<?php

declare(strict_types=1);

use App\Domains\Marketplace\Services\ComposeValidator;

function validCompose(string $extraService = '', string $webExtra = ''): string
{
    return <<<YAML
        services:
          web:
            image: wordpress:6.7-apache
            ports:
              - "127.0.0.1:{{UPENTRA_PORT}}:80"
            environment:
              WORDPRESS_DB_PASSWORD: "{{DB_PASSWORD}}"
              WP_HOME: "{{UPENTRA_URL}}"
            volumes:
              - wp-data:/var/www/html
        {$webExtra}
          db:
            image: mariadb:11.4
            command: ["sh", "-c", "echo \$\$HOME"]
            volumes:
              - type: volume
                source: db-data
                target: /var/lib/mysql
        {$extraService}
        volumes:
          wp-data:
          db-data:
        YAML;
}

function passwordVar(): array
{
    return [['key' => 'DB_PASSWORD', 'label' => 'Database password', 'default' => null, 'required' => true, 'generate' => 'password']];
}

function composeErrors(string $compose, ?array $variables = null, int $webPort = 80): array
{
    return (new ComposeValidator)->errors($compose, $variables ?? passwordVar(), $webPort);
}

it('accepts a safe template', function () {
    expect(composeErrors(validCompose()))->toBe([]);
});

it('rejects YAML that does not parse or has no services', function () {
    expect(composeErrors("services: [\n"))->toContain("The compose file isn't valid YAML.")
        ->and(composeErrors("volumes:\n  a:\n"))->toContain('The compose file needs at least one service.');
});

it('rejects dangerous service settings', function (string $line, string $error) {
    expect(composeErrors(validCompose(webExtra: "    {$line}")))->toContain($error);
})->with([
    'privileged' => ['privileged: true', 'Service web uses privileged, which is not allowed.'],
    'host network' => ['network_mode: host', 'Service web uses network_mode, which is not allowed.'],
    'host pid' => ['pid: host', 'Service web uses pid, which is not allowed.'],
    'host ipc' => ['ipc: host', 'Service web uses ipc, which is not allowed.'],
    'capabilities' => ['cap_add: [SYS_ADMIN]', 'Service web uses cap_add, which is not allowed.'],
    'devices' => ['devices: ["/dev/sda:/dev/sda"]', 'Service web uses devices, which is not allowed.'],
    'security options' => ['security_opt: ["seccomp:unconfined"]', 'Service web uses security_opt, which is not allowed.'],
    'user namespace' => ['userns_mode: host', 'Service web uses userns_mode, which is not allowed.'],
    'build' => ['build: .', 'Service web uses build, which is not allowed.'],
    'env file' => ['env_file: /etc/environment', 'Service web uses env_file, which is not allowed.'],
    'extends' => ['extends: {file: /etc/x.yml, service: a}', 'Service web uses extends, which is not allowed.'],
]);

it('only allows named volumes', function (string $volume) {
    $compose = str_replace('      - wp-data:/var/www/html', "      - {$volume}", validCompose());

    expect(implode(' ', composeErrors($compose)))->toContain('Service web mounts a host path');
})->with([
    'absolute' => ['/etc:/host-etc'],
    'docker socket' => ['/var/run/docker.sock:/var/run/docker.sock'],
    'relative' => ['./data:/data'],
    'home' => ['~/x:/x'],
    'parent' => ['../x:/x'],
]);

it('rejects bind mounts in the long syntax', function () {
    $compose = str_replace("      - type: volume\n        source: db-data", "      - type: bind\n        source: /", validCompose());

    expect($compose)->toContain('type: bind')
        ->and(implode(' ', composeErrors($compose)))->toContain('Service db mounts a host path');
});

it('requires pinned image tags', function (string $image) {
    $compose = str_replace('image: mariadb:11.4', "image: {$image}", validCompose());

    expect(composeErrors($compose))->toContain("Service db must use an image with a version tag, not \"{$image}\".");
})->with(['mariadb', 'mariadb:latest', 'ghcr.io/acme/db']);

it('accepts registry ports and digests in image names', function () {
    $compose = str_replace('image: mariadb:11.4', 'image: registry.example.com:5000/acme/db@sha256:'.str_repeat('a', 64), validCompose());

    expect(composeErrors($compose))->toBe([]);
});

it('publishes only the web port on localhost', function (string $ports, int $webPort) {
    $compose = str_replace('      - "127.0.0.1:{{UPENTRA_PORT}}:80"', $ports, validCompose());

    expect(implode(' ', composeErrors($compose, webPort: $webPort)))->toContain('Publish only the web port');
})->with([
    'public bind' => ['      - "0.0.0.0:{{UPENTRA_PORT}}:80"', 80],
    'fixed host port' => ['      - "8080:80"', 80],
    'extra port' => ["      - \"127.0.0.1:{{UPENTRA_PORT}}:80\"\n      - \"127.0.0.1:9000:9000\"", 80],
    'wrong container port' => ['      - "127.0.0.1:{{UPENTRA_PORT}}:80"', 8080],
]);

