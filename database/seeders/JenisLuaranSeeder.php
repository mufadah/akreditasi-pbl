<?php

namespace Database\Seeders;

use App\Models\JenisLuaran;
use Illuminate\Database\Seeder;

class JenisLuaranSeeder extends Seeder
{
    /**
     * Master kategori kanonik yang dipakai kontrak API Akreditasi.
     * Nama lama sengaja tidak dibuat ulang agar tidak ada duplikat master.
     *
     * @var array<int, array<string, string|null>>
     */
    private const DATA = [
        ['nama_jenis_luaran' => 'Jurnal Internasional Bereputasi', 'indeks' => 'Scopus'],
        ['nama_jenis_luaran' => 'Jurnal Internasional', 'indeks' => null],
        ['nama_jenis_luaran' => 'Jurnal Nasional Terakreditasi', 'indeks' => 'SINTA'],
        ['nama_jenis_luaran' => 'Jurnal Nasional', 'indeks' => null],
        ['nama_jenis_luaran' => 'Prosiding Seminar Internasional', 'indeks' => null],
        ['nama_jenis_luaran' => 'Hak Cipta / HKI', 'indeks' => 'DJKI'],
        ['nama_jenis_luaran' => 'Paten', 'indeks' => 'DJKI'],
        ['nama_jenis_luaran' => 'Desain Industri', 'indeks' => 'DJKI'],
        ['nama_jenis_luaran' => 'Produk Teknologi / Prototipe', 'indeks' => 'TKT'],
        ['nama_jenis_luaran' => 'Buku Ajar / Monograf', 'indeks' => 'ISBN'],
    ];

    public function run(): void
    {
        foreach (self::DATA as $item) {
            JenisLuaran::firstOrCreate(
                [
                    'nama_jenis_luaran' => $item['nama_jenis_luaran'],
                    'indeks' => $item['indeks'],
                ]
            );
        }
    }
}
