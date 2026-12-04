<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Actions\ByoConnection;
use Illuminate\Http\JsonResponse;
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
        $headers = ['Content-Type' => 'text/x-shellscript; charset=utf-8', 'Cache-Control' => 'no-store'];
        $server = $this->byo->findByToken($token);

        // The command is `curl -fsSL … | sudo bash`: curl -f prints nothing useful for an error
        // status, so an unknown or used link gets a script that explains itself and exits 1.
        // It reveals nothing about which tokens exist.
        if ($server === null) {
            return response($scripts->render('byo-expired'), 200, $headers);
        }

        $script = $scripts->render('byo-bootstrap', [
            'publicKey' => (string) $server->sshKey?->public_key,
            'readyUrl' => url("/byo/{$token}/ready"),
        ]);

        return response($script, 200, $headers);
    }

    /**
     * The script added the Upentra key and calls in. The caller's address is not compared
     * with the server's: behind a proxy or NAT it differs even on the right machine.
     * Provisioning then connects to the IP the team entered with the Upentra key, which only
     * works if the key really is on that server, so the token can't hand over anything else.
     */
    public function ready(string $token): JsonResponse
    {
        $server = $this->byo->findByToken($token);
        if ($server === null) {
            return response()->json(['message' => 'This connect command has expired or was already used. Copy a new one from the server page in Upentra.'], 404);
        }

        $this->byo->connect($server);

        return response()->json(['message' => 'Connected. Upentra is setting up your server now.']);
    }
}
