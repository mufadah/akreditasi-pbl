<?php

return [
    /*
     * Set true saat API menyajikan data contoh/seed agar konsumen tahu bahwa
     * angka tersebut bukan data produksi. Bisa juga di override per request
     * lewat query ?is_simulation=true.
     */
    'is_simulation' => env('TRIDHARMA_IS_SIMULATION', false),

    'pendanaan' => [
        'tingkat' => ['internal', 'lokal', 'nasional', 'internasional'],
    ],

    'publikasi' => [
        'kategori' => [
            'internasional_bereputasi',
            'internasional',
            'nasional_terakreditasi',
            'nasional',
            'prosiding',
        ],
    ],

    'hki' => [
        'kategori' => ['paten', 'hak_cipta', 'desain_industri', 'produk_teknologi'],
        'status' => ['terdaftar', 'tersertifikasi'],
    ],

    'kerjasama' => [
        'kategori' => ['pendidikan', 'penelitian', 'pkm'],
        'tingkat' => ['lokal', 'nasional', 'internasional'],
        'status' => ['aktif', 'nonaktif', 'selesai', 'kedaluwarsa'],
    ],
];
