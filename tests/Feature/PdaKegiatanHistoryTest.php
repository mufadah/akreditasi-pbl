<?php

use App\Models\AnggotaKegiatan;
use App\Models\Dosen;
use App\Models\Kegiatan;
use App\Services\PdaSyncService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

function dosenDtps(string $nama, string $nidn): Dosen
{
    return Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => $nama,
        'nidn' => $nidn,
        'email' => $nidn.'@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);
}

function detailPda(): array
{
    $tahunIni = (int) now()->format('Y');

    return [
        'penelitian' => [
            ['judul' => 'Smart Flexi Inverter', 'tahun_usulan' => (string) $tahunIni, 'tahun_kegiatan' => (string) $tahunIni, 'tahun_pelaksanaan' => (string) $tahunIni, 'kelompok_bidang' => 'Teknik Elektro', 'afiliasi' => 'Politeknik Negeri Semarang'],
            ['judul' => 'Penelitian Lama', 'tahun_usulan' => '2019', 'tahun_kegiatan' => '2020', 'tahun_pelaksanaan' => '2020', 'afiliasi' => 'Politeknik Negeri Semarang'],
            ['judul' => 'Penelitian Mendatang', 'tahun_usulan' => (string) ($tahunIni + 1), 'tahun_kegiatan' => (string) ($tahunIni + 1), 'tahun_pelaksanaan' => (string) ($tahunIni + 1)],
            ['judul' => '', 'tahun_pelaksanaan' => '2024'],
            ['judul' => 'Tanpa Tahun'],
        ],
        'pengabdian' => [
            ['judul' => 'Asesmen Lapangan Program Studi', 'tahun' => '2025', 'lokasi' => 'Cimahi, Jawa Barat'],
        ],
    ];
}

test('syncKegiatanHistory imports all years with derived status, afiliasi and lokasi', function () {
    $dosen = dosenDtps('Dosen A', '0000000001');

    $hasil = app(PdaSyncService::class)->syncKegiatanHistory($dosen, detailPda());

    expect($hasil['penelitian'])->toBe(3)
        ->and($hasil['pengabdian'])->toBe(1)
        ->and($hasil['dilewati'])->toBe(2);

    $lama = Kegiatan::where('judul_kegiatan', 'Penelitian Lama')->first();
    expect($lama->status_kegiatan)->toBe('Selesai')
        ->and($lama->tahun_pelaksanaan)->toBe(2020)
        ->and($lama->afiliasi)->toBe('Politeknik Negeri Semarang');

    expect(Kegiatan::where('judul_kegiatan', 'Smart Flexi Inverter')->value('status_kegiatan'))->toBe('Berjalan')
        ->and(Kegiatan::where('judul_kegiatan', 'Penelitian Mendatang')->value('status_kegiatan'))->toBe('Pengajuan');

    $pkm = Kegiatan::where('judul_kegiatan', 'Asesmen Lapangan Program Studi')->first();
    expect($pkm->lokasi_kegiatan)->toBe('Cimahi, Jawa Barat')
        ->and($pkm->tahun_pelaksanaan)->toBe(2025);

    expect(AnggotaKegiatan::where('id_dosen', $dosen->id_dosen)->where('peran', 'Anggota Dosen')->count())->toBe(4);
});

test('syncKegiatanHistory deduplicates across lecturers and only adds members', function () {
    $tahunIni = (int) now()->format('Y');
    $a = dosenDtps('Dosen A', '0000000001');
    $b = dosenDtps('Dosen B', '0000000002');
    $service = app(PdaSyncService::class);

    $service->syncKegiatanHistory($a, detailPda());
    $jumlahKegiatan = Kegiatan::count();

    $hasil = $service->syncKegiatanHistory($b, [
        'penelitian' => [['judul' => ' smart flexi inverter ', 'tahun_pelaksanaan' => (string) $tahunIni]],
    ]);

    expect(Kegiatan::count())->toBe($jumlahKegiatan)
        ->and($hasil['penelitian'])->toBe(0)
        ->and($hasil['anggota_ditambahkan'])->toBe(1);

    $kegiatan = Kegiatan::where('judul_kegiatan', 'Smart Flexi Inverter')->first();
    expect(AnggotaKegiatan::where('id_kegiatan', $kegiatan->id_kegiatan)->count())->toBe(2);

    // Menjalankan ulang tidak menggandakan apa pun.
    $service->syncKegiatanHistory($b, ['penelitian' => [['judul' => 'Smart Flexi Inverter', 'tahun_pelaksanaan' => (string) $tahunIni]]]);
    expect(AnggotaKegiatan::where('id_kegiatan', $kegiatan->id_kegiatan)->count())->toBe(2);
});

test('pda:sync-kegiatan only processes DTPS lecturers and dry-run saves nothing', function () {
    $dtps = dosenDtps('Dosen Uji DTPS', '0000000001');
    Dosen::create([
        'id_jabatan' => 1, 'id_pendidikan' => 1, 'nama_dosen' => 'Pengajar Luar Uji', 'nidn' => '0000000099',
        'email' => 'luar@polines.ac.id', 'status_dosen' => 'Tidak Tetap',
    ]);

    $dipanggil = [];
    $mock = Mockery::mock(PdaSyncService::class)->makePartial();
    $mock->shouldReceive('resolvePdaSlug')->andReturnUsing(function (Dosen $d) use (&$dipanggil) {
        $dipanggil[] = $d->nama_dosen;

        return 'slug-'.$d->id_dosen;
    });
    $mock->shouldReceive('fetchLecturerFromPda')->andReturn(detailPda());
    app()->instance(PdaSyncService::class, $mock);

    $awal = Kegiatan::count();

    $this->artisan('pda:sync-kegiatan', ['--dry-run' => true])->assertExitCode(0);
    expect(Kegiatan::count())->toBe($awal)
        ->and($dipanggil)->toContain('Dosen Uji DTPS')
        ->and($dipanggil)->not->toContain('Pengajar Luar Uji');

    $this->artisan('pda:sync-kegiatan')->assertExitCode(0);
    // Data PDA sama untuk semua dosen DTPS: 4 kegiatan unik (3 penelitian + 1 PkM), tanpa duplikat.
    expect(Kegiatan::count())->toBe($awal + 4)
        ->and(AnggotaKegiatan::where('id_dosen', $dtps->id_dosen)->count())->toBe(4);
});
