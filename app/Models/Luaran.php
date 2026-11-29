<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Luaran extends Model
{
    protected $table = 'luaran';

    protected $primaryKey = 'id_luaran';

    protected $fillable = [
        'id_kegiatan',
        'id_dosen',
        'id_jenis_luaran',
        'pda_id',
        'judul_publikasi',
        'dosen_daftar',

        // Field Buku
        'judul_buku',
        'isbn',
        'penerbit_buku',
        'tahun_terbit',
        'jenis_buku',
        'bidang_ilmu',
        'halaman_buku',
        'tautan_buku',

        // Field Jurnal
        'nama_jurnal',
        'issn',
        'e_issn',
        'volume',
        'tanggal_terbit',
        'doi',
        'nomor_edisi',
        'edisi',
        'halaman_jurnal',
        'indeksasi',
        'kuartil',
        'penerbit',
        'keterangan',
        'pda_kategori',
        'pda_metadata',
        'tautan_jurnal',

        // Field Prosiding
        'nama_seminar',
        'nama_prosiding',
        'isbn_prosiding',
        'penyelenggara',
        'tanggal_seminar',
        'lokasi_seminar',
        'halaman_prosiding',
        'doi_prosiding',
        'tautan_seminar',

        // Field HKI
        'jenis_hki',
        'judul_hak_cipta',
        'nomor_pendaftaran_hki',
        'nomor_sertifikat_hki',
        'tanggal_pendaftaran_hki',
        'tanggal_terbit_sertifikat_hki',
        'pemegang_hki',
        'status_hki',
        'tautan_hki',

        // Field Produk
        'nama_produk',
        'jenis_produk',
        'status_pengembangan',
        'tingkat_kesiapanterapan',
        'tanggal_pembuatan',
        'deskripsi_produk',
        'tautan_produk',

        // Kategori kanonik untuk API Akreditasi
        'kategori_publikasi',
        'kategori_hki',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tahun_terbit' => 'integer',
            'tanggal_terbit' => 'date',
            'tanggal_seminar' => 'date',
            'tanggal_pendaftaran_hki' => 'date',
            'tanggal_terbit_sertifikat_hki' => 'date',
            'tanggal_pembuatan' => 'date',
        ];
    }

    public function kegiatan(): BelongsTo
    {
        return $this->belongsTo(Kegiatan::class, 'id_kegiatan', 'id_kegiatan');
    }

    public function dosen(): BelongsTo
    {
        return $this->belongsTo(Dosen::class, 'id_dosen', 'id_dosen');
    }

    public function jenisLuaran(): BelongsTo
    {
        return $this->belongsTo(JenisLuaran::class, 'id_jenis_luaran', 'id_jenis_luaran');
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(Evidence::class, 'id_luaran', 'id_luaran');
    }

    /**
     * Authors (penulis) for this luaran
     */
    public function penulis(): HasMany
    {
        return $this->hasMany(LuaranPenulis::class, 'id_luaran', 'id_luaran');
    }
}
