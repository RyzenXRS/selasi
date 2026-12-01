<?php

namespace Tests\Feature;

use App\Models\DetailPesanan;
use App\Models\ItemKeranjang;
use App\Models\Keranjang;
use App\Models\Pengguna;
use App\Models\Pesanan;
use App\Models\Produk;
use App\Models\Stok;
use App\Models\Ulasan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CartAndOrderTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $cultivator;
    protected Pengguna $buyer;
    protected Produk $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cultivator = Pengguna::factory()->create(['role' => Pengguna::PERAN_PEMBUDIDAYA]);
        $this->buyer      = Pengguna::factory()->create(['role' => Pengguna::PERAN_PEMBELI]);

        $this->product = Produk::create([
            'id_pembudidaya' => $this->cultivator->id_pengguna,
            'nama_produk'    => 'Selada Romaine Segar',
            'harga'          => 15000.00,
            'status_produk'  => true,
        ]);

        Stok::create([
            'id_produk'   => $this->product->id_produk,
            'jumlah_stok' => 50,
        ]);
    }

    public function test_buyer_can_add_item_to_cart(): void
    {
        $response = $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/v1/keranjang', [
                'id_produk' => $this->product->id_produk,
                'jumlah'    => 3,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.jumlah', 3);

        $this->assertDatabaseHas('item_keranjang', [
            'id_produk' => $this->product->id_produk,
            'jumlah'    => 3,
        ]);
    }

    public function test_buyer_can_checkout(): void
    {
        // Add item to cart first
        $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/v1/keranjang', [
                'id_produk' => $this->product->id_produk,
                'jumlah'    => 2,
            ]);

        // Checkout with COD + pickup schedule
        $response = $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/v1/pesanan/checkout', [
                'metode_pembayaran'   => 'COD',
                'tanggal_pengambilan' => '2026-12-05',
                'jam_pengambilan'     => '09:00',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total_harga', 30000)
            ->assertJsonPath('data.tanggal_pengambilan', '2026-12-05')
            ->assertJsonPath('data.jam_pengambilan', '09:00');

        $orderId = $response->json('data.id_pesanan');

        $this->actingAs($this->buyer, 'sanctum')
            ->getJson('/api/v1/pesanan/' . $orderId)
            ->assertOk()
            ->assertJsonPath('data.tanggal_pengambilan', '2026-12-05')
            ->assertJsonPath('data.jam_pengambilan', '09:00');

        // Check stock reduced from 50 to 48
        $this->assertDatabaseHas('stok', [
            'id_produk'   => $this->product->id_produk,
            'jumlah_stok' => 48,
        ]);
    }

    public function test_cultivator_delete_removes_unreferenced_product(): void
    {
        $response = $this->actingAs($this->cultivator, 'sanctum')
            ->deleteJson('/api/v1/produk/' . $this->product->id_produk);

        $response->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseMissing('produk', ['id_produk' => $this->product->id_produk]);
        $this->assertDatabaseMissing('stok', ['id_produk' => $this->product->id_produk]);
    }

    public function test_cultivator_delete_removes_ordered_product_and_preserves_history(): void
    {
        $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/v1/keranjang', [
                'id_produk' => $this->product->id_produk,
                'jumlah' => 1,
            ])
            ->assertCreated();

        $order = Pesanan::create([
            'id_pembeli' => $this->buyer->id_pengguna,
            'tanggal_pesanan' => now(),
            'total_harga' => 45000,
            'metode_pembayaran' => Pesanan::METODE_COD,
            'status_pesanan' => Pesanan::STATUS_DIPROSES,
        ]);
        DetailPesanan::create([
            'id_pesanan' => $order->id_pesanan,
            'id_produk' => $this->product->id_produk,
            'jumlah' => 3,
            'harga_satuan' => 15000,
            'subtotal' => 45000,
        ]);
        Ulasan::create([
            'id_produk' => $this->product->id_produk,
            'id_pembeli' => $this->buyer->id_pengguna,
            'id_pesanan' => $order->id_pesanan,
            'rating' => 5,
            'komentar' => 'Segar',
            'tanggal_ulasan' => now(),
        ]);

        $response = $this->actingAs($this->cultivator, 'sanctum')
            ->deleteJson('/api/v1/produk/' . $this->product->id_produk);

        $response->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseMissing('produk', ['id_produk' => $this->product->id_produk]);
        $this->assertDatabaseHas('detail_pesanan', [
            'id_pesanan' => $order->id_pesanan,
            'id_produk' => null,
            'nama_produk_snapshot' => 'Selada Romaine Segar',
            'id_pembudidaya_snapshot' => $this->cultivator->id_pengguna,
        ]);
        $this->assertDatabaseHas('ulasan', [
            'id_pesanan' => $order->id_pesanan,
            'id_produk' => null,
            'nama_produk_snapshot' => 'Selada Romaine Segar',
        ]);
        $this->assertDatabaseMissing('stok', ['id_produk' => $this->product->id_produk]);
        $this->assertDatabaseMissing('item_keranjang', ['id_produk' => $this->product->id_produk]);

        $this->getJson('/api/v1/produk?per_page=50')
            ->assertOk()
            ->assertJsonMissing(['id_produk' => $this->product->id_produk]);

        $this->actingAs($this->buyer, 'sanctum')
            ->getJson('/api/v1/pesanan/' . $order->id_pesanan)
            ->assertOk()
            ->assertJsonPath('data.detail_pesanan.0.nama_produk', 'Selada Romaine Segar');

        $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/v1/keranjang', [
                'id_produk' => $this->product->id_produk,
                'jumlah' => 1,
            ])
            ->assertUnprocessable();

        $this->getJson('/api/v1/ulasan?per_page=20')
            ->assertOk()
            ->assertJsonFragment(['nama_produk' => 'Selada Romaine Segar']);
    }

    public function test_cultivator_can_view_product_reviews_and_rating(): void
    {
        $order = Pesanan::create([
            'id_pembeli' => $this->buyer->id_pengguna,
            'tanggal_pesanan' => now(),
            'total_harga' => 15000,
            'metode_pembayaran' => 'COD',
            'status_pesanan' => 'SELESAI',
        ]);

        Ulasan::create([
            'id_produk' => $this->product->id_produk,
            'id_pembeli' => $this->buyer->id_pengguna,
            'id_pesanan' => $order->id_pesanan,
            'rating' => 5,
            'komentar' => 'Selada segar dan renyah!',
            'tanggal_ulasan' => now(),
        ]);

        $this->actingAs($this->cultivator, 'sanctum')
            ->getJson('/api/v1/produk?per_page=50&cultivator_id=' . $this->cultivator->id_pengguna)
            ->assertOk()
            ->assertJsonPath('data.0.rating_avg', 5)
            ->assertJsonPath('data.0.reviews_count', 1);

        $this->actingAs($this->cultivator, 'sanctum')
            ->getJson('/api/v1/produk/' . $this->product->id_produk . '/ulasan')
            ->assertOk()
            ->assertJsonFragment([
                'rating' => 5,
                'komentar' => 'Selada segar dan renyah!',
            ]);
    }
}
