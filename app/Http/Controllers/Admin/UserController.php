<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Platform\Actions\SuspendUser;
use App\Domains\Platform\Actions\UnsuspendUser;
use App\Domains\Platform\Directory\Page;
use App\Domains\Platform\Directory\UserDirectory;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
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

    public function show(Request $request, User $user, UserDirectory $users): Response
    {
        return Inertia::render('admin/users/show', [
            'user' => $users->detail($user),
            'canSuspend' => ! $user->is($request->user()) && ! $user->is_super_admin,
        ]);
    }

    public function suspend(Request $request, User $user, SuspendUser $suspend): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        /** @var User $admin */
        $admin = $request->user();
        $suspend->handle($admin, $user, $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$user->name} is suspended."]);

        return back();
    }

    public function unsuspend(Request $request, User $user, UnsuspendUser $unsuspend): RedirectResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        $unsuspend->handle($admin, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$user->name} can sign in again."]);

        return back();
    }
}
