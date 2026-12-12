<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Entry\Entry;
use Chronicle\Verification\VerificationRun;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->useEloquentDriver();
});

function writeTwoTenants(): void
{
    for ($i = 1; $i <= 3; $i++) {
        recordInStream('tenant:1', "a.event{$i}");
        recordInStream('tenant:2', "b.event{$i}");
    }
}

it('verifies the default stream only on a plain run, and says other streams exist', function () {
    recordInStream('default');
    writeTwoTenants();

    // Corrupt a tenant stream: a plain run does not look at it.
    DB::table('chronicle_entries')->where('stream', 'tenant:1')->where('sequence', 2)->update(['payload_hash' => str_repeat('0', 64)]);

    $this->artisan('chronicle:verify')
        ->expectsOutputToContain('Verifying the default stream only; 2 other stream(s) exist')
        ->expectsOutput('Ledger integrity OK')
        ->assertExitCode(0);
});

it('says nothing about streams on a ledger that has none', function () {
    recordInStream('default');

    $this->artisan('chronicle:verify')
        ->doesntExpectOutputToContain('stream')
        ->assertExitCode(0);
});

it('fails a plain run when every entry is in another stream', function (array $options) {
    writeTwoTenants();

    $this->artisan('chronicle:verify', $options)
        ->expectsOutputToContain('Nothing was verified: the default stream has no entries, and 2 other stream(s) exist. Use --stream=<name> or --all-streams.')
        ->doesntExpectOutputToContain('integrity OK')
        ->assertExitCode(1);

    expect(VerificationRun::query()->count())->toBe(0);
})->with([
    'full' => [[]],
    'resume' => [['--resume' => true]],
    'checkpoints only' => [['--checkpoints-only' => true]],
    'since the last checkpoint' => [['--since-last-checkpoint' => true]],
    'default named' => [['--stream' => 'default']],
]);

it('fails for a stream that does not exist', function (string $recorded) {
    recordInStream($recorded);

    $this->artisan('chronicle:verify', ['--stream' => 'tenant:99'])
        ->expectsOutputToContain('Nothing was verified: stream [tenant:99] does not exist')
        ->doesntExpectOutputToContain('integrity OK')
        ->assertExitCode(1);

    expect(VerificationRun::query()->count())->toBe(0);
})->with(['default', 'tenant:9', 'Tenant:99']);

it('passes on a ledger nothing was recorded in', function (array $options) {
    $this->artisan('chronicle:verify', $options)
        ->expectsOutput('Ledger integrity OK')
        ->assertExitCode(0);
})->with(['plain' => [[]], 'default named' => [['--stream' => 'default']]]);

it('passes on a stream whose entries were all pruned', function (string $stream, array $options) {
    recordInStream('default');
    recordInStream('tenant:1');
    Entry::query()->inStream($stream)->toBase()->delete();

    $this->artisan('chronicle:verify', $options)
        ->expectsOutput('Ledger integrity OK')
        ->assertExitCode(0);
})->with([
    'default' => ['default', []],
    'a named one' => ['tenant:1', ['--stream' => 'tenant:1']],
]);

it('verifies a stream that has entries but is missing from the registry', function (string $stream, array $options) {
    recordInStream('default');
    recordInStream('tenant:1');
    DB::table('chronicle_streams')->where('stream', $stream)->delete();

    $this->artisan('chronicle:verify', $options)
        ->expectsOutputToContain('Entries checked: 1')
        ->assertExitCode(0);
})->with([
    'default' => ['default', []],
    'a named one' => ['tenant:1', ['--stream' => 'tenant:1']],
]);

it('verifies one stream with --stream', function () {
    writeTwoTenants();

    $this->artisan('chronicle:verify', ['--stream' => 'tenant:2'])
        ->expectsOutput('Ledger integrity OK')
        ->expectsOutputToContain('Entries checked: 3')
        ->assertExitCode(0);
});

