<?php

use App\Exceptions\PdaBlockedException;
use App\Models\Dosen;
use App\Models\DosenHistory;
use App\Models\JabatanAkademik;
use App\Models\Pendidikan;
use App\Services\PdaBrowserFetchService;
use App\Services\PdaDosenMasterSyncService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

test('pda enrichment updates existing positions and appends unmatched target lecturers', function () {
    $defaultPosition = JabatanAkademik::where('nama_jabatan', 'Tenaga Pengajar')->firstOrFail();
    $lektorPosition = JabatanAkademik::where('nama_jabatan', 'Lektor')->firstOrFail();
    $education = Pendidikan::where('jenjang', 'S2')->firstOrFail();
    $existingByNip = Dosen::create([
        'id_jabatan' => $defaultPosition->id_jabatan,
        'id_pendidikan' => $education->id_pendidikan,
        'nama_dosen' => 'Nama Lokal Dengan NIP',
        'nidn' => '1000000001',
        'nuptk' => '198001012005011001',
        'email' => 'existing-nip@example.test',
        'status_dosen' => 'DTT',
        'status_keaktifan' => 'Cuti',
    ]);
    $existingByNidn = Dosen::create([
        'id_jabatan' => $defaultPosition->id_jabatan,
        'id_pendidikan' => $education->id_pendidikan,
        'nama_dosen' => 'Nama Lokal Dengan NIDN',
        'nidn' => '1000000002',
        'nuptk' => '198101012006011002',
        'email' => 'existing-nidn@example.test',
        'status_dosen' => 'DTT',
    ]);
    $existingByName = Dosen::create([
        'id_jabatan' => $defaultPosition->id_jabatan,
        'id_pendidikan' => $education->id_pendidikan,
        'nama_dosen' => 'Dr. Ir. Nur Contoh, S.T., M.T.',
        'nidn' => '1000000003',
        'nuptk' => '198201012007011003',
        'email' => 'existing-name@example.test',
        'status_dosen' => 'DTPS',
    ]);
    $protectedDosen = Dosen::create([
        'id_jabatan' => $lektorPosition->id_jabatan,
        'id_pendidikan' => $education->id_pendidikan,
        'nama_dosen' => 'Jabatan Sudah Spesifik',
        'nidn' => '1000000004',
        'nuptk' => '198301012008011004',
        'email' => 'protected@example.test',
        'status_dosen' => 'DTT',
        'status_keaktifan' => 'Non-Aktif',
    ]);
    $guruBesarPosition = JabatanAkademik::where('nama_jabatan', 'Guru Besar')->firstOrFail();
    $higherRankDosen = Dosen::create([
        'id_jabatan' => $guruBesarPosition->id_jabatan,
        'id_pendidikan' => $education->id_pendidikan,
        'nama_dosen' => 'Jabatan Tinggi Tidak Diturunkan',
        'nidn' => '1000000005',
        'nuptk' => '198401012009011005',
        'email' => 'higher-rank@example.test',
        'status_dosen' => 'DTT',
    ]);

    $lecturers = [
        [
            'nama' => 'Nama PDA Berbeda',
            'nidn' => '9999999991',
            'nip' => '198001012005011001',
            'email_polines' => 'must-not-overwrite@example.test',
            'slug' => 'match-nip',
            'jabatan_fungsional' => 'Lektor',
            'homebase_jurusan' => 'Teknik Elektro',
            'homebase_prodi_nama' => 'Akuntansi',
            'jenjang' => 'D3',
        ],
        [
            'nama' => 'Nama PDA Berbeda',
            'nidn' => '1000000002',
            'nip' => '198101019999011002',
            'email_polines' => 'must-not-overwrite-either@example.test',
            'slug' => 'match-nidn',
            'jabatan_fungsional' => 'Asisten Ahli',
            'homebase_jurusan' => 'Akuntansi',
            'homebase_prodi_nama' => 'Akuntansi',
            'jenjang' => 'D3',
        ],
        [
            'nama' => 'NUR CONTOH',
            'nidn' => '9999999993',
            'nip' => '199901019999011003',
            'email_polines' => 'must-not-overwrite-name@example.test',
            'slug' => 'match-name',
            'jabatan_fungsional' => 'Lektor Kepala',
            'homebase_jurusan' => 'Administrasi Bisnis',
            'homebase_prodi_nama' => 'Akuntansi',
            'jenjang' => 'D3',
        ],
        [
            'nama' => 'Jabatan Sudah Spesifik',
            'nidn' => '1000000004',
            'nip' => '198301012008011004',
            'slug' => 'protected',
            'jabatan_fungsional' => 'Lektor Kepala',
            'homebase_jurusan' => 'Administrasi Bisnis',
            'homebase_prodi_nama' => 'Akuntansi',
            'jenjang' => 'D3',
        ],
        [
            'nama' => 'Jabatan Tinggi Tidak Diturunkan',
            'nidn' => '1000000005',
            'nip' => '198401012009011005',
            'slug' => 'higher-rank',
            'jabatan_fungsional' => 'Tenaga Pengajar',
        ],
        [
            'nama' => 'Dosen Baru TRK',
            'nidn' => '2000000001',
            'nip' => '199001012019031001',
            'email_polines' => 'trk-new@polines.ac.id',
            'slug' => 'new-trk',
            'jabatan_fungsional' => 'Profesor',
            'pendidikan_terakhir' => 'S3',
            'homebase_jurusan' => 'Teknik Elektro',
            'jenjang' => 'D4',
            'homebase_prodi_nama' => 'Teknologi Rekayasa Komputer',
        ],
        [
            'nama' => 'Dosen Baru TI',
            'nidn' => '2000000002',
            'nip' => '199101012019031002',
            'email_polines' => 'ti-new@polines.ac.id',
            'slug' => 'new-ti',
            'jabatan_fungsional' => 'Lektor',
            'pendidikan_terakhir' => 'S2',
            'homebase_jurusan' => 'Teknik Elektro',
            'jenjang' => 'D3',
            'homebase_prodi_nama' => 'Teknik Informatika',
        ],
        [
            'nama' => 'Dosen Pengampu Agama',
            'nidn' => '2000000003',
            'nip' => '199201012019031003',
            'email_polines' => 'mku-new@polines.ac.id',
            'slug' => 'new-mku',
            'jabatan_fungsional' => 'Asisten Ahli',
            'pendidikan_terakhir' => 'S2',
            'homebase_jurusan' => 'Administrasi Bisnis',
            'jenjang' => 'D3',
            'homebase_prodi_nama' => 'Administrasi Bisnis',
        ],
        [
            'nama' => 'Dosen Semester Lama',
            'nidn' => '2000000004',
            'nip' => '199301012019031004',
            'email_polines' => 'old-mku@polines.ac.id',
            'slug' => 'old-mku',
            'jabatan_fungsional' => 'Lektor',
            'pendidikan_terakhir' => 'S2',
            'homebase_jurusan' => 'Administrasi Bisnis',
            'jenjang' => 'D3',
            'homebase_prodi_nama' => 'Administrasi Bisnis',
        ],
    ];

    $profiles = [
        'match-nip' => [
            'namaSemester' => '2026/2027 Ganjil',
        ],
        'new-mku' => [
            'namaSemester' => '2026/2027 Ganjil',
            'pengajaranTerbaru' => [
                ['semester' => '2026/2027 Ganjil', 'kelas' => 'TI-1A', 'mata_kuliah' => 'Pendidikan Agama'],
                ['semester' => '2025/2026 Genap', 'kelas' => 'IK-1A', 'mata_kuliah' => 'Bahasa Indonesia'],
            ],
        ],
        'old-mku' => [
            'namaSemester' => '2025/2026 Genap',
            'pengajaranTerbaru' => [
                ['semester' => '2025/2026 Genap', 'kelas' => 'TI-2A', 'mata_kuliah' => 'Pendidikan Agama'],
            ],
        ],
    ];

    Http::fake([
        'https://pda.polines.ac.id/internal/dosen/list*' => Http::response([
            'data' => $lecturers,
            'last_page' => 1,
        ]),
        'https://pda.polines.ac.id/dosen/*' => function (Request $request) use ($profiles) {
            $slug = basename(parse_url($request->url(), PHP_URL_PATH));
            $html = '<div id="app" data-page="'.htmlspecialchars(
                json_encode(['props' => $profiles[$slug]], JSON_THROW_ON_ERROR),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            ).'"></div>';

            return Http::response($html, 200, ['Content-Type' => 'text/html']);
        },
    ]);

    $this->artisan('pda:sync-dosen')
        ->expectsOutput('D4 Teknologi Rekayasa Komputer (DTPS): 1')
        ->expectsOutput('D3 Teknik Informatika (DTPS): 1')
        ->expectsOutput('Pengampu MKU lintas prodi (DTT): 1')
        ->expectsOutput('Ditambahkan: 3 | Diperbarui: 8 | Dilewati: 0')
        ->expectsOutput('Homebase jurusan/prodi dosen eksisting yang diisi: 4')
        ->assertSuccessful();

    expect($existingByNip->fresh()->jabatanAkademik->nama_jabatan)->toBe('Lektor')
        ->and($existingByNip->fresh()->nidn)->toBe('1000000001')
        ->and($existingByNip->fresh()->nama_dosen)->toBe('Nama Lokal Dengan NIP')
        ->and($existingByNip->fresh()->email)->toBe('existing-nip@example.test')
        ->and($existingByNip->fresh()->status_dosen)->toBe('DTT')
        ->and($existingByNip->fresh()->status_keaktifan)->toBe('Cuti')
        ->and($existingByNip->fresh()->jurusan)->toBe('Teknik Elektro')
        ->and($existingByNip->fresh()->prodi)->toBe('D3 - Akuntansi')
        ->and($existingByNidn->fresh()->jabatanAkademik->nama_jabatan)->toBe('Asisten Ahli')
        ->and($existingByNidn->fresh()->nuptk)->toBe('198101012006011002')
        ->and($existingByNidn->fresh()->email)->toBe('existing-nidn@example.test')
        ->and($existingByNidn->fresh()->jurusan)->toBe('Akuntansi')
        ->and($existingByName->fresh()->jabatanAkademik->nama_jabatan)->toBe('Lektor Kepala')
        ->and($protectedDosen->fresh()->jabatanAkademik->nama_jabatan)->toBe('Lektor Kepala')
        ->and($higherRankDosen->fresh()->jabatanAkademik->nama_jabatan)->toBe('Guru Besar')
        ->and($protectedDosen->fresh()->status_keaktifan)->toBe('Non-Aktif');

    $this->assertDatabaseHas('dosen', [
        'nidn' => '2000000001',
        'status_dosen' => 'DTPS',
        'status_keaktifan' => 'Aktif',
        'jurusan' => 'Teknik Elektro',
        'prodi' => 'D4 - Teknologi Rekayasa Komputer',
    ]);
    $this->assertDatabaseHas('dosen', [
        'nidn' => '2000000002',
        'status_dosen' => 'DTPS',
        'status_keaktifan' => 'Aktif',
        'prodi' => 'D3 - Teknik Informatika',
    ]);
    $this->assertDatabaseHas('dosen', [
        'nidn' => '2000000003',
        'status_dosen' => 'DTT',
        'status_keaktifan' => 'Aktif',
        'jurusan' => 'Administrasi Bisnis',
        'prodi' => 'D3 - Administrasi Bisnis',
    ]);
    $this->assertDatabaseMissing('dosen', ['nidn' => '2000000004']);
    $this->assertDatabaseCount('dosen_histories', 7);
    expect(JabatanAkademik::whereRaw('LOWER(nama_jabatan) = ?', ['profesor'])->exists())->toBeFalse();

    $historyCount = DosenHistory::where('sumber_data', 'PDA')->count();
    $this->artisan('pda:sync-dosen')->assertSuccessful();
    expect(DosenHistory::where('sumber_data', 'PDA')->count())->toBe($historyCount);
    $this->assertDatabaseCount('dosen', 17);
});

