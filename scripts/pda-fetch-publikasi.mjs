#!/usr/bin/env node
/**
 * Mengambil data publikasi PDA Polines lewat Chrome (headless) agar lolos
 * Cloudflare managed challenge yang memblokir HTTP client biasa.
 *
 * Hasil disimpan sebagai JSON yang bisa diimpor dengan:
 *   php artisan pda:sync-publikasi --file=storage/app/pda/publikasi.json
 *
 * Pemakaian:
 *   node scripts/pda-fetch-publikasi.mjs [--pages=10] [--year=2025] [--limit=50]
 *                                        [--out=storage/app/pda/publikasi.json] [--headless=0]
 *
 * Path Chrome bisa diatur lewat environment CHROME_PATH.
 */
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const API_URL = 'https://pda.polines.ac.id/internal/publikasi/list';
const USER_AGENT =
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

const options = {
    pages: null,
    year: null,
    limit: 50,
    concurrency: 4,
    out: 'storage/app/pda/publikasi.json',
    headless: true,
    challengeTimeoutMs: 120_000,
};

for (const arg of process.argv.slice(2)) {
    const match = /^--([a-z-]+)(?:=(.*))?$/.exec(arg);

    if (!match) {
        continue;
    }

    const [, key, value] = match;
    const numeric = Number(value);

    switch (key) {
        case 'pages':
            options.pages = Number.isFinite(numeric) && numeric > 0 ? numeric : null;
            break;
        case 'year':
            options.year = value ? String(value) : null;
            break;
        case 'limit':
            options.limit = Number.isFinite(numeric) && numeric > 0 ? numeric : 50;
            break;
        case 'concurrency':
            options.concurrency = Number.isFinite(numeric) && numeric > 0 ? numeric : 4;
            break;
        case 'out':
            options.out = value || options.out;
            break;
        case 'headless':
            options.headless = value !== '0';
            break;
        case 'timeout':
            options.challengeTimeoutMs = Number.isFinite(numeric) && numeric > 0 ? numeric * 1000 : options.challengeTimeoutMs;
            break;
    }
}

