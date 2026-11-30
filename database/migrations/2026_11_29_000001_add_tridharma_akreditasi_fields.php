<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menambahkan field yang dibutuhkan kontrak API Akreditasi tanpa Menghapus
     * field lama yang masih dipakai client/import existing.
     */
    public function up(): void
    {
        if (Schema::hasTable('dosen') && ! Schema::hasColumn('dosen', 'id_prodi')) {
            Schema::table('dosen', function (Blueprint $table) {
                $table->unsignedBigInteger('id_prodi')->nullable()->after('prodi');
            });
        }

        if (Schema::hasTable('pendanaan_kegiatan')) {
            Schema::table('pendanaan_kegiatan', function (Blueprint $table) {
                if (! Schema::hasColumn('pendanaan_kegiatan', 'tingkat_dana')) {
                    $table->string('tingkat_dana', 50)->nullable();
                }
                if (! Schema::hasColumn('pendanaan_kegiatan', 'jenis_kegiatan')) {
                    $table->string('jenis_kegiatan', 100)->nullable();
                }
                if (! Schema::hasColumn('pendanaan_kegiatan', 'tahun')) {
                    $table->integer('tahun')->nullable();
                }
                if (! Schema::hasColumn('pendanaan_kegiatan', 'bukti_dokumen')) {
                    $table->string('bukti_dokumen', 2048)->nullable();
                }
            });

            DB::table('pendanaan_kegiatan')
                ->whereNull('tahun')
                ->whereNotNull('tahun_pendanaan')
                ->update(['tahun' => DB::raw('tahun_pendanaan')]);

            DB::table('pendanaan_kegiatan')
                ->whereNull('jenis_kegiatan')
                ->whereNotNull('jenis_pendanaan')
                ->update(['jenis_kegiatan' => DB::raw('jenis_pendanaan')]);
        }

        if (Schema::hasTable('kerja_sama')) {
            Schema::table('kerja_sama', function (Blueprint $table) {
                if (! Schema::hasColumn('kerja_sama', 'kategori_kerjasama')) {
                    $table->string('kategori_kerjasama', 50)->nullable();
                }
                if (! Schema::hasColumn('kerja_sama', 'tahun')) {
                    $table->integer('tahun')->nullable();
                }
                if (! Schema::hasColumn('kerja_sama', 'id_prodi')) {
                    $table->unsignedBigInteger('id_prodi')->nullable();
                }
            });

            DB::table('kerja_sama')
                ->whereNull('tahun')
                ->whereNotNull('tanggal_mulai')
                ->orderBy('id_kerjasama')
                ->chunkById(200, function ($rows) {
                    foreach ($rows as $row) {
                        DB::table('kerja_sama')
                            ->where('id_kerjasama', $row->id_kerjasama)
                            ->update(['tahun' => (int) substr((string) $row->tanggal_mulai, 0, 4) ?: null]);
                    }
                }, 'id_kerja_sama');
        }

        if (Schema::hasTable('luaran')) {
            Schema::table('luaran', function (Blueprint $table) {
                if (! Schema::hasColumn('luaran', 'kategori_publikasi')) {
                    $table->string('kategori_publikasi', 80)->nullable();
                }
                if (! Schema::hasColumn('luaran', 'kategori_hki')) {
                    $table->string('kategori_hki', 80)->nullable();
                }
            });
        }

        if (Schema::hasTable('hki')) {
            Schema::table('hki', function (Blueprint $table) {
                if (! Schema::hasColumn('hki', 'kategori_hki')) {
                    $table->string('kategori_hki', 80)->nullable();
                }
                if (! Schema::hasColumn('hki', 'status_hki')) {
                    $table->string('status_hki', 50)->nullable();
                }
                if (! Schema::hasColumn('hki', 'tautan_evidence')) {
                    $table->string('tautan_evidence', 2048)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('hki')) {
            Schema::table('hki', function (Blueprint $table) {
                foreach (['tautan_evidence', 'status_hki', 'kategori_hki'] as $column) {
                    if (Schema::hasColumn('hki', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('luaran')) {
            Schema::table('luaran', function (Blueprint $table) {
                foreach (['kategori_hki', 'kategori_publikasi'] as $column) {
                    if (Schema::hasColumn('luaran', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('kerja_sama')) {
            Schema::table('kerja_sama', function (Blueprint $table) {
                foreach (['id_prodi', 'tahun', 'kategori_kerjasama'] as $column) {
                    if (Schema::hasColumn('kerja_sama', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('pendanaan_kegiatan')) {
            Schema::table('pendanaan_kegiatan', function (Blueprint $table) {
                foreach (['bukti_dokumen', 'tahun', 'jenis_kegiatan', 'tingkat_dana'] as $column) {
                    if (Schema::hasColumn('pendanaan_kegiatan', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('dosen') && Schema::hasColumn('dosen', 'id_prodi')) {
            Schema::table('dosen', function (Blueprint $table) {
                $table->dropColumn('id_prodi');
            });
        }
    }
};
