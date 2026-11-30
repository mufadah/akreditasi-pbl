<?php

use App\Models\AnggotaKegiatan;
use App\Models\Dosen;
use App\Models\Evidence;
use App\Models\JenisKegiatan;
use App\Models\JenisKerjaSama;
use App\Models\JenisLuaran;
use App\Models\Kegiatan;
use App\Models\KerjaSama;
use App\Models\Luaran;
use App\Models\Mitra;
use App\Models\PendanaanKegiatan;
use Database\Seeders\DatabaseSeeder;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $this->token = JWT::encode([
        'sub' => 1,
        'email' => 'integration@polines.ac.id',
        'role' => 'ADMINISTRATOR',
        'permissions' => ['*'],
        'exp' => time() + 3600,
    ], config('jwt.secret', 'secret-key-default-tridharma-akreditasi-pbl-2026-min-32-bytes'), 'HS256');
});

test('exact summary alias is authenticated and exposes the akreditasi shape', function () {
    $this->getJson('/api/tridharma-summary?tahun=2025')
        ->assertStatus(401)
        ->assertJson(['success' => false]);

    $response = $this->withToken($this->token)
        ->getJson('/api/tridharma-summary?tahun=2025&id_prodi=Teknologi&page=1&per_page=10')
        ->assertOk();

    $response->assertJsonStructure([
        'success',
        'code',
        'message',
        'data' => [
            'dosen' => ['total'],
            'penelitian' => ['total_kegiatan', 'melibatkan_mahasiswa', 'hibah_nasional_bima', 'hibah_internal_polines', 'mandiri'],
            'pkm' => ['total_kegiatan', 'melibatkan_mahasiswa', 'hibah_pkm_nasional', 'hibah_internal', 'mandiri'],
            'publikasi' => ['jurnal_internasional_scopus', 'jurnal_nasional_sinta', 'prosiding_seminar_ieee', 'buku_isbn'],
            'hki' => ['paten_terdaftar', 'hak_cipta_program_komputer'],
            'kerjasama_dudika_aktif',
        ],
        'meta' => ['pagination', 'filters', 'is_simulation'],
    ]);

    expect($response->json('meta.is_simulation'))->toBeFalse()
        ->and($response->json('data.filter_tahun'))->toBe(2025)
        ->and($response->json('data.filter_id_prodi'))->toBe('Teknologi');
});

test('pendanaan payload is stored and returned with the required akreditasi fields', function () {
    $jenisPenelitian = JenisKegiatan::where('nama_jenis_kegiatan', 'Penelitian')->firstOrFail();

    $response = $this->withToken($this->token)->postJson('/api/kegiatan', [
        'id_jenis_kegiatan' => $jenisPenelitian->id_jenis_kegiatan,
        'judul_kegiatan' => 'Kegiatan Integrasi API Test',
        'tahun_kegiatan' => 2025,
        'status_kegiatan' => 'Selesai',
        'pendanaan' => [[
            'sumber_dana' => 'Hibah BIMA',
            'jumlah_dana' => 50000000,
            'tahun' => 2025,
            'tingkat_dana' => 'Nasional',
            'jenis_pendanaan' => 'Hibah',
            'bukti_dokumen' => 'https://example.test/hibah-bima.pdf',
        ]],
    ])->assertCreated();

    $pendanaan = $response->json('data.pendanaan.0');

    expect($pendanaan)->toHaveKeys([
        'id_kegiatan',
        'sumber_dana',
        'tingkat_dana',
        'jenis_kegiatan',
        'jumlah_dana',
        'tahun',
        'bukti_dokumen',
    ])
        ->and($pendanaan['tingkat_dana'])->toBe('nasional')
        ->and($pendanaan['jenis_kegiatan'])->toBe('Penelitian')
        ->and($pendanaan['tahun'])->toBe(2025)
        ->and($pendanaan['bukti_dokumen'])->toBe('https://example.test/hibah-bima.pdf');
});

