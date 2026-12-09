<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

it('sends guests from / to the login page', function (): void {
    $this->get('/')->assertRedirect(route('login'));
});

it('sends signed-in users from / to their dashboard', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertRedirect(route('dashboard'));
});

it('still sends / to the installer before Upentra is installed', function (): void {
    config(['install.assume_installed' => false]);
    Storage::fake('local'); // no install marker on disk

    $this->get('/')->assertRedirect('/install');
});

it('tells the login page whether registration is open', function (): void {
    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/login')
            ->where('canRegister', true));
});
