<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Actions\UpdateEnvironment;
use App\Domains\Applications\Models\Application;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class EnvironmentController extends Controller
{
    public function update(Request $request, Application $app, UpdateEnvironment $updateEnvironment): RedirectResponse
    {
        Gate::authorize('update', $app);

        $validated = $request->validate([
            'variables' => ['present', 'array', 'max:200'],
            'variables.*.key' => ['required', 'string', 'max:128', 'regex:/^[A-Z_][A-Z0-9_]*$/', 'distinct'],
            'variables.*.value' => ['present', 'nullable', 'string', 'max:32768'],
        ], [
            'variables.*.key.regex' => 'Use capital letters, numbers and underscores, like DB_PASSWORD.',
            'variables.*.key.distinct' => 'Each variable can only appear once.',
        ]);

        /** @var list<array{key: string, value: string|null}> $variables */
        $variables = array_values($validated['variables']);
        $updateEnvironment->handle($app, $variables);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Environment saved. Deploy to apply it.']);

        return back();
    }
}
