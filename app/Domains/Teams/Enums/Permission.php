<?php

declare(strict_types=1);

namespace App\Domains\Teams\Enums;

enum Permission: string
{
    case ManageBilling = 'manage_billing';
    case DeleteTeam = 'delete_team';
    case ManageMembers = 'manage_members';
    case ManageProviders = 'manage_providers';
    case ManageServers = 'manage_servers';
    /** Reboot/power, restart services and workers, handle alerts; never configuration. */
    case OperateServers = 'operate_servers';
    case ManageApplications = 'manage_applications';
    case Deploy = 'deploy';
    case ManageDomains = 'manage_domains';
    case ManageDatabases = 'manage_databases';
    case ViewResources = 'view_resources';

    public function label(): string
    {
        return match ($this) {
            self::ManageBilling => 'Manage Billing',
            self::DeleteTeam => 'Delete Team',
            self::ManageMembers => 'Manage Members',
            self::ManageProviders => 'Manage Cloud Providers',
            self::ManageServers => 'Manage Servers',
            self::OperateServers => 'Operate Servers',
            self::ManageApplications => 'Manage Sites & Apps',
            self::Deploy => 'Deploy Applications',
            self::ManageDomains => 'Manage Domains & SSL',
            self::ManageDatabases => 'Manage Databases',
            self::ViewResources => 'View Resources',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ManageBilling => 'Change subscription plans, payment methods, and view invoices.',
            self::DeleteTeam => 'Permanently delete the team and all of its resources.',
            self::ManageMembers => 'Invite teammates, change roles, customize privileges, and assign sites.',
            self::ManageProviders => 'Connect and remove DigitalOcean, Hetzner, and other cloud providers.',
            self::ManageServers => 'Create, resize, configure, and delete servers.',
            self::OperateServers => 'Reboot/power servers, restart services and workers, and handle alerts.',
            self::ManageApplications => 'Create, edit settings, manage environment variables, and delete sites.',
            self::Deploy => 'Trigger deployments, rollbacks, and runtime restarts.',
            self::ManageDomains => 'Attach custom domains, verify DNS records, and issue SSL certificates.',
            self::ManageDatabases => 'Create and delete databases, manage database users, and link apps.',
            self::ViewResources => 'Read-only access to assigned sites, servers, and logs.',
        };
    }

    /**
     * Permissions that can be granted via custom member privileges (owner-only billing/delete excluded for non-owners).
     *
     * @return list<self>
     */
    public static function delegatable(): array
    {
        return [
            self::ViewResources,
            self::Deploy,
            self::ManageApplications,
            self::ManageDomains,
            self::ManageDatabases,
            self::OperateServers,
            self::ManageServers,
            self::ManageProviders,
            self::ManageMembers,
        ];
    }
}
