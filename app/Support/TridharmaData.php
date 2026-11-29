<?php

namespace App\Support;

use App\Models\Kegiatan;
use App\Models\KerjaSama;
use App\Models\Luaran;
use App\Models\PendanaanKegiatan;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Normalisasi dan penyajian data Tridharma untuk konsumsi API Akreditasi.
 */
final class TridharmaData
{
    public const TINGKAT_DANA = ['internal', 'lokal', 'nasional', 'internasional'];

    public const TINGKAT_KERJA_SAMA = ['lokal', 'nasional', 'internasional'];

    public const KATEGORI_PUBLIKASI = [
        'internasional_bereputasi',
        'internasional',
        'nasional_terakreditasi',
        'nasional',
        'prosiding',
    ];

    public const KATEGORI_HKI = ['paten', 'hak_cipta', 'desain_industri', 'produk_teknologi'];

    public const KATEGORI_KERJA_SAMA = ['pendidikan', 'penelitian', 'pkm', 'lainnya'];

    public static function normalizeTingkatDana(?string $value): string
    {
        $value = Str::lower(trim((string) $value));

        return match (true) {
            str_contains($value, 'internasional'), str_contains($value, 'international') => 'internasional',
            str_contains($value, 'nasional'), str_contains($value, 'national') => 'nasional',
            str_contains($value, 'lokal'), str_contains($value, 'local') => 'lokal',
            default => 'internal',
        };
    }

    public static function normalizeTingkatKerjaSama(?string $value): string
    {
        $value = Str::lower(trim((string) $value));

        return match (true) {
            str_contains($value, 'internasional'), str_contains($value, 'international') => 'internasional',
            str_contains($value, 'nasional'), str_contains($value, 'national') => 'nasional',
            default => 'lokal',
        };
    }

    public static function kategoriJenisKegiatan(?string $nama): ?string
    {
        $nama = Str::lower(trim((string) $nama));

        if ($nama === '') {
            return null;
        }

        return match (true) {
            str_contains($nama, 'penelitian'), str_contains($nama, 'research') => 'penelitian',
            str_contains($nama, 'pkm'), str_contains($nama, 'pengabdian'), str_contains($nama, 'masyarakat') => 'pkm',
            default => 'lainnya',
        };
    }

    public static function kategoriPublikasi(Luaran $luaran): ?string
    {
        if (filled($luaran->kategori_publikasi)) {
            return Str::lower((string) $luaran->kategori_publikasi);
        }

        $jenis = Str::lower((string) ($luaran->jenisLuaran?->nama_jenis_luaran ?? ''));
        $indeksasi = Str::lower((string) ($luaran->indeksasi ?? ''));

        if (str_contains($jenis, 'prosiding') || str_contains($jenis, 'seminar')) {
            return 'prosiding';
        }

        if (! str_contains($jenis, 'jurnal')) {
            return null;
        }

        $bereputasi = str_contains($jenis, 'bereputasi')
            || str_contains($indeksasi, 'scopus')
            || str_contains($indeksasi, 'web of science')
            || str_contains($indeksasi, 'wos');

        if (str_contains($jenis, 'internasional') && $bereputasi) {
            return 'internasional_bereputasi';
        }

        if (str_contains($jenis, 'internasional')) {
            return 'internasional';
        }

        $terakreditasi = str_contains($jenis, 'terakreditasi') || str_contains($indeksasi, 'sinta');

        if (str_contains($jenis, 'nasional') && $terakreditasi) {
            return 'nasional_terakreditasi';
        }

        if (str_contains($jenis, 'nasional')) {
            return 'nasional';
        }

        if ($bereputasi) {
            return 'internasional_bereputasi';
        }

        if ($terakreditasi) {
            return 'nasional_terakreditasi';
        }

        return 'nasional';
    }

    public static function kategoriHki(Luaran $luaran): ?string
    {
        if (filled($luaran->kategori_hki)) {
            return Str::lower((string) $luaran->kategori_hki);
        }

        $teks = Str::lower(implode(' ', array_filter([
            $luaran->jenis_hki,
            $luaran->jenisLuaran?->nama_jenis_luaran,
            $luaran->judul_hak_cipta,
            $luaran->nama_produk,
        ])));

        return match (true) {
            str_contains($teks, 'paten') => 'paten',
            str_contains($teks, 'hak cipta'), str_contains($teks, 'copyright') => 'hak_cipta',
            str_contains($teks, 'desain industri'), str_contains($teks, 'industrial design') => 'desain_industri',
            str_contains($teks, 'produk'), str_contains($teks, 'prototipe'), str_contains($teks, 'teknologi') => 'produk_teknologi',
            default => null,
        };
    }

