<?php

declare(strict_types=1);

namespace App\Http\Requests\Apps;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\PhpRuntimeService;
use App\Domains\Servers\Services\PhpVersionManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreAppRequest extends FormRequest
{
    /**
     * Remote https:// or git@host: URLs only. No local paths, other protocols (file://,
     * ext::), option-looking values or shell characters ever reach `git clone`.
     */
    public const REPOSITORY_URL = '/^(https:\/\/[A-Za-z0-9.-]+(:[0-9]{1,5})?\/[A-Za-z0-9._~\/-]+|git@[A-Za-z0-9.-]+:[A-Za-z0-9._~\/-]+)$/';

    /**
     * Git branch names we accept (git check-ref-format rules over a safe character set): no
     * leading dash or "/", no "..", no "//", no part starting with "." or ending in ".lock",
     * and no trailing "/" or ".".
     */
    public const BRANCH = '/^(?!-)(?!\/)(?!.*\.\.)(?!.*\/\/)(?!(.*\/)?\.)(?!.*\.lock(\/|$))(?!.*[\/.]$)[A-Za-z0-9._\/-]+$/';

    public function authorize(): bool
    {
        return Gate::allows('create', Application::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/'],
            'server' => ['required', 'string', 'size:26'],
            'type' => ['required', Rule::enum(AppType::class)],
            'repository_url' => ['required', 'string', 'max:500', 'regex:'.self::REPOSITORY_URL],
            'repository_full_name' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._-]+\/[A-Za-z0-9._-]+$/'],
            'branch' => ['required', 'string', 'max:200', 'regex:'.self::BRANCH],
            // Created on the first deploy. Laravel (and possibly-Laravel) apps must pick one.
            'database' => [Rule::requiredIf(in_array($this->input('type'), [AppType::Laravel->value, AppType::Auto->value], true)), 'nullable', 'string', Rule::in(['mysql', 'postgresql'])],
            'php_version' => ['sometimes', 'nullable', 'string', Rule::in(PhpVersionManager::SUPPORTED)],
            'php_memory_limit' => ['sometimes', 'nullable', 'string', Rule::in(PhpRuntimeService::MEMORY_LIMITS)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => 'Use lowercase letters, numbers and dashes, like shop.',
            'repository_url.regex' => 'Use an https:// or git@ address of a Git repository.',
            'database.required' => 'Choose PostgreSQL or MySQL.',
            'database.in' => 'Choose PostgreSQL or MySQL.',
            'branch.regex' => "That isn't a valid branch name.",
        ];
    }
}
