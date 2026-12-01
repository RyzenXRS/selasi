<?php

namespace App\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'metode_pembayaran'   => ['nullable', 'string'],
            'payment_method'      => ['nullable', 'string'],
            'tanggal_pengambilan' => ['nullable', 'date_format:Y-m-d'],
            'jam_pengambilan'     => ['nullable', 'string', 'max:10'],
            'id_item_keranjang'   => ['nullable', 'array'],
            'id_item_keranjang.*' => ['integer'],
        ];
    }
}
