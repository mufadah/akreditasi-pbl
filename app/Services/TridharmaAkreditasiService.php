<?php

namespace App\Services;

use App\Models\Dosen;
use App\Models\Hki;
use App\Models\Kegiatan;
use App\Models\KerjaSama;
use App\Models\Luaran;
use App\Models\PendanaanKegiatan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Ringkasan Tridharma untuk konsumen API Akreditasi.
 *
 * Semua filter memakai id_prodi (dosen), tahun, dan batas halaman yang sama
 * dengan kontrak endpoint daftar. Data lama tetap dihitung, tetapi tidak
 * digandakan dengan data unified ketika keduanya terisi.
 */
class TridharmaAkreditasiService
{
    /** @param array{id_prodi?: int|string|null, tahun?: int|null} $filters */
    public function summary(array $filters): array
    {
        $idProdi = $filters['id_prodi'] ?? null;
        $tahun = $filters['tahun'] ?? null;

        $dosen = $this->dosen($idProdi, $tahun);
        $kegiatan = $this->kegiatan($idProdi, $tahun);
        $pendanaan = $this->pendanaan($idProdi, $tahun);
        $luaran = $this->luaran($idProdi, $tahun);
        $hki = $this->hki($idProdi, $tahun, $luaran['records']);
        $kerjaSama = $this->kerjaSama($idProdi, $tahun);

        $publikasi = $luaran['publikasi'];

        return [
            'filter' => [
                'id_prodi' => $idProdi,
                'tahun' => $tahun,
            ],
            'dosen' => $dosen,
            'kegiatan' => $kegiatan['ringkasan'],
            'penelitian' => $kegiatan['penelitian'],
            'pkm' => $kegiatan['pkm'],
            'hibah' => $pendanaan,
            'publikasi' => $publikasi,
            'hki' => $hki,
            'kerja_sama' => $kerjaSama,
            // Kompatibilitas dengan respons lama /api/v1/tridharma/summary.
            'luaran' => $luaran['semua'],
            'grand_total' => $kegiatan['ringkasan']['total']
                + $publikasi['total']
                + $hki['total'],
        ];
    }

