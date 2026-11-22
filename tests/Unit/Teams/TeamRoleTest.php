<?php

declare(strict_types=1);

use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Enums\TeamRole;

it('maps the RBAC matrix', function (TeamRole $role, Permission $permission, bool $expected) {
    expect($role->can($permission))->toBe($expected);
})->with([
    [TeamRole::Owner, Permission::ManageBilling, true],
    [TeamRole::Owner, Permission::DeleteTeam, true],
    [TeamRole::Admin, Permission::ManageBilling, false],
    [TeamRole::Admin, Permission::DeleteTeam, false],
    [TeamRole::Admin, Permission::ManageMembers, true],
    [TeamRole::Admin, Permission::ManageProviders, true],
    [TeamRole::Admin, Permission::ManageServers, true],
    [TeamRole::Developer, Permission::ManageServers, false],
    [TeamRole::Developer, Permission::ManageMembers, false],
    [TeamRole::Developer, Permission::ManageApplications, true],
    [TeamRole::Developer, Permission::Deploy, true],
    [TeamRole::Developer, Permission::ManageDomains, true],
    [TeamRole::Developer, Permission::ManageDatabases, true],
    [TeamRole::Viewer, Permission::Deploy, false],
    [TeamRole::Viewer, Permission::ManageApplications, false],
    [TeamRole::Viewer, Permission::ViewResources, true],
]);

it('grants owners every permission', function () {
    foreach (Permission::cases() as $permission) {
        expect(TeamRole::Owner->can($permission))->toBeTrue();
    }
});
