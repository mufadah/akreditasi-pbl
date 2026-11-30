<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pendanaan_kegiatan', function (Blueprint $table) {
            if (! Schema::hasColumn('pendanaan_kegiatan', 'tingkat_dana')) {
                $table->string('tingkat_dana', 50)->nullable()->after('sumber_dana');
            }

            if (! Schema::hasColumn('pendanaan_kegiatan', 'jenis_kegiatan')) {
                $table->string('jenis_kegiatan', 100)->nullable()->after('tingkat_dana');
            }

            if (! Schema::hasColumn('pendanaan_kegiatan', 'bukti_dokumen')) {
                $table->string('bukti_dokumen', 2048)->nullable()->after('keterangan');
            }
        });

        Schema::table('kerja_sama', function (Blueprint $table) {
            if (! Schema::hasColumn('kerja_sama', 'kategori_kerja_sama')) {
                $table->string('kategori_kerja_sama', 50)->nullable()->after('bentuk_kegiatan');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pendanaan_kegiatan', function (Blueprint $table) {
            foreach (['tingkat_dana', 'jenis_kegiatan', 'bukti_dokumen'] as $column) {
                if (Schema::hasColumn('pendanaan_kegiatan', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('kerja_sama', function (Blueprint $table) {
            if (Schema::hasColumn('kerja_sama', 'kategori_kerja_sama')) {
                $table->dropColumn('kategori_kerja_sama');
            }
        });
    }
};
