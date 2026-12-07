<?php

use App\Models\Dosen;
use App\Models\JabatanAkademik;
use App\Models\KonfigurasiMetrik;
use App\Models\Pendidikan;
use App\Services\K1ApiService;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $secret = config('jwt.secret', 'secret-key-default-tridharma-akreditasi-pbl-2026-min-32-bytes');

    $buatToken = fn ($role) => JWT::encode([
        'sub' => 1,
        'email' => strtolower($role).'@example.com',
        'name' => $role,
        'role' => $role,
        'exp' => time() + 3600,
    ], $secret, 'HS256');

    $this->adminToken = $buatToken('ADMINISTRATOR');
    $this->dosenToken = $buatToken('DOSEN');

    $this->mock(K1ApiService::class, fn ($mock) => $mock->shouldReceive('getStatistikMahasiswa')->andReturnUsing(
        fn ($params) => match (strtolower($params['prodi'])) {
            'teknologi rekayasa komputer' => ['total_mahasiswa' => 120, 'jenjang' => 'D4'],
            'teknik informatika' => ['total_mahasiswa' => 90, 'jenjang' => 'D3'],
            default => null,
        }
    ));
});

function dosenRasio($nama, $prodi, $status = 'DTPS')
{
    static $urut = 0;
    $urut++;

    return Dosen::create([
        'id_jabatan' => JabatanAkademik::firstOrCreate(['nama_jabatan' => 'Lektor'])->id_jabatan,
        'id_pendidikan' => Pendidikan::firstOrCreate(
            ['jenjang' => 'S2'],
            ['universitas' => 'Universitas Uji', 'program_studi' => 'Informatika', 'tahun_lulus' => 2020]
        )->id_pendidikan,
        'nidn' => sprintf('77777%05d', $urut),
        'nama_dosen' => $nama,
        'email' => "rasio{$urut}@uji.test",
        'status_dosen' => $status,
        'prodi' => $prodi,
    ]);
}

function skenarioRasio()
{
    dosenRasio('Dosen A', 'Teknologi Rekayasa Komputer');
    dosenRasio('Dosen B', 'Teknologi Rekayasa Komputer');
    dosenRasio('Dosen C', 'Teknik Informatika');
    dosenRasio('Dosen D', null);
    dosenRasio('Dosen E', 'Teknologi Rekayasa Komputer', 'Non-DTPS');
    dosenRasio('Dosen F', 'Prodi Tanpa Data K1');
}

function barisRasio($response)
{
    return collect($response->json('data.per_prodi'))->keyBy('prodi');
}

test('menghitung rasio per prodi dari data DTPS dan mahasiswa K1', function () {
    skenarioRasio();

    $response = $this->withToken($this->adminToken)->getJson('/api/v1/rasio-per-prodi?tahun=2025');

    $response->assertStatus(200)->assertJson(['success' => true]);

    $baris = barisRasio($response);

    expect($response->json('data.tahun'))->toBe(2025)
        ->and($baris->keys()->all())->toBe(['Prodi Tanpa Data K1', 'Teknik Informatika', 'Teknologi Rekayasa Komputer'])
        ->and($baris['Teknologi Rekayasa Komputer']['total_dtps'])->toBe(2)
        ->and($baris['Teknologi Rekayasa Komputer']['total_mahasiswa'])->toBe(120)
        ->and($baris['Teknologi Rekayasa Komputer']['rasio_mahasiswa_per_dtps'])->toEqual(60)
        ->and($baris['Teknologi Rekayasa Komputer']['jenjang'])->toBe('D4')
        ->and($baris['Teknik Informatika']['rasio_mahasiswa_per_dtps'])->toEqual(90)
        ->and($baris['Teknik Informatika']['jenjang'])->toBe('D3')
        ->and($baris['Prodi Tanpa Data K1']['total_mahasiswa'])->toBeNull()
        ->and($baris['Prodi Tanpa Data K1']['status'])->toBe('data_tidak_tersedia');

    expect($response->json('data.ringkasan'))->toMatchArray([
        'total_dtps' => 5,
        'dtps_tanpa_prodi' => 1,
        'total_prodi' => 3,
        'prodi_melebihi_batas' => 0,
    ]);
});

