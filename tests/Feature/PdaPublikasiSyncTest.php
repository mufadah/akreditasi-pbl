<?php

use App\Models\Dosen;
use App\Models\JenisLuaran;
use App\Models\Luaran;
use App\Services\PdaPublikasiSyncService;
use Database\Seeders\DatabaseSeeder;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

test('pda publication sync imports matching lecturer publications and uses the required request headers', function () {
    $dosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen Publikasi Test',
        'nidn' => '0011223344',
        'nuptk' => '198001012005011001',
        'email' => 'publikasi-test@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);

    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'api.crossref.org')) {
            return Http::response(['message' => ['items' => []]]);
        }

        if (str_contains($request->url(), 'api.openalex.org')) {
            return Http::response(['results' => []]);
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ((int) ($query['page'] ?? 0) === 1) {
            return Http::response([
                'data' => [
                    'data' => [[
                        'judul' => 'Publikasi Uji PDA',
                        'jenis_publikasi' => 'Jurnal',
                        'indeksasi' => 'SCOPUS Q2',
                        'tahun' => 2024,
                        'tanggal_terbit' => '17/05/2024',
                        'doi' => '10.1234/pda.test',
                        'url' => 'https://example.test/publikasi',
                        'authors' => [[
                            'nama' => 'Dosen Publikasi Test',
                            'nip' => '198001012005011001',
                        ]],
                    ]],
                ],
            ]);
        }

        return Http::response(['data' => ['data' => []]]);
    });

    $this->artisan('pda:sync-publikasi --pages=3 --year=2024')
        ->assertSuccessful();

    $luaran = Luaran::query()->where('nama_jurnal', 'Publikasi Uji PDA')->firstOrFail();

    expect($luaran->id_dosen)->toBe($dosen->id_dosen)
        ->and($luaran->tahun_terbit)->toBe(2024)
        ->and($luaran->tanggal_terbit->format('Y-m-d'))->toBe('2024-05-17')
        ->and($luaran->doi)->toBe('10.1234/pda.test')
        ->and($luaran->indeksasi)->toBe('SCOPUS Q2')
        ->and($luaran->tautan_jurnal)->toBe('https://example.test/publikasi')
        ->and(JenisLuaran::find($luaran->id_jenis_luaran)->nama_jenis_luaran)->toBe('Jurnal Internasional Bereputasi');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'page=1')
        && str_contains($request->url(), 'limit=50')
        && str_contains($request->url(), 'sort=tanggal')
        && str_contains($request->url(), 'direction=desc')
        && $request->hasHeader('Referer', 'https://pda.polines.ac.id/publikasi')
        && $request->hasHeader('X-Requested-With', 'XMLHttpRequest'));
});

test('pda publication sync classifies a plain artikel type as a journal', function () {
    $dosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen Artikel Test',
        'nidn' => '0066778899',
        'nuptk' => '198401012005011006',
        'email' => 'artikel-test@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);

    Http::fake(function (Request $request) use ($dosen) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return Http::response([
            'data' => [
                'data' => (int) ($query['page'] ?? 0) === 1 ? [[
                    'judul' => 'Artikel Tanpa Indeksasi',
                    'jenis_publikasi' => 'Artikel',
                    'tahun' => 2024,
                    'authors' => [['nidn' => $dosen->nidn]],
                ]] : [],
            ],
        ]);
    });

    $this->artisan('pda:sync-publikasi --pages=2 --no-doi')
        ->expectsOutputToContain('Rincian jenis: Artikel 1, Buku 0, Prosiding 0')
        ->assertSuccessful();

    $luaran = Luaran::query()->where('nama_jurnal', 'Artikel Tanpa Indeksasi')->firstOrFail();

    expect($luaran->id_dosen)->toBe($dosen->id_dosen)
        ->and($luaran->jenisLuaran->nama_jenis_luaran)->toBe('Jurnal Nasional Terakreditasi');
});

