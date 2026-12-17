<?php

namespace App\Console\Commands;

use App\Services\DosenAccountSyncService;
use Illuminate\Console\Command;

class SyncDosenAccountsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'pda:sync-akun-dosen
                            {--create : Buat akun K1 jika email dosen belum terdaftar}
                            {--password= : Password awal untuk akun yang baru dibuat}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sinkronkan akun SSO K1 dengan data dosen (isi user_id, opsi buat akun)';

    /**
     * Execute the console command.
     */
    public function handle(DosenAccountSyncService $service): int
    {
        $result = $service->sync(
            (bool) $this->option('create'),
            $this->option('password') ?: null
        );

        foreach ($result['errors'] as $error) {
            $this->warn('  - '.$error);
        }

        if (! $result['success']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        $this->info($result['message']);

        return self::SUCCESS;
    }
}
