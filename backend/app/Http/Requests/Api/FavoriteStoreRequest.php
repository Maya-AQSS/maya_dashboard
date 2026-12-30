<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class FavoriteStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Sin `exists`: una que no existe y una que no se puede ver dan el mismo 404.
            'application_id' => ['required', 'integer'],
        ];
    }
}
