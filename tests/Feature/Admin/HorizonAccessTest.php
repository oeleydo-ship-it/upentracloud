<?php

declare(strict_types=1);

use App\Models\User;

it('lets only super admins open the Horizon dashboard', function () {
    $this->actingAs(User::factory()->withPersonalTeam()->create())->get('/horizon')->assertForbidden();
    $this->actingAs(User::factory()->withPersonalTeam()->superAdmin()->create())->get('/horizon')->assertOk();
});
