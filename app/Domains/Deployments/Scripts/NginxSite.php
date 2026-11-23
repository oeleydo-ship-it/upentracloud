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
    public const HOSTNAME = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/';

    public const ORIGIN_CERTIFICATE = '/etc/upentra/certs/cloudflare-origin.pem';

    public const ORIGIN_KEY = '/etc/upentra/certs/cloudflare-origin.key';

    private const SLUG = '/^[a-z0-9]([a-z0-9-]{0,58}[a-z0-9])?$/';

    private const WEB_DIRECTORY = '/^(?!.*\.\.)[A-Za-z0-9_][A-Za-z0-9._\/-]{0,99}$/';

    /**
     * Hostnames listed in `certificates` (each must also be a server name) get their own
     * HTTPS server with the Let's Encrypt certificate stored under that hostname, and
     * their plain-HTTP requests are redirected. The others are served over HTTP.
     *
     * Hostnames listed in `origin` are free addresses behind the Cloudflare proxy: HTTPS
     * with the platform's Cloudflare origin certificate, plain HTTP redirected.
     *
     * @param  array{slug: string, mode: 'php'|'static'|'proxy', serverNames: list<string>, webDirectory?: string|null, spa?: bool, certificates?: list<string>, origin?: list<string>}  $site
     */
    public static function render(array $site): string
    {
        $slug = self::check($site['slug'], self::SLUG, 'app slug');
        $names = array_values(array_unique(array_map(fn (string $name) => self::check(strtolower($name), self::HOSTNAME, 'hostname'), $site['serverNames'])));
        $secure = array_values(array_intersect($names, array_map(strtolower(...), $site['certificates'] ?? [])));
        $origin = array_values(array_diff(array_intersect($names, array_map(strtolower(...), $site['origin'] ?? [])), $secure));
        $plain = array_values(array_diff($names, $secure, $origin));

        if ($names === []) {
            throw new InvalidArgumentException('An nginx site needs at least one hostname.');
        }

        $current = "/home/upentra/apps/{$slug}/current";
        $body = match ($site['mode']) {
            'php' => self::php($current.'/'.self::check(trim($site['webDirectory'] ?? 'public', '/'), self::WEB_DIRECTORY, 'web directory')),
            'static' => self::static(self::root($current, $site['webDirectory'] ?? null), (bool) ($site['spa'] ?? false)),
            'proxy' => self::proxy($slug),
        };
        $acme = "    location ^~ /.well-known/acme-challenge/ {\n        root /var/www/letsencrypt;\n        default_type text/plain;\n    }\n";
        $logs = "    client_max_body_size 64m;\n    access_log /var/log/nginx/upentra-{$slug}.access.log;\n    error_log /var/log/nginx/upentra-{$slug}.error.log;\n";

        $config = "# Managed by Upentra. Changes are overwritten on the next deploy.\n";

        if ($site['mode'] === 'proxy') {
            $config .= "upstream upentra_{$slug} {\n    include /etc/nginx/upentra/{$slug}.upstream;\n    keepalive 16;\n}\n\n";
        }

        if ($plain !== []) {
            $config .= "server {\n    listen 80;\n    listen [::]:80;\n    server_name ".implode(' ', $plain).";\n{$logs}\n{$acme}\n{$body}}\n";
        }

        if ([...$secure, ...$origin] !== []) {
            $config .= "\nserver {\n    listen 80;\n    listen [::]:80;\n    server_name ".implode(' ', [...$secure, ...$origin]).";\n\n{$acme}\n    location / {\n        return 301 https://\$host\$request_uri;\n    }\n}\n";
        }

        if ($origin !== []) {
            $config .= "\nserver {\n    listen 443 ssl http2;\n    listen [::]:443 ssl http2;\n    server_name ".implode(' ', $origin).";\n"
                .'    ssl_certificate '.self::ORIGIN_CERTIFICATE.";\n    ssl_certificate_key ".self::ORIGIN_KEY.";\n{$logs}\n{$body}}\n";
        }

        foreach ($secure as $host) {
            // `listen … http2`, not `http2 on;` (nginx 1.25+): Ubuntu 24.04 ships nginx 1.24.
            $config .= "\nserver {\n    listen 443 ssl http2;\n    listen [::]:443 ssl http2;\n    server_name {$host};\n"
                ."    ssl_certificate /etc/letsencrypt/live/{$host}/fullchain.pem;\n    ssl_certificate_key /etc/letsencrypt/live/{$host}/privkey.pem;\n{$logs}\n{$acme}\n{$body}}\n";
        }

        return $config;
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

    /** The release itself for '.' or nothing, else a checked folder inside it. */
    private static function root(string $current, ?string $webDirectory): string
    {
        $directory = trim((string) $webDirectory, '/');

        return in_array($directory, ['', '.'], true) ? $current : $current.'/'.self::check($directory, self::WEB_DIRECTORY, 'web directory');
    }

    private static function check(string $value, string $pattern, string $what): string
    {
        if (preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException("Invalid {$what} for an nginx site.");
        }

        return $value;
    }
}
