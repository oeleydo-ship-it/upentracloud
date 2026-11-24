<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Directory\Page;
use App\Domains\Platform\Directory\UserDirectory;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request, UserDirectory $users): Response
    {
        $q = Page::search($request);

        return Inertia::render('admin/users/index', [
            'users' => $users->list($q),
            'filters' => ['q' => $q],
        ]);
    }
}