it('fails --stream for the stream that was tampered with, and not for the other', function () {
    writeTwoTenants();

    DB::table('chronicle_entries')->where('stream', 'tenant:1')->where('sequence', 2)->update(['payload_hash' => str_repeat('0', 64)]);

    $this->artisan('chronicle:verify', ['--stream' => 'tenant:1'])
        ->expectsOutput('Integrity violation detected.')
        ->assertExitCode(1);

    $this->artisan('chronicle:verify', ['--stream' => 'tenant:2'])
        ->expectsOutput('Ledger integrity OK')
        ->assertExitCode(0);
});

it('verifies every stream with --all-streams and reports them one by one', function () {
    recordInStream('default');
    writeTwoTenants();

    $this->artisan('chronicle:verify', ['--all-streams' => true])
        ->expectsOutputToContain('Stream [default]')
        ->expectsOutputToContain('Stream [tenant:1]')
        ->expectsOutputToContain('Stream [tenant:2]')
        ->expectsOutput('All 3 stream(s) verified.')
        ->assertExitCode(0);
});

it('names the failed stream with --all-streams and still checks the others', function () {
    recordInStream('default');
    writeTwoTenants();

    DB::table('chronicle_entries')->where('stream', 'tenant:1')->where('sequence', 2)->update(['payload_hash' => str_repeat('0', 64)]);

    $this->artisan('chronicle:verify', ['--all-streams' => true])
        ->expectsOutputToContain('Stream [tenant:2]')
        ->expectsOutput('1 of 3 stream(s) failed verification: tenant:1')
        ->assertExitCode(1);
});

it('verifies the empty default stream when --all-streams meets an empty ledger', function () {
    $this->artisan('chronicle:verify', ['--all-streams' => true])
        ->expectsOutput('All 1 stream(s) verified.')
        ->assertExitCode(0);
});

it('refuses --stream together with --all-streams', function () {
    $this->artisan('chronicle:verify', ['--stream' => 'tenant:1', '--all-streams' => true])
        ->expectsOutputToContain('either --stream or --all-streams')
        ->assertExitCode(1);
});

it('refuses an invalid stream name', function () {
    $this->artisan('chronicle:verify', ['--stream' => 'bad name'])
        ->expectsOutputToContain('not valid')
        ->assertExitCode(1);
});

it('creates a checkpoint for a stream', function () {
    writeTwoTenants();

    $this->artisan('chronicle:checkpoint', ['--stream' => 'tenant:1'])
        ->expectsOutputToContain('Stream: tenant:1')
        ->assertExitCode(0);

    expect(Checkpoint::query()->inStream('tenant:1')->count())->toBe(1)
        ->and(Checkpoint::query()->inStream('tenant:2')->count())->toBe(0)
        ->and(Checkpoint::query()->inStream('default')->count())->toBe(0);
});

it('creates a checkpoint for every stream with --all-streams', function () {
    recordInStream('default');
    writeTwoTenants();

    $this->artisan('chronicle:checkpoint', ['--all-streams' => true])->assertExitCode(0);

    expect(Checkpoint::query()->orderBy('stream')->pluck('stream')->all())->toBe(['default', 'tenant:1', 'tenant:2']);
});

it('fails to checkpoint a stream without entries', function () {
    $this->artisan('chronicle:checkpoint', ['--stream' => 'tenant:7'])
        ->expectsOutputToContain('stream [tenant:7] is empty')
        ->assertExitCode(1);
});

it('verifies a stream incrementally from its last checkpoint', function () {
    writeTwoTenants();

    $this->artisan('chronicle:checkpoint', ['--stream' => 'tenant:1'])->assertExitCode(0);
    recordInStream('tenant:1', 'a.after');

    $this->artisan('chronicle:verify', ['--stream' => 'tenant:1', '--since-last-checkpoint' => true])
        ->expectsOutputToContain('Records checked: 1')
        ->assertExitCode(0);
});

it('falls back to the full walk of a stream without checkpoints', function () {
    writeTwoTenants();

    $this->artisan('chronicle:checkpoint', ['--stream' => 'tenant:1'])->assertExitCode(0);

    // tenant:2 has no checkpoint of its own; tenant:1's must not count for it.
    $this->artisan('chronicle:verify', ['--stream' => 'tenant:2', '--since-last-checkpoint' => true])
        ->expectsOutput('No checkpoints exist; falling back to full verification.')
        ->assertExitCode(0);
});

