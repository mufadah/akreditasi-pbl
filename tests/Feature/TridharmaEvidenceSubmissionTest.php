<?php

use App\Models\Dosen;
use App\Models\Evidence;
use App\Models\JenisKegiatan;
use App\Models\JenisKerjaSama;
use App\Models\JenisLuaran;
use App\Models\Kegiatan;
use App\Models\KerjaSama;
use App\Models\Luaran;
use App\Models\Mitra;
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

test('POST /api/tridharma/evidence creates kegiatan and linked evidence in one transaction', function () {
    $jenisPenelitian = JenisKegiatan::where('nama_jenis_kegiatan', 'Penelitian')->firstOrFail();
    $judul = 'Kegiatan Wrapper Evidence '.uniqid();
    $url = 'https://example.test/wrapper-kegiatan-'.uniqid().'.pdf';

    $response = $this->withToken($this->token)->postJson('/api/tridharma/evidence', [
        'jenis' => 'kegiatan',
        'data' => [
            'id_jenis_kegiatan' => $jenisPenelitian->id_jenis_kegiatan,
            'judul_kegiatan' => $judul,
            'tahun_kegiatan' => 2026,
            'status_kegiatan' => 'Selesai',
        ],
        'evidence' => [
            'nama_file' => 'Bukti kegiatan wrapper',
            'jenis_dokumen' => 'Laporan Akhir',
            'url_drive' => $url,
            'tanggal_upload' => '2026-11-30',
        ],
    ])->assertCreated();

    $idKegiatan = $response->json('data.id_kegiatan');

    expect($idKegiatan)->not->toBeNull()
        ->and($response->json('data.evidence_url'))->toBe($url)
        ->and($response->json('data.evidence.id_kegiatan'))->toBe($idKegiatan)
        ->and($response->json('data.evidence.status_validasi'))->toBe('Menunggu Validasi')
        ->and($response->json('meta.is_simulation'))->toBeFalse()
        ->and(Kegiatan::where('judul_kegiatan', $judul)->exists())->toBeTrue()
        ->and(Evidence::where('id_kegiatan', $idKegiatan)->where('url_drive', $url)->exists())->toBeTrue();
});

test('POST /api/tridharma/evidence rolls back parent when evidence payload is invalid', function () {
    $jenisPenelitian = JenisKegiatan::where('nama_jenis_kegiatan', 'Penelitian')->firstOrFail();
    $judul = 'Kegiatan Rollback Evidence '.uniqid();
    $namaFile = 'Evidence invalid '.uniqid();

    $response = $this->withToken($this->token)->postJson('/api/tridharma/evidence', [
        'jenis' => 'kegiatan',
        'data' => [
            'id_jenis_kegiatan' => $jenisPenelitian->id_jenis_kegiatan,
            'judul_kegiatan' => $judul,
            'tahun_kegiatan' => 2026,
        ],
        'evidence' => [
            'nama_file' => $namaFile,
            'jenis_dokumen' => 'Laporan Akhir',
        ],
    ])->assertStatus(422);

    expect($response->json('success'))->toBeFalse()
        ->and($response->json('meta.rolled_back'))->toBeTrue()
        ->and(Kegiatan::where('judul_kegiatan', $judul)->exists())->toBeFalse()
        ->and(Evidence::where('nama_file', $namaFile)->exists())->toBeFalse();
});

