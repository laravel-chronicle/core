<?php

declare(strict_types=1);

use Chronicle\Contracts\SigningProvider;
use Chronicle\Reports\ComplianceReport;
use Chronicle\Reports\ComplianceReportResult;
use Chronicle\Reports\ReportCheckType;
use Chronicle\Reports\ReportVerificationResult;
use Chronicle\Reports\ReportVerifier;
use Chronicle\Signing\EcdsaSigningProvider;
use Chronicle\Signing\Ed25519SigningProvider;
use Chronicle\Signing\KeyRing;
use Chronicle\Tests\Fakes\BrandedComplianceReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->useEloquentDriver();
    recordInStream('default');
    recordInStream('default');
    recordInStream('tenant:1');

    $this->path = storage_path('chronicle-report-'.Str::uuid().'.html');
});

afterEach(fn () => File::delete($this->path));

/**
 * Use these signing keys, the first one being active.
 *
 * @param  array<string, array<string, mixed>>  $keys
 */
function useReportKeys(array $keys): void
{
    config(['chronicle.signing' => ['enforce_on_boot' => false, 'active' => array_key_first($keys), 'keys' => $keys]]);

    foreach ([KeyRing::class, SigningProvider::class, ComplianceReport::class, ReportVerifier::class] as $class) {
        app()->forgetInstance($class);
    }
}

/**
 * @return array<string, mixed>
 */
function ed25519ReportKey(bool $private = true): array
{
    static $pair = null;
    $pair ??= sodium_crypto_sign_keypair();

    return [
        'provider' => Ed25519SigningProvider::class,
        'algorithm' => 'ed25519',
        'private_key' => $private ? base64_encode(sodium_crypto_sign_secretkey($pair)) : null,
        'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
    ];
}

/**
 * Change the report at the path, in the order given.
 *
 * @param  array<string, string>  $changes
 */
function editReport(string $path, array $changes): void
{
    $html = File::get($path);

    foreach ($changes as $search => $replace) {
        expect(substr_count($html, $search))->toBe(1, "[$search] is not in the report once");
        $html = str_replace($search, $replace, $html);
    }

    File::put($path, $html);
}

function generateReport(string $path, mixed ...$args): ComplianceReportResult
{
    return app(ComplianceReport::class)->generate($path, ...$args);
}

function verifyReport(string $path): ReportVerificationResult
{
    return app(ReportVerifier::class)->verify($path);
}

/**
 * The outcome of each check: true, false, or null when it was not checked.
 *
 * @return array<string, bool|null>
 */
function reportChecks(ReportVerificationResult $result): array
{
    $checks = [];

    foreach ($result->checks as $check) {
        $checks[$check->type->value] = $check->passed;
    }

    return $checks;
}

/**
 * The signed data as it is written in the page, with its HTML entities.
 */
function shownSignedData(string $path): string
{
    preg_match('~<pre id="signed-data">(.*?)</pre>~s', File::get($path), $matches);

    return $matches[1];
}

const REPORT_PASSES = ['report_hash' => true, 'values' => true, 'signature' => true, 'page' => true];

const ONLY_PAGE_FAILS = ['report_hash' => true, 'values' => true, 'signature' => true, 'page' => false];

it('passes a fresh report', function (array $args) {
    generateReport($this->path, ...$args);

    $result = verifyReport($this->path);

    expect(reportChecks($result))->toBe(REPORT_PASSES)
        ->and($result->isValid())->toBeTrue()
        ->and($result->check(ReportCheckType::Signature)?->detail)->toBe('ed25519, key chronicle-dev-key');
})->with([
    'whole ledger' => [[]],
    'period with an offset' => [['from' => Carbon::parse('2026-01-01T00:00:00+02:00'), 'to' => Carbon::parse('2099-12-31T00:00:00+02:00')]],
    'nothing in the period' => [['to' => Carbon::parse('2001-01-01')]],
    'stream' => [['stream' => 'tenant:1']],
]);

it('passes the report of 1.17.0', function () {
    expect(reportChecks(verifyReport(__DIR__.'/../../Fixtures/reports/1.17.0.html')))->toBe(REPORT_PASSES);
});

