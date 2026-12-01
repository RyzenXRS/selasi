<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('satuan') && is_string($this->input('satuan'))) {
            $this->merge(['satuan' => strtolower(trim($this->input('satuan')))]);
        }
        if ($this->has('unit') && is_string($this->input('unit'))) {
            $this->merge(['unit' => strtolower(trim($this->input('unit')))]);
        }
    }

    public function rules(): array
    {
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');

        return [
            'nama_produk'   => [$isUpdate ? 'nullable' : 'required_without:name', 'string', 'max:100'],
            'name'          => [$isUpdate ? 'nullable' : 'required_without:nama_produk', 'string', 'max:100'],
            'deskripsi'     => ['nullable', 'string'],
            'description'   => ['nullable', 'string'],
            'harga'         => [$isUpdate ? 'nullable' : 'required_without:price', 'numeric', 'min:0'],
            'price'         => [$isUpdate ? 'nullable' : 'required_without:harga', 'numeric', 'min:0'],
            'foto_produk'   => ['nullable'],
            'image'         => ['nullable'],
            'status_produk' => ['nullable'],
            'status'        => ['nullable'],
            'jumlah_stok'           => ['nullable', 'numeric', 'min:0'],
            'stock'                 => ['nullable', 'numeric', 'min:0'],
            // Jadwal pengambilan per produk
            'jadwal_pengambilan'    => ['nullable', 'array'],
            'jadwal_pengambilan.*.tanggal' => ['nullable', 'date_format:Y-m-d'],
            'jadwal_pengambilan.*.jam'     => ['nullable', 'array'],
            'jadwal_pengambilan.*.jam.*'   => ['nullable', 'date_format:H:i'],
            // Field lama (compat)
            'tanggal_pengambilan'   => ['nullable', 'date_format:Y-m-d'],
            'jam_pengambilan'       => ['nullable', 'date_format:H:i'],
            'satuan'                => ['nullable', 'string', 'in:kg,pcs'],
            'unit'                  => ['nullable', 'string', 'in:kg,pcs'],
        ];
    }
}
