<?php

declare(strict_types=1);

namespace App\Http\Requests\Teams;

use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $team = $this->route('team');

        // Throws 404 for non-members and 403 for members without ManageMembers.
        Gate::authorize('manageMembers', $team instanceof Team ? $team : abort(404));

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => ['required', Rule::in(array_map(fn (TeamRole $r) => $r->value, TeamRole::assignable()))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['role.in' => 'Choose admin, developer or viewer.'];
    }
}