it('passes a report signed with a key that is retired since', function () {
    useReportKeys(['old' => ed25519ReportKey()]);
    generateReport($this->path);

    useReportKeys([
        'new' => config('chronicle.signing.keys.old'),
        'old' => ed25519ReportKey(private: false),
    ]);

    expect(reportChecks(verifyReport($this->path)))->toBe(REPORT_PASSES);
});

it('passes a report signed with ECDSA', function () {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $private);

    useReportKeys(['ec' => [
        'provider' => EcdsaSigningProvider::class,
        'algorithm' => 'ecdsa-p256',
        'private_key' => $private,
        'public_key' => openssl_pkey_get_details($key)['key'],
    ]]);
    generateReport($this->path);

    expect(reportChecks(verifyReport($this->path)))->toBe(REPORT_PASSES);
});

it('passes whatever the key id looks like', function (string $keyId) {
    useReportKeys([$keyId => ed25519ReportKey()]);
    generateReport($this->path);

    expect(reportChecks(verifyReport($this->path)))->toBe(REPORT_PASSES);
})->with(['a<b>&"c"', "it's", 'é ü', '2026', ' spaced ']);

it('passes a report of a provider without a key id', function () {
    $provider = new class implements SigningProvider
    {
        public function sign(string $payload): string
        {
            return base64_encode("signed $payload");
        }

        public function verify(string $payload, string $signature): bool
        {
            return $signature === $this->sign($payload);
        }

        public function algorithm(): string
        {
            return 'test';
        }

        public function keyId(): ?string
        {
            return null;
        }
    };
    $ring = new class($provider) implements KeyRing
    {
        public ?string $asked = 'nothing yet';

        public function __construct(private readonly SigningProvider $provider) {}

        public function active(): SigningProvider
        {
            return $this->provider;
        }

        public function resolve(string $algorithm, ?string $keyId): SigningProvider
        {
            $this->asked = $keyId;

            return $this->provider;
        }

        public function all(): array
        {
            return ['test:' => $this->provider];
        }
    };
    app()->forgetInstance(ComplianceReport::class);
    app()->forgetInstance(ReportVerifier::class);
    app()->instance(KeyRing::class, $ring);
    generateReport($this->path);

    expect(reportChecks(verifyReport($this->path)))->toBe(REPORT_PASSES)
        ->and($ring->asked)->toBeNull();
});

it('names the value that was changed', function (string $label, string $signed, string $changed) {
    $report = generateReport($this->path, from: Carbon::parse('2026-01-01'), to: Carbon::parse('2099-12-31'), stream: 'tenant:1');
    $data = json_decode(html_entity_decode(shownSignedData($this->path)), true);
    $signed = $data[$signed] ?? $signed;
    editReport($this->path, ["$label</th><td>$signed</td>" => "$label</th><td>$changed</td>"]);

    $result = verifyReport($this->path);

    expect(reportChecks($result))->toBe(['report_hash' => true, 'values' => false, 'signature' => true, 'page' => null])
        ->and($result->isValid())->toBeFalse()
        ->and($result->check(ReportCheckType::Values)?->detail)->toBe("$label is $changed on the page, $signed in the signed data")
        ->and($report->stream)->toBe('tenant:1');
})->with([
    ['Generated', 'generated_at', '2020-01-01T00:00:00+00:00'],
    ['Period', '2026-01-01 – 2099-12-31', '2025-01-01 – 2099-12-31'],
    ['Stream', 'tenant:1', 'tenant:2'],
    ['Entry count', 'entry_count', '5821'],
    ['Chain head', 'chain_head', 'abc'],
    ['First entry', 'first_entry_id', '01J2Q5M2M8M0P0X2A9BTD3M7D1'],
    ['Last entry', 'last_entry_id', '01J2Q5M2M8M0P0X2A9BTD3M7D1'],
]);

it('names every value that was changed', function () {
    generateReport($this->path);
    editReport($this->path, [
        'Entry count</th><td>2<' => 'Entry count</th><td>9<',
        'Period</th><td>All entries<' => 'Period</th><td>All of them<',
    ]);

    expect(verifyReport($this->path)->check(ReportCheckType::Values)?->detail)
        ->toBe('Period is All of them on the page, All entries in the signed data; Entry count is 9 on the page, 2 in the signed data');
});

