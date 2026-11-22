<?php

declare(strict_types=1);

use App\Domains\Shared\DomainServiceProvider;
use Illuminate\Support\Facades\Gate;
use Tests\Support\TestUlidModel;

interface FakeDomainContract {}
final class FakeDomainImpl implements FakeDomainContract {}
final class FakeDomainPolicy {}

it('registers scoped bindings and policies', function () {
    $provider = new class($this->app) extends DomainServiceProvider
    {
        protected array $scopedBindings = [FakeDomainContract::class => FakeDomainImpl::class];

        protected array $policies = [TestUlidModel::class => FakeDomainPolicy::class];
    };

    $this->app->register($provider);

    expect(app(FakeDomainContract::class))->toBeInstanceOf(FakeDomainImpl::class)
        ->and(app(FakeDomainContract::class))->toBe(app(FakeDomainContract::class))
        ->and(Gate::getPolicyFor(TestUlidModel::class))->toBeInstanceOf(FakeDomainPolicy::class);
});
