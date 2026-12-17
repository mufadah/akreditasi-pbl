<?php

use App\Models\Dosen;
use Database\Seeders\DatabaseSeeder;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

/**
 * @param  array<string, mixed>  $claims
 */
function dosenToken(array $claims): string
{
    return JWT::encode($claims + ['exp' => time() + 3600], config('jwt.secret'), 'HS256');
}

test('dosen dikenali dari user_id meskipun email token berbeda', function () {
    $dosen = Dosen::first();
    $other = Dosen::where('id_dosen', '!=', $dosen->id_dosen)->first();

    $dosen->update(['user_id' => 777]);

    $token = dosenToken([
        'sub' => 777,
        'email' => 'email.lain@polines.ac.id',
        'role' => 'dosen',
    ]);

    $this->withToken($token)->getJson("/api/luaran?id_dosen={$dosen->id_dosen}")->assertOk();
    $this->withToken($token)->getJson("/api/luaran?id_dosen={$other->id_dosen}")->assertForbidden();
});

test('login dosen mengisi user_id dari email yang cocok', function () {
    $dosen = Dosen::first();
    $dosen->update(['user_id' => null]);

    $token = dosenToken([
        'sub' => 888,
        'email' => $dosen->email,
        'role' => 'dosen',
    ]);

    $this->withToken($token)->getJson("/api/luaran?id_dosen={$dosen->id_dosen}")->assertOk();

    expect($dosen->fresh()->user_id)->toBe(888);
});

test('user_id yang sudah terisi tidak ditimpa token lain', function () {
    $dosen = Dosen::first();
    $dosen->update(['user_id' => 999]);

    $token = dosenToken([
        'sub' => 888,
        'email' => $dosen->email,
        'role' => 'dosen',
    ]);

    $this->withToken($token)->getJson("/api/luaran?id_dosen={$dosen->id_dosen}")->assertOk();

    expect($dosen->fresh()->user_id)->toBe(999);
});
