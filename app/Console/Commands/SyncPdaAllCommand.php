<?php

namespace App\Console\Commands;

use App\Models\Luaran;
use App\Services\PdaDosenMasterSyncService;
use App\Services\PdaPublikasiSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

#[Signature('pda:sync-all {--compact : Mode ringkas tanpa log rincian per publikasi}')]
#[Description('Satu perintah otomatis: sinkronisasi master dosen dan seluruh publikasi PDA')]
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

        try {
            $pubRes = $publikasiService->sync(
                maxPages: 50,
                onItem: function (array $item) use ($isCompact, &$byDosen) {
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
                }
            );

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
        } catch (ConnectionException|RuntimeException $e) {
            $this->error("   ✘ Gagal sinkronisasi publikasi: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('✔ Seluruh proses sinkronisasi PDA selesai dengan sukses.');

        return self::SUCCESS;
    }
}
