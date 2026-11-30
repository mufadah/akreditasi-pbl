<?php

namespace Database\Seeders;

use App\Models\JenisHki;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

class JenisHkiSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! Schema::hasTable('jenis_hki')) {
            return;
        }

        $data = [
            'Hak Cipta',
            'Paten',
            'Merek',
            'Desain Industri',
            'Produk Teknologi',
        ];

        foreach ($data as $nama) {
            JenisHki::updateOrCreate(
                ['nama_hki' => $nama],
                ['nama_hki' => $nama]
            );
        }
    }
}
