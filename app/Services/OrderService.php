<?php

namespace App\Services;

use App\Models\DetailPesanan;
use App\Models\Notifikasi;
use App\Models\Pembayaran;
use App\Models\Pengguna;
use App\Models\Pesanan;
use App\Models\Stok;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(
        protected CartService $cartService,
        protected MidtransService $midtransService
    ) {}

    public function checkout(Pengguna $pembeli, array $data): Pesanan
    {
        $cart = $this->cartService->getOrCreateCart($pembeli);
        $cart->load('items.produk.stok');

        if ($cart->items->isEmpty()) {
            throw ValidationException::withMessages([
                'cart' => ['Keranjang belanja Anda kosong.'],
            ]);
        }

        $selectedIds = collect($data['id_item_keranjang'] ?? [])
            ->map(fn($id) => (int) $id)
            ->filter()
            ->values();

        $checkoutItems = $selectedIds->isNotEmpty()
            ? $cart->items->whereIn('id_item_keranjang', $selectedIds)->values()
            : $cart->items;

        if ($checkoutItems->isEmpty()) {
            throw ValidationException::withMessages([
                'cart' => ['Keranjang belanja Anda kosong.'],
            ]);
        }

        $firstItem = $checkoutItems->first();
        $cultivatorId = $firstItem->produk?->id_pembudidaya;

        foreach ($checkoutItems as $item) {
            $prodStock = $item->produk?->stok?->jumlah_stok ?? 0;
            if ($prodStock < $item->jumlah) {
                throw ValidationException::withMessages([
                    'stock' => ["Stok untuk produk '{$item->produk?->nama_produk}' tidak cukup."],
                ]);
            }
        }

        $metodePembayaran = strtoupper($data['metode_pembayaran'] ?? $data['payment_method'] ?? 'QRIS');
        $tanggalPengambilan = $data['tanggal_pengambilan'] ?? null;
        $jamPengambilan = $data['jam_pengambilan'] ?? null;

        return DB::transaction(function () use ($pembeli, $cultivatorId, $cart, $checkoutItems, $selectedIds, $metodePembayaran, $tanggalPengambilan, $jamPengambilan) {
            $totalHarga = $checkoutItems->sum(fn($item) => $item->jumlah * ($item->harga_satuan ?? $item->produk?->harga ?? 0));

            $pesanan = Pesanan::create([
                'id_pembeli'          => $pembeli->id_pengguna,
                'tanggal_pesanan'     => Carbon::now(),
                'total_harga'         => $totalHarga,
                'metode_pembayaran'   => $metodePembayaran,
                'status_pesanan'      => ($metodePembayaran === 'COD') ? Pesanan::STATUS_DIPROSES : Pesanan::STATUS_MENUNGGU_PEMBAYARAN,
                'tanggal_pengambilan' => $tanggalPengambilan,
                'jam_pengambilan'     => $jamPengambilan,
            ]);

            foreach ($checkoutItems as $item) {
                $harga = (float) ($item->harga_satuan ?? $item->produk?->harga ?? 0);
                DetailPesanan::create([
                    'id_pesanan'   => $pesanan->id_pesanan,
                    'id_produk'    => $item->id_produk,
                    'nama_produk_snapshot' => $item->produk?->nama_produk,
                    'foto_produk_snapshot' => $item->produk?->foto_produk,
                    'id_pembudidaya_snapshot' => $item->produk?->id_pembudidaya,
                    'jumlah'       => $item->jumlah,
                    'harga_satuan' => $harga,
                    'subtotal'     => $item->jumlah * $harga,
                ]);

                // Kurangi stok di tabel stok
                Stok::where('id_produk', $item->id_produk)->decrement('jumlah_stok', $item->jumlah);
            }

            // Catat data pembayaran awal (QRIS batas waktu 15 menit)
            Pembayaran::create([
                'id_pesanan'        => $pesanan->id_pesanan,
                'id_pembudidaya'    => $cultivatorId,
                'metode_pembayaran' => $metodePembayaran,
                'status_pembayaran' => Pembayaran::STATUS_MENUNGGU,
                'jumlah_bayar'      => $totalHarga,
                'order_id_gateway'  => 'ORD-' . $pesanan->id_pesanan . '-' . time(),
                'waktu_kadaluarsa'  => ($metodePembayaran === 'QRIS') ? Carbon::now()->addMinutes(15) : Carbon::now()->addHours(24),
            ]);

            // Hapus produk yang dicheckout dari keranjang
            if ($selectedIds->isNotEmpty()) {
                $cart->items()->whereIn('id_item_keranjang', $selectedIds)->delete();
            } else {
                $this->cartService->clearCart($pembeli);
            }

            $pesanan->load(['detailPesanan.produk', 'pembeli', 'pembayaran']);

            if ($metodePembayaran === 'QRIS' && config('midtrans.server_key')) {
                try {
                    $this->midtransService->createSnapTransaction($pesanan);
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Midtrans Snap generation deferred: ' . $e->getMessage());
                }
            }

            // Kirim notifikasi pesanan baru ke masing-masing pembudidaya terkait
            $cultivatorIds = $checkoutItems->pluck('produk.id_pembudidaya')->filter()->unique();
            $nomorPesanan  = 'ORD-' . str_pad((string) $pesanan->id_pesanan, 3, '0', STR_PAD_LEFT);
            $totalFormatted = number_format($totalHarga, 0, ',', '.');
            foreach ($cultivatorIds as $cId) {
                Notifikasi::create([
                    'id_pengguna'      => $cId,
                    'id_pengelolaan'   => null,
                    'jenis_notifikasi' => 'PESANAN_BARU',
                    'isi_notifikasi'   => "Pesanan baru {$nomorPesanan} dari {$pembeli->nama} sebesar Rp {$totalFormatted} (Metode: {$metodePembayaran}).",
                    'status_dibaca'    => false,
                    'waktu_notifikasi' => Carbon::now(),
                ]);
            }

            return $pesanan->fresh(['detailPesanan.produk', 'pembeli', 'pembayaran']);
        });
    }

    public function updateOrderStatus(Pesanan $pesanan, array $data): Pesanan
    {
        if (in_array($pesanan->status_pesanan, [Pesanan::STATUS_SELESAI, Pesanan::STATUS_DIBATALKAN])) {
            throw ValidationException::withMessages([
                'status_pesanan' => ["Pesanan yang sudah berstatus {$pesanan->status_pesanan} tidak dapat diubah lagi."],
            ]);
        }

        $status = str_replace(' ', '_', strtoupper(trim($data['status_pesanan'] ?? $data['order_status'] ?? '')));

        if ($status === 'DIBATALKAN' || $status === 'CANCELLED') {
            return $this->cancelOrder($pesanan, $data['cancellation_reason'] ?? 'Dibatalkan oleh pembudidaya');
        }

        if ($status === 'SELESAI' || $status === 'COMPLETED') {
            $pesanan->status_pesanan = Pesanan::STATUS_SELESAI;
            if ($pesanan->pembayaran && $pesanan->metode_pembayaran === 'COD') {
                $pesanan->pembayaran->update([
                    'status_pembayaran' => Pembayaran::STATUS_LUNAS,
                    'waktu_pembayaran'  => Carbon::now(),
                ]);
            }
        } elseif (!empty($status)) {
            $pesanan->status_pesanan = $status;
        }

        $pesanan->save();
        return $pesanan->fresh(['detailPesanan.produk', 'pembeli', 'pembayaran']);
    }

    public function cancelOrder(Pesanan $pesanan, string $reason = ''): Pesanan
    {
        if (in_array($pesanan->status_pesanan, [Pesanan::STATUS_SELESAI, Pesanan::STATUS_DIBATALKAN])) {
            throw ValidationException::withMessages([
                'status_pesanan' => ["Pesanan sudah dalam status {$pesanan->status_pesanan} dan tidak dapat dibatalkan."],
            ]);
        }

        return DB::transaction(function () use ($pesanan, $reason) {
            // Kembalikan stok
            foreach ($pesanan->detailPesanan as $item) {
                if ($item->id_produk) {
                    Stok::where('id_produk', $item->id_produk)->increment('jumlah_stok', $item->jumlah);
                }
            }

            $pesanan->update([
                'status_pesanan' => Pesanan::STATUS_DIBATALKAN,
            ]);

            if ($pesanan->pembayaran) {
                $pesanan->pembayaran->update([
                    'status_pembayaran' => Pembayaran::STATUS_DIBATALKAN,
                ]);
            }

            // Kirim notifikasi pembatalan pesanan ke masing-masing pembudidaya terkait
            $pesanan->loadMissing(['detailPesanan.produk', 'pembeli']);
            $cultivatorIds = $pesanan->detailPesanan
                ->pluck('id_pembudidaya_snapshot')
                ->merge($pesanan->detailPesanan->pluck('produk.id_pembudidaya'))
                ->filter()
                ->unique();
            $nomorPesanan  = 'ORD-' . str_pad((string) $pesanan->id_pesanan, 3, '0', STR_PAD_LEFT);
            $namaPembeli   = $pesanan->pembeli?->nama ?? 'Pembeli';
            $alasanTeks    = $reason ? " Alasan: {$reason}." : '';

            foreach ($cultivatorIds as $cId) {
                Notifikasi::create([
                    'id_pengguna'      => $cId,
                    'id_pengelolaan'   => null,
                    'jenis_notifikasi' => Notifikasi::JENIS_PESANAN_DIBATALKAN,
                    'isi_notifikasi'   => "Pesanan {$nomorPesanan} dari {$namaPembeli} telah dibatalkan.{$alasanTeks}",
                    'status_dibaca'    => false,
                    'waktu_notifikasi' => Carbon::now(),
                ]);
            }

            return $pesanan->fresh(['detailPesanan.produk', 'pembeli', 'pembayaran']);
        });
    }

    /**
     * Batalkan otomatis pesanan QRIS yang melewati batas waktu pembayaran (15 menit)
     * dan kembalikan stok tanpa memasukkan ulang ke keranjang.
     */
    public function expireIfPastDeadline(Pesanan $pesanan): Pesanan
    {
        $pesanan->loadMissing(['pembayaran', 'detailPesanan']);
        $pembayaran = $pesanan->pembayaran;

        if (
            $pesanan->metode_pembayaran !== Pesanan::METODE_QRIS ||
            $pesanan->status_pesanan !== Pesanan::STATUS_MENUNGGU_PEMBAYARAN ||
            !$pembayaran ||
            $pembayaran->status_pembayaran !== Pembayaran::STATUS_MENUNGGU
        ) {
            return $pesanan;
        }

        $deadline = $pembayaran->waktu_kadaluarsa
            ?? ($pesanan->tanggal_pesanan ? $pesanan->tanggal_pesanan->copy()->addMinutes(15) : null);

        if (!$deadline || Carbon::now()->lt($deadline)) {
            return $pesanan;
        }

        return DB::transaction(function () use ($pesanan) {
            $locked = Pesanan::with(['pembayaran', 'detailPesanan'])
                ->lockForUpdate()
                ->find($pesanan->id_pesanan);

            if (
                !$locked ||
                $locked->status_pesanan !== Pesanan::STATUS_MENUNGGU_PEMBAYARAN ||
                !$locked->pembayaran ||
                $locked->pembayaran->status_pembayaran !== Pembayaran::STATUS_MENUNGGU
            ) {
                return $locked ?? $pesanan;
            }

            foreach ($locked->detailPesanan as $item) {
                if ($item->id_produk) {
                    Stok::where('id_produk', $item->id_produk)->increment('jumlah_stok', $item->jumlah);
                }
            }

            $locked->update(['status_pesanan' => Pesanan::STATUS_DIBATALKAN]);
            $locked->pembayaran->update(['status_pembayaran' => Pembayaran::STATUS_KADALUARSA]);

            return $locked->fresh(['detailPesanan.produk', 'pembeli', 'pembayaran']);
        });
    }
}