it('verifies the checkpoint chain of one stream', function () {
    writeTwoTenants();

    $this->artisan('chronicle:checkpoint', ['--stream' => 'tenant:1'])->assertExitCode(0);

    $this->artisan('chronicle:verify', ['--stream' => 'tenant:1', '--checkpoints-only' => true])
        ->expectsOutputToContain('Records checked: 1')
        ->assertExitCode(0);
});

it('refuses a from-checkpoint that belongs to another stream', function () {
    writeTwoTenants();

    $this->artisan('chronicle:checkpoint', ['--stream' => 'tenant:2'])->assertExitCode(0);
    $other = Checkpoint::query()->inStream('tenant:2')->firstOrFail();

    $this->artisan('chronicle:verify', ['--stream' => 'tenant:1', '--from-checkpoint' => $other->id])
        ->expectsOutputToContain('not found in stream [tenant:1]')
        ->assertExitCode(1);
});

it('verifies an entry range inside a stream by the ULIDs of its entries', function () {
    writeTwoTenants();

    $entries = Entry::query()->inStream('tenant:1')->orderBy('sequence')->get();

    $this->artisan('chronicle:verify', ['--stream' => 'tenant:1', '--from' => $entries[0]->id, '--to' => $entries[2]->id])
        ->expectsOutputToContain('Records checked: 3')
        ->assertExitCode(0);

    $foreign = Entry::query()->inStream('tenant:2')->firstOrFail();

    $this->artisan('chronicle:verify', ['--stream' => 'tenant:1', '--from' => $foreign->id, '--to' => $entries[2]->id])
        ->expectsOutputToContain('not found')
        ->assertExitCode(1);
});

it('keeps the resume progress of each stream apart', function () {
    writeTwoTenants();

    $this->artisan('chronicle:checkpoint', ['--all-streams' => true])->assertExitCode(0);
    $this->artisan('chronicle:verify', ['--stream' => 'tenant:1'])->assertExitCode(0);

    $run = VerificationRun::query()->firstOrFail();

    expect($run->stream)->toBe('tenant:1')
        ->and($run->last_checkpoint_id)->toBe(Checkpoint::query()->inStream('tenant:1')->value('id'));

    // tenant:2 never ran: resuming it has no previous run, so it walks in full.
    $this->artisan('chronicle:verify', ['--stream' => 'tenant:2', '--resume' => true])
        ->expectsOutput('Resume found no previous run; running full verification.')
        ->assertExitCode(0);
});

it('reports on one stream', function () {
    writeTwoTenants();

    $path = storage_path('chronicle-test-report-'.uniqid().'.html');

    $this->artisan('chronicle:report', ['path' => $path, '--stream' => 'tenant:1'])
        ->expectsOutputToContain('Stream: tenant:1')
        ->expectsOutputToContain('Entries: 3')
        ->assertExitCode(0);

    $html = (string) file_get_contents($path);
    @unlink($path);

    expect($html)->toContain('&quot;stream&quot;:&quot;tenant:1&quot;')
        ->and($html)->toContain('<th class="label">Stream</th>');
});

it('keeps the default stream report free of any stream', function () {
    recordInStream('default');
    writeTwoTenants();

    $path = storage_path('chronicle-test-report-'.uniqid().'.html');

    $this->artisan('chronicle:report', ['path' => $path])->expectsOutputToContain('Entries: 1')->assertExitCode(0);

    $html = (string) file_get_contents($path);
    @unlink($path);

    expect($html)->not->toContain('&quot;stream&quot;')
        ->and($html)->not->toContain('<th class="label">Stream</th>');
});

it('shows stats per stream', function () {
    recordInStream('default');
    writeTwoTenants();
    recordInStream('tenant:2', 'b.extra');

    $this->artisan('chronicle:stats', ['--stream' => 'tenant:2', '--json' => true])
        ->expectsOutputToContain('"total_entries": 4')
        ->assertExitCode(0);

    $this->artisan('chronicle:stats', ['--json' => true, '--by-stream' => true])
        ->expectsOutputToContain('"tenant:2": 4')
        ->assertExitCode(0);
});
