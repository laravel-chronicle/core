<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Exports\ExportManager;
use Chronicle\Exports\ExportSigner;
use Chronicle\Facades\Chronicle;
use Chronicle\Signing\KeyRing;
use Chronicle\Verification\ExportChainVerifier;
use Chronicle\Verification\ExportVerifier;
use Chronicle\Verification\VerificationFailure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->useEloquentDriver();

    $this->exportPaths = [];
});

afterEach(function () {
    foreach ($this->exportPaths as $path) {
        File::deleteDirectory($path);
    }
});

function exportPath(object $test): string
{
    $path = storage_path('chronicle-test-export-'.Str::uuid());
    $test->exportPaths[] = $path;

    return $path;
}

/**
 * @return list<array<string, mixed>>
 */
function exportedEntries(string $path): array
{
    return array_map(
        fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
        array_values(array_filter(explode("\n", (string) file_get_contents($path.'/entries.ndjson')))),
    );
}

function writeThreeStreams(): void
{
    for ($i = 1; $i <= 3; $i++) {
        recordInStream('tenant:1', "a.event{$i}");
        recordInStream('tenant:2', "b.event{$i}");
        recordInStream('default', "d.event{$i}");
    }
}

it('exports one stream with none of the other streams\' entries, and verifies it', function () {
    writeThreeStreams();

    $path = exportPath($this);

    $result = app(ExportManager::class)->export($path, 'tenant:1');

    $lines = exportedEntries($path);

    expect($result->entryCount)->toBe(3)
        ->and($result->stream)->toBe('tenant:1')
        ->and(array_map(fn (array $line) => $line['action'], $lines))->toBe(['a.event1', 'a.event2', 'a.event3'])
        ->and(collect($lines)->pluck('payload.stream')->unique()->all())->toBe(['tenant:1']);

    $verified = app(ExportVerifier::class)->verify($path);

    expect($verified->isValid())->toBeTrue()
        ->and($verified->stream())->toBe('tenant:1')
        ->and($verified->entryCount())->toBe(3);
});

it('records the stream in the manifest', function () {
    recordInStream('tenant:1');

    $path = exportPath($this);
    app(ExportManager::class)->export($path, 'tenant:1');

    $manifest = json_decode((string) file_get_contents($path.'/manifest.json'), true);

    expect($manifest['stream'])->toBe('tenant:1');
});

it('exports the default stream as before: only its entries, and no stream in its signed data', function () {
    writeThreeStreams();

    $path = exportPath($this);
    $result = app(ExportManager::class)->export($path);

    $lines = exportedEntries($path);

    expect($result->entryCount)->toBe(3)
        ->and($result->stream)->toBe('default')
        ->and(array_map(fn (array $line) => $line['action'], $lines))->toBe(['d.event1', 'd.event2', 'd.event3'])
        ->and(app(ExportVerifier::class)->verify($path)->isValid())->toBeTrue();
});

