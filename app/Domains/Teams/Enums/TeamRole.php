<?php

declare(strict_types=1);

namespace App\Domains\Teams\Enums;

/**
 * Team roles and the RBAC matrix from the design spec (§4.3).
 */
enum TeamRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Developer = 'developer';
    case Operator = 'operator';
    case Viewer = 'viewer';

    public function can(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /**
     * @return list<Permission>
     */
    public function permissions(): array
    {
        $developer = [
            Permission::ManageApplications,
            Permission::Deploy,
            Permission::ManageDomains,
            Permission::ManageDatabases,
            Permission::ViewResources,
        ];

        return match ($this) {
            self::Owner => Permission::cases(),
            self::Admin => [Permission::ManageMembers, Permission::ManageProviders, Permission::ManageServers, Permission::OperateServers, ...$developer],
            self::Developer => $developer,
            self::Operator => [Permission::OperateServers, Permission::Deploy, Permission::ViewResources],
            self::Viewer => [Permission::ViewResources],
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * Roles that can be given through an invitation or a role change (never owner).
     *
     * @return list<self>
     */
    public static function assignable(): array
    {
        return [self::Admin, self::Developer, self::Operator, self::Viewer];
    }
}
