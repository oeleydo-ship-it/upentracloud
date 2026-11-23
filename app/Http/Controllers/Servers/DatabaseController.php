<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Databases\Actions\CreateDatabase;
use App\Domains\Databases\Actions\DeleteDatabase;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Servers\Models\Server;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class DatabaseController extends Controller
{
    public function store(Request $request, Server $server, CreateDatabase $create): RedirectResponse
    {
        Gate::authorize('create', [DatabaseInstance::class, $server]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'engine' => ['sometimes', Rule::enum(DatabaseEngine::class)],
        ]);

        $db = $create->handle($server, $data['name'], DatabaseEngine::from($data['engine'] ?? 'mysql'), $request->user());

        return $this->done("Database {$db->name} created.");
    }

    public function destroy(Request $request, Server $server, DatabaseInstance $database, DeleteDatabase $delete): RedirectResponse
    {
        Gate::authorize('delete', $database);
        $delete->handle($database, (string) $request->input('confirm', ''), $request->user());

        return $this->done("Database {$database->name} deleted.");
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