test('POST /api/tridharma/evidence supports luaran and kerja sama without changing their store endpoints', function () {
    $dosen = Dosen::firstOrFail();
    $jenisJurnal = JenisLuaran::where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $urlLuaran = 'https://example.test/wrapper-luaran-'.uniqid().'.pdf';

    $luaranResponse = $this->withToken($this->token)->postJson('/api/tridharma/evidence', [
        'jenis' => 'luaran',
        'data' => [
            'id_dosen' => $dosen->id_dosen,
            'id_jenis_luaran' => $jenisJurnal->id_jenis_luaran,
            'nama_jurnal' => 'Jurnal Wrapper Evidence '.uniqid(),
            'indeksasi' => 'Scopus',
            'tahun_terbit' => 2026,
        ],
        'evidence' => [
            'nama_file' => 'Bukti luaran wrapper',
            'jenis_dokumen' => 'Publikasi',
            'url_drive' => $urlLuaran,
        ],
    ])->assertCreated();

    $urlKerjaSama = 'https://example.test/wrapper-kerja-sama-'.uniqid().'.pdf';
    $kerjaSamaResponse = $this->withToken($this->token)->postJson('/api/tridharma/evidence', [
        'jenis' => 'kerja_sama',
        'data' => [
            'id_mitra' => Mitra::firstOrFail()->id_mitra,
            'id_jenis_kerjasama' => JenisKerjaSama::firstOrFail()->id_jenis_kerjasama,
            'id_dosen' => $dosen->id_dosen,
            'judul_kerja_sama' => 'Kerja Sama Wrapper Evidence '.uniqid(),
            'tingkat' => 'Nasional',
            'bentuk_kegiatan' => 'Riset bersama',
            'nomor_dokumen' => 'KS-WRAPPER-'.uniqid(),
            'jenis_dokumen' => 'MoA',
            'tanggal_mulai' => '2026-01-01',
            'tanggal_selesai' => '2028-01-01',
        ],
        'evidence' => [
            'nama_file' => 'Bukti kerja sama wrapper',
            'jenis_dokumen' => 'MoA',
            'url_drive' => $urlKerjaSama,
        ],
    ])->assertCreated();

    $idLuaran = $luaranResponse->json('data.id_luaran');
    $idKerjaSama = $kerjaSamaResponse->json('data.id_kerja_sama');

    expect($luaranResponse->json('data.evidence_url'))->toBe($urlLuaran)
        ->and(Evidence::where('id_luaran', $idLuaran)->where('url_drive', $urlLuaran)->exists())->toBeTrue()
        ->and($kerjaSamaResponse->json('data.evidence_url'))->toBe($urlKerjaSama)
        ->and(Evidence::where('id_kerjasama', $idKerjaSama)->where('url_drive', $urlKerjaSama)->exists())->toBeTrue()
        ->and(Luaran::find($idLuaran))->not->toBeNull()
        ->and(KerjaSama::find($idKerjaSama))->not->toBeNull();
});

test('POST /api/tridharma/evidence respects duplicate URL guard and konfirmasi_lanjut', function () {
    $jenisPenelitian = JenisKegiatan::where('nama_jenis_kegiatan', 'Penelitian')->firstOrFail();
    $url = 'https://example.test/wrapper-duplikat-'.uniqid().'.pdf';

    Evidence::create([
        'nama_file' => 'Evidence existing',
        'jenis_dokumen' => 'Laporan Akhir',
        'url_drive' => $url,
    ]);

    $payload = [
        'jenis' => 'kegiatan',
        'data' => [
            'id_jenis_kegiatan' => $jenisPenelitian->id_jenis_kegiatan,
            'judul_kegiatan' => 'Kegiatan Duplikat URL '.uniqid(),
            'tahun_kegiatan' => 2026,
        ],
        'evidence' => [
            'nama_file' => 'Bukti duplikat',
            'jenis_dokumen' => 'Laporan Akhir',
            'url_drive' => $url,
        ],
    ];

    $duplicate = $this->withToken($this->token)->postJson('/api/tridharma/evidence', $payload)
        ->assertStatus(409);

    expect($duplicate->json('meta.rolled_back'))->toBeTrue()
        ->and(Kegiatan::where('judul_kegiatan', $payload['data']['judul_kegiatan'])->exists())->toBeFalse();

    $payload['konfirmasi_lanjut'] = true;

    $confirmed = $this->withToken($this->token)->postJson('/api/tridharma/evidence', $payload)
        ->assertCreated();

    expect($confirmed->json('data.evidence_url'))->toBe($url)
        ->and(Kegiatan::where('judul_kegiatan', $payload['data']['judul_kegiatan'])->exists())->toBeTrue();
});

test('POST /api/tridharma/evidence reports simulation flag from the request', function () {
    $jenisPenelitian = JenisKegiatan::where('nama_jenis_kegiatan', 'Penelitian')->firstOrFail();

    $response = $this->withToken($this->token)->postJson('/api/tridharma/evidence?is_simulation=true', [
        'jenis' => 'kegiatan',
        'data' => [
            'id_jenis_kegiatan' => $jenisPenelitian->id_jenis_kegiatan,
            'judul_kegiatan' => 'Kegiatan Simulasi Wrapper '.uniqid(),
            'tahun_kegiatan' => 2026,
        ],
        'evidence' => [
            'nama_file' => 'Bukti simulasi wrapper',
            'jenis_dokumen' => 'Laporan Akhir',
            'url_drive' => 'https://example.test/wrapper-simulasi-'.uniqid().'.pdf',
        ],
    ])->assertCreated();

    expect($response->json('meta.is_simulation'))->toBeTrue();
});
