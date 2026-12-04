<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/__test/ip', fn (Request $request) => $request->ip());
});

it('ignores X-Forwarded-For when no proxy is trusted', function () {
    config(['trustedproxy.proxies' => null]);

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('/__test/ip')->assertSee('127.0.0.1');
});

it('uses the forwarded address from a trusted proxy only', function () {
    config(['trustedproxy.proxies' => '127.0.0.1,10.0.0.0/8']);

    $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('/__test/ip')->assertSee('203.0.113.9');

    // A visitor who isn't the proxy can't fake their address.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('/__test/ip')->assertSee('198.51.100.7');
});
