<?php

namespace App\Services;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

class PdaBrowserFetchService
{
    /**
     * @return array<string, mixed>
     */
    public function fetch(): array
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
}
