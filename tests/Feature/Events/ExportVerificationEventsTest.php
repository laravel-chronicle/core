<?php

declare(strict_types=1);

use Chronicle\Events\ExportVerificationFailed;
use Chronicle\Events\ExportVerificationPassed;
use Chronicle\Exports\ExportManager;
use Chronicle\Signing\KeyRing;
use Chronicle\Support\CanonicalPayloadSerializer;
use Chronicle\Tests\Fakes\ExtendedExportVerifier;
use Chronicle\Verification\ExportVerifier;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->useEloquentDriver();
    recordInStream('default');
    recordInStream('tenant:1');
    recordInStream('tenant:1');

    $this->path = storage_path('chronicle-test-export-'.Str::uuid());
});

afterEach(fn () => File::deleteDirectory($this->path));

function breakExport(string $path): void
{
    $manifest = json_decode(File::get("$path/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    $manifest['dataset_hash'] = str_repeat('0', 64);
    File::put("$path/manifest.json", json_encode($manifest, JSON_THROW_ON_ERROR));
}

/**
 * The export events fired while $verify ran.
 *
 * @return list<ExportVerificationPassed|ExportVerificationFailed>
 */
function exportEventsOf(Closure $verify): array
{
    Event::fake([ExportVerificationPassed::class, ExportVerificationFailed::class]);

    $verify();

    return [
        ...Event::dispatched(ExportVerificationPassed::class)->map(fn (array $args) => $args[0])->values()->all(),
        ...Event::dispatched(ExportVerificationFailed::class)->map(fn (array $args) => $args[0])->values()->all(),
    ];
}

it('fires when an export passes', function (string $stream, int $count) {
    $export = app(ExportManager::class)->export($this->path, $stream);

    $events = exportEventsOf(fn () => app(ExportVerifier::class)->verify($this->path));

    expect($events)->toEqual([
        new ExportVerificationPassed(
            path: $this->path,
            stream: $stream,
            entryCount: $count,
            datasetHash: $export->datasetHash,
            chainHead: $export->chainHead,
        ),
    ])->and(unserialize(serialize($events)))->toEqual($events);
})->with([['default', 1], ['tenant:1', 2]]);

it('fires when an export fails', function () {
    app(ExportManager::class)->export($this->path);
    breakExport($this->path);

    $events = exportEventsOf(fn () => app(ExportVerifier::class)->verify($this->path));

    expect($events)->toEqual([
        new ExportVerificationFailed(path: $this->path, failureCode: 'dataset_hash_mismatch'),
    ])->and(unserialize(serialize($events)))->toEqual($events);
});

it('fires when there is no export at the path', function () {
    expect(exportEventsOf(fn () => app(ExportVerifier::class)->verify($this->path)))->toEqual([
        new ExportVerificationFailed(path: $this->path, failureCode: 'entries_missing'),
    ]);
});

it('fires once for chronicle:verify-export', function (bool $broken, int $exitCode, string $event) {
    app(ExportManager::class)->export($this->path);

    if ($broken) {
        breakExport($this->path);
    }

    $events = exportEventsOf(fn () => $this->artisan('chronicle:verify-export', ['path' => $this->path])->assertExitCode($exitCode)->run());

    expect($events)->toHaveCount(1)->and($events[0])->toBeInstanceOf($event);
})->with([
    'pass' => [false, 0, ExportVerificationPassed::class],
    'fail' => [true, 1, ExportVerificationFailed::class],
]);

it('fires nothing for an export verified without events', function () {
    app(ExportManager::class)->export($this->path);

    $events = exportEventsOf(function () {
        $verifier = app(ExportVerifier::class);

        expect($verifier->withoutEvents()->verify($this->path)->isValid())->toBeTrue();
        breakExport($this->path);
        expect($verifier->withoutEvents()->verify($this->path)->isValid())->toBeFalse();

        // The shared one still fires.
        $verifier->verify($this->path);
    });

    expect($events)->toHaveCount(1);
});

it('returns the result of an export when a listener throws', function () {
    Exceptions::fake();
    Event::listen(fn (ExportVerificationPassed $event) => throw new RuntimeException('webhook down'));
    app(ExportManager::class)->export($this->path);

    expect(app(ExportVerifier::class)->verify($this->path)->isValid())->toBeTrue();

    Exceptions::assertReported(RuntimeException::class);
});

it('keeps the class of an extended verifier without events', function () {
    $verifier = new ExtendedExportVerifier(app(KeyRing::class), app(CanonicalPayloadSerializer::class));

    expect($verifier->withoutEvents())->toBeInstanceOf(ExtendedExportVerifier::class)
        ->and($verifier->withoutEvents()->withoutEvents())->toBeInstanceOf(ExtendedExportVerifier::class);
});
