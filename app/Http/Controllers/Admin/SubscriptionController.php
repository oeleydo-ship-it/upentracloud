<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Directory\Page;
use App\Domains\Platform\Directory\SubscriptionDirectory;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SubscriptionController extends Controller
{
    public function index(Request $request, SubscriptionDirectory $subscriptions): Response
    {
        $data = $request->validate(['state' => ['nullable', Rule::in(SubscriptionDirectory::STATES)]]);
        $q = Page::search($request);
        $state = $data['state'] ?? null;

        return Inertia::render('admin/subscriptions', [
            'subscriptions' => $subscriptions->list($q, $state),
            'counts' => $subscriptions->counts(),
            'filters' => ['q' => $q, 'state' => $state],
        ]);
    }
}
