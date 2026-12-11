<?php

namespace App\Console\Commands;

use App\Exceptions\PdaBlockedException;
use App\Models\Luaran;
use App\Services\PdaBrowserFetchService;
use App\Services\PdaPublikasiSyncService;
use App\Services\PdaSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

#[Signature('pda:sync-publikasi {--pages=5} {--year=} {--file= : Impor dari file JSON hasil scripts/pda-fetch-publikasi.mjs tanpa mengakses PDA} {--import-dosen : Impor/perbarui master dosen TRK dan pengajar luar sebelum sinkronisasi} {--prodi=Teknologi Rekayasa Komputer : Program studi master dosen} {--homebase-only : Hanya dosen homebase tanpa pengajar luar} {--compact : Mode ringkas tanpa rincian per publikasi} {--no-browser : Jangan otomatis ambil data lewat Chrome saat Cloudflare memblokir} {--no-doi : Jangan cari DOI publikasi baru} {--doi-sleep=200 : Jeda pencarian DOI dalam milidetik}')]
#[Description('Sinkronisasi publikasi ilmiah dari PDA Polines')]
class SyncPdaPublikasiCommand extends Command
{
    public function handle(PdaPublikasiSyncService $syncService, PdaSyncService $pdaSyncService): int
    {
        $pages = filter_var($this->option('pages'), FILTER_VALIDATE_INT);
        $yearOption = $this->option('year');
        $year = $yearOption !== null && $yearOption !== '' ? (string) $yearOption : null;
        $isCompact = (bool) $this->option('compact');

        if ($pages === false || $pages < 1) {
            $this->error('Opsi --pages harus berupa bilangan bulat minimal 1.');

            return self::INVALID;
        }

        if ($year !== null && ! preg_match('/^\d{4}$/', $year)) {
            $this->error('Opsi --year harus berupa tahun empat digit.');

            return self::INVALID;
        }

        if ($this->option('import-dosen')) {
            $prodi = (string) ($this->option('prodi') ?: 'Teknologi Rekayasa Komputer');
            $homebaseOnly = (bool) $this->option('homebase-only');
            $isTrk = str_contains(strtolower($prodi), 'rekayasa komputer');
            $includePengajar = $isTrk && ! $homebaseOnly;

            $this->info("Mengimpor master data dosen [{$prodi}]".($includePengajar ? ' beserta dosen luar pengajar TRK' : '').' dari PDA...');
            $dosenRes = $pdaSyncService->importDosenMasterList(
                prodi: $prodi,
                includePengajarLuar: $includePengajar
            );
            $this->info("✔ Master dosen: Total {$dosenRes['total_dataset']}, Ditambahkan {$dosenRes['created']}, Diperbarui {$dosenRes['updated']}.");
        }

        $byDosen = [];

        $fileOption = $this->option('file');
        $filePath = is_string($fileOption) && $fileOption !== '' ? $this->resolvePath($fileOption) : null;

        if ($filePath !== null) {
            $this->info("Mengimpor publikasi dari file: {$filePath}");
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
                ];
                $byDosen[$nama]['total']++;

                if (! $isCompact) {
                    $badge = $item['status'] === 'created'
                        ? '<fg=green;options=bold>[BARU]</>'
                        : '<fg=cyan>[ADA]</>';
                    $tahun = $item['year'] ?? '-';
                    $typeName = $item['type']['name'] ?? '';
                    $this->line("   {$badge} [{$statusDosen}] <options=bold>{$nama}</> ({$tahun}) - {$typeName}");
                    $this->line("         <fg=gray>↳ \"{$item['title']}\"</>");
                }
            };

            if ($filePath !== null) {
                $result = $syncService->syncFromFile($filePath, $year, $onItem);
            } else {
                try {
                    $result = $syncService->sync(maxPages: $pages, year: $year, onItem: $onItem);
                } catch (PdaBlockedException $blocked) {
                    if ($this->option('no-browser')) {
                        throw $blocked;
                    }

                    $this->warn('Cloudflare memblokir akses langsung. Mengambil data lewat Chrome (butuh beberapa saat)...');
                    $fetchedFile = app(PdaBrowserFetchService::class)->fetchPublications(pages: $pages, year: $year);
                    $this->info("Data browser tersimpan di: {$fetchedFile}");

                    $result = $syncService->syncFromFile($fetchedFile, $year, $onItem);
                }
            }
        } catch (PdaBlockedException|ConnectionException|RuntimeException $exception) {
            $this->error('Sinkronisasi publikasi PDA gagal: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info("Halaman diproses: {$result['pages']}");
        $this->info("Publikasi ditambahkan: {$result['created']}");
        $this->info("Publikasi sudah ada: {$result['already_exists']}");

        $byType = $result['by_type'] ?? [];
        $this->info('Rincian jenis: Artikel '.($byType['journal'] ?? 0).', Buku '.($byType['book'] ?? 0).', Prosiding '.($byType['proceedings'] ?? 0).' (termasuk yang sudah ada)');

        $this->info("Publikasi dilewati: {$result['skipped']}");

        $this->enrichDoi($lastLuaranId);

        return self::SUCCESS;
    }

    private function enrichDoi(int $lastLuaranId): void
    {
        if ($this->option('no-doi') || ! Luaran::query()->where('id_luaran', '>', $lastLuaranId)->exists()) {
            return;
        }

        $this->newLine();
        $this->info('Mencari DOI publikasi baru lewat Crossref...');

        $this->call('luaran:enrich-doi', [
            '--after-id' => $lastLuaranId,
            '--ringkas' => true,
            '--trust-source' => true,
            '--sleep' => (int) $this->option('doi-sleep'),
        ]);
    }

    private function resolvePath(string $path): string
    {
        $isAbsolute = str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;

        return $isAbsolute ? $path : base_path($path);
    }
}
