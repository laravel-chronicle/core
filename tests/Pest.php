<?php

declare(strict_types=1);

use Chronicle\Auth\AuthEventRecorder;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Doctor\Doctor;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Entry\PendingEntry;
use Chronicle\Facades\Chronicle;
use Chronicle\Tests\Fakes\FakeSqsQueue;
use Chronicle\Tests\Fakes\FakeUser;
use Chronicle\Tests\Fakes\InMemoryUserProvider;
use Chronicle\Tests\Feature\UI\UiTestCase;
use Chronicle\Tests\TestCase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

pest()->extends(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in(__DIR__);

uses(UiTestCase::class)->in(__DIR__.'/Feature/UI');

/**
 * Like toBe(), but the keys of an associative array (nested ones too) may come
 * in any order. MySQL's json type stores object keys in its own order, so a
 * decoded column does not keep the order it was written in. Values are still
 * compared strictly, and a list keeps its order.
 */
expect()->extend('toBeInAnyKeyOrder', function (array $expected) {
    return $this->and(sortKeysDeep($this->value))->toBe(sortKeysDeep($expected));
});

/**
 * Sort the keys of every associative array in $value, at any depth.
 */
function sortKeysDeep(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $value = array_map(sortKeysDeep(...), $value);

    if (! array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

/**
 * Create a plain object reference for use as an actor / subject in tests.
 * DefaultReferenceResolver resolves any object with a public $id property.
 */
function ref(string $id): object
{
    $obj = new stdClass;
    $obj->id = $id;

    return $obj;
}

/**
 * Record one entry and create a checkpoint anchoring it. Used by anchoring tests.
 * The caller must enable the eloquent driver first (e.g. $this->useEloquentDriver()).
 */
function makeAnchorCheckpoint(): Checkpoint
{
    Chronicle::record()->actor(ref('a'))->action('anchor.one')->subject(ref('s'))->commit();

    return app(CheckpointCreator::class)->create();
}

/**
 * Record one entry in a named stream. The caller must enable the eloquent
 * driver first (e.g. $this->useEloquentDriver()).
 */
/**
 * Drop the (stream, created_at) index of the entries, which the streams migration
 * cannot roll back its column from while it exists: rollbacks run newest first.
 */
function dropEntryDateIndex(): void
{
    /** @var Migration $migration */
    $migration = require __DIR__.'/../database/migrations/2026_06_06_000010_add_stream_created_at_index_to_chronicle_entries.php';

    $migration->down();
}

function recordInStream(string $stream, string $action = 'stream.event', string $subject = 'ledger'): void
{
    Chronicle::stream($stream)->record()->actor('system')->action($action)->subject(ref($subject))->commit();
}

function makePolicyPending(): PendingEntry
{
    return new PendingEntry([
        'id' => '01J2Q5M2M8M0P0X2A9BTD3M7D1',
        'actor_type' => 'App\\Models\\User',
        'actor_id' => '42',
        'action' => 'order.placed',
        'subject_type' => 'App\\Models\\Order',
        'subject_id' => '7',
        'metadata' => [],
        'context' => [],
        'diff' => null,
        'tags' => [],
        'correlation_id' => null,
        'created_at' => Carbon::parse('2026-01-01 00:00:00', 'UTC'),
    ]);
}

function validEntryPayload(): array
{
    return [
        'id' => Str::ulid()->toString(),
        'actor_type' => 'App\\Models\\User',
        'actor_id' => '1',
        'action' => 'order.placed',
        'subject_type' => 'App\\Models\\Order',
        'subject_id' => '42',
        'payload' => ['action' => 'order.placed'],
        'payload_hash' => hash('sha256', '{}'),
        'chain_hash' => null,
        'metadata' => [],
        'context' => [],
        'diff' => null,
        'tags' => [],
        'correlation_id' => null,
        'checkpoint_id' => null,
        'created_at' => Carbon::now(),
    ];
}

function seedUiEntries(int $count = 5): void
{
    for ($i = 1; $i <= $count; $i++) {
        DB::table(
            config('chronicle.tables.entries', 'chronicle_entries')
        )->insert([
            'id' => Str::ulid()->toString(),
            'actor_type' => 'App\\Models\\User',
            'actor_id' => (string) $i,
            'action' => $i % 2 === 0 ? 'invoice.sent' : 'invoice.created',
            'subject_type' => 'App\\Models\\Invoice',
            'subject_id' => (string) $i,
            'payload' => json_encode(['action' => 'invoice.created'], JSON_THROW_ON_ERROR),
            'payload_hash' => hash('sha256', '{}'),
            'chain_hash' => hash('sha256', (string) $i),
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'context' => json_encode([], JSON_THROW_ON_ERROR),
            'tags' => json_encode($i % 3 === 0 ? ['billing'] : [], JSON_THROW_ON_ERROR),
            'diff' => json_encode(null, JSON_THROW_ON_ERROR),
            'correlation_id' => null,
            'checkpoint_id' => null,
            'sequence' => $i,
            'created_at' => now()->subMinutes($i)->toDateTimeString(),
        ]);
    }
}

/**
 * Resolve the SQS message options Laravel would send for the given job and queue.
 *
 * Pass $queue as null to push without an explicit queue name, in which case SQS
 * resolves $connectionDefault - the `queue` key of the connection config.
 *
 * @return array<string, string>
 */
function sqsOptionsFor(object $job, ?string $queue, string $connectionDefault = 'default'): array
{
    return (new FakeSqsQueue($connectionDefault))->getQueueableOptions($job, $queue, '{}');
}

/**
 * Two accounts the `web` guard can sign in, both with the password `secret-pw`:
 * a@example.com (id 1) and b@example.com (id 2).
 *
 * @return array{FakeUser, FakeUser}
 */
function authUsers(): array
{
    $users = array_map(
        fn (int $id, string $email) => (new FakeUser)->forceFill(['id' => $id, 'email' => $email, 'password' => 'secret-pw']),
        [1, 2],
        ['a@example.com', 'b@example.com'],
    );

    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
        'auth.providers.users' => ['driver' => 'memory'],
    ]);
    Auth::provider('memory', fn () => new InMemoryUserProvider($users));

    return $users;
}

/**
 * Turn on auth event recording the way the service provider does at boot.
 *
 * @param  array<string, mixed>  $config
 */
function recordAuthEvents(array $config = []): void
{
    config(['chronicle.auth_events' => ['enabled' => true, ...$config]]);

    Event::subscribe(AuthEventRecorder::class);
}

/**
 * What chronicle:doctor finds in one group, as "status: message".
 *
 * @return list<string>
 */
function doctorResults(string $group, int $maxAgeDays = 7): array
{
    return array_map(
        fn (DoctorResult $result) => "{$result->status->value}: $result->message",
        app(Doctor::class)->run($maxAgeDays)[$group] ?? [],
    );
}

/**
 * The fixes it gives there.
 *
 * @return list<string|null>
 */
function doctorFixes(string $group, int $maxAgeDays = 7): array
{
    return array_map(fn (DoctorResult $result) => $result->fix, app(Doctor::class)->run($maxAgeDays)[$group] ?? []);
}
