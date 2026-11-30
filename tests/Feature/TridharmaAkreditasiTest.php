<?php

use App\Models\AnggotaKegiatan;
use App\Models\Dosen;
use App\Models\JenisKegiatan;
use App\Models\JenisLuaran;
use App\Models\Kegiatan;
use App\Models\KerjaSama;
use App\Models\Mitra;
use Database\Seeders\DatabaseSeeder;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $secret = config('jwt.secret', 'secret-key-default-tridharma-akreditasi-pbl-2026-min-32-bytes');
    $this->token = JWT::encode([
        'sub' => 1,
        'email' => 'qa-akreditasi@polines.ac.id',
        'role' => 'ADMINISTRATOR',
        'permissions' => ['*'],
        'exp' => time() + 3600,
    ], $secret, 'HS256');
});

function dosenProdiUji(int $idProdi): Dosen
{
    return Dosen::create([
        'nidn' => '70000000'.$idProdi,
        'nama_dosen' => 'Dosen Prodi '.$idProdi,
        'email' => 'prodi'.$idProdi.'@polines.ac.id',
        'id_jabatan' => 3,
        'id_pendidikan' => 1,
        'status_dosen' => 'DTPS',
        'id_prodi' => $idProdi,
    ]);
}

function kegiatanProdiUji(Dosen $dosen, string $namaJenis = 'Penelitian'): Kegiatan
{
    $kegiatan = Kegiatan::create([
        'id_jenis_kegiatan' => JenisKegiatan::where('nama_jenis_kegiatan', $namaJenis)->value('id_jenis_kegiatan'),
        'judul_kegiatan' => 'Kegiatan Prodi '.$dosen->id_prodi,
        'tahun_kegiatan' => 2026,
        'status_kegiatan' => 'Selesai',
    ]);

    AnggotaKegiatan::create([
        'id_kegiatan' => $kegiatan->id_kegiatan,
        'id_dosen' => $dosen->id_dosen,
        'jenis_anggota' => 'dosen',
        'peran' => 'Ketua',
    ]);

    return $kegiatan;
}

test('alias tridharma summary tersedia dan memuat seluruh blok yang diminta', function () {
    $response = $this->withToken($this->token)
        ->getJson('/api/tridharma-summary?id_prodi=1&tahun=2026')
        ->assertOk();

    $response->assertJsonStructure([
        'success',
        'meta' => ['is_simulation', 'id_prodi', 'tahun'],
        'data' => [
            'filter' => ['id_prodi', 'tahun'],
            'dosen' => ['total', 'by_status'],
            'kegiatan' => ['total', 'by_jenis'],
            'penelitian' => ['total', 'by_status'],
            'pkm' => ['total', 'by_status'],
            'hibah' => ['total', 'total_dana', 'by_tingkat', 'by_jenis_kegiatan'],
            'publikasi' => ['total', 'by_kategori'],
            'hki' => ['total', 'by_jenis', 'by_status'],
            'kerja_sama' => ['total', 'aktif', 'by_kategori', 'by_tingkat'],
        ],
    ]);

    expect($response->json('data.filter.id_prodi'))->toBe(1)
        ->and($response->json('data.hibah.by_tingkat'))->toHaveKeys(['internal', 'lokal', 'nasional', 'internasional'])
        ->and($response->json('data.publikasi.by_kategori'))->toHaveKeys([
            'internasional_bereputasi', 'internasional', 'nasional_terakreditasi', 'nasional', 'prosiding',
        ])
        ->and($response->json('data.hki.by_jenis'))->toHaveKeys(['paten', 'hak_cipta', 'desain_industri', 'produk_teknologi']);
});

test('ringkasan memfilter id_prodi dan tahun serta menandai simulasi', function () {
    $dosen = dosenProdiUji(77);
    kegiatanProdiUji($dosen);

    $response = $this->withToken($this->token)
        ->getJson('/api/tridharma-summary?id_prodi=77&tahun=2026&is_simulation=true')
        ->assertOk();

    expect($response->json('data.dosen.total'))->toBe(1)
        ->and($response->json('data.kegiatan.total'))->toBe(1)
        ->and($response->json('meta.is_simulation'))->toBeTrue();
});

test('pendanaan kegiatan menyimpan field kanonik dan menolak tingkat invalid', function () {
    $dosen = Dosen::query()->firstOrFail();
    $jenis = JenisKegiatan::where('nama_jenis_kegiatan', 'Penelitian')->firstOrFail();

    $payload = [
        'id_jenis_kegiatan' => $jenis->id_jenis_kegiatan,
        'judul_kegiatan' => 'Kegiatan Pendanaan Kanonik',
        'tahun_kegiatan' => 2026,
        'anggota' => [[
            'jenis_anggota' => 'dosen',
            'id_dosen' => $dosen->id_dosen,
            'peran' => 'Ketua',
        ]],
        'pendanaan' => [[
            'sumber_dana' => 'Kemenristek',
            'jumlah_dana' => 125000000,
            'tingkat_dana' => 'Nasional',
            'jenis_kegiatan' => 'Penelitian',
            'tahun' => 2026,
            'bukti_dokumen' => 'https://example.test/hibah.pdf',
        ]],
    ];

    $created = $this->withToken($this->token)->postJson('/api/kegiatan', $payload)->assertCreated();
    $pendanaan = $created->json('data.pendanaan.0');

    expect($pendanaan['tingkat_dana'])->toBe('nasional')
        ->and($pendanaan['jenis_kegiatan'])->toBe('Penelitian')
        ->and((int) $pendanaan['tahun'])->toBe(2026)
        ->and((int) $pendanaan['tahun_pendanaan'])->toBe(2026)
        ->and($pendanaan['bukti_dokumen'])->toBe('https://example.test/hibah.pdf');

    $invalid = $payload;
    $invalid['judul_kegiatan'] = 'Kegiatan Pendanaan Invalid';
    $invalid['pendanaan'][0]['tingkat_dana'] = 'galaksi';

    $this->withToken($this->token)->postJson('/api/kegiatan', $invalid)
        ->assertStatus(422)
        ->assertJsonPath('success', false);
});

