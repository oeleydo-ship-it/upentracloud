<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Teams\Actions\ResolveUserTeam;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveCurrentTeam
{
    public function __construct(
        private readonly ResolveUserTeam $resolveUserTeam,
        private readonly CurrentTeam $currentTeam,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User) {
            $this->currentTeam->set($this->resolveUserTeam->handle($user));
        }

        return $next($request);
    }
}
