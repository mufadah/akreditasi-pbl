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
        Schema::table('dosen', function (Blueprint $table) {
            // Menyimpan id user SSO (klaim "sub" JWT) agar login Dosen tidak
            // perlu menebak lewat id_dosen. Sengaja tanpa foreign key karena
            // id user berasal dari SSO K1, bukan tabel users lokal.
            $table->unsignedBigInteger('user_id')->nullable()->after('id_dosen')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dosen', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
            $table->dropColumn('user_id');
        });
    }
};
