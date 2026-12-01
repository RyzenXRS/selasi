<?php

namespace App\Services;

use App\Models\Pengguna;
use App\Models\Produk;
use App\Models\Stok;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProductService
{
    public function createProduct(Pengguna $pembudidaya, array $data): Produk
    {
        $foto = $data['foto_produk'] ?? $data['image'] ?? null;
        $fotoPath = null;
        if ($foto && is_object($foto) && method_exists($foto, 'store')) {
            $fotoPath = $foto->store('products', 'public');
        } elseif (is_string($foto) && preg_match('/^data:image\/(\w+);base64,/', $foto, $matches)) {
            $imageType = strtolower($matches[1]);
            $imageData = substr($foto, strpos($foto, ',') + 1);
            $imageData = base64_decode($imageData);
            if ($imageData !== false) {
                $ext = ($imageType === 'jpeg' || $imageType === 'jpg') ? 'jpg' : ($imageType === 'png' ? 'png' : 'webp');
                $fileName = 'products/' . \Illuminate\Support\Str::random(32) . '.' . $ext;
                Storage::disk('public')->put($fileName, $imageData);
                $fotoPath = $fileName;
            }
        } elseif (is_string($foto)) {
            $fotoPath = $foto;
        }

        // Normalisasi jadwal pengambilan. Menerima field baru (jadwal_pengambilan) maupun field lama.
        $jadwal = $data['jadwal_pengambilan'] ?? null;
        if (empty($jadwal) && isset($data['tanggal_pengambilan'])) {
            $jadwal = [[
                'tanggal' => $data['tanggal_pengambilan'],
                'jam'     => isset($data['jam_pengambilan']) ? [$data['jam_pengambilan']] : [],
            ]];
        }

        $satuan = $this->resolveSatuan($data) ?? 'kg';

        $produk = Produk::create([
            'id_pembudidaya' => $pembudidaya->id_pengguna,
            'nama_produk'    => $data['nama_produk'] ?? $data['name'],
            'deskripsi'      => $data['deskripsi'] ?? $data['description'] ?? null,
            'harga'          => $data['harga'] ?? $data['price'],
            'satuan'         => $satuan,
            'foto_produk'    => $fotoPath,
            'status_produk'  => isset($data['status_produk']) ? (bool) $data['status_produk'] : true,
            'jadwal'         => $jadwal,
        ]);

        $jumlahStok = $data['jumlah_stok'] ?? $data['stock'] ?? 0;
        Stok::create([
            'id_produk'      => $produk->id_produk,
            'jumlah_stok'    => $jumlahStok,
            'tanggal_update' => Carbon::now(),
        ]);

        return $produk->load('stok');
    }

    public function updateProduct(Produk $produk, array $data): Produk
    {
        $foto = $data['foto_produk'] ?? $data['image'] ?? null;
        if ($foto && is_object($foto) && method_exists($foto, 'store')) {
            if ($produk->foto_produk && Storage::disk('public')->exists($produk->foto_produk)) {
                Storage::disk('public')->delete($produk->foto_produk);
            }
            $data['foto_produk'] = $foto->store('products', 'public');
        } elseif (is_string($foto) && preg_match('/^data:image\/(\w+);base64,/', $foto, $matches)) {
            $imageType = strtolower($matches[1]);
            $imageData = substr($foto, strpos($foto, ',') + 1);
            $imageData = base64_decode($imageData);
            if ($imageData !== false) {
                if ($produk->foto_produk && Storage::disk('public')->exists($produk->foto_produk)) {
                    Storage::disk('public')->delete($produk->foto_produk);
                }
                $ext = ($imageType === 'jpeg' || $imageType === 'jpg') ? 'jpg' : ($imageType === 'png' ? 'png' : 'webp');
                $fileName = 'products/' . \Illuminate\Support\Str::random(32) . '.' . $ext;
                Storage::disk('public')->put($fileName, $imageData);
                $data['foto_produk'] = $fileName;
            }
        }

        $payload = [];
        if (isset($data['nama_produk']) || isset($data['name'])) {
            $payload['nama_produk'] = $data['nama_produk'] ?? $data['name'];
        }
        if (isset($data['deskripsi']) || isset($data['description'])) {
            $payload['deskripsi'] = $data['deskripsi'] ?? $data['description'];
        }
        if (isset($data['harga']) || isset($data['price'])) {
            $payload['harga'] = $data['harga'] ?? $data['price'];
        }
        $satuan = $this->resolveSatuan($data);
        if ($satuan !== null) {
            $payload['satuan'] = $satuan;
        }
        if (isset($data['foto_produk'])) {
            $payload['foto_produk'] = $data['foto_produk'];
        }
        if (isset($data['status_produk'])) {
            $payload['status_produk'] = (bool) $data['status_produk'];
        }
        // Jadwal pengambilan (field baru)
        if (array_key_exists('jadwal_pengambilan', $data)) {
            $jadwal = $data['jadwal_pengambilan'];
            // Fallback dari field lama jika jadwal_pengambilan null tapi tanggal_pengambilan ada
            if (empty($jadwal) && isset($data['tanggal_pengambilan'])) {
                $jadwal = [[
                    'tanggal' => $data['tanggal_pengambilan'],
                    'jam'     => isset($data['jam_pengambilan']) ? [$data['jam_pengambilan']] : [],
                ]];
            }
            $payload['jadwal'] = $jadwal;
        } elseif (isset($data['tanggal_pengambilan'])) {
            // Hanya field lama dikirim – wrap ke format baru
            $payload['jadwal'] = [[
                'tanggal' => $data['tanggal_pengambilan'],
                'jam'     => isset($data['jam_pengambilan']) ? [$data['jam_pengambilan']] : [],
            ]];
        }

        if (!empty($payload)) {
            $produk->update($payload);
        }

        if (isset($data['jumlah_stok']) || isset($data['stock'])) {
            $stokVal = $data['jumlah_stok'] ?? $data['stock'];
            Stok::updateOrInsert(
                ['id_produk' => $produk->id_produk],
                [
                    'jumlah_stok'    => $stokVal,
                    'tanggal_update' => Carbon::now(),
                ]
            );
        }

        return $produk->fresh()->load('stok');
    }

    public function deleteProduct(Produk $produk): void
    {
        $fotoPath = DB::transaction(function () use ($produk) {
            $produk->itemKeranjang()->delete();
            $produk->stok()->delete();

            $hasHistory = $produk->detailPesanan()->exists() || $produk->ulasan()->exists();
            if ($hasHistory) {
                $produk->detailPesanan()->update([
                    'nama_produk_snapshot' => $produk->nama_produk,
                    'foto_produk_snapshot' => $produk->foto_produk,
                    'id_pembudidaya_snapshot' => $produk->id_pembudidaya,
                    'id_produk' => null,
                ]);
                $produk->ulasan()->update([
                    'nama_produk_snapshot' => $produk->nama_produk,
                    'foto_produk_snapshot' => $produk->foto_produk,
                    'id_produk' => null,
                ]);
            }

            $fotoPath = $hasHistory ? null : $produk->foto_produk;
            $produk->delete();

            return $fotoPath;
        });

        if ($fotoPath) {
            Storage::disk('public')->delete($fotoPath);
        }
    }

    private function resolveSatuan(array $data): ?string
    {
        if (!array_key_exists('satuan', $data) && !array_key_exists('unit', $data)) {
            return null;
        }
        $raw = strtolower(trim((string) ($data['satuan'] ?? $data['unit'] ?? '')));
        if ($raw === '') {
            return null;
        }
        return $raw === 'pcs' ? 'pcs' : 'kg';
    }
}
