<?php

use App\Models\Dosen;
use App\Services\DosenAccountSyncService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    config([
        'services.k1.base_url' => 'https://akademik.test/api',
        'services.k1.admin_email' => 'admin@polines.ac.id',
        'services.k1.admin_password' => 'rahasia',
        'services.k1.admin_token' => '',
        'services.k1.dosen_default_password' => 'password-awal',
    ]);
});

test('akun K1 yang sudah ada dihubungkan ke user_id dosen', function () {
    $dosen = Dosen::first();
    $dosen->update(['email' => 'dosen.terdaftar@polines.ac.id', 'user_id' => null]);

    $users = Dosen::all()
        ->values()
        ->map(fn (Dosen $item, int $index): array => [
            'id' => $item->id_dosen === $dosen->id_dosen ? 55 : 100 + $index,
            'name' => $item->nama_dosen,
            'email' => $item->email,
            'role' => 'DOSEN',
        ])
        ->all();

    Http::fake(function (Request $request) use ($users) {
        $url = $request->url();

        if (str_contains($url, '/auth/login')) {
            return Http::response(['success' => true, 'data' => ['authorization' => ['access_token' => 'admin-token']]]);
        }

        if ($request->method() === 'GET' && str_contains($url, '/users')) {
            return Http::response(['success' => true, 'data' => $users]);
        }

        return Http::response(['success' => false], 404);
    });

    $result = app(DosenAccountSyncService::class)->sync(create: true);

    expect($result['success'])->toBeTrue()
        ->and($result['created'])->toBe(0)
        ->and($dosen->fresh()->user_id)->toBe(55);

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/users'));
});

test('akun K1 dibuat lewat api users saat email dosen belum terdaftar', function () {
    $dosen = Dosen::first();
    $dosen->update(['email' => 'dosen.baru@polines.ac.id', 'user_id' => null]);

    // Dosen lain sudah punya akun; hanya dosen target yang belum.
    $existingUsers = Dosen::where('id_dosen', '!=', $dosen->id_dosen)
        ->get()
        ->values()
        ->map(fn (Dosen $item, int $index): array => ['id' => 100 + $index, 'email' => $item->email, 'role' => 'DOSEN'])
        ->all();

    Http::fake(function (Request $request) use ($existingUsers) {
        $url = $request->url();

        if (str_contains($url, '/auth/login')) {
            return Http::response(['success' => true, 'data' => ['authorization' => ['access_token' => 'admin-token']]]);
        }

        if ($request->method() === 'GET' && str_contains($url, '/users')) {
            return Http::response(['success' => true, 'data' => $existingUsers]);
        }

        if ($request->method() === 'POST' && str_contains($url, '/users')) {
            return Http::response(['success' => true, 'data' => ['id' => 77, 'email' => $request['email']]], 201);
        }

        return Http::response(['success' => false], 404);
    });

    $result = app(DosenAccountSyncService::class)->sync(create: true);

    expect($result['success'])->toBeTrue()
        ->and($result['created'])->toBe(1)
        ->and($dosen->fresh()->user_id)->toBe(77);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->url(), '/users')
        && $request['email'] === 'dosen.baru@polines.ac.id'
        && $request['role'] === 'DOSEN'
        && $request['password'] === 'password-awal');
});

test('tanpa kredensial admin K1 tidak ada request yang dikirim', function () {
    config([
        'services.k1.admin_email' => '',
        'services.k1.admin_password' => '',
        'services.k1.admin_token' => '',
    ]);

    Http::fake();

    $result = app(DosenAccountSyncService::class)->sync(create: true);

    expect($result['success'])->toBeFalse();
    Http::assertNothingSent();
});
