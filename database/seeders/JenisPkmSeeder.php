<?php

namespace Database\Seeders;

use App\Models\JenisPkm;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

class JenisPkmSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! Schema::hasTable('jenis_pkm')) {
            return;
        }

        $data = [
            'Pelatihan',
            'Penyuluhan',
            'Pendampingan',
        ];

        foreach ($data as $nama) {
            JenisPkm::updateOrCreate(
                ['nama_jenis_pkm' => $nama],
                [
                    'nama_jenis_pkm' => $nama,
                    'jenis_pkm' => $nama,
                ]
            );
        }
    }
}
