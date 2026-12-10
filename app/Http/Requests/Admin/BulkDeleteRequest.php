<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkDeleteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth('web')->check();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $customers = $this->routeIs('admin.users.bulk-destroy');
        $exists = Rule::exists($customers ? 'customers' : 'contact_messages', 'id');
        if ($customers) {
            $exists->whereNull('deleted_at');
        }

        return ['confirm' => ['required', 'accepted'], 'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['required', 'integer', 'distinct', $exists]];
    }
}