test('pda enrichment fails explicitly when the public directory is unavailable', function () {
    Http::fake([
        'https://pda.polines.ac.id/internal/dosen/list*' => Http::response([], 503),
    ]);

    $this->artisan('pda:sync-dosen')
        ->expectsOutput('PDA mengembalikan HTTP 503 saat mengambil direktori dosen.')
        ->assertFailed();
});

test('pda sync uses the browser fetcher when Cloudflare blocks the directory', function () {
    $lektor = JabatanAkademik::where('nama_jabatan', 'Lektor')->firstOrFail();
    $education = Pendidikan::where('jenjang', 'S2')->firstOrFail();
    Dosen::create([
        'id_jabatan' => $lektor->id_jabatan,
        'id_pendidikan' => $education->id_pendidikan,
        'nama_dosen' => 'Dosen Browser Fetch',
        'nidn' => '3000000003',
        'email' => 'browser-fetch@example.test',
        'status_dosen' => 'DTPS',
    ]);

    $lecturers = [[
        'nama' => 'Dosen Browser Fetch',
        'nidn' => '3000000003',
        'slug' => 'blocked-profile',
        'jabatan_fungsional' => 'Lektor Kepala',
    ]];

    Http::fake([
        'https://pda.polines.ac.id/internal/dosen/list*' => Http::response(
            '<html>Just a moment...</html>',
            403,
            ['cf-mitigated' => 'challenge']
        ),
    ]);

    $browserFetcher = Mockery::mock(PdaBrowserFetchService::class);
    $browserFetcher->shouldReceive('fetchDosen')
        ->once()
        ->andReturn(['data' => $lecturers, 'profiles' => ['blocked-profile' => []]]);
    $syncService = new PdaDosenMasterSyncService($browserFetcher);

    $result = $syncService->sync();

    $this->assertDatabaseHas('dosen', [
        'nidn' => '3000000003',
        'id_jabatan' => JabatanAkademik::where('nama_jabatan', 'Lektor Kepala')->value('id_jabatan'),
    ]);
    expect($result['updated_jabatan'])->toBe(1);
});

