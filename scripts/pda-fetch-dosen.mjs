import { spawn } from 'node:child_process';
import { access, mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { constants } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const baseUrl = 'https://pda.polines.ac.id';
const directoryUrl = `${baseUrl}/internal/dosen/list?limit=500`;
const outputPath = join(process.cwd(), 'storage', 'app', 'pda', 'dosen.json');
const challengeText = /just a moment|checking your browser|challenge-platform/i;
const sleep = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

function browserCandidates() {
    const candidates = [
        process.env.PDA_CHROME_PATH,
        process.platform === 'win32' ? 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe' : null,
        process.platform === 'win32' ? 'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe' : null,
        process.platform === 'win32' ? join(process.env.LOCALAPPDATA ?? '', 'Google', 'Chrome', 'Application', 'chrome.exe') : null,
        process.platform === 'win32' ? 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe' : null,
        process.platform === 'win32' ? join(process.env.LOCALAPPDATA ?? '', 'Microsoft', 'Edge', 'Application', 'msedge.exe') : null,
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/usr/bin/google-chrome',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        'chrome',
        'chromium',
    ].filter(Boolean);

    return candidates;
}

async function findBrowser() {
    for (const candidate of browserCandidates()) {
        if (candidate.includes('/') || candidate.includes('\\')) {
            try {
                await access(candidate, constants.F_OK);
                return candidate;
            } catch {
                continue;
            }
        }

        const pathDirectories = (process.env.PATH ?? '').split(process.platform === 'win32' ? ';' : ':');
        const extensions = process.platform === 'win32'
            ? (process.env.PATHEXT ?? '.EXE;.CMD;.BAT').split(';')
            : [''];

        for (const directory of pathDirectories) {
            for (const extension of extensions) {
                const executable = join(directory, `${candidate}${extension}`);
                try {
                    await access(executable, constants.F_OK);
                    return executable;
                } catch {
                    continue;
                }
            }
        }
    }

    throw new Error('Chrome/Chromium tidak ditemukan. Atur PDA_CHROME_PATH ke executable browser.');
}

async function waitForDevTools(portFile, browser, browserError) {
    const deadline = Date.now() + 20000;

    while (Date.now() < deadline) {
        if (browser.exitCode !== null) {
            throw new Error(`Chrome/Chromium berhenti lebih awal (exit code ${browser.exitCode}).`);
        }
        if (browserError.error) {
            throw new Error(`Chrome/Chromium tidak dapat dijalankan: ${browserError.error.message}`);
        }

        try {
            const [port] = (await readFile(portFile, 'utf8')).trim().split(/\r?\n/);
            if (port) {
                return port;
            }
        } catch {
            await sleep(100);
        }
    }

    throw new Error('Chrome/Chromium tidak membuka endpoint DevTools dalam 20 detik.');
}

async function connectToPage(port) {
    const response = await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' });
    if (!response.ok) {
        throw new Error(`Chrome DevTools mengembalikan HTTP ${response.status}.`);
    }

    const target = await response.json();
    const socket = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {
        socket.addEventListener('open', resolve, { once: true });
        socket.addEventListener('error', () => reject(new Error('Gagal tersambung ke Chrome DevTools.')), { once: true });
    });

    let commandId = 0;
    const pending = new Map();
    socket.addEventListener('message', ({ data }) => {
        const message = JSON.parse(data);
        if (!message.id || !pending.has(message.id)) {
            return;
        }

        const callbacks = pending.get(message.id);
        pending.delete(message.id);
        if (message.error) {
            callbacks.reject(new Error(message.error.message));
        } else {
            callbacks.resolve(message.result ?? {});
        }
    });

    return {
        close: () => socket.close(),
        command(method, params = {}) {
            return new Promise((resolve, reject) => {
                const id = ++commandId;
                pending.set(id, { resolve, reject });
                socket.send(JSON.stringify({ id, method, params }));
            });
        },
    };
}

async function evaluate(page, expression) {
    const result = await page.command('Runtime.evaluate', {
        expression,
        awaitPromise: true,
        returnByValue: true,
    });

    if (result.exceptionDetails) {
        throw new Error(result.exceptionDetails.text ?? 'JavaScript pada halaman PDA gagal dijalankan.');
    }

    return result.result?.value;
}

