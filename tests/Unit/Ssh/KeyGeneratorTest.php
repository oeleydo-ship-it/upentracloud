<?php

declare(strict_types=1);

use App\Domains\Ssh\KeyGenerator;
use phpseclib3\Crypt\PublicKeyLoader;

it('generates an OpenSSH ed25519 keypair with a matching SHA256 fingerprint', function () {
    $pair = (new KeyGenerator)->ed25519('upentra web-1');

    expect($pair['public'])->toStartWith('ssh-ed25519 ')->toEndWith(' upentra web-1')
        ->and($pair['private'])->toStartWith('-----BEGIN OPENSSH PRIVATE KEY-----')
        ->and($pair['fingerprint'])->toStartWith('SHA256:');

    $private = PublicKeyLoader::load($pair['private']);
    expect('SHA256:'.$private->getPublicKey()->getFingerprint('sha256'))->toBe($pair['fingerprint']);
});

it('computes the fingerprint of an OpenSSH public key line', function () {
    $pair = (new KeyGenerator)->ed25519('x');

    expect(KeyGenerator::fingerprint($pair['public']))->toBe($pair['fingerprint']);
});

it('generates a different key every time', function () {
    expect((new KeyGenerator)->ed25519('a')['public'])->not->toBe((new KeyGenerator)->ed25519('a')['public']);
});
