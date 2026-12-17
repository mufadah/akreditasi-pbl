<?php

namespace App\Console\Commands;

use App\Models\Dosen;
use App\Services\PdaSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncPdaKegiatanCommand extends Command
{
    protected $signature = 'pda:sync-kegiatan
                            {--dosen= : ID dosen tertentu (default: semua dosen DTPS)}
                            {--dry-run : Hitung saja, tidak menyimpan apa pun}';

    protected $description = 'Impor seluruh riwayat Penelitian & PkM dosen DTPS (prodi TRK) dari PDA Polines';

    public function handle(PdaSyncService $service): int
    {
        $query = Dosen::query()->where('status_dosen', 'DTPS')->orderBy('id_dosen');
        if ($this->option('dosen')) {
            $query->where('id_dosen', (int) $this->option('dosen'));
        }

        $dosenList = $query->get();
        if ($dosenList->isEmpty()) {
            $this->warn('Tidak ada dosen DTPS yang cocok.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $this->info(($dryRun ? '[DRY-RUN] ' : '')."Mengimpor Penelitian & PkM untuk {$dosenList->count()} dosen...");

        $total = ['penelitian' => 0, 'pengabdian' => 0, 'anggota_ditambahkan' => 0, 'dilewati' => 0];

        DB::beginTransaction();

        try {
            foreach ($dosenList as $dosen) {
                $slug = $service->resolvePdaSlug($dosen);
                $detail = $slug ? $service->fetchLecturerFromPda($slug) : null;

                if (! $detail) {
                    $this->warn("  ✘ [{$dosen->nama_dosen}] profil PDA tidak ditemukan / gagal diambil.");

                    continue;
                }

                $hasil = $service->syncKegiatanHistory($dosen, $detail);
                foreach ($hasil as $kunci => $jumlah) {
                    $total[$kunci] += $jumlah;
                }

                $this->line("  ✔ [{$dosen->nama_dosen}] penelitian baru {$hasil['penelitian']}, PkM baru {$hasil['pengabdian']}, anggota ditambah {$hasil['anggota_ditambahkan']}, dilewati {$hasil['dilewati']}");

                usleep(300000);
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error('Gagal: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info("Total: penelitian baru {$total['penelitian']}, PkM baru {$total['pengabdian']}, anggota ditambah {$total['anggota_ditambahkan']}, dilewati {$total['dilewati']}".($dryRun ? ' (TIDAK disimpan)' : ''));

        return self::SUCCESS;
    }
}
