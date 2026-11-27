<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Directory\Page;
use App\Domains\Platform\Directory\ServerDirectory;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ServerController extends Controller
{
    public function index(Request $request, ServerDirectory $servers): Response
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(ServerStatus::class)],
            'mode' => ['nullable', Rule::enum(ServerMode::class)],
        ]);
        $q = Page::search($request);
        $status = isset($data['status']) ? ServerStatus::from($data['status']) : null;
        $mode = isset($data['mode']) ? ServerMode::from($data['mode']) : null;

        return Inertia::render('admin/servers', [
            'servers' => $servers->list($q, $status, $mode),
            'managedOverview' => $servers->managedOverview(),
            'filters' => ['q' => $q, 'status' => $status?->value, 'mode' => $mode?->value],
            'statuses' => ServerDirectory::statuses(),
            'modes' => ServerDirectory::modes(),
        ]);
    }
}
