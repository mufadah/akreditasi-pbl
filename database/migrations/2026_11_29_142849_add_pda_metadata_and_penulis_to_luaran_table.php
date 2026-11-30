<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // MySQL membatasi ukuran baris InnoDB 65535 byte. Empat kolom URL
        // VARCHAR(2048) menyisakan ruang yang sangat kecil, sehingga penambahan
        // kolom berikutnya gagal. TEXT disimpan di luar baris, jadi aman.
        Schema::table('luaran', function (Blueprint $table) {
            foreach (['tautan_buku', 'tautan_jurnal', 'tautan_seminar', 'tautan_hki'] as $column) {
                if (Schema::hasColumn('luaran', $column)) {
                    $table->text($column)->nullable()->change();
                }
            }
        });

        Schema::table('luaran', function (Blueprint $table) {
            if (! Schema::hasColumn('luaran', 'pda_id')) {
                $table->string('pda_id', 64)->nullable()->index()->after('id_jenis_luaran');
            }
            if (!Schema::hasColumn('luaran', 'judul_publikasi')) {
                $table->text('judul_publikasi')->nullable()->after('pda_id');
            }
            if (!Schema::hasColumn('luaran', 'dosen_daftar')) {
                $table->text('dosen_daftar')->nullable()->after('judul_publikasi');
            }
            if (!Schema::hasColumn('luaran', 'e_issn')) {
                $table->text('e_issn')->nullable()->after('issn');
            }
            if (!Schema::hasColumn('luaran', 'edisi')) {
                $table->text('edisi')->nullable()->after('nomor_edisi');
            }
            if (!Schema::hasColumn('luaran', 'kuartil')) {
                $table->string('kuartil', 20)->nullable()->after('indeksasi');
            }
            if (!Schema::hasColumn('luaran', 'penerbit')) {
                $table->text('penerbit')->nullable()->after('kuartil');
            }
            if (!Schema::hasColumn('luaran', 'keterangan')) {
                $table->longText('keterangan')->nullable()->after('penerbit');
            }
            if (!Schema::hasColumn('luaran', 'pda_kategori')) {
                $table->text('pda_kategori')->nullable()->after('keterangan');
            }
            if (!Schema::hasColumn('luaran', 'pda_metadata')) {
                $table->json('pda_metadata')->nullable()->after('pda_kategori');
            }
        });

        if (!Schema::hasTable('luaran_penulis')) {
            Schema::create('luaran_penulis', function (Blueprint $table) {
                $table->increments('id_luaran_penulis');
                $table->unsignedInteger('id_luaran');
                $table->unsignedInteger('id_dosen')->nullable();
                $table->string('id_penulis_pda', 64)->nullable();
                $table->string('id_sdm', 64)->nullable();
                $table->string('nama', 255);
                $table->unsignedInteger('urutan')->default(1);
                $table->string('afiliasi', 255)->nullable();
                $table->string('peran', 100)->nullable();
                $table->string('jenis', 100)->nullable();
                $table->boolean('corresponding_author')->default(false);
                $table->boolean('is_local_dosen')->default(false);
                $table->string('slug', 255)->nullable();
                $table->timestamps();

                $table->index(['id_luaran', 'urutan']);
                $table->foreign('id_luaran')->references('id_luaran')->on('luaran')->cascadeOnDelete();
                $table->foreign('id_dosen')->references('id_dosen')->on('dosen')->nullOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('luaran_penulis');

        Schema::table('luaran', function (Blueprint $table) {
            $table->dropIndex(['pda_id']);
            $table->dropColumn([
                'pda_id',
                'judul_publikasi',
                'dosen_daftar',
                'e_issn',
                'edisi',
                'kuartil',
                'penerbit',
                'keterangan',
                'pda_kategori',
                'pda_metadata',
            ]);
        });
    }
};
