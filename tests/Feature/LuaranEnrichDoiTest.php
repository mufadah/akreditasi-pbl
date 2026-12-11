<?php

use App\Models\Dosen;
use App\Models\JenisLuaran;
use App\Models\Luaran;
use App\Services\DoiLookupService;
use Database\Seeders\DatabaseSeeder;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();

    $this->seed(DatabaseSeeder::class);

    $this->dosen = Dosen::create([
        'id_jabatan' => 1,
        'id_pendidikan' => 1,
        'nama_dosen' => 'Dosen DOI Test',
        'nidn' => '0099001122',
        'nuptk' => '199001012020011001',
        'email' => 'doi-test@polines.ac.id',
        'status_dosen' => 'DTPS',
    ]);
});

test('enrich doi fills the doi of a journal luaran from crossref', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Evaluasi Kinerja Jaringan Serat Optik Pada Sistem Monitoring',
        'tahun_terbit' => 2024,
    ]);

    Http::fake([
        'api.crossref.org/*' => Http::response([
            'message' => [
                'items' => [[
                    'DOI' => '10.1234/jurnal.2024',
                    'title' => ['Evaluasi Kinerja Jaringan Serat Optik pada Sistem Monitoring'],
                    'issued' => ['date-parts' => [[2024]]],
                ]],
            ],
        ]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response(['responseCode' => 1]),
    ]);

    $this->artisan('luaran:enrich-doi')
        ->expectsOutputToContain('DOI ditemukan: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBe('10.1234/jurnal.2024');
});

test('enrich doi fills the doi from the stored tautan link', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Evaluasi Kinerja Jaringan Serat Optik Pada Sistem Monitoring',
        'tahun_terbit' => 2024,
        'tautan_jurnal' => 'https://doi.org/10.1234/jurnal.dari.tautan',
    ]);

    Http::fake([
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response(['responseCode' => 1]),
    ]);

    $this->artisan('luaran:enrich-doi')
        ->expectsOutputToContain('DOI ditemukan: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBe('10.1234/jurnal.dari.tautan');
});

test('enrich doi reads doi from linked journal page metadata', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Evaluasi Kinerja Jaringan Serat Optik Pada Sistem Monitoring',
        'tahun_terbit' => 2024,
        'tautan_jurnal' => 'https://journal.example/articles/42',
    ]);

    Http::fake([
        'https://journal.example/*' => Http::response(
            '<html><head><meta name="citation_doi" content="10.1234/jurnal.dari.halaman"></head></html>',
        ),
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response(['responseCode' => 1]),
    ]);

    $this->artisan('luaran:enrich-doi')
        ->expectsOutputToContain('DOI ditemukan: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBe('10.1234/jurnal.dari.halaman');
});

test('enrich doi skips books because books use isbn', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Buku%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'judul_buku' => 'Arsitektur Keamanan Siber Industri 4.0',
        'tahun_terbit' => 2025,
        'tautan_buku' => 'https://publisher.example/books/42',
    ]);

    Http::fake([
        'https://publisher.example/*' => Http::response(
            '<html><body><a href="https://doi.org/10.1234/buku.dari.halaman">DOI</a></body></html>',
        ),
    ]);

    $this->artisan('luaran:enrich-doi --after-id='.($luaran->id_luaran - 1))
        ->expectsOutputToContain('Bukan target DOI: Buku 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBeNull();

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'publisher.example'));
});

test('enrich doi skips hki and product luaran', function () {
    $hki = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%HKI%')->firstOrFail();
    $produk = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Produk%')->firstOrFail();
    $lastId = (int) Luaran::query()->max('id_luaran');

    Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $hki->id_jenis_luaran,
        'judul_hak_cipta' => 'Aplikasi Monitoring Kualitas Air',
        'tahun_terbit' => 2025,
    ]);
    Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $produk->id_jenis_luaran,
        'nama_produk' => 'Prototipe Alat Pengering Gabah',
        'tahun_terbit' => 2025,
    ]);

    $this->artisan('luaran:enrich-doi --after-id='.$lastId)
        ->expectsOutputToContain('Bukan target DOI: Buku 0, HKI 1, Produk 1')
        ->assertSuccessful();
});

test('enrich doi reads prosiding doi from linked page', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Prosiding%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_prosiding' => 'Analisis Keamanan Aplikasi Mobile Menggunakan Metode OWASP',
        'tahun_terbit' => 2023,
        'tautan_seminar' => 'https://proceedings.example/papers/42',
    ]);

    Http::fake([
        'https://proceedings.example/*' => Http::response(
            '<html><head><meta name="DC.Identifier" content="doi:10.1234/prosiding.dari.halaman"></head></html>',
        ),
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response(['responseCode' => 1]),
    ]);

    $this->artisan('luaran:enrich-doi')
        ->expectsOutputToContain('DOI ditemukan: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi_prosiding)->toBe('10.1234/prosiding.dari.halaman');
});