test('pda publication sync matches authors by nidn and name and skips outsiders and duplicate titles', function () {
    $nidnDosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen NIDN Test',
        'nidn' => '0022334455',
        'email' => 'nidn-test@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);
    $nameDosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen Name Test',
        'nidn' => '0033445566',
        'email' => 'name-test@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);

    $publications = [
        [
            'judul' => 'Publikasi Penulis NIDN',
            'jenis' => 'Jurnal',
            'indeksasi' => 'SINTA 2',
            'tahun' => 2024,
            'authors' => [['nidn' => '0022334455']],
        ],
        [
            'judul' => 'Publikasi Penulis Nama',
            'jenis' => 'Jurnal',
            'indeksasi' => 'SINTA 2',
            'tahun' => 2024,
            'authors' => ['Dosen Name Test'],
        ],
        [
            'judul' => 'Publikasi Penulis Luar',
            'jenis' => 'Jurnal',
            'indeksasi' => 'SINTA 2',
            'tahun' => 2024,
            'authors' => ['Penulis Bukan Dosen TRK'],
        ],
        [
            'judul' => 'Publikasi Penulis NIDN',
            'jenis' => 'Jurnal',
            'indeksasi' => 'SINTA 2',
            'tahun' => 2024,
            'authors' => [['nidn' => '0033445566']],
        ],
    ];

    Http::fake(function (Request $request) use ($publications) {
        if (str_contains($request->url(), 'api.crossref.org')) {
            return Http::response(['message' => ['items' => []]]);
        }

        if (str_contains($request->url(), 'api.openalex.org')) {
            return Http::response(['results' => []]);
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return Http::response([
            'data' => [
                'data' => (int) ($query['page'] ?? 0) === 1 ? $publications : [],
            ],
        ]);
    });

    $this->artisan('pda:sync-publikasi --pages=2')
        ->assertSuccessful();
    $this->artisan('pda:sync-publikasi --pages=2')
        ->assertSuccessful();

    expect(Luaran::query()->where('nama_jurnal', 'Publikasi Penulis NIDN')->firstOrFail()->id_dosen)->toBe($nidnDosen->id_dosen)
        ->and(Luaran::query()->where('nama_jurnal', 'Publikasi Penulis Nama')->firstOrFail()->id_dosen)->toBe($nameDosen->id_dosen)
        ->and(Luaran::query()->whereIn('nama_jurnal', [
            'Publikasi Penulis NIDN',
            'Publikasi Penulis Nama',
        ])->count())->toBe(2);
});

test('pda publication sync maps proceedings link aliases to tautan_seminar', function () {
    $dosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen Prosiding Test',
        'nidn' => '0044556677',
        'nuptk' => '198201012005011003',
        'email' => 'prosiding-test@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);

    $publications = [
        [
            'judul' => 'Prosiding PDA tautan',
            'jenis_publikasi' => 'Prosiding',
            'tautan_prosiding' => 'https://example.test/tautan',
        ],
        [
            'judul' => 'Prosiding PDA url',
            'jenis_publikasi' => 'Seminar',
            'url_prosiding' => 'https://example.test/url',
        ],
        [
            'judul' => 'Prosiding PDA link',
            'jenis_publikasi' => 'Prosiding',
            'link_prosiding' => 'https://example.test/link',
        ],
    ];

    foreach ($publications as &$publication) {
        $publication['authors'] = [['nip' => '198201012005011003']];
    }
    unset($publication);

    Http::fake(function (Request $request) use ($publications) {
        if (str_contains($request->url(), 'api.crossref.org')) {
            return Http::response(['message' => ['items' => []]]);
        }

        if (str_contains($request->url(), 'api.openalex.org')) {
            return Http::response(['results' => []]);
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return Http::response([
            'data' => [
                'data' => (int) ($query['page'] ?? 0) === 1 ? $publications : [],
            ],
        ]);
    });

    $this->artisan('pda:sync-publikasi --pages=2')
        ->assertSuccessful();

    expect($dosen->exists)->toBeTrue()
        ->and(Luaran::query()->where('nama_prosiding', 'Prosiding PDA tautan')->value('tautan_seminar'))->toBe('https://example.test/tautan')
        ->and(Luaran::query()->where('nama_prosiding', 'Prosiding PDA url')->value('tautan_seminar'))->toBe('https://example.test/url')
        ->and(Luaran::query()->where('nama_prosiding', 'Prosiding PDA link')->value('tautan_seminar'))->toBe('https://example.test/link');
});

test('luaran API stores and updates the seminar link field', function () {
    $dosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen API Prosiding Test',
        'nidn' => '0055667788',
        'nuptk' => '198301012005011004',
        'email' => 'api-prosiding-test@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);
    $jenisLuaran = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Prosiding%')->firstOrFail();
    $token = JWT::encode([
        'sub' => $dosen->id_dosen,
        'email' => $dosen->email,
        'role' => 'DOSEN',
        'exp' => time() + 3600,
    ], config('jwt.secret', 'secret-key-default-tridharma-akreditasi-pbl-2026-min-32-bytes'), 'HS256');

    $response = $this->withToken($token)->postJson('/api/luaran', [
        'id_dosen' => $dosen->id_dosen,
        'id_jenis_luaran' => $jenisLuaran->id_jenis_luaran,
        'nama_seminar' => 'Seminar API Test',
        'tautan_seminar' => 'https://example.test/seminar',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.tautan_seminar', 'https://example.test/seminar');

    $luaranId = $response->json('data.id_luaran');
    $this->withToken($token)->putJson("/api/luaran/{$luaranId}", [
        'tautan_seminar' => 'https://example.test/seminar-updated',
    ])->assertOk()
        ->assertJsonPath('data.tautan_seminar', 'https://example.test/seminar-updated');
});

test('pda publication sync rejects invalid options and reports remote errors', function () {
    $this->artisan('pda:sync-publikasi --pages=0')
        ->assertExitCode(2);

    Http::fake([
        'https://api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'https://api.openalex.org/*' => Http::response(['results' => []]),
        'https://pda.polines.ac.id/internal/publikasi/list*' => Http::response([], 503),
    ]);

    $this->artisan('pda:sync-publikasi --pages=1')
        ->expectsOutputToContain('PDA mengembalikan HTTP 503')
        ->assertExitCode(1);
});

test('pda publication sync reports a cloudflare challenge with the browser fetch workaround', function () {
    Http::fake([
        'https://api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'https://api.openalex.org/*' => Http::response(['results' => []]),
        'https://pda.polines.ac.id/internal/publikasi/list*' => Http::response(
            '<html><head><title>Just a moment...</title></head><body>cf_chl</body></html>',
            403
        ),
    ]);

    $this->artisan('pda:sync-publikasi --pages=1 --no-browser')
        ->expectsOutputToContain('Cloudflare challenge')
        ->assertExitCode(1);
});

test('pda publication sync imports publications from a json file without network access', function () {
    Http::fake();

    $dosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen File Test',
        'nidn' => '0066778899',
        'nuptk' => '198901012005011005',
        'email' => 'file-test@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);

    $file = tempnam(sys_get_temp_dir(), 'pda-publikasi-');
    file_put_contents($file, json_encode([
        'pages' => [
            [
                'data' => [
                    [
                        'judul' => 'Publikasi Dari File 2025',
                        'jenis_publikasi' => 'Jurnal nasional terakreditasi',
                        'kategori_kegiatan' => 'Jurnal nasional terakreditasi',
                        'tahun' => 2025,
                        'tanggal' => '2025-03-10',
                        'doi' => '10.1234/file.2025',
                        'tautan' => 'https://example.test/file',
                        'dosen' => ['nip' => '198901012005011005', 'nama' => 'Dosen File Test'],
                    ],
                    [
                        'judul' => 'Publikasi Dari File 2020',
                        'jenis_publikasi' => 'Jurnal nasional terakreditasi',
                        'tahun' => 2020,
                        'dosen' => ['nip' => '198901012005011005', 'nama' => 'Dosen File Test'],
                    ],
                ],
            ],
            [
                'data' => [
                    [
                        'judul' => 'Publikasi Dari File Halaman Dua',
                        'jenis_publikasi' => 'Prosiding Seminar Internasional',
                        'tahun' => 2025,
                        'tanggal' => '2025-08-01',
                        'dosen' => ['nip' => '198901012005011005', 'nama' => 'Dosen File Test'],
                    ],
                ],
            ],
        ],
    ]));

    try {
        $fileArg = str_replace('\\', '/', $file);
        $this->artisan('pda:sync-publikasi --file='.$fileArg.' --year=2025')
            ->expectsOutputToContain('Mengimpor publikasi dari file')
            ->expectsOutputToContain('Halaman diproses: 2')
            ->assertSuccessful();
    } finally {
        @unlink($file);
    }

    expect(Luaran::query()->where('nama_jurnal', 'Publikasi Dari File 2025')->value('id_dosen'))->toBe($dosen->id_dosen)
        ->and(Luaran::query()->where('nama_prosiding', 'Publikasi Dari File Halaman Dua')->exists())->toBeTrue()
        ->and(Luaran::query()->where('nama_jurnal', 'Publikasi Dari File 2020')->exists())->toBeFalse();
});

test('pda publication sync extracts doi from tautan when doi field is empty', function () {
    Http::fake();

    $dosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen DOI Dari Tautan',
        'nidn' => '0011001100',
        'nuptk' => '198901012020012001',
        'email' => 'doi-tautan@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);

    $file = tempnam(sys_get_temp_dir(), 'pda-doi-tautan-');
    file_put_contents($file, json_encode([[
        'judul' => 'Publikasi DOI Dari Tautan',
        'jenis_publikasi' => 'Jurnal nasional terakreditasi',
        'tahun' => 2025,
        'tanggal' => '2025-04-01',
        'tautan' => 'https://doi.org/10.1234/from-tautan',
        'dosen' => ['nip' => '198901012020012001', 'nama' => 'Dosen DOI Dari Tautan'],
    ]]));

    try {
        app(PdaPublikasiSyncService::class)->syncFromFile($file);
    } finally {
        unlink($file);
    }

    expect($dosen->exists)->toBeTrue()
        ->and(Luaran::query()->where('nama_jurnal', 'Publikasi DOI Dari Tautan')->value('doi'))->toBe('10.1234/from-tautan');
});

test('pda publication sync normalizes embedded doi urls in the doi field', function () {
    Http::fake();

    $dosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen DOI Field',
        'nidn' => '0011002200',
        'nuptk' => '198901012020012003',
        'email' => 'doi-field@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);

    $file = tempnam(sys_get_temp_dir(), 'pda-doi-field-');
    file_put_contents($file, json_encode([[
        'judul' => 'Publikasi DOI Field',
        'jenis_publikasi' => 'Jurnal nasional terakreditasi',
        'tahun' => 2025,
        'tanggal' => '2025-04-01',
        'DOI' => 'DOI: https://doi.org/10.1234/from-doi-field.',
        'tautan' => 'https://journal.example/articles/1',
        'dosen' => ['nip' => '198901012020012003', 'nama' => 'Dosen DOI Field'],
    ]]));

    try {
        app(PdaPublikasiSyncService::class)->syncFromFile($file);
    } finally {
        unlink($file);
    }

    expect($dosen->exists)->toBeTrue()
        ->and(Luaran::query()->where('nama_jurnal', 'Publikasi DOI Field')->value('doi'))->toBe('10.1234/from-doi-field');
});

test('pda publication sync fills doi for newly imported publications in one command', function () {
    $dosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen DOI Otomatis',
        'nidn' => '0077889900',
        'nuptk' => '199202022020012002',
        'email' => 'doi-otomatis@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);

    $file = tempnam(sys_get_temp_dir(), 'pda-doi-sync-');
    file_put_contents($file, json_encode([
        'pages' => [[
            'data' => [[
                'judul' => 'Optimasi Algoritma Deteksi Intrusi Pada Jaringan Komputer',
                'jenis_publikasi' => 'Jurnal nasional terakreditasi',
                'tahun' => 2025,
                'tanggal' => '2025-04-02',
                'dosen' => ['nip' => '199202022020012002', 'nama' => 'Dosen DOI Otomatis'],
            ]],
        ]],
    ]));

    Http::fake([
        'api.crossref.org/*' => Http::response([
            'message' => [
                'items' => [[
                    'DOI' => '10.1234/otomatis.2025',
                    'title' => ['Optimasi Algoritma Deteksi Intrusi pada Jaringan Komputer'],
                    'issued' => ['date-parts' => [[2025]]],
                ]],
            ],
        ]),
        'doi.org/api/handles/*' => Http::response(['responseCode' => 1]),
    ]);

    try {
        $this->artisan('pda:sync-publikasi --file='.str_replace('\\', '/', $file))
            ->expectsOutputToContain('Mencari DOI publikasi baru')
            ->assertSuccessful();
    } finally {
        @unlink($file);
    }

    $luaran = Luaran::query()->where('nama_jurnal', 'Optimasi Algoritma Deteksi Intrusi Pada Jaringan Komputer')->first();

    expect($luaran)->not->toBeNull()
        ->and($luaran->id_dosen)->toBe($dosen->id_dosen)
        ->and($luaran->doi)->toBe('10.1234/otomatis.2025');
});

test('pda publication sync with --import-dosen imports trk and outside teaching lecturers before syncing publications', function () {
    Http::fake([
        'https://api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'https://api.openalex.org/*' => Http::response(['results' => []]),
        'https://pda.polines.ac.id/dosen?page=*' => Http::response([
            'current_page' => 1,
            'last_page' => 1,
            'data' => [
                [
                    'Nama_dosen' => 'Dosen TRK Asli',
                    'NIDN' => '0099887766',
                    'NIP' => '198501012010121001',
                    'slug' => 'dosen-trk-asli',
                    'homebase_prodi_nama' => 'Teknologi Rekayasa Komputer',
                ],
            ],
        ]),
        'https://pda.polines.ac.id/internal/dosen/list*' => Http::response([
            'data' => [
                [
                    'nama' => 'Dosen Luar Pengajar TRK',
                    'nidn' => '0077889900',
                    'nip' => '198602022012121002',
                    'slug' => 'afandi-nur-aziz-thohari',
                    'homebase_prodi_nama' => 'Teknik Elektro',
                ],
            ],
        ]),
        'https://pda.polines.ac.id/internal/publikasi/list*' => Http::response([
            'data' => [
                'data' => [
                    [
                        'judul' => 'Publikasi Riset TRK & Dosen Luar',
                        'jenis_publikasi' => 'Jurnal Internasional',
                        'indeksasi' => 'Scopus Q1',
                        'tahun' => 2025,
                        'doi' => '10.1234/trk.auto.2025',
                        'authors' => [
                            ['nip' => '198602022012121002'],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $this->artisan('pda:sync-publikasi --import-dosen --pages=1 --year=2025')
        ->expectsOutputToContain('Mengimpor master data dosen')
        ->expectsOutputToContain('Publikasi ditambahkan: 1')
        ->assertSuccessful();

    $importedDosenLuar = Dosen::query()->where('nuptk', '198602022012121002')->first();
    expect($importedDosenLuar)->not->toBeNull()
        ->and($importedDosenLuar->status_dosen)->toBe('Tidak Tetap');

    $luaran = Luaran::query()->where('nama_jurnal', 'Publikasi Riset TRK & Dosen Luar')->first();
    expect($luaran)->not->toBeNull()
        ->and($luaran->id_dosen)->toBe($importedDosenLuar->id_dosen)
        ->and($luaran->doi)->toBe('10.1234/trk.auto.2025');
});

test('pda:sync-all command syncs master dosen and publications', function () {
    Http::fake([
        'https://pda.polines.ac.id/internal/dosen/list*' => Http::response([
            'data' => [
                [
                    'nama' => 'Dosen TRK All-in-One',
                    'nidn' => '0011992288',
                    'nip' => '198703033015031003',
                    'slug' => 'dosen-trk-all',
                    'homebase_jurusan' => 'Teknik Elektro',
                    'homebase_prodi_nama' => 'Teknologi Rekayasa Komputer',
                    'jenjang' => 'D4',
                    'jabatan_fungsional' => 'Lektor',
                    'pendidikan_terakhir' => 'S3',
                ],
                [
                    'nama' => 'Dosen Pengajar Luar All',
                    'nidn' => '0044883377',
                    'nip' => '198804042016041004',
                    'slug' => 'aisyatul-karima',
                    'homebase_jurusan' => 'Teknik Elektro',
                    'homebase_prodi_nama' => 'Teknik Elektro',
                    'jenjang' => 'D3',
                    'jabatan_fungsional' => 'Lektor',
                    'pendidikan_terakhir' => 'S2',
                ],
            ],
        ]),
        'https://pda.polines.ac.id/dosen/*' => function () {
            $page = [
                'props' => [
                    'namaSemester' => '2026/2027 Ganjil',
                    'pengajaranTerbaru' => [
                        [
                            'semester' => '2026/2027 Ganjil',
                            'kelas' => 'TI-1A',
                            'mata_kuliah' => 'Pendidikan Agama',
                        ],
                    ],
                ],
            ];

            return Http::response(
                '<div id="app" data-page="'.htmlspecialchars(
                    json_encode($page, JSON_THROW_ON_ERROR),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                ).'"></div>',
                200,
                ['Content-Type' => 'text/html']
            );
        },
        'https://pda.polines.ac.id/internal/publikasi/list*' => Http::response([
            'data' => [
                'data' => [
                    [
                        'judul' => 'Publikasi Otomatis Sync All',
                        'jenis_publikasi' => 'Jurnal Nasional',
                        'indeksasi' => 'SINTA 2',
                        'tahun' => 2026,
                        'doi' => '10.1234/sync-all.2026',
                        'authors' => [
                            ['nip' => '198804042016041004'],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $this->artisan('pda:sync-all')
        ->expectsOutputToContain('SINKRONISASI OTOMATIS PDA POLINES')
        ->expectsOutputToContain('Seluruh proses sinkronisasi PDA selesai dengan sukses')
        ->assertSuccessful();

    $dosen = Dosen::query()->where('nuptk', '198804042016041004')->first();
    expect($dosen)->not->toBeNull()
        ->and($dosen->status_dosen)->toBe('DTT')
        ->and($dosen->jurusan)->toBe('Teknik Elektro')
        ->and($dosen->prodi)->toBe('D3 - Teknik Elektro')
        ->and($dosen->jabatanAkademik->nama_jabatan)->toBe('Lektor');
    $this->assertDatabaseHas('dosen', [
        'nuptk' => '198703033015031003',
        'status_dosen' => 'DTPS',
        'jurusan' => 'Teknik Elektro',
        'prodi' => 'D4 - Teknologi Rekayasa Komputer',
    ]);

    $luaran = Luaran::query()
        ->where('nama_jurnal', 'Publikasi Otomatis Sync All')
        ->first();

    expect($luaran)->not->toBeNull()
        ->and($luaran->id_dosen)->toBe($dosen->id_dosen);
});