async function navigate(page, url) {
    await page.command('Page.navigate', { url });
    const deadline = Date.now() + 60000;

    while (Date.now() < deadline) {
        const state = await evaluate(page, `({
            ready: document.readyState,
            title: document.title,
            body: document.body?.innerText ?? ''
        })`);
        const body = state?.body?.trim() ?? '';

        if (state?.ready === 'complete' && body !== '' && !challengeText.test(`${state.title} ${body}`)) {
            return body;
        }

        await sleep(500);
    }

    throw new Error(`Halaman ${url} tidak selesai dimuat atau masih menampilkan challenge Cloudflare.`);
}

async function fetchPageData(page, url) {
    await navigate(page, `${baseUrl}/dosen?mode=tetap`);
    const response = await evaluate(page, `(async () => {
        const response = await fetch(${JSON.stringify(url)}, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        });

        return {
            status: response.status,
            cfMitigated: response.headers.get('cf-mitigated'),
            body: await response.text()
        };
    })()`);

    if (response.status === 403
        || response.cfMitigated
        || challengeText.test(response.body)) {
        throw new Error(`Direktori PDA tetap menampilkan Cloudflare challenge (HTTP ${response.status}).`);
    }

    if (response.status < 200 || response.status >= 300) {
        throw new Error(`Direktori PDA mengembalikan HTTP ${response.status}.`);
    }

    try {
        return JSON.parse(response.body);
    } catch {
        throw new Error('Respons direktori PDA bukan JSON yang valid.');
    }
}

async function fetchProfile(page, slug) {
    await navigate(page, `${baseUrl}/dosen/${encodeURIComponent(slug)}`);
    const serializedPage = await evaluate(page, `(
        document.querySelector('#app[data-page]')?.getAttribute('data-page')
        ?? document.querySelector('[data-page]')?.getAttribute('data-page')
        ?? null
    )`);

    if (!serializedPage) {
        throw new Error(`Profil dosen ${slug} tidak memuat data Inertia.`);
    }

    let pageData;
    try {
        pageData = JSON.parse(serializedPage);
    } catch {
        throw new Error(`Data Inertia profil dosen ${slug} bukan JSON yang valid.`);
    }

    if (!pageData.props || typeof pageData.props !== 'object') {
        throw new Error(`Profil dosen ${slug} tidak memiliki props Inertia.`);
    }

    return pageData.props;
}

async function main() {
    if (typeof WebSocket !== 'function') {
        throw new Error('Node.js perlu menyediakan WebSocket global untuk mengendalikan Chrome DevTools.');
    }

    const browserPath = await findBrowser();
    const userDataDirectory = await mkdtemp(join(tmpdir(), 'pda-dosen-chrome-'));
    const portFile = join(userDataDirectory, 'DevToolsActivePort');
    const browser = spawn(browserPath, [
        '--headless=new',
        '--disable-gpu',
        '--disable-dev-shm-usage',
        '--no-first-run',
        '--no-default-browser-check',
        '--remote-debugging-port=0',
        `--user-data-dir=${userDataDirectory}`,
        'about:blank',
    ], { stdio: 'ignore' });
    const browserError = { error: null };
    browser.on('error', (error) => {
        browserError.error = error;
    });
    let page;

    try {
        const port = await waitForDevTools(portFile, browser, browserError);
        page = await connectToPage(port);
        await page.command('Page.enable');
        await page.command('Runtime.enable');

        const directory = await fetchPageData(page, directoryUrl);
        const lecturers = Array.isArray(directory) ? directory : directory.data;
        if (!Array.isArray(lecturers)) {
            throw new Error('Respons direktori PDA tidak berisi daftar data dosen.');
        }

        const profiles = {};
        for (const lecturer of lecturers) {
            const slug = typeof lecturer?.slug === 'string' ? lecturer.slug.trim() : '';
            if (slug === '' || Object.hasOwn(profiles, slug)) {
                continue;
            }

            profiles[slug] = await fetchProfile(page, slug);
            await sleep(300);
        }

        await mkdir(join(process.cwd(), 'storage', 'app', 'pda'), { recursive: true });
        await writeFile(outputPath, `${JSON.stringify({
            data: lecturers,
            profiles,
            captured_at: new Date().toISOString(),
        }, null, 2)}\n`, 'utf8');
        process.stdout.write(`Data dosen dan ${Object.keys(profiles).length} profil tersimpan di storage/app/pda/dosen.json\n`);
    } finally {
        page?.close();
        if (!browserError.error && browser.exitCode === null && browser.signalCode === null) {
            browser.kill();
            await new Promise((resolve) => browser.once('close', resolve));
        }
        await rm(userDataDirectory, { recursive: true, force: true });
    }
}

main().catch((error) => {
    process.stderr.write(`${error.message}\n`);
    process.exitCode = 1;
});
