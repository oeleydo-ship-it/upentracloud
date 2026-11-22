<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Scripts;

use InvalidArgumentException;

/**
 * Builds an app's nginx server block. nginx has no quoting we can rely on, so every
 * value is checked against a strict pattern instead of escaped; anything else throws.
 *
 * Modes: `php` (root current/{webDirectory}, php8.4-fpm), `static` (root
 * current/{webDirectory}, optional SPA fallback) and `proxy` (to the blue/green
 * upstream in /etc/nginx/upentra/{slug}.upstream, with websocket headers).
 */
final class NginxSite
{
    private const HOSTNAME = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/';

    private const SLUG = '/^[a-z0-9]([a-z0-9-]{0,58}[a-z0-9])?$/';

    private const WEB_DIRECTORY = '/^(?!.*\.\.)[A-Za-z0-9_][A-Za-z0-9._\/-]{0,99}$/';

    /**
     * @param  array{slug: string, mode: 'php'|'static'|'proxy', serverNames: list<string>, webDirectory?: string|null, spa?: bool, certificate?: array{fullchain: string, key: string}|null}  $site
     */
    public static function render(array $site): string
    {
        $slug = self::check($site['slug'], self::SLUG, 'app slug');
        $names = array_map(fn (string $name) => self::check(strtolower($name), self::HOSTNAME, 'hostname'), $site['serverNames']);

        if ($names === []) {
            throw new InvalidArgumentException('An nginx site needs at least one hostname.');
        }

        $serverName = implode(' ', $names);
        $current = "/home/upentra/apps/{$slug}/current";
        $body = match ($site['mode']) {
            'php' => self::php($current.'/'.self::check(trim($site['webDirectory'] ?? 'public', '/'), self::WEB_DIRECTORY, 'web directory')),
            'static' => self::static($current.'/'.self::check(trim($site['webDirectory'] ?? '.', '/') ?: '.', self::WEB_DIRECTORY, 'web directory'), (bool) ($site['spa'] ?? false)),
            'proxy' => self::proxy($slug),
        };
        $upstream = $site['mode'] === 'proxy'
            ? "upstream upentra_{$slug} {\n    include /etc/nginx/upentra/{$slug}.upstream;\n    keepalive 16;\n}\n\n"
            : '';
        $acme = "    location ^~ /.well-known/acme-challenge/ {\n        root /var/www/letsencrypt;\n        default_type text/plain;\n    }\n";
        $common = "    server_name {$serverName};\n    client_max_body_size 64m;\n    access_log /var/log/nginx/upentra-{$slug}.access.log;\n    error_log /var/log/nginx/upentra-{$slug}.error.log;\n\n{$acme}";

        $certificate = $site['certificate'] ?? null;

        if ($certificate === null) {
            return "# Managed by Upentra. Changes are overwritten on the next deploy.\n{$upstream}server {\n    listen 80;\n    listen [::]:80;\n{$common}\n{$body}}\n";
        }

        $fullchain = self::check($certificate['fullchain'], '/^\/etc\/letsencrypt\/live\/[a-z0-9.-]+\/fullchain\.pem$/', 'certificate path');
        $key = self::check($certificate['key'], '/^\/etc\/letsencrypt\/live\/[a-z0-9.-]+\/privkey\.pem$/', 'certificate key path');

        return "# Managed by Upentra. Changes are overwritten on the next deploy.\n{$upstream}"
            ."server {\n    listen 80;\n    listen [::]:80;\n    server_name {$serverName};\n\n{$acme}\n    location / {\n        return 301 https://\$host\$request_uri;\n    }\n}\n\n"
            ."server {\n    listen 443 ssl;\n    listen [::]:443 ssl;\n    http2 on;\n    ssl_certificate {$fullchain};\n    ssl_certificate_key {$key};\n{$common}\n{$body}}\n";
    }

    private static function php(string $root): string
    {
        return <<<NGINX
                root {$root};
                index index.php index.html;

                location / {
                    try_files \$uri \$uri/ /index.php?\$query_string;
                }

                location ~ \.php$ {
                    fastcgi_pass unix:/run/php/php8.4-fpm.sock;
                    fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
                    fastcgi_param DOCUMENT_ROOT \$realpath_root;
                    include fastcgi_params;
                    fastcgi_hide_header X-Powered-By;
                }

                location ~ /\.(?!well-known) {
                    deny all;
                }

            NGINX;
    }

    private static function static(string $root, bool $spa): string
    {
        $fallback = $spa ? '/index.html' : '=404';

        return <<<NGINX
                root {$root};
                index index.html;

                location / {
                    try_files \$uri \$uri/ {$fallback};
                }

                location ~ /\.(?!well-known) {
                    deny all;
                }

            NGINX;
    }

    private static function proxy(string $slug): string
    {
        return <<<NGINX
                location / {
                    proxy_pass http://upentra_{$slug};
                    proxy_http_version 1.1;
                    proxy_set_header Host \$host;
                    proxy_set_header X-Real-IP \$remote_addr;
                    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
                    proxy_set_header X-Forwarded-Proto \$scheme;
                    proxy_set_header Upgrade \$http_upgrade;
                    proxy_set_header Connection \$connection_upgrade;
                    proxy_read_timeout 300s;
                }

            NGINX;
    }

    private static function check(string $value, string $pattern, string $what): string
    {
        if (preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException("Invalid {$what} for an nginx site.");
        }

        return $value;
    }
}
