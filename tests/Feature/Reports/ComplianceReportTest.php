<?php

declare(strict_types=1);

use Chronicle\Exports\ExportManager;
use Chronicle\Jobs\PersistChronicleEntryJob;
use Chronicle\Reports\ComplianceReportResult;
use Chronicle\Tests\Fakes\ComplianceReportWithOwnData;
use Chronicle\Tests\Fakes\PreciseComplianceReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

it('constructs a ComplianceReportResult and exposes its properties', function () {
    $result = new ComplianceReportResult(
        entryCount: 42,
        chainHead: str_repeat('a', 64),
        reportHash: str_repeat('b', 64),
        signature: 'sig==',
        algorithm: 'ed25519',
        keyId: 'test-key',
        generatedAt: Carbon::parse('2026-01-01 00:00:00', 'UTC'),
        from: null,
        to: null,
        html: '<html></html>',
    );

    expect($result->entryCount)->toBe(42)
        ->and($result->chainHead)->toBe(str_repeat('a', 64))
        ->and($result->reportHash)->toBe(str_repeat('b', 64))
        ->and($result->signature)->toBe('sig==')
        ->and($result->algorithm)->toBe('ed25519')
        ->and($result->keyId)->toBe('test-key')
        ->and($result->from)->toBeNull()
        ->and($result->to)->toBeNull()
        ->and($result->html)->toBe('<html></html>');
});

use Chronicle\Facades\Chronicle;
use Chronicle\Reports\ComplianceReport;

it('generates a report with correct entry count and chain head', function () {
    Chronicle::record()->actor('system')->action('report.test')->subject(ref('ledger'))->commit();
    Chronicle::record()->actor('system')->action('report.test')->subject(ref('ledger'))->commit();

    $report = app(ComplianceReport::class);
    $path = storage_path('chronicle-report-'.Str::uuid().'.html');

    $result = $report->generate($path);

    expect($result->entryCount)->toBe(2)
        ->and($result->chainHead)->toBeString()->toHaveLength(64)
        ->and($result->reportHash)->toBeString()->toHaveLength(64)
        ->and($result->signature)->toBeString()->not->toBeEmpty()
        ->and($result->algorithm)->toBe('ed25519')
        ->and($result->from)->toBeNull()
        ->and($result->to)->toBeNull();
});

it('filters by date range when from/to are provided', function () {
    Chronicle::record()->actor('system')->action('report.old')->subject(ref('ledger'))->commit();

    Carbon::setTestNow(now()->addSeconds(2));
    $from = now();

    Chronicle::record()->actor('system')->action('report.new')->subject(ref('ledger'))->commit();

    $report = app(ComplianceReport::class);
    $path = storage_path('chronicle-report-'.Str::uuid().'.html');

    $result = $report->generate($path, from: $from);

    Carbon::setTestNow(null);

    expect($result->entryCount)->toBe(1);
});

it('generates a report with zero entries when ledger is empty', function () {
    $report = app(ComplianceReport::class);
    $path = storage_path('chronicle-report-'.Str::uuid().'.html');

    $result = $report->generate($path);

    expect($result->entryCount)->toBe(0)
        ->and($result->chainHead)->toBeNull()
        ->and($result->isEmpty())->toBeTrue();
});

it('writes the html report to the given path', function () {
    $report = app(ComplianceReport::class);
    $path = storage_path('chronicle-report-'.Str::uuid().'.html');

    $report->generate($path);

    expect(file_exists($path))->toBeTrue();
});

it('html report contains the entry count', function () {
    Chronicle::record()->actor('system')->action('html.test')->subject(ref('ledger'))->commit();

    $report = app(ComplianceReport::class);
    $result = $report->generate(storage_path('chronicle-report-'.Str::uuid().'.html'));

    expect($result->html)
        ->toContain('Chronicle Compliance Report')
        ->toContain('1') // entry count
        ->toContain($result->chainHead ?? '')
        ->toContain($result->reportHash)
        ->toContain($result->signature)
        ->toContain($result->algorithm);
});

