<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Tests\Fakes\FakeUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->useEloquentDriver();

    Schema::create('fake_users', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
        $table->string('email')->nullable();
        $table->string('password')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('fake_users');
});

it('filters the ledger by stream and shows the stream of an entry', function () {
    recordInStream('tenant:1', 'a.visible');
    recordInStream('tenant:2', 'b.hidden');

    $response = $this->actingAs(FakeUser::create(['name' => 'Admin']))->get('/chronicle?stream=tenant:1');

    $response->assertOk()->assertSee('a.visible')->assertDontSee('b.hidden');

    $entry = Entry::query()->inStream('tenant:1')->firstOrFail();

    $this->actingAs(FakeUser::first())->get('/chronicle/entries/'.$entry->id)->assertOk()->assertSee('tenant:1');
});
