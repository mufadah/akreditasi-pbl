<?php

namespace App\Services;

use App\Models\Dosen;

class DosenAccountSyncService
{
    public function __construct(
        protected K1ApiService $k1ApiService,
    ) {}

    /**
     * Cocokkan data dosen dengan akun SSO K1 berdasarkan email.
     * Akun yang belum ada bisa dibuat lewat API create user K1.
     *
     * @return array{success: bool, message: string, linked: int, created: int, skipped: int, failed: int, errors: array<int, string>}
     */
    public function sync(bool $create = false, ?string $defaultPassword = null): array
    {
        $result = [
            'success' => false,
            'message' => '',
            'linked' => 0,
            'created' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        $token = $this->k1ApiService->adminToken();
        if (! $token) {
            $result['message'] = 'Kredensial admin K1 belum dikonfigurasi (K1_ADMIN_TOKEN atau K1_ADMIN_EMAIL + K1_ADMIN_PASSWORD).';

            return $result;
        }

        $users = $this->k1ApiService->getUsers($token);
        if ($users === null) {
            $result['message'] = 'Daftar user K1 tidak dapat diambil.';

            return $result;
        }

        $usersByEmail = [];
        foreach ($users as $user) {
            if (is_array($user) && ! empty($user['email'])) {
                $usersByEmail[strtolower(trim((string) $user['email']))] = $user;
            }
        }

        $password = trim((string) ($defaultPassword ?? config('services.k1.dosen_default_password', '')));

        Dosen::query()
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('id_dosen')
            ->chunk(100, function ($dosens) use (&$result, &$usersByEmail, $create, $password, $token): void {
                foreach ($dosens as $dosen) {
                    $email = strtolower(trim((string) $dosen->email));

                    if ($email === '') {
                        $result['skipped']++;

                        continue;
                    }

                    $user = $usersByEmail[$email] ?? null;

                    if (! $user && $create) {
                        if ($password === '') {
                            $result['skipped']++;
                            $result['errors'][] = "Password awal kosong, akun {$email} tidak dibuat.";

                            continue;
                        }

                        $user = $this->k1ApiService->createUser([
                            'nama' => $dosen->nama_dosen,
                            'email' => $dosen->email,
                            'password' => $password,
                            'role' => 'DOSEN',
                        ], $token);

                        if (! $user) {
                            $result['failed']++;
                            $result['errors'][] = "Gagal membuat akun K1 untuk {$email}.";

                            continue;
                        }

                        $usersByEmail[$email] = $user;
                        $result['created']++;
                    }

                    $userId = is_array($user) ? ($user['id'] ?? null) : null;

                    if (is_numeric($userId) && (int) $userId > 0) {
                        if ((int) $dosen->user_id !== (int) $userId) {
                            $dosen->user_id = (int) $userId;
                            $dosen->save();
                        }
                        $result['linked']++;
                    } else {
                        $result['skipped']++;
                    }
                }
            });

        $result['success'] = true;
        $result['message'] = "Akun dosen: {$result['created']} dibuat, {$result['linked']} terhubung, {$result['skipped']} dilewati, {$result['failed']} gagal.";

        return $result;
    }
}