test('luaran menerima kategori publikasi dan status hki kanonik', function () {
    $dosen = Dosen::query()->firstOrFail();
    $jurnal = JenisLuaran::where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $hkiJenis = JenisLuaran::where('nama_jenis_luaran', 'like', '%HKI%')->firstOrFail();

    $publikasi = $this->withToken($this->token)->postJson('/api/luaran', [
        'id_dosen' => $dosen->id_dosen,
        'id_jenis_luaran' => $jurnal->id_jenis_luaran,
        'nama_jurnal' => 'Jurnal Uji Akreditasi',
        'kategori_publikasi' => 'internasional_bereputasi',
        'indeksasi' => 'Scopus',
    ])->assertCreated();

    $hki = $this->withToken($this->token)->postJson('/api/luaran', [
        'id_dosen' => $dosen->id_dosen,
        'id_jenis_luaran' => $hkiJenis->id_jenis_luaran,
        'judul_hak_cipta' => 'HKI Uji Akreditasi',
        'kategori_hki' => 'paten',
        'status_hki' => 'terdaftar',
        'tautan_hki' => 'https://example.test/hki.pdf',
    ])->assertCreated();

    expect($publikasi->json('data.kategori_publikasi'))->toBe('internasional_bereputasi')
        ->and($hki->json('data.kategori_hki'))->toBe('paten')
        ->and($hki->json('data.status_hki'))->toBe('terdaftar');
});

test('kerja sama menyimpan kategori dan mengembalikan meta pagination', function () {
    $dosen = dosenProdiUji(88);
    $mitra = Mitra::query()->firstOrFail();
    $jenis = App\Models\JenisKerjaSama::query()->firstOrFail();

    $createdKs = $this->withToken($this->token)->postJson('/api/kerja-sama', [
        'id_mitra' => $mitra->id_mitra,
        'id_jenis_kerjasama' => $jenis->id_jenis_kerjasama,
        'id_dosen' => $dosen->id_dosen,
        'id_prodi' => 88,
        'judul_kerja_sama' => 'Kerja Sama Penelitian Uji',
        'tingkat' => 'Internasional',
        'kategori_kerjasama' => 'penelitian',
        'bentuk_kegiatan' => 'Riset bersama',
        'tanggal_mulai' => '2026-01-01',
        'tanggal_selesai' => '2027-01-01',
        'tahun' => 2026,
        'status' => 'Aktif',
        'nomor_dokumen' => 'KS-UJI-88-2026',
        'jenis_dokumen' => 'MoU',
        'bukti_dokumen' => 'https://example.test/mou.pdf',
    ]);
    $createdKs->assertStatus(201, (string) $createdKs->getContent())
        ->assertJsonPath('data.kategori_kerjasama', 'penelitian');

    $list = $this->withToken($this->token)
        ->getJson('/api/kerja-sama?id_prodi=88&tahun=2026&per_page=5')
        ->assertOk();

    $list->assertJsonStructure([
        'meta' => ['current_page', 'per_page', 'total', 'last_page', 'is_simulation'],
    ]);

    expect($list->json('meta.per_page'))->toBe(5)
        ->and(collect($list->json('data.data'))->pluck('judul_kerja_sama'))
        ->toContain('Kerja Sama Penelitian Uji');
});

test('endpoint daftar tridharma menolak kategori di luar kontrak', function () {
    $this->withToken($this->token)->postJson('/api/kerja-sama', [
        'id_mitra' => Mitra::query()->firstOrFail()->id_mitra,
        'id_jenis_kerjasama' => App\Models\JenisKerjaSama::query()->firstOrFail()->id_jenis_kerjasama,
        'id_dosen' => Dosen::query()->firstOrFail()->id_dosen,
        'judul_kerja_sama' => 'Kerja Sama Invalid',
        'tingkat' => 'Nasional',
        'kategori_kerjasama' => 'olahraga',
        'bentuk_kegiatan' => 'Uji',
        'tanggal_mulai' => '2026-01-01',
        'tanggal_selesai' => '2027-01-01',
    ])->assertStatus(422)->assertJsonPath('success', false);

    $this->withToken($this->token)->postJson('/api/luaran', [
        'id_dosen' => Dosen::query()->firstOrFail()->id_dosen,
        'id_jenis_luaran' => JenisLuaran::where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail()->id_jenis_luaran,
        'nama_jurnal' => 'Jurnal Invalid',
        'kategori_publikasi' => 'unknown',
    ])->assertStatus(422)->assertJsonPath('success', false);
});
