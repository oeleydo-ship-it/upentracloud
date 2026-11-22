<?php

declare(strict_types=1);

namespace App\Http\Requests\Providers;

use App\Domains\Providers\Enums\ProviderType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProviderAccountRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(array_map(fn (ProviderType $t) => $t->value, ProviderType::available()))],
            'name' => ['required', 'string', 'max:80'],
            'token' => ['required', 'string', 'max:500'],
        ];
    }

    public function providerType(): ProviderType
    {
        return ProviderType::from($this->string('type')->toString());
    }
}
