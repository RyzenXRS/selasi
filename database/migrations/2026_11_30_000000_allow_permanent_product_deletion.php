<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('detail_pesanan', function (Blueprint $table) {
            $table->string('nama_produk_snapshot', 100)->nullable();
            $table->string('foto_produk_snapshot', 255)->nullable();
            $table->unsignedBigInteger('id_pembudidaya_snapshot')->nullable();
        });

        Schema::table('ulasan', function (Blueprint $table) {
            $table->string('nama_produk_snapshot', 100)->nullable();
            $table->string('foto_produk_snapshot', 255)->nullable();
        });

        DB::table('detail_pesanan')->chunkById(100, function ($details) {
            $products = DB::table('produk')
                ->whereIn('id_produk', $details->pluck('id_produk')->unique())
                ->get()
                ->keyBy('id_produk');

            foreach ($details as $detail) {
                $product = $products->get($detail->id_produk);
                if (!$product) {
                    continue;
                }

                DB::table('detail_pesanan')
                    ->where('id_detail_pesanan', $detail->id_detail_pesanan)
                    ->update([
                        'nama_produk_snapshot' => $product->nama_produk,
                        'foto_produk_snapshot' => $product->foto_produk,
                        'id_pembudidaya_snapshot' => $product->id_pembudidaya,
                    ]);
            }
        }, 'id_detail_pesanan');

        DB::table('ulasan')->chunkById(100, function ($reviews) {
            $products = DB::table('produk')
                ->whereIn('id_produk', $reviews->pluck('id_produk')->unique())
                ->get()
                ->keyBy('id_produk');

            foreach ($reviews as $review) {
                $product = $products->get($review->id_produk);
                if (!$product) {
                    continue;
                }

                DB::table('ulasan')
                    ->where('id_ulasan', $review->id_ulasan)
                    ->update([
                        'nama_produk_snapshot' => $product->nama_produk,
                        'foto_produk_snapshot' => $product->foto_produk,
                    ]);
            }
        }, 'id_ulasan');

        Schema::table('detail_pesanan', function (Blueprint $table) {
            $table->dropForeign(['id_produk']);
            $table->unsignedBigInteger('id_produk')->nullable()->change();
            $table->foreign('id_produk')
                ->references('id_produk')->on('produk')
                ->nullOnDelete()
                ->deferrable()->initiallyImmediate();
        });

        Schema::table('ulasan', function (Blueprint $table) {
            $table->dropForeign(['id_produk']);
            $table->unsignedBigInteger('id_produk')->nullable()->change();
            $table->foreign('id_produk')
                ->references('id_produk')->on('produk')
                ->nullOnDelete()
                ->deferrable()->initiallyImmediate();
        });
    }

    public function down(): void
    {
        if (
            DB::table('detail_pesanan')->whereNull('id_produk')->exists()
            || DB::table('ulasan')->whereNull('id_produk')->exists()
        ) {
            throw new RuntimeException('Cannot reverse permanent product deletions while historical snapshots exist.');
        }

        Schema::table('detail_pesanan', function (Blueprint $table) {
            $table->dropForeign(['id_produk']);
            $table->unsignedBigInteger('id_produk')->nullable(false)->change();
            $table->foreign('id_produk')
                ->references('id_produk')->on('produk')
                ->deferrable()->initiallyImmediate();
            $table->dropColumn(['nama_produk_snapshot', 'foto_produk_snapshot', 'id_pembudidaya_snapshot']);
        });

        Schema::table('ulasan', function (Blueprint $table) {
            $table->dropForeign(['id_produk']);
            $table->unsignedBigInteger('id_produk')->nullable(false)->change();
            $table->foreign('id_produk')
                ->references('id_produk')->on('produk')
                ->deferrable()->initiallyImmediate();
            $table->dropColumn(['nama_produk_snapshot', 'foto_produk_snapshot']);
        });
    }
};