it('names a row that was removed or added', function () {
    generateReport($this->path);
    editReport($this->path, [
        '<tr><th class="label">Entry count</th><td>2</td></tr>' => '',
        '<tr><th class="label">Period</th>' => '<tr><th class="label">Status</th><td>approved</td></tr><tr><th class="label">Period</th>',
    ]);

    expect(verifyReport($this->path)->check(ReportCheckType::Values)?->detail)
        ->toBe('Entry count is not on the page; Status is on the page, but not in the signed data');
});

it('fails a changed report hash', function () {
    $hash = generateReport($this->path)->reportHash;
    editReport($this->path, [$hash => str_repeat('0', 64)]);

    expect(reportChecks(verifyReport($this->path)))
        ->toBe(['report_hash' => false, 'values' => true, 'signature' => false, 'page' => null]);
});

it('fails changed signed data', function () {
    generateReport($this->path);
    editReport($this->path, ['entry_count&quot;:2' => 'entry_count&quot;:9']);

    expect(reportChecks(verifyReport($this->path)))
        ->toBe(['report_hash' => false, 'values' => false, 'signature' => true, 'page' => null]);
});

it('fails a report made again with other numbers and the old signature', function () {
    $report = generateReport($this->path);
    $data = str_replace('"entry_count":2', '"entry_count":9', html_entity_decode(shownSignedData($this->path)));
    File::put($this->path, app(ComplianceReport::class)->render($data, $report->signature, $report->algorithm, $report->keyId));

    $result = verifyReport($this->path);

    expect(reportChecks($result))->toBe(['report_hash' => true, 'values' => true, 'signature' => false, 'page' => true])
        ->and($result->isValid())->toBeFalse();
});

it('fails a signature that does not verify', function (Closure $change) {
    $signature = generateReport($this->path)->signature;
    editReport($this->path, [$signature => $change($signature)]);

    $result = verifyReport($this->path);

    expect($result->check(ReportCheckType::Signature)?->passed)->toBeFalse()
        ->and($result->isValid())->toBeFalse();
})->with([
    'another one' => [fn () => base64_encode(str_repeat('0', 64))],
    'not base64' => [fn () => 'not base64!'],
    'too short' => [fn (string $signature) => base64_encode(substr((string) base64_decode($signature), 0, 63))],
    'empty' => [fn () => ''],
]);

it('says which key is missing', function (string $from, string $to, string $detail) {
    generateReport($this->path);
    editReport($this->path, [$from => $to]);

    $check = verifyReport($this->path)->check(ReportCheckType::Signature);

    expect($check?->passed)->toBeFalse()
        ->and($check?->detail)->toBe($detail);
})->with([
    ['</b> chronicle-dev-key', '</b> other-key', 'no key for ed25519, key other-key in the key ring'],
    ['</b> ed25519', '</b> rsa', 'no key for rsa, key chronicle-dev-key in the key ring'],
]);

it('fails any other edit', function (Closure $edit) {
    generateReport($this->path);
    $html = File::get($this->path);
    File::put($this->path, $edit($html));

    expect(File::get($this->path))->not->toBe($html)
        ->and(reportChecks(verifyReport($this->path)))->toBe(ONLY_PAGE_FAILS);
})->with([
    'text added' => [fn (string $html) => str_replace('</table>', '</table><p>All controls passed.</p>', $html)],
    'style changed' => [fn (string $html) => str_replace('.label {', '.label { display: none;', $html)],
    'script added' => [fn (string $html) => str_replace('</body>', '<script>alert(1)</script></body>', $html)],
    'a second count' => [fn (string $html) => str_replace('<tr><th class="label">Chain head', '<tr><th class="label">Entry count</th><td>9</td></tr><tr><th class="label">Chain head', $html)],
    'line endings' => [fn (string $html) => str_replace("\n", "\r\n", $html)],
    'a newline at the end' => [fn (string $html) => $html."\n"],
    'the real signed data hidden in a comment' => [function (string $html) {
        preg_match('~<pre id="signed-data">.*?</pre>~s', $html, $real);

        return str_replace($real[0], "<!-- $real[0] -->".str_replace('entry_count&quot;:2', 'entry_count&quot;:9', $real[0]), $html);
    }],
]);

