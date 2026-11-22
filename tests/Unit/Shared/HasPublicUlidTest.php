<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\TestUlidModel;

uses(RefreshDatabase::class);

it('assigns a ulid on create and routes by it', function () {
    $model = TestUlidModel::create(['name' => 'x']);

    expect($model->ulid)->toBeString()->toHaveLength(26)
        ->and($model->getRouteKeyName())->toBe('ulid');
});

it('keeps an explicitly provided ulid', function () {
    $model = TestUlidModel::create(['name' => 'x', 'ulid' => '01JDKZ6Q3W7Y8Z9A0B1C2D3E4F']);

    expect($model->ulid)->toBe('01JDKZ6Q3W7Y8Z9A0B1C2D3E4F');
});

it('assigns a ulid even when events are faked', function () {
    Event::fake();

    expect(TestUlidModel::create(['name' => 'x'])->ulid)->toHaveLength(26);
});

it('does not overwrite the ulid of a model loaded from the database', function () {
    $created = TestUlidModel::create(['name' => 'x']);

    expect(TestUlidModel::query()->findOrFail($created->id)->ulid)->toBe($created->ulid)
        ->and(TestUlidModel::query()->findOrFail($created->id)->isDirty())->toBeFalse();
});
