<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Databases\Actions\CreateDatabase;
use App\Domains\Databases\Actions\CreateDatabaseUser;
use App\Domains\Databases\Actions\DeleteDatabaseUser;
use App\Domains\Databases\Actions\RotateDatabasePassword;
use App\Domains\Databases\Actions\UpdateDatabaseUser;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Jobs\InstallPostgresJob;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Servers\Models\Server;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Database users. A new or rotated password is flashed once to the person who asked
 * for it (`databasePassword`) and never appears in page props afterwards.
 */
class DatabaseUserController extends Controller
{
    public function store(Request $request, Server $server, CreateDatabaseUser $create): RedirectResponse
    {
        Gate::authorize('create', [DatabaseInstance::class, $server]);
        $data = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'engine' => ['sometimes', Rule::enum(DatabaseEngine::class)],
            'databases' => ['present', 'array', 'max:100'],
            'databases.*' => ['string'],
        ]);

        [$user, $password] = $create->handle(
            $server, $data['username'], DatabaseEngine::from($data['engine'] ?? 'mysql'), array_values($data['databases']), $request->user(),
        );
        Inertia::flash('databasePassword', ['username' => $user->username, 'password' => $password]);

        return $this->done("User {$user->username} created.");
    }

    public function update(Request $request, Server $server, DatabaseUser $databaseUser, UpdateDatabaseUser $update): RedirectResponse
    {
        Gate::authorize('update', $databaseUser);
        $data = $request->validate(['databases' => ['present', 'array', 'max:100'], 'databases.*' => ['string']]);

        $update->handle($databaseUser, array_values($data['databases']), $request->user());

        return $this->done("Access for {$databaseUser->username} updated.");
    }

    public function rotate(Request $request, Server $server, DatabaseUser $databaseUser, RotateDatabasePassword $rotate): RedirectResponse
    {
        Gate::authorize('update', $databaseUser);
        $password = $rotate->handle($databaseUser, $request->user());
        Inertia::flash('databasePassword', ['username' => $databaseUser->username, 'password' => $password]);

        return $this->done("Password for {$databaseUser->username} changed.");
    }

    public function destroy(Request $request, Server $server, DatabaseUser $databaseUser, DeleteDatabaseUser $delete): RedirectResponse
    {
        Gate::authorize('delete', $databaseUser);
        $delete->handle($databaseUser, (string) $request->input('confirm', ''), $request->user());

        return $this->done("User {$databaseUser->username} deleted.");
    }

    public function installPostgres(Request $request, Server $server): RedirectResponse
    {
        Gate::authorize('create', [DatabaseInstance::class, $server]);

        if ($server->postgres_installed_at !== null) {
            throw ValidationException::withMessages(['engine' => 'PostgreSQL is already installed.']);
        }

        try {
            CreateDatabase::ensureUsable($server, DatabaseEngine::MySql, 'engine');
        } catch (ValidationException) {
            throw ValidationException::withMessages(['engine' => 'The server must be ready before you can install PostgreSQL.']);
        }

        InstallPostgresJob::dispatch($server->id, $request->user()?->id);

        return $this->done('Installing PostgreSQL. This takes a few minutes; follow it in the activity log.');
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