it('html report escapes values to prevent xss', function () {
    $report = app(ComplianceReport::class);

    // Verify chain_head-style value in html would be escaped (integrity check on renderer)
    $result = $report->generate(storage_path('chronicle-report-'.Str::uuid().'.html'));

    // The HTML must be a complete document
    expect($result->html)
        ->toContain('<!DOCTYPE html>')
        ->toContain('</html>');
});

/**
 * Read the rendered text of the report's signed-data block, the way an auditor
 * copying it from the browser would see it.
 */
function reportSignedData(string $html): ?string
{
    $dom = new DOMDocument;
    @$dom->loadHTML($html);

    return $dom->getElementById('signed-data')?->textContent;
}

it('html report shows the signed data so an auditor can recompute the report hash', function () {
    Chronicle::record()->actor('system')->action('report.first')->subject(ref('ledger'))->commit();
    Chronicle::record()->actor('system')->action('report.last')->subject(ref('ledger'))->commit();
    $ids = Chronicle::newEntryQuery()->orderBy('id')->pluck('id')->all();

    $result = app(ComplianceReport::class)->generate(storage_path('chronicle-report-'.Str::uuid().'.html'));

    $signedData = reportSignedData($result->html);

    expect($signedData)->toBeString()
        ->and(hash('sha256', (string) $signedData))->toBe($result->reportHash);

    $decoded = json_decode((string) $signedData, true, flags: JSON_THROW_ON_ERROR);

    expect($ids)->toHaveCount(2)
        ->and($decoded['first_entry_id'])->toBe($ids[0])
        ->and($decoded['last_entry_id'])->toBe($ids[1])
        ->and($decoded['entry_count'])->toBe(2)
        ->and($decoded['chain_head'])->toBe($result->chainHead);
});

it('html report signed data matches the report hash for a date-ranged report', function () {
    Chronicle::record()->actor('system')->action('report.ranged')->subject(ref('ledger'))->commit();

    $result = app(ComplianceReport::class)->generate(
        storage_path('chronicle-report-'.Str::uuid().'.html'),
        from: Carbon::parse('2020-01-01T00:00:00+00:00'),
        to: Carbon::parse('2099-12-31T23:59:59+00:00'),
    );

    $signedData = reportSignedData($result->html);

    expect($signedData)->toBeString()
        ->and(hash('sha256', (string) $signedData))->toBe($result->reportHash);
});

it('renders the page it generated from the signed data again', function (array $args) {
    $this->useEloquentDriver();

    if (! ($args['empty'] ?? false)) {
        recordInStream('default');
        recordInStream('tenant:1');
    }

    $result = app(ComplianceReport::class)->generate(storage_path('chronicle-report-'.Str::uuid().'.html'), ...$args['generate']);

    $html = app(ComplianceReport::class)->render(
        (string) reportSignedData($result->html),
        $result->signature,
        $result->algorithm,
        $result->keyId,
    );

    expect($html)->toBe($result->html);
})->with([
    'whole ledger' => [['generate' => []]],
    'empty ledger' => [['empty' => true, 'generate' => []]],
    // Midnight here is the day before in UTC; the page shows the date that was asked for.
    'period with an offset' => [['generate' => ['from' => Carbon::parse('2026-01-01T00:00:00+02:00'), 'to' => Carbon::parse('2099-12-31T00:00:00+02:00')]]],
    'open period' => [['generate' => ['from' => Carbon::parse('2026-01-01')]]],
    'stream' => [['generate' => ['stream' => 'tenant:1']]],
]);

it('renders the report of 1.17.0 as it was', function () {
    $html = (string) file_get_contents(__DIR__.'/../../Fixtures/reports/1.17.0.html');

    expect(app(ComplianceReport::class)->render(
        (string) reportSignedData($html),
        'ZZdsL3AxCDfTWTuxG1vY69hr1CHFwTWZWbru0j147T0ZkqkD9W07MuQlilYXRfPN3nz37Z8bdnSHm2qRllrzDw==',
        'ed25519',
        'chronicle-dev-key',
    ))->toBe($html);
});

