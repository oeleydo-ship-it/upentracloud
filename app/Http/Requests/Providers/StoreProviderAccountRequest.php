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
            ...self::credentialRules(ProviderType::tryFrom((string) $this->input('type'))),
        ];
    }

    /**
     * Rules for the fields an account of this type is connected with (a token, or Contabo's four).
     *
     * @return array<string, list<string>>
     */
    public static function credentialRules(?ProviderType $type): array
    {
        $fields = ($type ?? ProviderType::DigitalOcean)->credentialFields();

        return collect($fields)->mapWithKeys(fn (array $f) => [$f['key'] => ['required', 'string', 'max:500']])->all();
    }

    /**
     * The trimmed credential fields for this type, as stored on the account.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public static function credentialsFrom(ProviderType $type, array $input): array
    {
        return collect($type->credentialFields())
            ->mapWithKeys(fn (array $f) => [$f['key'] => trim((string) ($input[$f['key']] ?? ''))])
            ->all();
    }

    /** @return array<string, string> */
    public function credentials(): array
    {
        return self::credentialsFrom($this->providerType(), $this->all());
    }

    public function providerType(): ProviderType
    {
        return ProviderType::from($this->string('type')->toString());
    }
}