test('enrich doi rejects candidates with a different title or year', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Sistem Informasi Manajemen Arsip Berbasis Web Di Perguruan Tinggi',
        'tahun_terbit' => 2024,
    ]);

    Http::fake([
        'api.crossref.org/*' => Http::response([
            'message' => [
                'items' => [[
                    'DOI' => '10.1234/tahun.salah',
                    'title' => ['Sistem Informasi Manajemen Arsip Berbasis Web Di Perguruan Tinggi'],
                    'issued' => ['date-parts' => [[2019]]],
                ]],
            ],
        ]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response(['responseCode' => 1]),
    ]);

    $this->artisan('luaran:enrich-doi')->assertSuccessful();

    expect($luaran->fresh()->doi)->toBeNull();
});

test('enrich doi stores proceedings doi in doi_prosiding and honors dry run', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Prosiding%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_prosiding' => 'Analisis Keamanan Aplikasi Mobile Menggunakan Metode OWASP',
        'tahun_terbit' => 2023,
    ]);

    Http::fake([
        'api.crossref.org/*' => Http::response([
            'message' => [
                'items' => [[
                    'DOI' => 'https://doi.org/10.1234/prosiding.2023',
                    'title' => ['Analisis Keamanan Aplikasi Mobile Menggunakan Metode OWASP'],
                    'issued' => ['date-parts' => [[2023]]],
                ]],
            ],
        ]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response(['responseCode' => 1]),
    ]);

    $this->artisan('luaran:enrich-doi --dry-run')
        ->expectsOutputToContain('DOI ditemukan: 1')
        ->expectsOutputToContain('dry-run')
        ->assertSuccessful();

    expect($luaran->fresh()->doi_prosiding)->toBeNull();

    $this->artisan('luaran:enrich-doi --force')
        ->expectsOutputToContain('DOI ditemukan: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi_prosiding)->toBe('10.1234/prosiding.2023');
});

test('enrich doi rejects a doi that is not registered at doi.org', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Metode Pengukuran Kualitas Layanan Sistem Informasi Akademik',
        'tahun_terbit' => 2025,
    ]);

    Http::fake([
        'api.crossref.org/*' => Http::response([
            'message' => [
                'items' => [[
                    'DOI' => '10.9999/belum.terdaftar',
                    'title' => ['Metode Pengukuran Kualitas Layanan Sistem Informasi Akademik'],
                    'issued' => ['date-parts' => [[2025]]],
                ]],
            ],
        ]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response([], 404),
    ]);

    $this->artisan('luaran:enrich-doi')
        ->expectsOutputToContain('DOI tidak terdaftar: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBeNull();
});

test('enrich doi verify only clears stored doi that no longer resolve', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Pemodelan Sistem Antrian Pada Layanan Publik Digital',
        'tahun_terbit' => 2023,
        'doi' => '10.9999/tidak.ada',
    ]);

    Http::fake([
        'doi.org/api/handles/*' => Http::response(['responseCode' => 100], 404),
    ]);

    $this->artisan('luaran:enrich-doi --verify-only')
        ->expectsOutputToContain('DOI tidak terdaftar')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBeNull();
});

test('enrich doi reads doi from a linked pdf', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Evaluasi Kinerja Jaringan Serat Optik Pada Sistem Monitoring',
        'tahun_terbit' => 2024,
        'tautan_jurnal' => 'https://journal.example/files/42',
    ]);

    $pdf = doiTestPdf(
        '<p>Evaluasi Kinerja Jaringan Serat Optik Pada Sistem Monitoring</p>'
        .'<p>DOI: 10.1234/jurnal.dari.pdf</p>'
    );

    Http::fake([
        'https://journal.example/*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response(['responseCode' => 1]),
    ]);

    $this->artisan('luaran:enrich-doi')
        ->expectsOutputToContain('DOI ditemukan: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBe('10.1234/jurnal.dari.pdf');
});

test('enrich doi ignores reference dois inside a linked pdf', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Analisis Kinerja Jaringan Tanpa Doi Pada Halaman Pertama',
        'tahun_terbit' => 2024,
        'tautan_jurnal' => 'https://journal.example/files/43.pdf',
    ]);

    $pdf = doiTestPdf(
        '<p>Artikel ini tidak mencantumkan doi pada halaman pertama.</p>'
        .'<div style="page-break-before: always;"></div>'
        .'<p>Daftar Pustaka</p>'
        .'<p>10.1111/referensi.satu</p>'
        .'<p>10.2222/referensi.dua</p>'
    );

    Http::fake([
        'https://journal.example/*' => Http::response($pdf, 200, ['Content-Type' => 'application/octet-stream']),
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response(['responseCode' => 1]),
    ]);

    $this->artisan('luaran:enrich-doi --after-id='.($luaran->id_luaran - 1))
        ->expectsOutputToContain('DOI tidak ditemukan: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBeNull();
});