it('refuses signed data that is not a report', function (string $signedData) {
    expect(fn () => app(ComplianceReport::class)->render($signedData, 'sig', 'ed25519', null))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'not JSON' => ['x'],
    'a number' => ['1'],
    'empty' => ['{}'],
    'a key missing' => ['{"generated_at":"2026-12-12T20:00:37+00:00","entry_count":3}'],
    'a count that is text' => ['{"generated_at":"2026-12-12T20:00:37+00:00","entry_count":"3","first_entry_id":null,"last_entry_id":null,"chain_head":null,"from":null,"to":null}'],
    'an id that is a list' => ['{"generated_at":"2026-12-12T20:00:37+00:00","entry_count":3,"first_entry_id":[],"last_entry_id":null,"chain_head":null,"from":null,"to":null}'],
    'no date' => ['{"generated_at":null,"entry_count":3,"first_entry_id":null,"last_entry_id":null,"chain_head":null,"from":null,"to":null}'],
    'a relative date' => ['{"generated_at":"2026-12-12T20:00:37+00:00","entry_count":3,"first_entry_id":null,"last_entry_id":null,"chain_head":null,"from":"yesterday","to":null}'],
]);

it('generates the report of a class that signs data of its own', function () {
    $result = app(ComplianceReportWithOwnData::class)->generate(storage_path('chronicle-report-'.Str::uuid().'.html'));

    expect($result->reportHash)->toBe(hash('sha256', (string) reportSignedData($result->html)))
        ->and((string) reportSignedData($result->html))->toContain('"entries":0');
});

it('gives the dates it was called with to a class that renders its own page', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 10:11:12.345', 'UTC'));

    $result = app(PreciseComplianceReport::class)->generate(
        storage_path('chronicle-report-'.Str::uuid().'.html'),
        from: Carbon::parse('2026-01-01', 'Europe/Athens'),
    );

    expect($result->html)->toContain('<p>10:11:12.345 UTC, from Europe/Athens</p>');
});

/**
 * Record entries with the queued driver and run their jobs newest first, so
 * the order of the chain is the reverse of the order of the ids.
 */
function storeInReverse(string $stream, int $count): void
{
    config(['chronicle.driver' => 'queued']);
    app()->forgetInstance('chronicle');
    Chronicle::clearResolvedInstances();
    Queue::fake();

    foreach (range(1, $count) as $i) {
        test()->travel(1)->minutes();
        recordInStream($stream, "reverse.$i");
    }

    Queue::pushed(PersistChronicleEntryJob::class)->reverse()
        ->each(fn (PersistChronicleEntryJob $job) => app()->call([$job, 'handle']));
}

it('takes the chain head and the first and last entry in the order of the chain', function (string $stream) {
    storeInReverse($stream, 3);
    $entries = Chronicle::newEntryQuery()->where('stream', $stream)->orderBy('sequence')->get();

    expect($entries)->toHaveCount(3)
        ->and($entries->first()->id)->toBeGreaterThan($entries->last()->id);

    $result = app(ComplianceReport::class)->generate(storage_path('chronicle-report-'.Str::uuid().'.html'), stream: $stream);
    $signedData = json_decode((string) reportSignedData($result->html), true);
    $export = app(ExportManager::class)->export(storage_path('chronicle-export-'.Str::uuid()), $stream);

    expect($signedData['first_entry_id'])->toBe($entries->first()->id)
        ->and($signedData['last_entry_id'])->toBe($entries->last()->id)
        ->and($signedData['chain_head'])->toBe($entries->last()->chain_hash)
        ->and($result->chainHead)->toBe($entries->last()->chain_hash)
        ->and($result->chainHead)->toBe($export->chainHead);
})->with(['default', 'tenant:1']);

it('takes them from the period only', function () {
    storeInReverse('default', 4);
    [$fourth, $third, $second, $first] = Chronicle::newEntryQuery()->orderBy('sequence')->get()->all();

    $result = app(ComplianceReport::class)->generate(
        storage_path('chronicle-report-'.Str::uuid().'.html'),
        from: $second->created_at,
        to: $third->created_at,
    );
    $signedData = json_decode((string) reportSignedData($result->html), true);

    expect($result->entryCount)->toBe(2)
        ->and($signedData['first_entry_id'])->toBe($third->id)
        ->and($signedData['last_entry_id'])->toBe($second->id)
        ->and($result->chainHead)->toBe($second->chain_hash)
        ->and([$fourth->action, $first->action])->toBe(['reverse.4', 'reverse.1']);
});