    /** @return array<string, mixed> */
    private function dosen(int|string|null $idProdi, ?int $tahun): array
    {
        $query = Dosen::query();

        if ($idProdi !== null) {
            $this->whereProdiDosen($query, $idProdi);
        }

        if ($tahun !== null) {
            $query->where(function (Builder $q) use ($tahun) {
                $q->whereHas('anggotaKegiatan.kegiatan', function (Builder $k) use ($tahun) {
                    $this->filterTahunKegiatan($k, $tahun);
                })->orWhereHas('luaran', function (Builder $l) use ($tahun) {
                    $this->filterTahunLuaran($l, $tahun);
                });
            });
        }

        $status = (clone $query)
            ->select('status_dosen', \Illuminate\Support\Facades\DB::raw('count(*) as total'))
            ->groupBy('status_dosen')
            ->pluck('total', 'status_dosen');

        return [
            'total' => (clone $query)->count(),
            'total_aktif' => (clone $query)->where('status_dosen', 'DTPS')->count(),
            'by_status' => [
                'dtps' => (int) ($status['DTPS'] ?? 0),
                'non_dtps' => (int) ($status['Non-DTPS'] ?? 0),
                'lainnya' => (int) $status->except(['DTPS', 'Non-DTPS'])->sum(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function kegiatan(int|string|null $idProdi, ?int $tahun): array
    {
        $query = Kegiatan::query()->with('jenisKegiatan');

        if ($tahun !== null) {
            $this->filterTahunKegiatan($query, $tahun);
        }

        if ($idProdi !== null) {
            $query->whereHas('anggota.dosen', fn (Builder $q) => $this->whereProdiDosen($q, $idProdi));
        }

        $penelitian = (clone $query)->where(function (Builder $q) {
            $q->whereHas('jenisKegiatan', function (Builder $j) {
                $j->whereRaw('LOWER(nama_jenis_kegiatan) LIKE ?', ['%penelitian%']);
            })->orWhereNotNull('id_jenis_kegiatan');
        });

        $pkm = (clone $query)->whereHas('jenisKegiatan', function (Builder $j) {
            $j->whereRaw('LOWER(nama_jenis_kegiatan) LIKE ?', ['%pkm%'])
                ->orWhereRaw('LOWER(nama_jenis_kegiatan) LIKE ?', ['%pengabdian%']);
        });

        // Kegiatan yang bukan PkM dikategorikan sebagai penelitian agar total
        // tetap kompatibel dengan kontrak lama yang hanya mengenal dua jenis.
        $penelitian = $penelitian->whereDoesntHave('jenisKegiatan', function (Builder $j) {
            $j->whereRaw('LOWER(nama_jenis_kegiatan) LIKE ?', ['%pkm%'])
                ->orWhereRaw('LOWER(nama_jenis_kegiatan) LIKE ?', ['%pengabdian%']);
        });

        return [
            'ringkasan' => [
                'total' => (clone $query)->count(),
                'by_jenis' => [
                    'penelitian' => (clone $penelitian)->count(),
                    'pkm' => (clone $pkm)->count(),
                ],
            ],
            'penelitian' => [
                'total' => (clone $penelitian)->count(),
                'by_status' => $this->statusKegiatan($penelitian),
            ],
            'pkm' => [
                'total' => (clone $pkm)->count(),
                'by_status' => $this->statusKegiatan($pkm),
            ],
        ];
    }

    /** @return array<string, int> */
    private function statusKegiatan(Builder $query): array
    {
        $status = (clone $query)
            ->select('status_kegiatan', \Illuminate\Support\Facades\DB::raw('count(*) as total'))
            ->groupBy('status_kegiatan')
            ->pluck('total', 'status_kegiatan');

        $normalize = static function (string $key) {
            return mb_strtolower(trim($key));
        };

        $byStatus = ['berjalan' => 0, 'selesai' => 0, 'usulan' => 0, 'lainnya' => 0];
        foreach ($status as $nama => $total) {
            $key = $normalize((string) $nama);
            $target = match ($key) {
                'berjalan', 'berlangsung', 'in progress' => 'berjalan',
                'selesai', 'completed' => 'selesai',
                'usulan', 'diusulkan', 'proposal' => 'usulan',
                default => 'lainnya',
            };
            $byStatus[$target] += (int) $total;
        }

        return $byStatus;
    }

    /** @return array<string, mixed> */
    private function pendanaan(int|string|null $idProdi, ?int $tahun): array
    {
        $query = PendanaanKegiatan::query()->whereHas('kegiatan');

        if ($idProdi !== null) {
            $query->whereHas('kegiatan.anggota.dosen', fn (Builder $q) => $this->whereProdiDosen($q, $idProdi));
        }

        if ($tahun !== null) {
            $query->where(function (Builder $q) use ($tahun) {
                $q->where('tahun', $tahun)
                    ->orWhere('tahun_pendanaan', $tahun)
                    ->orWhereHas('kegiatan', function (Builder $k) use ($tahun) {
                        $this->filterTahunKegiatan($k, $tahun);
                    });
            });
        }

        $records = (clone $query)->get(['jumlah_dana', 'tingkat_dana', 'jenis_kegiatan']);
        $tingkat = $this->zeroKeys(config('tridharma.pendanaan.tingkat', []));

        foreach ($records as $record) {
            $key = mb_strtolower((string) ($record->tingkat_dana ?: 'lainnya'));
            if (! array_key_exists($key, $tingkat)) {
                $key = 'lainnya';
                $tingkat[$key] = ($tingkat[$key] ?? 0) + 1;
            } else {
                $tingkat[$key]++;
            }
        }

        return [
            'total' => $records->count(),
            'total_dana' => (float) $records->sum('jumlah_dana'),
            'by_tingkat' => $tingkat,
            'by_jenis_kegiatan' => [
                'penelitian' => $records->filter(fn ($r) => $this->isPenelitian($r->jenis_kegiatan))->count(),
                'pkm' => $records->filter(fn ($r) => $this->isPkm($r->jenis_kegiatan))->count(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function luaran(int|string|null $idProdi, ?int $tahun): array
    {
        $query = Luaran::query()->with('jenisLuaran');

        if ($idProdi !== null) {
            $query->whereHas('dosen', fn (Builder $q) => $this->whereProdiDosen($q, $idProdi));
        }

        if ($tahun !== null) {
            $this->filterTahunLuaran($query, $tahun);
        }

        $records = (clone $query)->get();
        $kategori = $this->zeroKeys(config('tridharma.publikasi.kategori', []));
        $publikasiRecords = $records->filter(function ($record) {
            return in_array(
                $this->kategoriPublikasi($record),
                config('tridharma.publikasi.kategori', []),
                true
            );
        });

        foreach ($publikasiRecords as $record) {
            $key = $this->kategoriPublikasi($record);
            $kategori[$key] = ($kategori[$key] ?? 0) + 1;
        }

        $byJenis = (clone $query)
            ->join('jenis_luaran', 'luaran.id_jenis_luaran', '=', 'jenis_luaran.id_jenis_luaran')
            ->select('jenis_luaran.nama_jenis_luaran', \Illuminate\Support\Facades\DB::raw('count(luaran.id_luaran) as total'))
            ->groupBy('jenis_luaran.nama_jenis_luaran')
            ->pluck('total', 'nama_jenis_luaran');

        return [
            'records' => $records,
            'semua' => [
                'total' => $records->count(),
                'by_jenis' => $byJenis,
            ],
            'publikasi' => [
                'total' => $publikasiRecords->count(),
                'by_kategori' => $kategori,
            ],
        ];
    }

    /**
     * @param Collection<int, Luaran> $luaranRecords
     * @return array<string, mixed>
     */
    private function hki(int|string|null $idProdi, ?int $tahun, Collection $luaranRecords): array
    {
        $jenis = $this->zeroKeys(config('tridharma.hki.kategori', []));
        $status = $this->zeroKeys(config('tridharma.hki.status', []));
        $denganBukti = 0;

        $unified = $luaranRecords->filter(fn ($record) => $this->isHkiLuaran($record));

        if ($unified->isNotEmpty()) {
            foreach ($unified as $record) {
                $kategori = $this->kategoriHki($record->kategori_hki, $record->jenis_hki);
                $jenis[$kategori] = ($jenis[$kategori] ?? 0) + 1;

                $statusKey = mb_strtolower((string) ($record->status_hki ?: 'lainnya'));
                if (! array_key_exists($statusKey, $status)) {
                    $statusKey = 'lainnya';
                    $status[$statusKey] = ($status[$statusKey] ?? 0) + 1;
                } else {
                    $status[$statusKey]++;
                }

                if (! empty($record->tautan_hki) || $record->evidence()->exists()) {
                    $denganBukti++;
                }
            }

            return [
                'total' => $unified->count(),
                'by_jenis' => $jenis,
                'by_status' => $status,
                'dengan_evidence' => $denganBukti,
                'sumber' => 'luaran',
            ];
        }

        // Fallback untuk instalasi yang belum memakai tabel luaran terpadu.
        $query = Hki::query()->with('jenisHki');
        if ($idProdi !== null) {
            $query->whereHas('dosen', fn (Builder $q) => $this->whereProdiDosen($q, $idProdi));
        }
        if ($tahun !== null) {
            $query->where('tahun', $tahun);
        }

        $records = (clone $query)->get();
        foreach ($records as $record) {
            $kategori = $this->kategoriHki(
                $record->kategori_hki,
                $record->jenisHki?->nama_hki
            );
            $jenis[$kategori] = ($jenis[$kategori] ?? 0) + 1;

            $statusKey = mb_strtolower((string) ($record->status_hki ?: 'lainnya'));
            if (! array_key_exists($statusKey, $status)) {
                $statusKey = 'lainnya';
                $status[$statusKey] = ($status[$statusKey] ?? 0) + 1;
            } else {
                $status[$statusKey]++;
            }

            if (! empty($record->tautan_evidence) || $record->id_evidence !== null) {
                $denganBukti++;
            }
        }

        return [
            'total' => $records->count(),
            'by_jenis' => $jenis,
            'by_status' => $status,
            'dengan_evidence' => $denganBukti,
            'sumber' => 'hki_legacy',
        ];
    }

    private function isHkiLuaran(Luaran $record): bool
    {
        $nama = mb_strtolower((string) $record->jenisLuaran?->nama_jenis_luaran);
        $kategori = mb_strtolower((string) ($record->kategori_hki ?: ''));

        return $kategori !== ''
            || str_contains($nama, 'hki')
            || str_contains($nama, 'hak cipta')
            || str_contains($nama, 'paten')
            || str_contains($nama, 'desain industri')
            || str_contains($nama, 'produk teknologi');
    }

    /** @return array<string, mixed> */
    private function kerjaSama(int|string|null $idProdi, ?int $tahun): array
    {
        $query = KerjaSama::query();

        if ($idProdi !== null) {
            $query->where(function (Builder $q) use ($idProdi) {
                $q->where('id_prodi', $idProdi)
                    ->orWhereHas('dosen', fn (Builder $d) => $this->whereProdiDosen($d, $idProdi));
            });
        }

        if ($tahun !== null) {
            $query->where(function (Builder $q) use ($tahun) {
                $q->where('tahun', $tahun)
                    ->orWhereYear('tanggal_mulai', $tahun)
                    ->orWhereYear('tanggal_selesai', $tahun);
            });
        }

        $records = (clone $query)->get();
        $kategori = $this->zeroKeys(config('tridharma.kerjasama.kategori', []));
        $tingkat = $this->zeroKeys(config('tridharma.kerjasama.tingkat', []));
        $aktif = 0;
        $denganDokumen = 0;

        foreach ($records as $record) {
            $kategoriKey = mb_strtolower((string) ($record->kategori_kerjasama ?: 'lainnya'));
            if (! array_key_exists($kategoriKey, $kategori)) {
                $kategoriKey = 'lainnya';
                $kategori[$kategoriKey] = ($kategori[$kategoriKey] ?? 0) + 1;
            } else {
                $kategori[$kategoriKey]++;
            }

            $tingkatKey = mb_strtolower((string) ($record->tingkat ?: 'lainnya'));
            if (! array_key_exists($tingkatKey, $tingkat)) {
                $tingkatKey = 'lainnya';
                $tingkat[$tingkatKey] = ($tingkat[$tingkatKey] ?? 0) + 1;
            } else {
                $tingkat[$tingkatKey]++;
            }

            if (mb_strtolower((string) $record->status) === 'aktif') {
                $aktif++;
            }
            if (! empty($record->bukti_dokumen)) {
                $denganDokumen++;
            }
        }

        return [
            'total' => $records->count(),
            'aktif' => $aktif,
            'dengan_dokumen' => $denganDokumen,
            'by_kategori' => $kategori,
            'by_tingkat' => $tingkat,
        ];
    }

    /**
     * Filter program studi pada tabel dosen: kolom id_prodi kanonik atau teks
     * prodi lama bila backfill belum dilakukan.
     */
    private function whereProdiDosen(Builder $query, int|string $idProdi): void
    {
        $query->where(function (Builder $q) use ($idProdi) {
            $q->where('id_prodi', $idProdi)
                ->orWhere('prodi', 'like', '%'.$idProdi.'%');
        });
    }

    private function filterTahunKegiatan(Builder $query, int $tahun): void
    {
        $query->where(function (Builder $q) use ($tahun) {
            $q->where('tahun_kegiatan', $tahun)
                ->orWhere('tahun_pelaksanaan', $tahun)
                ->orWhere('tahun_usulan', $tahun);
        });
    }

    private function filterTahunLuaran(Builder $query, int $tahun): void
    {
        $query->where(function (Builder $q) use ($tahun) {
            $q->where('tahun_terbit', $tahun)
                ->orWhereYear('tanggal_terbit', $tahun)
                ->orWhereYear('tanggal_seminar', $tahun)
                ->orWhereYear('tanggal_pendaftaran_hki', $tahun)
                ->orWhereYear('tanggal_terbit_sertifikat_hki', $tahun)
                ->orWhereYear('tanggal_pembuatan', $tahun);
        });
    }

    private function isPenelitian(mixed $jenis): bool
    {
        $jenis = mb_strtolower((string) $jenis);

        return $jenis !== '' && ! $this->isPkm($jenis);
    }

    private function isPkm(mixed $jenis): bool
    {
        $jenis = mb_strtolower((string) $jenis);

        return str_contains($jenis, 'pkm') || str_contains($jenis, 'pengabdian');
    }

    private function kategoriPublikasi(Luaran $luaran): string
    {
        $kategori = mb_strtolower((string) ($luaran->kategori_publikasi ?: ''));
        if ($kategori !== '') {
            return $kategori;
        }

        $nama = mb_strtolower((string) $luaran->jenisLuaran?->nama_jenis_luaran);
        $indeks = mb_strtolower((string) ($luaran->indeksasi ?: $luaran->jenisLuaran?->indeks));

        if (str_contains($nama, 'prosiding') || str_contains($nama, 'seminar')) {
            return 'prosiding';
        }
        if (str_contains($nama, 'internasional bereputasi') || str_contains($indeks, 'scopus') || str_contains($indeks, 'web of science')) {
            return 'internasional_bereputasi';
        }
        if (str_contains($nama, 'nasional terakreditasi') || str_contains($indeks, 'sinta')) {
            return 'nasional_terakreditasi';
        }
        if (str_contains($nama, 'internasional')) {
            return 'internasional';
        }
        if (str_contains($nama, 'nasional')) {
            return 'nasional';
        }

        return 'lainnya';
    }

    private function kategoriHki(mixed $kategori, mixed $namaJenis): string
    {
        $value = mb_strtolower((string) ($kategori ?: $namaJenis ?: ''));

        return match (true) {
            str_contains($value, 'paten') => 'paten',
            str_contains($value, 'hak cipta') || str_contains($value, 'copyright') => 'hak_cipta',
            str_contains($value, 'desain industri') || str_contains($value, 'industrial design') => 'desain_industri',
            str_contains($value, 'produk teknologi') || str_contains($value, 'prototipe') => 'produk_teknologi',
            default => 'lainnya',
        };
    }

    /**
     * @param array<int, string> $keys
     * @return array<string, int>
     */
    private function zeroKeys(array $keys): array
    {
        $result = [];
        foreach ($keys as $key) {
            $result[(string) $key] = 0;
        }

        return $result;
    }
}
