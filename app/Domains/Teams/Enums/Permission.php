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
}
