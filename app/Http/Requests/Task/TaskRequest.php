<?php

namespace App\Http\Requests\Task;

use Illuminate\Foundation\Http\FormRequest;

class TaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');

        return [
            'id_pengelolaan' => ['nullable', 'exists:pengelolaan,id_pengelolaan'],
            'batch_id'       => ['nullable', 'exists:pengelolaan,id_pengelolaan'],
            'nama_tugas'     => [$isUpdate ? 'sometimes' : 'required_without:title', 'string', 'max:150'],
            'title'          => [$isUpdate ? 'sometimes' : 'required_without:nama_tugas', 'string', 'max:150'],
            'tanggal_tugas'  => ['nullable', 'date', 'before_or_equal:today'],
            'task_date'      => ['nullable', 'date', 'before_or_equal:today'],
            'status'         => ['nullable'],
        ];
    }
}