test('status mengikuti batas rasio dari konfigurasi metrik', function () {
    skenarioRasio();

    $tanpaBatas = barisRasio($this->withToken($this->adminToken)->getJson('/api/v1/rasio-per-prodi'));

    expect($tanpaBatas['Teknik Informatika']['status'])->toBe('batas_belum_diatur');

    KonfigurasiMetrik::create([
        'kode_indikator' => 'EW-RASIO',
        'nama_indikator' => 'Batas rasio mahasiswa per dosen',
        'bidang' => 'SDM',
        'rumus_formula' => 'total_mahasiswa / total_dtps',
        'ambang_target' => 70,
        'jenjang' => 'S1',
    ]);

    $response = $this->withToken($this->adminToken)->getJson('/api/v1/rasio-per-prodi');

    $baris = barisRasio($response);

    expect($baris['Teknik Informatika']['status'])->toBe('melebihi_batas')
        ->and($baris['Teknologi Rekayasa Komputer']['status'])->toBe('aman')
        ->and($baris['Teknologi Rekayasa Komputer']['batas_maksimal'])->toEqual(70)
        ->and($response->json('data.ringkasan.prodi_melebihi_batas'))->toBe(1);
});

test('mengelompokkan per jenjang berdasarkan data K1 dan menandai prodi yang tidak dihitung', function () {
    skenarioRasio();

    $jenjang = collect($this->withToken($this->adminToken)->getJson('/api/v1/rasio-per-prodi')->json('data.per_jenjang'))->keyBy('jenjang');

    expect($jenjang->keys()->sort()->values()->all())->toBe(['D3', 'D4', 'tidak diketahui'])
        ->and($jenjang['D4']['jumlah_prodi'])->toBe(1)
        ->and($jenjang['D4']['total_dtps'])->toBe(2)
        ->and($jenjang['D4']['total_mahasiswa'])->toBe(120)
        ->and($jenjang['D4']['rasio_mahasiswa_per_dtps'])->toEqual(60)
        ->and($jenjang['D3']['rasio_mahasiswa_per_dtps'])->toEqual(90)
        ->and($jenjang['tidak diketahui']['total_mahasiswa'])->toBeNull()
        ->and($jenjang['tidak diketahui']['rasio_mahasiswa_per_dtps'])->toBeNull()
        ->and($jenjang['tidak diketahui']['prodi_tidak_dihitung'])->toBe(1);
});

test('filter prodi tidak membedakan huruf besar dan kecil', function () {
    skenarioRasio();

    $response = $this->withToken($this->adminToken)->getJson('/api/v1/rasio-per-prodi?prodi=teknik informatika');

    expect($response->json('data.per_prodi'))->toHaveCount(1)
        ->and($response->json('data.per_prodi.0.prodi'))->toBe('Teknik Informatika')
        ->and($response->json('data.per_prodi.0.total_dtps'))->toBe(1);
});

test('prodi tanpa dosen DTPS ditandai tidak_ada_dtps tanpa error', function () {
    skenarioRasio();

    $response = $this->withToken($this->adminToken)->getJson('/api/v1/rasio-per-prodi?prodi=Prodi Fiktif');

    $response->assertStatus(200);

    expect($response->json('data.per_prodi.0.total_dtps'))->toBe(0)
        ->and($response->json('data.per_prodi.0.status'))->toBe('tidak_ada_dtps')
        ->and($response->json('data.per_prodi.0.rasio_mahasiswa_per_dtps'))->toBeNull();
});

test('endpoint tetap menjawab saat API mahasiswa error', function () {
    $this->mock(K1ApiService::class, fn ($mock) => $mock->shouldReceive('getStatistikMahasiswa')->andThrow(new RuntimeException('K1 mati')));
    skenarioRasio();

    $response = $this->withToken($this->adminToken)->getJson('/api/v1/rasio-per-prodi');

    $response->assertStatus(200);

    expect(barisRasio($response)->pluck('status')->unique()->all())->toBe(['data_tidak_tersedia']);
});

test('tanpa data dosen hasilnya kosong dan tidak error', function () {
    $response = $this->withToken($this->adminToken)->getJson('/api/v1/rasio-per-prodi');

    $response->assertStatus(200);

    expect($response->json('data.per_prodi'))->toBe([])
        ->and($response->json('data.per_jenjang'))->toBe([])
        ->and($response->json('data.ringkasan.total_dtps'))->toBe(0);
});

test('tahun tidak valid ditolak dengan 422', function () {
    $this->withToken($this->adminToken)->getJson('/api/v1/rasio-per-prodi?tahun=24')->assertStatus(422);
});

test('role dosen ditolak dengan 403', function () {
    $this->withToken($this->dosenToken)->getJson('/api/v1/rasio-per-prodi')->assertStatus(403);
});

test('tanpa token ditolak dengan 401', function () {
    $this->getJson('/api/v1/rasio-per-prodi')->assertStatus(401);
}); 