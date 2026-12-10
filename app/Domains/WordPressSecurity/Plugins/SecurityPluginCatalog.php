<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Plugins;

/**
 * The security plugins Upentra installs for customers. Only these slugs can be installed,
 * activated or deactivated from the Security tab. Plugins that share a group overlap (two
 * firewalls, two login limiters) and are never activated together without an explicit
 * confirmation.
 *
 * @phpstan-type Plugin array{slug: string, name: string, developer: string, description: string, features: list<string>, groups: list<string>, settings_path: string, icon: string}
 */
final class SecurityPluginCatalog
{
    public const GROUP_LABELS = [
        'firewall' => 'web application firewall',
        'login_limit' => 'login attempt limiting',
        'two_factor' => 'two-factor authentication',
    ];

    /** @return list<Plugin> */
    public function all(): array
    {
        return [
            [
                'slug' => 'wordfence',
                'name' => 'Wordfence',
                'developer' => 'Wordfence',
                'description' => 'Firewall, malware scanner and login security in one plugin.',
                'features' => ['Web application firewall', 'Malware scanner', 'Login attempt limiting', 'Two-factor authentication'],
                'groups' => ['firewall', 'login_limit', 'two_factor'],
                'settings_path' => '/wp-admin/admin.php?page=Wordfence',
                'icon' => 'shield-check',
            ],
            [
                'slug' => 'better-wp-security',
                'name' => 'Solid Security',
                'developer' => 'SolidWP',
                'description' => 'Hardening, brute-force protection and two-factor sign-in (formerly iThemes Security).',
                'features' => ['Brute-force protection', 'Two-factor authentication', 'Security hardening', 'File change detection'],
                'groups' => ['firewall', 'login_limit', 'two_factor'],
                'settings_path' => '/wp-admin/admin.php?page=itsec',
                'icon' => 'shield',
            ],
            [
                'slug' => 'sucuri-scanner',
                'name' => 'Sucuri Security',
                'developer' => 'Sucuri Inc.',
                'description' => 'Security activity auditing, file integrity monitoring and post-hack steps.',
                'features' => ['Activity auditing', 'File integrity monitoring', 'Remote malware scan', 'Post-hack actions'],
                'groups' => [],
                'settings_path' => '/wp-admin/admin.php?page=sucuriscan',
                'icon' => 'scan-search',
            ],
            [
                'slug' => 'wp-security-audit-log',
                'name' => 'WP Activity Log',
                'developer' => 'Melapress',
                'description' => 'Keeps a log of changes and sign-ins on the site, for audits and investigations.',
                'features' => ['User activity log', 'Sign-in tracking', 'Content and settings changes'],
                'groups' => [],
                'settings_path' => '/wp-admin/admin.php?page=wsal-auditlog',
                'icon' => 'list-checks',
            ],
            [
                'slug' => 'limit-login-attempts-reloaded',
                'name' => 'Limit Login Attempts Reloaded',
                'developer' => 'Limit Login Attempts',
                'description' => 'Blocks an address after repeated failed sign-ins.',
                'features' => ['Login attempt limiting', 'Lockout notifications', 'Allow and deny lists'],
                'groups' => ['login_limit'],
                'settings_path' => '/wp-admin/admin.php?page=limit-login-attempts',
                'icon' => 'lock-keyhole',
            ],
            [
                'slug' => 'two-factor',
                'name' => 'Two-Factor',
                'developer' => 'WordPress.org community',
                'description' => 'Adds two-factor sign-in (authenticator apps, email codes, security keys) for each user.',
                'features' => ['Authenticator app codes', 'Email codes', 'Backup codes'],
                'groups' => ['two_factor'],
                'settings_path' => '/wp-admin/profile.php#two-factor-options',
                'icon' => 'key-round',
            ],
        ];
    }

    /** @return Plugin|null */
    public function find(string $slug): ?array
    {
        foreach ($this->all() as $plugin) {
            if ($plugin['slug'] === $slug) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * Active plugins that overlap with $slug.
     *
     * @param  list<string>  $activeSlugs
     * @return list<string>
     */
    public function conflicts(string $slug, array $activeSlugs): array
    {
        $groups = $this->find($slug)['groups'] ?? [];

        return array_values(array_filter($activeSlugs, function (string $other) use ($slug, $groups): bool {
            return $other !== $slug && array_intersect($groups, $this->find($other)['groups'] ?? []) !== [];
        }));
    }
}
