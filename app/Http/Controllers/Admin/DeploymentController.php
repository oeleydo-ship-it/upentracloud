<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Platform\Directory\DeploymentDirectory;
use App\Domains\Platform\Directory\Page;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DeploymentController extends Controller
{
    public function index(Request $request, DeploymentDirectory $deployments): Response
    {
        $data = $request->validate(['status' => ['nullable', Rule::enum(DeploymentStatus::class)]]);
        $q = Page::search($request);
        $status = isset($data['status']) ? DeploymentStatus::from($data['status']) : null;

        return Inertia::render('admin/deployments', [
            'deployments' => $deployments->list($q, $status),
            'filters' => ['q' => $q, 'status' => $status?->value],
            'statuses' => DeploymentDirectory::statuses(),
        ]);
    }
}