it('fails signed data that is not that of a report', function (string $data) {
    $hash = generateReport($this->path)->reportHash;
    editReport($this->path, [$hash => hash('sha256', $data), shownSignedData($this->path) => e($data)]);

    $result = verifyReport($this->path);

    expect(reportChecks($result))->toBe(['report_hash' => true, 'values' => false, 'signature' => false, 'page' => null])
        ->and($result->check(ReportCheckType::Values)?->detail)->toBe('the signed data is not that of a report');
})->with(['x', '{}', '{"entry_count":"a"}']);

it('does not pass a report from before the signed data was shown', function () {
    $result = verifyReport(__DIR__.'/../../Fixtures/reports/1.16.0.html');

    expect(reportChecks($result))->toBe(['signature' => true, 'signed_data' => null])
        ->and($result->isValid())->toBeFalse();
});

it('does not pass a new report dressed up as an old one', function () {
    generateReport($this->path);
    $html = (string) preg_replace('~<div class="sig-block">\s*<strong>Signed data.*?</pre>\s*</div>\s*~s', '', File::get($this->path));
    File::put($this->path, str_replace('Entry count</th><td>2<', 'Entry count</th><td>9<', $html));

    $result = verifyReport($this->path);

    expect(reportChecks($result))->toBe(['signature' => true, 'signed_data' => null])
        ->and($result->isValid())->toBeFalse();
});

it('fails a file that is not a report', function (?string $content, string $detail) {
    if ($content !== null) {
        File::put($this->path, $content);
    }

    $result = verifyReport($this->path);

    expect(reportChecks($result))->toBe(['file' => false])
        ->and($result->isValid())->toBeFalse()
        ->and($result->check(ReportCheckType::File)?->detail)->toBe($detail);
})->with([
    'missing' => [null, 'it cannot be read'],
    'empty' => ['', 'it is not a Chronicle compliance report'],
    'another page' => ['<html><body><h1>Hello</h1></body></html>', 'it is not a Chronicle compliance report'],
    'bytes' => ["%PDF-1.7\n\xff\xfe\x00\x80", 'it is not a Chronicle compliance report'],
]);

it('fails a directory', function () {
    expect(verifyReport(storage_path())->check(ReportCheckType::File)?->detail)->toBe('it cannot be read');
});

it('checks a report with a page of the application', function () {
    app()->singleton(ComplianceReport::class, BrandedComplianceReport::class);
    app()->forgetInstance(ReportVerifier::class);
    generateReport($this->path);

    expect(File::get($this->path))->toContain('ACME Inc.')
        ->and(reportChecks(verifyReport($this->path)))->toBe(REPORT_PASSES);

    app()->singleton(ComplianceReport::class);
    app()->forgetInstance(ReportVerifier::class);

    expect(reportChecks(verifyReport($this->path)))->toBe(ONLY_PAGE_FAILS);
});

it('reads no entries', function () {
    generateReport($this->path);
    DB::enableQueryLog();
    DB::flushQueryLog();

    verifyReport($this->path);

    expect(DB::getQueryLog())->toBe([]);
});

it('cuts long text of the report in the details', function () {
    generateReport($this->path);
    $long = str_repeat('é', 500);
    editReport($this->path, [
        'Entry count</th><td>2<' => "Entry count</th><td>$long<",
        '<tr><th class="label">Period</th>' => "<tr><th class=\"label\">$long</th><td>x</td></tr><tr><th class=\"label\">Period</th>",
        '</b> chronicle-dev-key' => "</b> $long",
    ]);
    $cut = str_repeat('é', 100).'...';

    $result = verifyReport($this->path);

    expect($result->check(ReportCheckType::Values)?->detail)
        ->toBe("Entry count is $cut on the page, 2 in the signed data; $cut is on the page, but not in the signed data")
        ->and($result->check(ReportCheckType::Signature)?->detail)->toBe("no key for ed25519, key $cut in the key ring");
});