test('kegiatan responses expose consistent jenis identifiers and pagination meta', function () {
    $jenisPenelitian = JenisKegiatan::where('nama_jenis_kegiatan', 'Penelitian')->firstOrFail();

    Kegiatan::create([
        'id_jenis_kegiatan' => $jenisPenelitian->id_jenis_kegiatan,
        'judul_kegiatan' => 'Kegiatan Meta Pagination Test',
        'tahun_kegiatan' => 2025,
    ]);

    $response = $this->withToken($this->token)
        ->getJson('/api/kegiatan?search=Kegiatan Meta Pagination Test&all=true')
        ->assertOk();

    $items = $response->json('data.data');

    expect($items)->not->toBeEmpty()
        ->and($items[0])->toHaveKeys(['id_jenis_kegiatan', 'nama_jenis_kegiatan', 'kategori_kegiatan'])
        ->and($items[0]['kategori_kegiatan'])->toBe('penelitian')
        ->and($response->json('meta.pagination.total'))->toBe(count($items))
        ->and($response->json('meta.pagination.per_page'))->toBe(count($items))
        ->and($response->json('meta.is_simulation'))->toBeFalse();
});

test('luaran responses expose publication, hki, status, and evidence fields', function () {
    $dosen = Dosen::firstOrFail();
    $jenisJurnal = JenisLuaran::where('nama_jenis_luaran', 'like', '%Jurnal Internasional Bereputasi%')->firstOrFail();

    $luaran = Luaran::create([
        'id_dosen' => $dosen->id_dosen,
        'id_jenis_luaran' => $jenisJurnal->id_jenis_luaran,
        'nama_jurnal' => 'Jurnal Integrasi API',
        'indeksasi' => 'Scopus',
        'tahun_terbit' => 2025,
    ]);

    Evidence::create([
        'id_luaran' => $luaran->id_luaran,
        'jenis_dokumen' => 'Publikasi',
        'nama_file' => 'https://example.test/publikasi.pdf',
        'url_drive' => 'https://example.test/publikasi.pdf',
    ]);

    $response = $this->withToken($this->token)
        ->getJson('/api/luaran?search=Jurnal Integrasi API&all=true')
        ->assertOk();

    $item = collect($response->json('data.data'))
        ->firstWhere('id_luaran', $luaran->id_luaran);

    expect($item)->not->toBeNull()
        ->and($item['kategori_publikasi'])->toBe('internasional_bereputasi')
        ->and($item['tautan_evidence'])->toBe('https://example.test/publikasi.pdf')
        ->and($item['status_terdaftar'])->toBeFalse()
        ->and($item['status_tersertifikasi'])->toBeFalse();
});

test('kerja sama responses expose category, normalized level, validity, and document link', function () {
    $mitra = Mitra::firstOrFail();
    $jenisKerjaSama = JenisKerjaSama::firstOrFail();
    $dosen = Dosen::firstOrFail();

    $created = $this->withToken($this->token)->postJson('/api/kerja-sama', [
        'id_mitra' => $mitra->id_mitra,
        'id_jenis_kerjasama' => $jenisKerjaSama->id_jenis_kerjasama,
        'id_dosen' => $dosen->id_dosen,
        'judul_kerja_sama' => 'Riset Integrasi API Test',
        'tingkat' => 'Internasional',
        'kategori_kerja_sama' => 'penelitian',
        'bentuk_kegiatan' => 'Riset bersama',
        'nomor_dokumen' => 'KS-API-IMPROVEMENT-001',
        'jenis_dokumen' => 'MoA',
        'tanggal_mulai' => '2026-01-01',
        'tanggal_selesai' => '2028-01-01',
        'bukti_dokumen' => 'https://example.test/ks.pdf',
        'status' => 'Aktif',
    ])->assertCreated();

    $id = $created->json('data.id_kerja_sama');

    expect($created->json('data.tingkat_kerja_sama'))->toBe('internasional')
        ->and($created->json('data.kategori_kerja_sama'))->toBe('penelitian')
        ->and($created->json('data.status_aktif'))->toBeTrue()
        ->and($created->json('data.tanggal_berlaku.mulai'))->toBe('2026-01-01')
        ->and($created->json('data.tautan_dokumen_kerja_sama'))->toBe('https://example.test/ks.pdf');

    $list = $this->withToken($this->token)
        ->getJson('/api/kerja-sama?search=KS-API-IMPROVEMENT-001&tahun=2026&status_aktif=true&all=true')
        ->assertOk();

    expect(collect($list->json('data.data'))->pluck('id_kerja_sama'))->toContain($id)
        ->and($list->json('meta.is_simulation'))->toBeFalse();
});

