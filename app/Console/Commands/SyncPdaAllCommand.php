<?php

namespace App\Console\Commands;

use App\Exceptions\PdaBlockedException;
use App\Models\Luaran;
use App\Services\PdaBrowserFetchService;
use App\Services\PdaDosenMasterSyncService;
use App\Services\PdaPublikasiSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

#[Signature('pda:sync-all {--prodi=Teknologi Rekayasa Komputer : Nama program studi} {--file= : Impor publikasi dari file JSON hasil scripts/pda-fetch-publikasi.mjs} {--compact : Mode ringkas tanpa log rincian per publikasi} {--no-browser : Jangan otomatis ambil data lewat Chrome saat Cloudflare memblokir} {--no-doi : Jangan cari DOI publikasi baru} {--doi-sleep=200 : Jeda pencarian DOI dalam milidetik}')]
#[Description('Sinkronisasi master dosen dan seluruh publikasi PDA, dengan opsi impor file dan fallback browser')]
class SyncPdaAllCommand extends Command
{
    public function handle(PdaDosenMasterSyncService $dosenMasterService, PdaPublikasiSyncService $publikasiService): int
    {
        $this->info('========================================================');
        $this->info('  SINKRONISASI OTOMATIS PDA POLINES (DOSEN & PUBLIKASI)  ');
        $this->info('========================================================');

        $isCompact = (bool) $this->option('compact');

        // 1. Sinkronisasi master dosen PDA
        $this->newLine();
        $this->line('1. Menyinkronkan master dosen PDA...');
        try {
            $dosenRes = $dosenMasterService->sync();
        } catch (ConnectionException|RuntimeException $exception) {
            $this->error("   ✘ Gagal sinkron master dosen: {$exception->getMessage()}");

            return self::FAILURE;
        }
        $this->info("   ✔ Dosen ditambah  : {$dosenRes['created']}");
        $this->info("   ✔ Dosen diperbarui: {$dosenRes['updated']}");
        $this->info("   ✔ Jabatan diisi   : {$dosenRes['updated_jabatan']}");
        $this->info("   ✔ Homebase diisi  : {$dosenRes['updated_homebase']}");

        // 2. Sinkronisasi Publikasi PDA (Siklus 3 Bulanan / Berkala)
        $this->newLine();
        $this->line('2. Menyinkronkan publikasi ilmiah PDA Polines...');
        if (! $isCompact) {
            $this->comment('   [LOG RINCIAN TEMUAN PUBLIKASI AKTIF]');
        }

        $byDosen = [];

        $fileOption = $this->option('file');
        $filePath = is_string($fileOption) && $fileOption !== '' ? $this->resolvePath($fileOption) : null;

        if ($filePath !== null) {
            $this->info("   Mengimpor publikasi dari file: {$filePath}");
        }

        $lastLuaranId = (int) (Luaran::max('id_luaran') ?? 0);

        try {
            $onItem = function (array $item) use ($isCompact, &$byDosen) {
                $nama = $item['dosen']->nama_dosen;
                $statusDosen = $item['dosen']->status_dosen ?? 'DTPS';

                $byDosen[$nama] ??= [
                    'nama' => $nama,
                    'status' => $statusDosen,
                    'total' => 0,
                    'scopus' => 0,
                    'sinta' => 0,
                    'prosiding' => 0,
                    'buku' => 0,
                ];
                $byDosen[$nama]['total']++;

                $kind = $item['type']['kind'] ?? '';
                $typeName = $item['type']['name'] ?? '';
                if (str_contains(strtolower($typeName), 'internasional bereputasi')) {
                    $byDosen[$nama]['scopus']++;
                } elseif (str_contains(strtolower($typeName), 'nasional terakreditasi')) {
                    $byDosen[$nama]['sinta']++;
                } elseif ($kind === 'proceedings') {
                    $byDosen[$nama]['prosiding']++;
                } elseif ($kind === 'book') {
                    $byDosen[$nama]['buku']++;
                }

                if (! $isCompact) {
                    $badge = $item['status'] === 'created'
                        ? '<fg=green;options=bold>[BARU]</>'
                        : '<fg=cyan>[ADA]</>';
                    $tahun = $item['year'] ?? '-';
                    $this->line("   {$badge} [{$statusDosen}] <options=bold>{$nama}</> ({$tahun}) - {$typeName}");
                    $this->line("         <fg=gray>↳ \"{$item['title']}\"</>");
                }
            };

            if ($filePath !== null) {
                $pubRes = $publikasiService->syncFromFile($filePath, null, $onItem);
            } else {
                try {
                    $pubRes = $publikasiService->sync(maxPages: 50, onItem: $onItem);
                } catch (PdaBlockedException $blocked) {
                    if ($this->option('no-browser')) {
                        throw $blocked;
                    }

                    $this->warn('   ⚠ Cloudflare memblokir akses langsung. Mengambil data lewat Chrome (butuh beberapa saat)...');
                    $fetchedFile = app(PdaBrowserFetchService::class)->fetchPublications();
                    $this->info("   Data browser tersimpan di: {$fetchedFile}");

                    $pubRes = $publikasiService->syncFromFile($fetchedFile, null, $onItem);
                }
            }

            $this->newLine();
            $totalLuaran = Luaran::count();
            $this->info("   ✔ Halaman diproses        : {$pubRes['pages']}");
            $this->info("   ✔ Publikasi baru ditambah : {$pubRes['created']}");
            $this->info("   ✔ Sudah ada di database   : {$pubRes['already_exists']} (up-to-date)");
            $this->info("   ✔ Dilewati (prodi lain)   : {$pubRes['skipped']}");
            $this->info("   ✔ Total luaran tersimpan  : {$totalLuaran}");

            if (! $isCompact && ! empty($byDosen)) {
                $this->newLine();
                $this->info('--- REKAPITULASI TEMUAN PUBLIKASI PER DOSEN (LAM INFOKOM) ---');
                uasort($byDosen, fn ($a, $b) => $b['total'] <=> $a['total']);
                $this->table(
                    ['Nama Dosen', 'Status', 'Total', 'Jurnal Scopus', 'Jurnal SINTA', 'Prosiding', 'Buku'],
                    array_values($byDosen)
                );
            }
        } catch (PdaBlockedException|ConnectionException|RuntimeException $e) {
            $this->error("   ✘ Gagal sinkronisasi publikasi: {$e->getMessage()}");

            return self::FAILURE;
        }

        if (! $this->option('no-doi') && Luaran::query()->where('id_luaran', '>', $lastLuaranId)->exists()) {
            $this->newLine();
            $this->info('3. Mencari DOI publikasi baru lewat Crossref...');
            $this->call('luaran:enrich-doi', [
                '--after-id' => $lastLuaranId,
                '--ringkas' => true,
                '--trust-source' => true,
                '--sleep' => (int) $this->option('doi-sleep'),
            ]);
        }

        $this->newLine();
        $this->info('✔ Seluruh proses sinkronisasi PDA selesai dengan sukses.');

        return self::SUCCESS;
    }

    private function resolvePath(string $path): string
    {
        $isAbsolute = str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;

        return $isAbsolute ? $path : base_path($path);
    }
}
