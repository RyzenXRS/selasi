<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('produk', function (Blueprint $table) {
            // Jadwal pengambilan per produk: array [{ tanggal: "YYYY-MM-DD", jam: ["HH:MM", ...] }, ...]
            $table->json('jadwal')->nullable()->after('status_produk');
        });
    }

    public function down(): void
    {
        Schema::table('produk', function (Blueprint $table) {
            $table->dropColumn('jadwal');
        });
    }
};
