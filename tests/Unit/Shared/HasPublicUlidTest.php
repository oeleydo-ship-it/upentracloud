<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TestUlidModel;

beforeEach(function () {
    Schema::dropIfExists('test_ulid_models');
    Schema::create('test_ulid_models', function (Blueprint $table) {
        $table->id();
        $table->ulid('ulid')->unique();
        $table->string('name');
        $table->timestamps();
    });
});

afterEach(fn () => Schema::dropIfExists('test_ulid_models'));

it('assigns a ulid on create and routes by it', function () {
    $model = TestUlidModel::create(['name' => 'x']);

    expect($model->ulid)->toBeString()->toHaveLength(26)
        ->and($model->getRouteKeyName())->toBe('ulid');
});

it('keeps an explicitly provided ulid', function () {
    $model = TestUlidModel::create(['name' => 'x', 'ulid' => '01JDKZ6Q3W7Y8Z9A0B1C2D3E4F']);

    expect($model->ulid)->toBe('01JDKZ6Q3W7Y8Z9A0B1C2D3E4F');
});