test('summary derives real counts instead of simulation values', function () {
    $prodi = 'API Improvement Prodi '.uniqid();
    $dosen = Dosen::firstOrFail();
    $dosen->update(['prodi' => $prodi]);

    $jenisPenelitian = JenisKegiatan::where('nama_jenis_kegiatan', 'Penelitian')->firstOrFail();
    $kegiatan = Kegiatan::create([
        'id_jenis_kegiatan' => $jenisPenelitian->id_jenis_kegiatan,
        'judul_kegiatan' => 'Ringkasan Nyata Test',
        'tahun_kegiatan' => 2025,
        'status_kegiatan' => 'Selesai',
    ]);

    AnggotaKegiatan::create([
        'id_kegiatan' => $kegiatan->id_kegiatan,
        'id_dosen' => $dosen->id_dosen,
        'jenis_anggota' => 'dosen',
        'peran' => 'Ketua',
    ]);
    AnggotaKegiatan::create([
        'id_kegiatan' => $kegiatan->id_kegiatan,
        'id_mahasiswa' => 99001,
        'jenis_anggota' => 'mahasiswa',
        'peran' => 'Anggota',
    ]);

    PendanaanKegiatan::create([
        'id_kegiatan' => $kegiatan->id_kegiatan,
        'sumber_dana' => 'Hibah BIMA',
        'tingkat_dana' => 'nasional',
        'jenis_kegiatan' => 'Penelitian',
        'jumlah_dana' => 25000000,
        'tahun_pendanaan' => 2025,
    ]);

    $jenisJurnal = JenisLuaran::where('nama_jenis_luaran', 'like', '%Jurnal Internasional Bereputasi%')->firstOrFail();
    Luaran::create([
        'id_kegiatan' => $kegiatan->id_kegiatan,
        'id_dosen' => $dosen->id_dosen,
        'id_jenis_luaran' => $jenisJurnal->id_jenis_luaran,
        'nama_jurnal' => 'Jurnal Ringkasan Nyata',
        'indeksasi' => 'Scopus',
        'tahun_terbit' => 2025,
    ]);

    KerjaSama::create([
        'id_mitra' => Mitra::firstOrFail()->id_mitra,
        'id_jenis_kerjasama' => JenisKerjaSama::firstOrFail()->id_jenis_kerjasama,
        'id_dosen' => $dosen->id_dosen,
        'judul_kerja_sama' => 'Riset Ringkasan Nyata',
        'tingkat' => 'Nasional',
        'kategori_kerja_sama' => 'penelitian',
        'bentuk_kegiatan' => 'Riset bersama',
        'nomor_dokumen' => 'KS-RINGKASAN-NYATA',
        'jenis_dokumen' => 'MoA',
        'tanggal_mulai' => '2025-01-01',
        'tanggal_selesai' => '2027-01-01',
        'status' => 'Aktif',
    ]);

    $response = $this->withToken($this->token)
        ->getJson('/api/v1/tridharma-summary?tahun=2025&id_prodi='.urlencode($prodi))
        ->assertOk();

    expect($response->json('data.dosen.total'))->toBeGreaterThanOrEqual(1)
        ->and($response->json('data.penelitian.total_kegiatan'))->toBeGreaterThanOrEqual(1)
        ->and($response->json('data.penelitian.melibatkan_mahasiswa'))->toBeGreaterThanOrEqual(1)
        ->and($response->json('data.penelitian.hibah_nasional_bima'))->toBeGreaterThanOrEqual(1)
        ->and($response->json('data.publikasi.jurnal_internasional_scopus'))->toBeGreaterThanOrEqual(1)
        ->and($response->json('data.kerjasama_dudika_aktif'))->toBeGreaterThanOrEqual(1)
        ->and($response->json('meta.is_simulation'))->toBeFalse()
        ->and($response->json('meta.source'))->toBe('unified');
});