test('enrich doi ignores a single reference doi on a later page', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Artikel Tanpa Doi Dengan Satu Referensi Berdoi',
        'tahun_terbit' => 2024,
        'tautan_jurnal' => 'https://journal.example/files/44.pdf',
    ]);

    $pdf = doiTestPdf(
        '<p>Halaman pertama tanpa doi sama sekali.</p>'
        .'<div style="page-break-before: always;"></div>'
        .'<p>Daftar Pustaka</p>'
        .'<p>10.1111/referensi.tunggal</p>'
    );

    Http::fake([
        'https://journal.example/*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response(['responseCode' => 1]),
    ]);

    $this->artisan('luaran:enrich-doi --after-id='.($luaran->id_luaran - 1))
        ->expectsOutputToContain('DOI tidak ditemukan: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBeNull();
});

test('doi lookup follows a pdf link on a galley page', function () {
    $service = app(DoiLookupService::class);
    $pdf = doiTestPdf(
        '<p>A Systematic Review of Artificial Intelligence</p>'
        .'<p>https://doi.org/10.1234/kinetik.contoh</p>'
    );

    Http::fake([
        'https://journal.example/index.php/kinetik/article/view/*' => Http::response(
            '<html><body><a href="https://journal.example/index.php/kinetik/article/download/1772/124/125">Download PDF</a></body></html>',
        ),
        'https://journal.example/index.php/kinetik/article/download/*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
    ]);

    expect($service->findDoiInUrl('https://journal.example/index.php/kinetik/article/view/1772/124'))
        ->toBe('10.1234/kinetik.contoh');
});

test('doi lookup follows a relative citation pdf url meta', function () {
    $service = app(DoiLookupService::class);
    $pdf = doiTestPdf('<p>DOI: 10.1234/meta.pdf</p>');

    Http::fake([
        'https://journal.example/article/1' => Http::response(
            '<html><head><meta name="citation_pdf_url" content="/files/1.pdf"></head></html>',
        ),
        'https://journal.example/files/1.pdf' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
    ]);

    expect($service->findDoiInUrl('https://journal.example/article/1'))
        ->toBe('10.1234/meta.pdf');
});

test('doi lookup ignores reference dois in a pdf linked from a galley page', function () {
    $service = app(DoiLookupService::class);
    $pdf = doiTestPdf(
        '<p>Halaman pertama tanpa doi.</p>'
        .'<div style="page-break-before: always;"></div>'
        .'<p>Daftar Pustaka</p>'
        .'<p>10.1111/referensi.satu</p>'
    );

    Http::fake([
        'https://journal.example/index.php/kinetik/article/view/*' => Http::response(
            '<html><body><a href="https://journal.example/index.php/kinetik/article/download/1772/124/125">Download PDF</a></body></html>',
        ),
        'https://journal.example/index.php/kinetik/article/download/*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
    ]);

    expect($service->findDoiInUrl('https://journal.example/index.php/kinetik/article/view/1772/124'))
        ->toBeNull();
});

test('doi lookup trims url query parameters from a doi embedded in a link', function () {
    $service = app(DoiLookupService::class);

    expect($service->findDoiInUrl('https://example.com/file?id=10.1234/artikel.satu&type=printable'))
        ->toBe('10.1234/artikel.satu');
});

test('trust source saves an unregistered doi printed in page metadata', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Evaluasi Kinerja Jaringan Serat Optik Pada Sistem Monitoring',
        'tahun_terbit' => 2024,
        'tautan_jurnal' => 'https://journal.example/articles/42',
    ]);

    Http::fake([
        'https://journal.example/*' => Http::response(
            '<html><head><meta name="citation_doi" content="10.9999/baru.belum.terdaftar"></head></html>',
        ),
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response([], 404),
    ]);

    $this->artisan('luaran:enrich-doi --trust-source')
        ->expectsOutputToContain('DOI belum terdaftar (disimpan dari sumber): 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBe('10.9999/baru.belum.terdaftar');
});

test('trust source ignores an unregistered doi taken from a generic html link', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Evaluasi Kinerja Jaringan Serat Optik Pada Sistem Monitoring',
        'tahun_terbit' => 2024,
        'tautan_jurnal' => 'https://journal.example/articles/43',
    ]);

    Http::fake([
        'https://journal.example/*' => Http::response(
            '<html><body><a href="https://doi.org/10.9999/referensi.belum.terdaftar">Referensi</a></body></html>',
        ),
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response([], 404),
    ]);

    $this->artisan('luaran:enrich-doi --trust-source')
        ->expectsOutputToContain('DOI tidak terdaftar: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBeNull();
});

