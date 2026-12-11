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

    private const BODY_SIZE = '/^(16|32|64|128|256|512|1024)m$/';

    /**
     * Hostnames listed in `certificates` (each must also be a server name) get their own
     * HTTPS server with the Let's Encrypt certificate stored under that hostname, and
     * their plain-HTTP requests are redirected (when `forceHttps` is true).
     *
     * Hostnames listed in `origin` are free addresses behind the Cloudflare proxy: HTTPS
     * with the platform's Cloudflare origin certificate, plain HTTP redirected.
     *
     * Hostnames listed in `disabled` (a free address switched off with "Disable Upentra
     * Preview URL") never reach the app: they get their own servers that answer 404 on
     * HTTP and, with the certificate they hold (`certificates`/`origin`), on HTTPS. Without
     * these blocks nginx would hand the hostname to the default server, another app. The
     * ACME challenge path stays open so the certificate keeps renewing for when it returns.
     *
     * @param  array{
     *     slug: string,
     *     mode: 'php'|'static'|'proxy',
     *     serverNames: list<string>,
     *     webDirectory?: string|null,
     *     spa?: bool,
     *     certificates?: list<string>,
     *     origin?: list<string>,
     *     disabled?: list<string>,
     *     clientMaxBodySize?: string,
     *     proxyReadTimeout?: int,
     *     forceHttps?: bool,
     *     securityHeaders?: bool,
     *     basicAuth?: bool,
     *     maintenanceMode?: bool,
     *     dashboards?: list<string>,
     *     noIndex?: bool,
     *     reverbPort?: int|null,
     *     phpVersion?: string|null
     * }  $site
     */
    public static function render(array $site): string
    {
        $slug = self::check($site['slug'], self::SLUG, 'app slug');
        $disabled = array_values(array_unique(array_map(fn (string $name) => self::check(strtolower($name), self::HOSTNAME, 'hostname'), $site['disabled'] ?? [])));
        $names = array_values(array_diff(array_unique(array_map(fn (string $name) => self::check(strtolower($name), self::HOSTNAME, 'hostname'), $site['serverNames'])), $disabled));
        $secure = array_values(array_intersect($names, array_map(strtolower(...), $site['certificates'] ?? [])));
        $origin = array_values(array_diff(array_intersect($names, array_map(strtolower(...), $site['origin'] ?? [])), $secure));
        $forceHttps = $site['forceHttps'] ?? true;
        $plain = $forceHttps
            ? array_values(array_diff($names, $secure, $origin))
            : $names;

        if ($names === []) {
            throw new InvalidArgumentException('An nginx site needs at least one hostname.');
        }

        $maxBody = self::check($site['clientMaxBodySize'] ?? '64m', self::BODY_SIZE, 'client_max_body_size');
        $timeout = max(30, min(900, (int) ($site['proxyReadTimeout'] ?? 300)));
        $securityHeaders = (bool) ($site['securityHeaders'] ?? false);
        $basicAuth = (bool) ($site['basicAuth'] ?? false);
        $maintenanceMode = (bool) ($site['maintenanceMode'] ?? false);

        $authDirectives = $basicAuth
            ? "        auth_basic \"Restricted\";\n        auth_basic_user_file /etc/nginx/upentra/{$slug}.htpasswd;\n"
            : '';

        $phpVersion = self::check(trim((string) ($site['phpVersion'] ?? '8.4')), '/^8\.[1-5]$/', 'PHP version');
        $phpMemoryLimit = isset($site['phpMemoryLimit']) && trim((string) $site['phpMemoryLimit']) !== ''
            ? self::check(strtoupper(trim((string) $site['phpMemoryLimit'])), '/^(128|256|512|1024|2048)M$/', 'PHP memory limit')
            : null;

        $current = "/home/upentra/apps/{$slug}/current";
        $body = $maintenanceMode
            ? self::maintenance()
            : match ($site['mode']) {
                'php' => self::php($current.'/'.self::check(trim($site['webDirectory'] ?? 'public', '/'), self::WEB_DIRECTORY, 'web directory'), $authDirectives, $slug, $site['dashboards'] ?? [], $phpVersion, $phpMemoryLimit, $maxBody, $timeout, $site['reverbPort'] ?? null),
                'static' => self::static(self::root($current, $site['webDirectory'] ?? null), (bool) ($site['spa'] ?? false), $authDirectives),
                'proxy' => self::proxy($slug, $timeout, $authDirectives),
            };

        $acme = "    location ^~ /.well-known/acme-challenge/ {\n        root /var/www/letsencrypt;\n        default_type text/plain;\n    }\n";
        $headersBlock = $securityHeaders
            ? "    add_header X-Frame-Options \"SAMEORIGIN\" always;\n    add_header X-Content-Type-Options \"nosniff\" always;\n    add_header Referrer-Policy \"strict-origin-when-cross-origin\" always;\n"
            : '';
        // Staging sites must never be indexed by search engines.
        $headersBlock .= ($site['noIndex'] ?? false) ? "    add_header X-Robots-Tag \"noindex, nofollow\" always;\n" : '';
        $logs ="    client_max_body_size {$maxBody};\n    access_log /var/log/nginx/upentra-{$slug}.access.log;\n    error_log /var/log/nginx/upentra-{$slug}.error.log;\n{$headersBlock}";

        $config = "# Managed by Upentra. Changes are overwritten on the next deploy.\n";

        if ($site['mode'] === 'proxy') {
            $config .= "upstream upentra_{$slug} {\n    include /etc/nginx/upentra/{$slug}.upstream;\n    keepalive 16;\n}\n\n";
        }

        if ($plain !== []) {
            $config .= "server {\n    listen 80;\n    listen [::]:80;\n    server_name ".implode(' ', $plain).";\n{$logs}\n{$acme}\n{$body}}\n";
        }

        if ($forceHttps && [...$secure, ...$origin] !== []) {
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

        $certificates = array_map(strtolower(...), $site['certificates'] ?? []);
        $originNames = array_map(strtolower(...), $site['origin'] ?? []);
        $refuse = "    location / {\n        return 404;\n    }\n";
        foreach ($disabled as $host) {
            $config .= "\n# Upentra preview URL disabled: {$host} no longer serves this app.\n"
                ."server {\n    listen 80;\n    listen [::]:80;\n    server_name {$host};\n    access_log off;\n\n{$acme}\n{$refuse}}\n";

            $tls = match (true) {
                in_array($host, $certificates, true) => "    ssl_certificate /etc/letsencrypt/live/{$host}/fullchain.pem;\n    ssl_certificate_key /etc/letsencrypt/live/{$host}/privkey.pem;\n",
                in_array($host, $originNames, true) => '    ssl_certificate '.self::ORIGIN_CERTIFICATE.";\n    ssl_certificate_key ".self::ORIGIN_KEY.";\n",
                default => null,
            };

            if ($tls !== null) {
                $config .= "\nserver {\n    listen 443 ssl http2;\n    listen [::]:443 ssl http2;\n    server_name {$host};\n{$tls}    access_log off;\n\n{$acme}\n{$refuse}}\n";
            }
        }

        return $config;
    }

    private static function maintenance(): string
    {
        $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Maintenance</title><style>body{font-family:system-ui,-apple-system,sans-serif;background:#0f172a;color:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;text-align:center}div{max-width:420px;padding:2rem}h1{font-size:1.5rem;margin-bottom:.5rem}p{color:#94a3b8;font-size:.95rem;line-height:1.5}</style></head><body><div><h1>Scheduled Maintenance</h1><p>This application is temporarily offline for maintenance. Please check back in a few moments.</p></div></body></html>';

        return "    error_page 503 @maintenance;\n    location / {\n        return 503;\n    }\n    location @maintenance {\n        default_type text/html;\n        add_header Retry-After 300 always;\n        return 503 '{$html}';\n    }\n";
    }

    /**
     * Each of `$dashboards` (horizon, pulse) gets a location: /{name} (and /index.php/{name},
     * which Laravel routes the same) asks for that dashboard's htpasswd and hands the signed-in
     * name to PHP as UPENTRA_{NAME}_USER. Regex locations are checked in order, so these sit
     * before the `\.php$` one.
     *
     * Horizon and Pulse render from inline scripts without a CSP nonce (Pulse's Alpine also
     * needs eval), so an app-wide nonce-based Content-Security-Policy leaves them blank. Behind
     * the login, the app's policy is swapped for one that allows inline scripts from this origin.
     *
     * With `$reverbPort`, Laravel Reverb's websocket path (/app/) and HTTP API (/apps/) go to
     * the Reverb server Supervisor runs on 127.0.0.1, so browsers and the app's broadcaster
     * reach it on 443 through the app's own hostname. Reverb checks its app key itself.
     *
     * @param  list<string>  $dashboards
     */
    private static function php(string $root, string $authDirectives, string $slug, array $dashboards = [], string $phpVersion = '8.4', ?string $phpMemoryLimit = null, string $maxBody = '64m', int $timeout = 300, ?int $reverbPort = null): string
    {
        $fpmSock = "unix:/run/php/php{$phpVersion}-fpm.sock";
        $upload = strtoupper($maxBody);
        $phpValues = [];
        if ($phpMemoryLimit !== null) {
            $phpValues[] = "memory_limit={$phpMemoryLimit}";
        }
        $phpValues[] = "upload_max_filesize={$upload}";
        $phpValues[] = "post_max_size={$upload}";
        $phpValues[] = "max_execution_time={$timeout}";
        $phpValueParam = $phpMemoryLimit !== null
            ? "\n                    fastcgi_param PHP_VALUE \"".implode('\\n', $phpValues).'";'
            : '';
        $locations = '';
        $csp = "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline' https://fonts.bunny.net; "
            ."font-src 'self' data: https://fonts.bunny.net; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'";
        foreach (array_values(array_unique($dashboards)) as $name) {
            if (! in_array($name, ['horizon', 'pulse'], true)) {
                throw new InvalidArgumentException('Invalid dashboard for an nginx site.');
            }

            $label = ucfirst($name);
            $param = 'UPENTRA_'.strtoupper($name).'_USER';
            $locations .= <<<NGINX
                    location ~* ^/(index\\.php/+)?{$name}(/|$) {
                        auth_basic "{$label}";
                        auth_basic_user_file /etc/nginx/upentra/{$slug}.{$name}.htpasswd;
                        fastcgi_pass {$fpmSock};
                        include fastcgi_params;
                        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;
                        fastcgi_param SCRIPT_NAME /index.php;
                        fastcgi_param DOCUMENT_ROOT \$realpath_root;
                        fastcgi_param {$param} \$remote_user;
                        fastcgi_hide_header X-Powered-By;
                        fastcgi_hide_header Content-Security-Policy;
                        add_header Content-Security-Policy "{$csp}" always;
                    }


                NGINX;
        }

        if ($reverbPort !== null) {
            if ($reverbPort < 1024 || $reverbPort > 65535) {
                throw new InvalidArgumentException('Invalid Reverb port for an nginx site.');
            }

            foreach (['app', 'apps'] as $path) {
                $locations .= "    location ^~ /{$path}/ {\n"
                    ."        proxy_pass http://127.0.0.1:{$reverbPort};\n"
                    ."        proxy_http_version 1.1;\n"
                    ."        proxy_set_header Host \$host;\n"
                    ."        proxy_set_header X-Real-IP \$remote_addr;\n"
                    ."        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;\n"
                    ."        proxy_set_header X-Forwarded-Proto \$scheme;\n"
                    ."        proxy_set_header Upgrade \$http_upgrade;\n"
                    ."        proxy_set_header Connection \"Upgrade\";\n"
                    ."        proxy_read_timeout 3600s;\n"
                    ."    }\n\n";
            }
        }

        return <<<NGINX
                root {$root};
                index index.php index.html;

            {$locations}    location / {
            {$authDirectives}        try_files \$uri \$uri/ /index.php?\$query_string;
                }

                location ~ \.php$ {
            {$authDirectives}        try_files \$uri =404;
                    fastcgi_pass {$fpmSock};
                    fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
                    fastcgi_param DOCUMENT_ROOT \$realpath_root;{$phpValueParam}
                    include fastcgi_params;
                    fastcgi_hide_header X-Powered-By;
                }

                location ~ /\.(?!well-known) {
                    deny all;
                }

            NGINX;
    }

    private static function static(string $root, bool $spa, string $authDirectives): string
    {
        $fallback = $spa ? '/index.html' : '=404';

        return <<<NGINX
                root {$root};
                index index.html;

                location / {
            {$authDirectives}        try_files \$uri \$uri/ {$fallback};
                }

                location ~ /\.(?!well-known) {
                    deny all;
                }

            NGINX;
    }

    private static function proxy(string $slug, int $timeout, string $authDirectives): string
    {
        return <<<NGINX
                location / {
            {$authDirectives}        proxy_pass http://upentra_{$slug};
                    proxy_http_version 1.1;
                    proxy_set_header Host \$host;
                    proxy_set_header X-Real-IP \$remote_addr;
                    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
                    proxy_set_header X-Forwarded-Proto \$scheme;
                    proxy_set_header Upgrade \$http_upgrade;
                    proxy_set_header Connection \$connection_upgrade;
                    proxy_read_timeout {$timeout}s;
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
