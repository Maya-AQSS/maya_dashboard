<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Requests\Concerns\AuthorizesByPermission;
use Illuminate\Foundation\Http\FormRequest;

class DashboardLayoutUpdateRequest extends FormRequest
{
    use AuthorizesByPermission;

    public function authorize(): bool
    {
        return $this->userHasPermission('dashboard.dashboard.update');
    }

    public function rules(): array
    {
        return [
            // `present`: un panel sin widgets también se puede guardar.
            'layout' => ['present', 'array', 'list', 'max:50'],
            'layout.*.i' => ['required', 'string', 'max:64', 'distinct'],
            'layout.*.x' => ['required', 'integer', 'min:0', 'max:1000'],
            'layout.*.y' => ['required', 'integer', 'min:0', 'max:1000'],
            'layout.*.w' => ['required', 'integer', 'min:0', 'max:1000'],
            'layout.*.h' => ['required', 'integer', 'min:0', 'max:1000'],
        ];
    }
}
