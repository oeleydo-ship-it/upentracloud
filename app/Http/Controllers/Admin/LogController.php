<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Directory\ActivityLog;
use App\Domains\Platform\Directory\Page;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LogController extends Controller
{
    public function index(Request $request, ActivityLog $log): Response
    {
        $data = $request->validate([
            'tab' => ['nullable', 'in:audit,security'],
            'team' => ['nullable', 'string', 'max:26'],
        ]);
        $tab = $data['tab'] ?? 'audit';
        $q = Page::search($request);
        $team = $tab === 'audit' ? ($data['team'] ?? null) : null;

        return Inertia::render('admin/logs', [
            'tab' => $tab,
            'rows' => $tab === 'audit' ? $log->audit($q, $team) : $log->security($q),
            'filters' => ['tab' => $tab, 'q' => $q, 'team' => $team],
        ]);
    }
}