    public static function tautanEvidence(Luaran $luaran): ?string
    {
        if ($luaran->relationLoaded('evidence')) {
            foreach ($luaran->evidence as $evidence) {
                if (! empty($evidence->url_drive)) {
                    return (string) $evidence->url_drive;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function presentKegiatan(Kegiatan $kegiatan): array
    {
        $data = $kegiatan->toArray();
        $namaJenis = $kegiatan->jenisKegiatan?->nama_jenis_kegiatan;

        $data['id_jenis_kegiatan'] = $kegiatan->id_jenis_kegiatan;
        $data['nama_jenis_kegiatan'] = $namaJenis;
        $data['kategori_kegiatan'] = self::kategoriJenisKegiatan($namaJenis);

        if ($kegiatan->relationLoaded('pendanaan')) {
            $data['pendanaan'] = $kegiatan->pendanaan
                ->map(fn (PendanaanKegiatan $pendanaan) => self::presentPendanaan($pendanaan, $kegiatan))
                ->values()
                ->all();
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function presentPendanaan(PendanaanKegiatan $pendanaan, ?Kegiatan $kegiatan = null): array
    {
        $data = $pendanaan->toArray();
        $namaJenis = $pendanaan->jenis_kegiatan
            ?: $kegiatan?->jenisKegiatan?->nama_jenis_kegiatan;

        $data['id_kegiatan'] = $pendanaan->id_kegiatan;
        $data['sumber_dana'] = $pendanaan->sumber_dana;
        $data['tingkat_dana'] = self::normalizeTingkatDana($pendanaan->tingkat_dana ?? $pendanaan->jenis_pendanaan);
        $data['jenis_kegiatan'] = $namaJenis;
        $data['jumlah_dana'] = $pendanaan->jumlah_dana;
        $data['tahun'] = $pendanaan->tahun_pendanaan;
        $data['bukti_dokumen'] = $pendanaan->bukti_dokumen;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function presentLuaran(Luaran $luaran): array
    {
        $data = $luaran->toArray();
        $data['kategori_publikasi'] = $luaran->kategori_publikasi ?: self::kategoriPublikasi($luaran);
        $data['kategori_hki'] = $luaran->kategori_hki ?: self::kategoriHki($luaran);
        $data['status_hki'] = $luaran->status_hki;
        $data['status_terdaftar'] = filled($luaran->nomor_pendaftaran_hki);
        $data['status_tersertifikasi'] = filled($luaran->nomor_sertifikat_hki)
            || filled($luaran->tanggal_terbit_sertifikat_hki);
        $data['tautan_evidence'] = self::tautanEvidence($luaran);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function presentKerjaSama(KerjaSama $kerjaSama): array
    {
        $data = $kerjaSama->toArray();
        $teks = Str::lower(trim((string) ($kerjaSama->bentuk_kegiatan ?? '').' '.(string) ($kerjaSama->judul_kerja_sama ?? '')));
        $tanggalSelesai = $kerjaSama->tanggal_selesai
            ? Carbon::parse($kerjaSama->tanggal_selesai)->startOfDay()
            : null;

        $data['kategori_kerjasama'] = $kerjaSama->kategori_kerjasama;
        $data['kategori_kerja_sama'] = $kerjaSama->kategori_kerjasama ?: match (true) {
            str_contains($teks, 'pendidikan'), str_contains($teks, 'kuliah'),
            str_contains($teks, 'magang'), str_contains($teks, 'dudika') => 'pendidikan',
            str_contains($teks, 'penelitian'), str_contains($teks, 'riset'), str_contains($teks, 'research') => 'penelitian',
            str_contains($teks, 'pkm'), str_contains($teks, 'pengabdian'), str_contains($teks, 'masyarakat') => 'pkm',
            default => 'lainnya',
        };
        $data['tingkat_kerja_sama'] = self::normalizeTingkatKerjaSama($kerjaSama->tingkat);
        $data['status_aktif'] = Str::lower((string) $kerjaSama->status) === 'aktif'
            && ($tanggalSelesai === null || ! $tanggalSelesai->lt(Carbon::today()));
        $data['tanggal_berlaku'] = [
            'mulai' => $kerjaSama->tanggal_mulai,
            'selesai' => $kerjaSama->tanggal_selesai,
        ];
        $data['tautan_dokumen_kerja_sama'] = $kerjaSama->bukti_dokumen;

        return $data;
    }
}