test('pda sync raises a blocked exception when browser fallback is disabled', function () {
    Http::fake([
        'https://pda.polines.ac.id/internal/dosen/list*' => Http::response(
            '<html>Just a moment...</html>',
            403
        ),
    ]);

    expect(fn () => app(PdaDosenMasterSyncService::class)->sync(useBrowser: false))
        ->toThrow(PdaBlockedException::class, 'HTTP 403');
});

test('pda sync detects Cloudflare headers and challenge page text', function () {
    Http::fake([
        'https://pda.polines.ac.id/internal/dosen/list*' => Http::sequence()
            ->push('Access denied', 200, ['cf-mitigated' => 'challenge'])
            ->push('<title>Just a moment...</title>', 200),
    ]);

    $syncService = app(PdaDosenMasterSyncService::class);

    expect(fn () => $syncService->sync(useBrowser: false))
        ->toThrow(PdaBlockedException::class);
    expect(fn () => $syncService->sync(useBrowser: false))
        ->toThrow(PdaBlockedException::class);
});

test('pda sync imports a local JSON file without network requests and normalizes position labels', function () {
    $lektor = JabatanAkademik::where('nama_jabatan', 'Lektor')->firstOrFail();
    $lektorKepala = JabatanAkademik::where('nama_jabatan', 'Lektor Kepala')->firstOrFail();
    $education = Pendidikan::where('jenjang', 'S2')->firstOrFail();
    $lektorDosen = Dosen::create([
        'id_jabatan' => $lektor->id_jabatan,
        'id_pendidikan' => $education->id_pendidikan,
        'nama_dosen' => 'Dosen Promosi Lektor',
        'nidn' => '3000000001',
        'email' => 'lektor-promotion@example.test',
        'status_dosen' => 'DTPS',
    ]);
    $professorDosen = Dosen::create([
        'id_jabatan' => $lektorKepala->id_jabatan,
        'id_pendidikan' => $education->id_pendidikan,
        'nama_dosen' => 'Dosen Promosi Profesor',
        'nidn' => '3000000002',
        'email' => 'professor-promotion@example.test',
        'status_dosen' => 'DTPS',
    ]);

    $payload = [
        'data' => [
            [
                'nama' => $lektorDosen->nama_dosen,
                'nidn' => $lektorDosen->nidn,
                'slug' => 'lektor-promotion',
                'jabatan_fungsional' => 'Lektor Kepala (400)',
            ],
            [
                'nama' => $professorDosen->nama_dosen,
                'nidn' => $professorDosen->nidn,
                'slug' => 'professor-promotion',
                'jabatan_fungsional' => 'Profesor',
            ],
        ],
        'profiles' => [],
    ];
    $filePath = tempnam(sys_get_temp_dir(), 'pda-dosen-');
    file_put_contents($filePath, json_encode($payload, JSON_THROW_ON_ERROR));

    Http::preventStrayRequests();

    try {
        $this->artisan('pda:sync-dosen', ['--file' => $filePath])->assertSuccessful();
        app(PdaDosenMasterSyncService::class)->sync($payload, useBrowser: false);
    } finally {
        unlink($filePath);
    }

    Http::assertNothingSent();

    expect($lektorDosen->fresh()->jabatanAkademik->nama_jabatan)->toBe('Lektor Kepala')
        ->and($professorDosen->fresh()->jabatanAkademik->nama_jabatan)->toBe('Guru Besar');

    $this->assertDatabaseHas('dosen_histories', [
        'id_dosen' => $lektorDosen->id_dosen,
        'sumber_data' => 'PDA',
        'jabatan_akademik' => 'Lektor Kepala',
    ]);
    $this->assertDatabaseHas('dosen_histories', [
        'id_dosen' => $professorDosen->id_dosen,
        'sumber_data' => 'PDA',
        'jabatan_akademik' => 'Guru Besar',
    ]);
});
