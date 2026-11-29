<?php

namespace Database\Seeders;

use App\Models\JenisLuaran;
use Illuminate\Database\Seeder;

class JenisLuaranSeeder extends Seeder
{
    /**
     * Master kategori kanonik yang dipakai kontrak API Akreditasi.
     * Nama ringkas lama tetap disertakan untuk template import lama.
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

        // Nama ringkas dipakai template import lama dan tetap didukung.
        ['nama_jenis_luaran' => 'Buku', 'indeks' => null],
        ['nama_jenis_luaran' => 'Jurnal', 'indeks' => 'Scopus'],
        ['nama_jenis_luaran' => 'Prosiding', 'indeks' => 'Scopus'],
        ['nama_jenis_luaran' => 'HKI', 'indeks' => null],
        ['nama_jenis_luaran' => 'Produk', 'indeks' => null],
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
