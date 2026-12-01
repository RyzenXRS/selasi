<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pesanan', function (Blueprint $table) {
            $table->date('tanggal_pengambilan')->nullable()->after('status_pesanan');
            $table->string('jam_pengambilan', 10)->nullable()->after('tanggal_pengambilan');
        });
    }

    public function down(): void
    {
        Schema::table('pesanan', function (Blueprint $table) {
            $table->dropColumn(['tanggal_pengambilan', 'jam_pengambilan']);
        });
    }
};