it('rejects ports on a second service', function () {
    expect(implode(' ', composeErrors(validCompose(webExtra: "    \n", extraService: "  cache:\n    image: redis:7\n    ports:\n      - \"6379:6379\"\n"))))
        ->toContain('Publish only the web port');
});

it('checks variables are declared, well named and not reserved', function () {
    expect(composeErrors(validCompose(), []))->toContain('{{DB_PASSWORD}} is used but not declared.')
        ->and(composeErrors(validCompose(), [...passwordVar(), ['key' => 'UPENTRA_URL', 'label' => 'x', 'default' => null, 'required' => false, 'generate' => 'none']]))
        ->toContain('UPENTRA_URL is set by Upentra and can\'t be declared.')
        ->and(composeErrors(validCompose(), [...passwordVar(), ['key' => 'bad-key', 'label' => 'x', 'default' => null, 'required' => false, 'generate' => 'none']]))
        ->toContain('bad-key isn\'t a valid variable name. Use capital letters, numbers and underscores.')
        ->and(composeErrors(validCompose(), [...passwordVar(), ...passwordVar()]))->toContain('DB_PASSWORD is declared twice.')
        ->and(composeErrors(validCompose(), [['key' => 'DB_PASSWORD', 'label' => 'x', 'default' => null, 'required' => true, 'generate' => 'magic']]))
        ->toContain('DB_PASSWORD has an unknown generate value.');
});

it('requires placeholders instead of raw compose variables', function () {
    $compose = str_replace('WP_HOME: "{{UPENTRA_URL}}"', 'WP_HOME: "${HOME_URL}"', validCompose());

    expect(composeErrors($compose))->toContain('Use {{NAME}} placeholders instead of $ variables. Write $$ for a literal dollar sign.');
});

it('rejects every service setting that is not on the allow-list', function (string $line, string $key) {
    expect(composeErrors(validCompose(webExtra: "    {$line}")))->toContain("Service web uses {$key}, which is not allowed.");
})->with([
    'api socket' => ['use_api_socket: true', 'use_api_socket'],
    'device cgroup rules' => ["device_cgroup_rules: ['b *:* rwm']", 'device_cgroup_rules'],
    'gpus' => ['gpus: all', 'gpus'],
    'deploy devices' => ['deploy: {resources: {reservations: {devices: [{capabilities: [gpu]}]}}}', 'deploy'],
    'uts' => ['uts: host', 'uts'],
    'cgroup' => ['cgroup: host', 'cgroup'],
    'runtime' => ['runtime: runc', 'runtime'],
    'privileged hook' => ['post_start: [{command: id, privileged: true}]', 'post_start'],
    'something new' => ['some_future_key: true', 'some_future_key'],
]);

it('only allows plain top-level volumes and networks', function (string $topLevel, string $error) {
    $compose = str_replace("volumes:\n  wp-data:\n  db-data:", rtrim($topLevel, "\n"), validCompose());

    expect($compose)->not->toBe(validCompose())
        ->and(composeErrors($compose))->toContain($error);
})->with([
    'bind through driver options' => ["volumes:\n  wp-data:\n    driver_opts: {type: none, o: bind, device: /}\n  db-data:\n", 'Volume wp-data can only be a plain named volume.'],
    'another project volume' => ["volumes:\n  wp-data:\n    external: true\n    name: shop-blue_db\n  db-data:\n", 'Volume wp-data can only be a plain named volume.'],
    'host network' => ["volumes:\n  wp-data:\n  db-data:\nnetworks:\n  h:\n    external: true\n    name: host\n", 'Network h can only be a plain network.'],
    'macvlan' => ["volumes:\n  wp-data:\n  db-data:\nnetworks:\n  lan:\n    driver: macvlan\n", 'Network lan can only be a plain network.'],
]);

it('only attaches services to declared plain networks', function () {
    $compose = validCompose(webExtra: '    networks: [outside]');

    expect(composeErrors($compose))->toContain('Service web joins network outside, which is not declared.');
});

it('allows inline config files but not ones read from the server', function () {
    $inline = validCompose(webExtra: "    configs:\n      - source: site\n        target: /etc/nginx/conf.d/default.conf")."\nconfigs:\n  site:\n    content: |\n      server { listen 80; root \$\$document_root; }\n";
    $fromFile = validCompose(webExtra: '    configs: [site]')."\nconfigs:\n  site:\n    file: /etc/shadow\n";

    expect(composeErrors($inline))->toBe([])
        ->and(composeErrors($fromFile))->toContain('Config site must have its content written inline.');
});
