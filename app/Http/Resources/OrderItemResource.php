<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $namaProduk = $this->produk?->nama_produk ?? $this->nama_produk_snapshot;
        $fotoProduk = $this->produk?->foto_produk ?? $this->foto_produk_snapshot;
        $fotoUrl = $fotoProduk
            ? (str_starts_with($fotoProduk, 'http') ? $fotoProduk : asset('storage/' . $fotoProduk))
            : null;

        return [
            'id_detail'    => $this->id_detail,
            'id'           => $this->id_detail,
            'id_pesanan'   => $this->id_pesanan,
            'order_id'     => $this->id_pesanan,
            'id_produk'    => $this->id_produk,
            'product_id'   => $this->id_produk,
            'nama_produk'  => $namaProduk,
            'product_name' => $namaProduk,
            'foto_produk'  => $fotoUrl,
            'image'        => $fotoUrl,
            'jumlah'       => (int) $this->jumlah,
            'quantity'     => (int) $this->jumlah,
            'harga_satuan' => (float) $this->harga_satuan,
            'price'        => (float) $this->harga_satuan,
            'satuan'       => $this->produk?->satuan ?: 'kg',
            'unit'         => $this->produk?->satuan ?: 'kg',
            'subtotal'     => (float) $this->subtotal,
        ];
    }
}
