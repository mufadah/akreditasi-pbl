<?php

namespace App\Services;

use App\Models\Dosen;
use App\Models\KonfigurasiMetrik;

class RasioDosenMahasiswaService
{
    private const MAKS_PRODI = 25;

    public function __construct(private K1ApiService $k1) {}

    public function hitung($tahun, $prodi = null)
    {
        $dtps = Dosen::query()->where('status_dosen', 'DTPS')->get(['id_dosen', 'prodi']);

        $kelompok = $dtps
            ->filter(fn ($dosen) => filled($dosen->prodi))
            ->groupBy(fn ($dosen) => mb_strtolower(trim($dosen->prodi)));

        $daftarProdi = $prodi !== null
            ? [trim($prodi)]
            : $kelompok->map(fn ($grup) => trim($grup->first()->prodi))->values()->all();

        $dipotong = count($daftarProdi) > self::MAKS_PRODI;
        $daftarProdi = array_slice($daftarProdi, 0, self::MAKS_PRODI);

        $batas = KonfigurasiMetrik::where('kode_indikator', 'EW-RASIO')->value('ambang_target');
        $batas = $batas === null ? null : (float) $batas;

        $baris = collect($daftarProdi)
            ->map(function ($nama) use ($kelompok, $tahun, $batas) {
                $dosen = $kelompok->get(mb_strtolower($nama), collect());
                $tampil = $dosen->isNotEmpty() ? trim($dosen->first()->prodi) : $nama;

                return $this->baris($tampil, $dosen->count(), $tahun, $batas);
            })
            ->sortBy(fn ($item) => mb_strtolower($item['prodi']))
            ->values()
            ->all();

        return [
            'tahun' => (int) $tahun,
            'filter' => ['prodi' => $prodi],
            'ringkasan' => [
                'total_dtps' => $dtps->count(),
                'dtps_tanpa_prodi' => $dtps->filter(fn ($dosen) => blank($dosen->prodi))->count(),
                'total_prodi' => count($baris),
                'prodi_melebihi_batas' => count(array_filter($baris, fn ($item) => $item['status'] === 'melebihi_batas')),
                'batas_maksimal' => $batas,
            ],
            'per_prodi' => $baris,
            'per_jenjang' => $this->perJenjang($baris),
            'catatan' => $this->catatan($dipotong),
        ];
    }

    private function baris($nama, $totalDtps, $tahun, $batas)
    {
        $data = $this->dataMahasiswa($nama, $tahun);
        $mahasiswa = $data['total_mahasiswa'] ?? null;
        $rasio = $mahasiswa !== null && $totalDtps > 0 ? round($mahasiswa / $totalDtps, 2) : null;

        $status = match (true) {
            $totalDtps === 0 => 'tidak_ada_dtps',
            $mahasiswa === null => 'data_tidak_tersedia',
            $batas === null => 'batas_belum_diatur',
            $rasio > $batas => 'melebihi_batas',
            default => 'aman',
        };

        return [
            'prodi' => $nama,
            'jenjang' => $data['jenjang'] ?? null,
            'total_dtps' => $totalDtps,
            'total_mahasiswa' => $mahasiswa,
            'rasio_mahasiswa_per_dtps' => $rasio,
            'batas_maksimal' => $batas,
            'status' => $status,
        ];
    }

    private function dataMahasiswa($nama, $tahun)
    {
        try {
            return $this->k1->getStatistikMahasiswa(['tahun' => $tahun, 'prodi' => $nama]) ?? [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function perJenjang($baris)
    {
        return collect($baris)
            ->groupBy(fn ($item) => $item['jenjang'] ?? 'tidak diketahui')
            ->map(function ($grup, $jenjang) {
                $berdata = $grup->filter(fn ($item) => $item['total_mahasiswa'] !== null && $item['total_dtps'] > 0);
                $dtps = $berdata->sum('total_dtps');
                $mahasiswa = $berdata->sum('total_mahasiswa');

                return [
                    'jenjang' => $jenjang,
                    'jumlah_prodi' => $grup->count(),
                    'total_dtps' => $grup->sum('total_dtps'),
                    'total_mahasiswa' => $berdata->isEmpty() ? null : $mahasiswa,
                    'rasio_mahasiswa_per_dtps' => $dtps > 0 ? round($mahasiswa / $dtps, 2) : null,
                    'prodi_tidak_dihitung' => $grup->count() - $berdata->count(),
                ];
            })
            ->values()
            ->all();
    }

    private function catatan($dipotong)
    {
        $catatan = [
            'Dosen dipetakan ke prodi memakai kolom prodi pada data dosen; DTPS tanpa prodi tidak ikut baris prodi.',
            'Jenjang hanya tersedia jika API K1 mengirimkannya pada data prodi.',
        ];

        if ($dipotong) {
            $catatan[] = 'Daftar prodi dibatasi '.self::MAKS_PRODI.' prodi pertama berdasarkan urutan data dosen.';
        }

        return $catatan;
    }
}
