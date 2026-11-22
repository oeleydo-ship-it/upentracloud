<?php

declare(strict_types=1);

namespace App\Domains\Ssh;

use InvalidArgumentException;
use phpseclib3\Crypt\EC;

final class KeyGenerator
{
    /**
     * @return array{public: string, private: string, fingerprint: string}
     */
    public function ed25519(string $comment): array
    {
        $key = EC::createKey('Ed25519');
        $public = $key->getPublicKey()->toString('OpenSSH', ['comment' => $comment]);

        return [
            'public' => $public,
            'private' => $key->toString('OpenSSH', ['comment' => $comment]),
            'fingerprint' => self::fingerprint($public),
        ];
    }

    /**
     * OpenSSH-style SHA256 fingerprint of a public key line ("ssh-ed25519 AAAA… comment").
     */
    public static function fingerprint(string $publicKeyLine): string
    {
        $parts = preg_split('/\s+/', trim($publicKeyLine)) ?: [];
        $blob = base64_decode($parts[1] ?? '', true);

        if ($blob === false || $blob === '') {
            throw new InvalidArgumentException('Not an OpenSSH public key.');
        }

        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }
}