it('verifies a pre-stream export whose manifest has no stream', function () {
    writeThreeStreams();

    $path = exportPath($this);
    app(ExportManager::class)->export($path);

    $manifest = json_decode((string) file_get_contents($path.'/manifest.json'), true);
    unset($manifest['stream']);
    file_put_contents($path.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

    $result = app(ExportVerifier::class)->verify($path);

    expect($result->isValid())->toBeTrue()
        ->and($result->stream())->toBe('default');
});

it('fails an export whose manifest is changed to claim another stream', function (string $claimed) {
    writeThreeStreams();

    $path = exportPath($this);
    app(ExportManager::class)->export($path, 'tenant:1');

    $manifest = json_decode((string) file_get_contents($path.'/manifest.json'), true);
    $manifest['stream'] = $claimed;
    file_put_contents($path.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

    $result = app(ExportVerifier::class)->verify($path);

    expect($result->isValid())->toBeFalse()
        ->and($result->failureCode())->toBe(VerificationFailure::ChainInvalid->value);
})->with([
    'the default stream' => ['default'],
    'another stream' => ['tenant:2'],
]);

it('fails an export whose manifest drops the stream of a non-default export', function () {
    recordInStream('tenant:1');

    $path = exportPath($this);
    app(ExportManager::class)->export($path, 'tenant:1');

    $manifest = json_decode((string) file_get_contents($path.'/manifest.json'), true);
    unset($manifest['stream']);
    file_put_contents($path.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

    expect(app(ExportVerifier::class)->verify($path)->isValid())->toBeFalse();
});

it('fails an export that has an entry of another stream spliced in', function () {
    recordInStream('tenant:1', 'a.event1');
    recordInStream('tenant:2', 'b.event1');

    $one = exportPath($this);
    $two = exportPath($this);
    app(ExportManager::class)->export($one, 'tenant:1');
    app(ExportManager::class)->export($two, 'tenant:2');

    // Append tenant:2's entry to tenant:1's dataset.
    file_put_contents($one.'/entries.ndjson', file_get_contents($two.'/entries.ndjson'), FILE_APPEND);

    $result = app(ExportVerifier::class)->verify($one);

    expect($result->isValid())->toBeFalse();
});

it('rejects a manifest with an invalid stream name', function () {
    recordInStream('tenant:1');

    $path = exportPath($this);
    app(ExportManager::class)->export($path, 'tenant:1');

    $manifest = json_decode((string) file_get_contents($path.'/manifest.json'), true);
    $manifest['stream'] = 'not valid!';
    file_put_contents($path.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

    expect(app(ExportVerifier::class)->verify($path)->failureCode())->toBe(VerificationFailure::ManifestInvalid->value);
});

it('verifies a stream\'s chain from its own genesis', function () {
    writeThreeStreams();

    $path = exportPath($this);
    app(ExportManager::class)->export($path, 'tenant:2');

    $chain = app(ExportChainVerifier::class);

    expect($chain->verify($path.'/entries.ndjson', 'tenant:2'))->toBeTrue()
        ->and($chain->verify($path.'/entries.ndjson'))->toBeFalse()
        ->and($chain->verify($path.'/entries.ndjson', 'tenant:1'))->toBeFalse();
});

it('exports an empty stream as an empty dataset that verifies', function () {
    recordInStream('tenant:1');

    $path = exportPath($this);
    $result = app(ExportManager::class)->export($path, 'tenant:2');

    expect($result->isEmpty())->toBeTrue()
        ->and(app(ExportVerifier::class)->verify($path)->isValid())->toBeTrue();
});

it('exports a stream through the artisan command', function () {
    writeThreeStreams();

    $path = exportPath($this);

    $this->artisan('chronicle:export', ['path' => $path, '--stream' => 'tenant:1'])
        ->expectsOutputToContain('tenant:1')
        ->assertExitCode(0);

    $this->artisan('chronicle:verify-export', ['path' => $path])
        ->expectsOutputToContain('Stream: tenant:1')
        ->assertExitCode(0);

    expect(exportedEntries($path))->toHaveCount(3);
});

it('refuses an invalid stream name in the export command', function () {
    $this->artisan('chronicle:export', ['path' => exportPath($this), '--stream' => 'bad name'])
        ->expectsOutputToContain('not valid')
        ->assertExitCode(1);
});

it('signs the stream of a non-default export', function () {
    recordInStream('tenant:1');

    $path = exportPath($this);
    app(ExportManager::class)->export($path, 'tenant:1');

    $manifest = json_decode((string) file_get_contents($path.'/manifest.json'), true);
    $signature = json_decode((string) file_get_contents($path.'/signature.json'), true);

    $signed = ExportSigner::canonicalPayload(
        $manifest['dataset_hash'], $manifest['entry_count'], $manifest['first_entry_id'], $manifest['last_entry_id'], $manifest['chain_head'], 'tenant:1',
    );
    $unsigned = ExportSigner::canonicalPayload(
        $manifest['dataset_hash'], $manifest['entry_count'], $manifest['first_entry_id'], $manifest['last_entry_id'], $manifest['chain_head'],
    );

    $provider = app(KeyRing::class)->resolve($signature['algorithm'], $signature['key_id']);

    expect($provider->verify($signed, $signature['signature']))->toBeTrue()
        ->and($provider->verify($unsigned, $signature['signature']))->toBeFalse()
        ->and($signed)->toContain('"stream":"tenant:1"')
        ->and($unsigned)->not->toContain('stream');
});

it('verifies a stream export of a ledger that was written with the facade only', function () {
    Chronicle::stream('tenant:1')->record()->actor('system')->action('a.event')->subject(ref('ledger'))->commit();

    $path = exportPath($this);
    app(ExportManager::class)->export($path, 'tenant:1');

    expect(app(ExportVerifier::class)->verify($path)->isValid())->toBeTrue();
});

it('fails to export when every entry is in another stream, and writes nothing', function (array $options) {
    recordInStream('tenant:1');
    recordInStream('tenant:2');
    $path = exportPath($this);

    $this->artisan('chronicle:export', ['path' => $path, ...$options])
        ->expectsOutputToContain('Nothing was exported: the default stream has no entries, and 2 other stream(s) exist. Use --stream=<name>.')
        ->doesntExpectOutputToContain('completed successfully')
        ->assertExitCode(1);

    expect(File::exists($path))->toBeFalse();
})->with(['plain' => [[]], 'default named' => [['--stream' => 'default']]]);

it('fails to export a stream that does not exist, and writes nothing', function () {
    recordInStream('default');
    $path = exportPath($this);

    $this->artisan('chronicle:export', ['path' => $path, '--stream' => 'tenant:99'])
        ->expectsOutputToContain('Nothing was exported: stream [tenant:99] does not exist. Names are case-sensitive.')
        ->assertExitCode(1);

    expect(File::exists($path))->toBeFalse();
});

it('still exports an empty ledger and a stream whose entries were all pruned', function () {
    $this->artisan('chronicle:export', ['path' => exportPath($this)])
        ->expectsOutputToContain('Entries exported: 0')
        ->assertExitCode(0);

    recordInStream('default');
    recordInStream('tenant:1');
    Entry::query()->inStream('tenant:1')->toBase()->delete();

    $this->artisan('chronicle:export', ['path' => exportPath($this), '--stream' => 'tenant:1'])
        ->expectsOutputToContain('Entries exported: 0')
        ->assertExitCode(0);
});

it('fails to report on a stream with nothing recorded in it, and writes nothing', function (array $options, string $reason) {
    recordInStream('tenant:1');
    $path = exportPath($this).'.html';

    $this->artisan('chronicle:report', ['path' => $path, ...$options])
        ->expectsOutputToContain("Nothing was reported: $reason")
        ->doesntExpectOutputToContain('generated successfully')
        ->assertExitCode(1);

    expect(File::exists($path))->toBeFalse();
})->with([
    'plain' => [[], 'the default stream has no entries, and 1 other stream(s) exist. Use --stream=<name>.'],
    'unknown name' => [['--stream' => 'tenant:99'], 'stream [tenant:99] does not exist. Names are case-sensitive.'],
]);

it('still reports on an empty ledger', function () {
    $path = exportPath($this).'.html';

    $this->artisan('chronicle:report', ['path' => $path])
        ->expectsOutputToContain('Entries: 0')
        ->assertExitCode(0);

    File::delete($path);
});
