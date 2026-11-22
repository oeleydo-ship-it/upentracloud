<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Actions\ByoConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Public endpoints used by the BYO install command run on the customer's server.
 * Authenticated only by the single-use token in the URL.
 */
class ByoController extends Controller
{
    public function __construct(private readonly ByoConnection $byo) {}

    public function script(string $token, ScriptRenderer $scripts): Response
    {
        $server = $this->byo->findByToken($token) ?? abort(404);

        $script = $scripts->render('byo-bootstrap', [
            'publicKey' => (string) $server->sshKey?->public_key,
            'readyUrl' => url("/byo/{$token}/ready"),
        ]);

        return response($script, 200, [
            'Content-Type' => 'text/x-shellscript; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function ready(Request $request, string $token): JsonResponse
    {
        $server = $this->byo->findByToken($token) ?? abort(404);

        if ($request->ip() !== $server->ipv4) {
            return response()->json(['message' => "Run the command on the server you added ({$server->ipv4})."], 422);
        }

        $this->byo->connect($server);

        return response()->json(['message' => 'Connected. Upentra is setting up your server now.']);
    }
}
