<?php

declare(strict_types=1);

namespace App\Http\Requests\Servers;

use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Tenancy\CurrentTeam;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreServerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Server::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $teamId = app(CurrentTeam::class)->get()?->id;

        return [
            'mode' => ['required', Rule::enum(ServerMode::class)],
            'name' => [
                'required', 'string', 'max:56', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/',
                Rule::unique('servers', 'name')->where('team_id', $teamId)->whereNull('deleted_at'),
            ],
            'provider_type' => ['required_if:mode,managed', 'nullable', 'string'],
            'provider_account' => ['required_if:mode,own_provider', 'nullable', 'string', 'size:26'],
            'region' => ['required_unless:mode,byo', 'nullable', 'string', 'max:50'],
            'size' => ['required_unless:mode,byo', 'nullable', 'string', 'max:50'],
            'ipv4' => ['required_if:mode,byo', 'nullable', 'ipv4', $this->publicAddressRule()],
            'ssh_port' => ['nullable', 'integer', 'between:1,65535'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => 'Use lowercase letters, numbers and dashes, like web-1.',
            'name.unique' => 'You already have a server with this name.',
            'ipv4.ipv4' => 'Enter the server\'s public IPv4 address.',
        ];
    }

    /**
     * BYO addresses must be public (unless config servers.allow_private_byo_addresses): workers must
     * never be pointed at private, loopback, link-local or reserved addresses.
     */
    private function publicAddressRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (config('servers.allow_private_byo_addresses') || ! is_string($value)) {
                return;
            }

            if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                $fail("Enter the server's public IPv4 address.");
            }
        };
    }

    public function mode(): ServerMode
    {
        return ServerMode::from($this->string('mode')->toString());
    }
}
