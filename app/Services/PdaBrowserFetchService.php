<?php

namespace App\Services;

use App\Exceptions\PdaBlockedException;
use Symfony\Component\Process\Process;

class PdaBrowserFetchService
{
    /**
     * Jalankan scripts/pda-fetch-publikasi.mjs (Chrome headless) dan kembalikan path file JSON.
     *
     * @throws PdaBlockedException
     */
    public function fetch(int $pages = 0, ?string $year = null, ?string $output = null): string
    {
        $script = base_path('scripts/pda-fetch-publikasi.mjs');

        if (! is_file($script)) {
            throw new PdaBlockedException("Script browser tidak ditemukan: {$script}");
        }

        $node = $this->nodeBinary();

        if ($node === null) {
            throw new PdaBlockedException(
                'Node.js tidak ditemukan. Pasang Node.js atau jalankan `node scripts/pda-fetch-publikasi.mjs` manual lalu impor dengan --file.'
            );
        }

        $output ??= storage_path('app/pda/publikasi.json');

        $command = [$node, $script, "--out={$output}"];

        if ($pages > 0) {
            $command[] = "--pages={$pages}";
        }

        if ($year !== null) {
            $command[] = "--year={$year}";
        }

        $process = new Process($command, base_path(), null, null, 900);
        $process->run();

        if (! $process->isSuccessful()) {
            $detail = trim($process->getErrorOutput()) ?: trim($process->getOutput());

            throw new PdaBlockedException('Gagal mengambil data lewat browser: '.($detail !== '' ? $detail : 'proses keluar dengan kode '.$process->getExitCode()));
        }

        if (! is_file($output)) {
            throw new PdaBlockedException("Browser selesai tetapi file publikasi tidak terbentuk: {$output}");
        }

        return $output;
    }

    private function nodeBinary(): ?string
    {
        $candidates = array_filter([
            env('NODE_BINARY'),
            'node',
            'C:/Program Files/nodejs/node.exe',
            'C:/Program Files (x86)/nodejs/node.exe',
        ]);

        foreach ($candidates as $candidate) {
            $process = new Process([$candidate, '--version'], base_path(), null, null, 15);

            try {
                $process->run();

                if ($process->isSuccessful()) {
                    return $candidate;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }
}