test('trust source ignores an unregistered doi found by title lookup', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Metode Pengukuran Kualitas Layanan Sistem Informasi Akademik',
        'tahun_terbit' => 2025,
    ]);

    Http::fake([
        'api.crossref.org/*' => Http::response([
            'message' => [
                'items' => [[
                    'DOI' => '10.9999/belum.terdaftar',
                    'title' => ['Metode Pengukuran Kualitas Layanan Sistem Informasi Akademik'],
                    'issued' => ['date-parts' => [[2025]]],
                ]],
            ],
        ]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response([], 404),
    ]);

    $this->artisan('luaran:enrich-doi --trust-source')
        ->expectsOutputToContain('DOI tidak terdaftar: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBeNull();
});

test('trust source saves an unregistered doi printed on a pdf first page', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Evaluasi Kinerja Jaringan Serat Optik Pada Sistem Monitoring',
        'tahun_terbit' => 2024,
        'tautan_jurnal' => 'https://journal.example/files/45.pdf',
    ]);

    $pdf = doiTestPdf(
        '<p>Evaluasi Kinerja Jaringan Serat Optik Pada Sistem Monitoring</p>'
        .'<p>DOI: 10.9999/pdf.belum.terdaftar</p>'
    );

    Http::fake([
        'https://journal.example/*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response([], 404),
    ]);

    $this->artisan('luaran:enrich-doi --trust-source')
        ->expectsOutputToContain('DOI belum terdaftar (disimpan dari sumber): 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBe('10.9999/pdf.belum.terdaftar');
});

test('wayback fallback saves a doi when the journal page blocks access', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Pendeteksian dan Pengenalan Wajah Pada Foto Secara Real Time',
        'tahun_terbit' => 2020,
        'tautan_jurnal' => 'https://journal.example/articles/1847',
    ]);

    Http::fake([
        'https://web.archive.org/*' => Http::response(
            '<html><head><meta name="citation_doi" content="10.32497/jtet.v9i1.1847"></head></html>',
        ),
        'https://journal.example/*' => Http::response('Forbidden', 403),
        'archive.org/wayback/available*' => Http::response([
            'archived_snapshots' => [
                'closest' => [
                    'available' => true,
                    'url' => 'https://web.archive.org/web/20241115194134/https://journal.example/articles/1847',
                ],
            ],
        ]),
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response([], 404),
    ]);

    $this->artisan('luaran:enrich-doi --trust-source --after-id='.($luaran->id_luaran - 1))
        ->expectsOutputToContain('DOI belum terdaftar (disimpan dari sumber): 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBe('10.32497/jtet.v9i1.1847');
});

test('wayback fallback ignores a doi taken from a generic link in the snapshot', function () {
    $jenis = JenisLuaran::query()->where('nama_jenis_luaran', 'like', '%Jurnal%')->firstOrFail();
    $luaran = Luaran::create([
        'id_dosen' => $this->dosen->id_dosen,
        'id_jenis_luaran' => $jenis->id_jenis_luaran,
        'nama_jurnal' => 'Pendeteksian dan Pengenalan Wajah Pada Foto Secara Real Time',
        'tahun_terbit' => 2020,
        'tautan_jurnal' => 'https://journal.example/articles/1848',
    ]);

    Http::fake([
        'https://web.archive.org/*' => Http::response(
            '<html><body><a href="https://doi.org/10.9999/referensi.belum.terdaftar">Referensi</a></body></html>',
        ),
        'https://journal.example/*' => Http::response('Forbidden', 403),
        'archive.org/wayback/available*' => Http::response([
            'archived_snapshots' => [
                'closest' => [
                    'available' => true,
                    'url' => 'https://web.archive.org/web/20241115194134/https://journal.example/articles/1848',
                ],
            ],
        ]),
        'api.crossref.org/*' => Http::response(['message' => ['items' => []]]),
        'api.openalex.org/*' => Http::response(['results' => []]),
        'doi.org/api/handles/*' => Http::response([], 404),
    ]);

    $this->artisan('luaran:enrich-doi --trust-source --after-id='.($luaran->id_luaran - 1))
        ->expectsOutputToContain('DOI tidak ditemukan: 1')
        ->assertSuccessful();

    expect($luaran->fresh()->doi)->toBeNull();
});

function doiTestPdf(string $body): string
{
    $dompdf = new Dompdf;
    $dompdf->loadHtml('<html><body style="font-family: sans-serif; font-size: 12px;">'.$body.'</body></html>');
    $dompdf->render();

    return $dompdf->output();
}
