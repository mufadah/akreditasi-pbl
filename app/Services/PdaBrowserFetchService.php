<?php

namespace App\Services;

use App\Exceptions\PdaBlockedException;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

class PdaBrowserFetchService
{
    /**
     * @return array<string, mixed>
     */
    public function fetchDosen(): array
    {
        $scriptPath = base_path('scripts/pda-fetch-dosen.mjs');
        if (! is_file($scriptPath)) {
            throw new RuntimeException('Script browser fetch PDA tidak ditemukan.');
        }

        $outputPath = storage_path('app/pda/dosen.json');
        $process = new Process([
            (string) env('PDA_NODE_BINARY', 'node'),
            $scriptPath,
        ], base_path());
        $process->setTimeout(900);
        $process->run();

        if (! $process->isSuccessful()) {
            $details = trim($process->getErrorOutput() ?: $process->getOutput());

            throw new RuntimeException(
                'Pengambilan data PDA dengan browser gagal: '.($details !== '' ? $details : 'proses browser gagal.')
            );
        }

        if (! is_file($outputPath) || ! is_readable($outputPath)) {
            throw new RuntimeException('Browser tidak menghasilkan file storage/app/pda/dosen.json yang dapat dibaca.');
        }

        $contents = file_get_contents($outputPath);
        if ($contents === false) {
            throw new RuntimeException('File hasil browser PDA tidak dapat dibaca.');
        }

        try {
            $payload = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('File hasil browser PDA bukan JSON yang valid.', previous: $exception);
        }

        if (! is_array($payload)) {
            throw new RuntimeException('File hasil browser PDA tidak berisi objek JSON yang dikenali.');
        }

        return $payload;
    }

    /**
     * Jalankan scripts/pda-fetch-publikasi.mjs (Chrome headless) dan kembalikan path file JSON.
     *
     * @throws PdaBlockedException
     */
    public function fetchPublications(int $pages = 0, ?string $year = null, ?string $output = null): string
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