function findChrome() {
    if (process.env.CHROME_PATH && fs.existsSync(process.env.CHROME_PATH)) {
        return process.env.CHROME_PATH;
    }

    const candidates = [
        'C:/Program Files/Google/Chrome/Application/chrome.exe',
        'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
        `${process.env.LOCALAPPDATA}/Google/Chrome/Application/chrome.exe`,
        'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
        'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
        '/usr/bin/google-chrome',
        '/usr/bin/google-chrome-stable',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ];

    return candidates.find((candidate) => candidate && fs.existsSync(candidate)) ?? null;
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

class Cdp {
    constructor(socket) {
        this.socket = socket;
        this.nextId = 0;
        this.pending = new Map();
    }

    static async connect(webSocketUrl) {
        const socket = new WebSocket(webSocketUrl);

        await new Promise((resolve, reject) => {
            socket.addEventListener('open', resolve, { once: true });
            socket.addEventListener('error', () => reject(new Error('Gagal terhubung ke Chrome DevTools.')), { once: true });
        });

        const client = new Cdp(socket);

        socket.addEventListener('message', (event) => {
            const message = JSON.parse(event.data);

            if (!message.id || !client.pending.has(message.id)) {
                return;
            }

            const { resolve, reject } = client.pending.get(message.id);
            client.pending.delete(message.id);

            if (message.error) {
                reject(new Error(message.error.message));
            } else {
                resolve(message.result);
            }
        });

        return client;
    }

    send(method, params = {}) {
        const id = ++this.nextId;

        return new Promise((resolve, reject) => {
            this.pending.set(id, { resolve, reject });
            this.socket.send(JSON.stringify({ id, method, params }));
        });
    }

    async evaluate(expression, { awaitPromise = false } = {}) {
        const result = await this.send('Runtime.evaluate', {
            expression,
            awaitPromise,
            returnByValue: true,
        });

        if (result.exceptionDetails) {
            throw new Error(result.exceptionDetails.exception?.description ?? 'Evaluasi JavaScript di halaman gagal.');
        }

        return result.result?.value;
    }

    close() {
        this.socket.close();
    }
}

async function waitForDevToolsPort(userDataDir, timeoutMs = 20_000) {
    const portFile = path.join(userDataDir, 'DevToolsActivePort');
    const deadline = Date.now() + timeoutMs;

    while (Date.now() < deadline) {
        if (fs.existsSync(portFile)) {
            const [port] = fs.readFileSync(portFile, 'utf8').split('\n');
            const parsed = Number(port);

            if (parsed > 0) {
                return parsed;
            }
        }

        await sleep(200);
    }

    throw new Error('Chrome tidak membuka port DevTools. Coba jalankan ulang atau set CHROME_PATH.');
}

async function firstPageTarget(port) {
    const deadline = Date.now() + 10_000;

    while (Date.now() < deadline) {
        const response = await fetch(`http://127.0.0.1:${port}/json/list`);

        if (response.ok) {
            const targets = await response.json();
            const page = targets.find((target) => target.type === 'page' && target.webSocketDebuggerUrl);

            if (page) {
                return page;
            }
        }

        await sleep(200);
    }

    throw new Error('Tidak menemukan tab Chrome untuk dijalankan.');
}

async function waitForJsonBody(cdp, timeoutMs) {
    const deadline = Date.now() + timeoutMs;

    while (Date.now() < deadline) {
        const firstCharacter = await cdp.evaluate(
            "document.body ? document.body.innerText.trim().slice(0, 1) : ''",
        );

        if (firstCharacter === '{' || firstCharacter === '[') {
            return;
        }

        await sleep(500);
    }

    const title = await cdp.evaluate('document.title');

    throw new Error(`Cloudflare challenge belum selesai setelah ${Math.round(timeoutMs / 1000)} detik (judul halaman: "${title}").`);
}

async function main() {
    const chromePath = findChrome();

    if (!chromePath) {
        throw new Error('Chrome/Edge tidak ditemukan. Set environment CHROME_PATH ke executable browser.');
    }

    const userDataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'pda-fetch-'));
    const chromeArgs = [
        options.headless ? '--headless=new' : '--new-window',
        '--remote-debugging-port=0',
        `--user-data-dir=${userDataDir}`,
        '--no-first-run',
        '--no-default-browser-check',
        '--disable-background-networking',
        '--disable-blink-features=AutomationControlled',
        '--disable-dev-shm-usage',
        '--no-sandbox',
        '--window-size=1280,900',
        'about:blank',
    ];

    const chrome = spawn(chromePath, chromeArgs, { stdio: ['ignore', 'ignore', 'pipe'] });
    let chromeError = '';
    chrome.stderr.on('data', (chunk) => {
        chromeError += chunk.toString();
    });

    const cleanup = () => {
        try {
            chrome.kill();
        } catch {
            // Proses mungkin sudah selesai.
        }

        try {
            fs.rmSync(userDataDir, { recursive: true, force: true });
        } catch {
            // Folder sementara mungkin masih dipakai; biarkan.
        }
    };

    process.on('SIGINT', () => {
        cleanup();
        process.exit(130);
    });

    try {
        const port = await waitForDevToolsPort(userDataDir);
        const target = await firstPageTarget(port);
        const cdp = await Cdp.connect(target.webSocketDebuggerUrl);

        await cdp.send('Page.enable');
        await cdp.send('Runtime.enable');
        await cdp.send('Network.enable');
        await cdp.send('Network.setUserAgentOverride', {
            userAgent: USER_AGENT,
            acceptLanguage: 'id-ID,id;q=0.9,en;q=0.8',
            platform: 'Win32',
        });

        const firstUrl = `${API_URL}?page=1&limit=${options.limit}&sort=tanggal&direction=desc`;
        await cdp.send('Page.navigate', { url: firstUrl });
        await waitForJsonBody(cdp, options.challengeTimeoutMs);

        process.stdout.write(`Cloudflare lolos, mengambil publikasi (limit ${options.limit}/halaman)...\n`);

        const payload = await cdp.evaluate(
            `(async () => {
                const apiUrl = ${JSON.stringify(API_URL)};
                const limit = ${options.limit};
                const maxPages = ${options.pages === null ? 'null' : options.pages};
                const concurrency = ${options.concurrency};

                const fetchPage = async (page) => {
                    const url = apiUrl + '?' + new URLSearchParams({
                        page: String(page),
                        limit: String(limit),
                        sort: 'tanggal',
                        direction: 'desc',
                    });
                    const response = await fetch(url, {
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    const text = await response.text();

                    if (!response.ok) {
                        throw new Error('Halaman ' + page + ' mengembalikan HTTP ' + response.status);
                    }

                    try {
                        return JSON.parse(text);
                    } catch (error) {
                        throw new Error('Halaman ' + page + ' bukan JSON (kemungkinan Cloudflare challenge).');
                    }
                };

                const firstPage = await fetchPage(1);
                const lastPage = Math.min(Number(firstPage.last_page || 1), maxPages ?? Number.MAX_SAFE_INTEGER);
                const results = new Array(lastPage + 1);
                results[1] = firstPage;

                let nextPage = 2;

                const worker = async () => {
                    while (nextPage <= lastPage) {
                        const page = nextPage++;
                        results[page] = await fetchPage(page);
                    }
                };

                await Promise.all(Array.from({ length: concurrency }, worker));

                return {
                    total: Number(results[1].total || 0),
                    last_page: lastPage,
                    pages: results.slice(1).filter(Boolean),
                };
            })()`,
            { awaitPromise: true },
        );

        let pages = payload.pages;

        if (options.year) {
            pages = pages.map((page) => ({
                ...page,
                data: (page.data ?? []).filter((item) => String(item?.tahun ?? '') === options.year),
            }));
        }

        const totalItems = pages.reduce((total, page) => total + (page.data?.length ?? 0), 0);
        const outPath = path.resolve(process.cwd(), options.out);

        fs.mkdirSync(path.dirname(outPath), { recursive: true });
        fs.writeFileSync(
            outPath,
            JSON.stringify({
                source: API_URL,
                fetched_at: new Date().toISOString(),
                year: options.year,
                total: totalItems,
                last_page: payload.last_page,
                pages,
            }),
        );

        process.stdout.write(
            `Selesai: ${pages.length} halaman, ${totalItems} publikasi -> ${outPath}\n`,
        );

        cdp.close();
    } catch (error) {
        const detail = chromeError.trim().split('\n').filter(Boolean).slice(-2).join(' | ');
        process.stderr.write(`Gagal: ${error.message}${detail ? ` (${detail})` : ''}\n`);
        process.exitCode = 1;
    } finally {
        cleanup();
    }
}

main();
