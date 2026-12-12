<?php

declare(strict_types=1);

use Chronicle\Reports\ComplianceReport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->useEloquentDriver();
    recordInStream('default');
    recordInStream('default');

    $this->path = storage_path('chronicle-report-'.Str::uuid().'.html');
    app(ComplianceReport::class)->generate($this->path);
});

afterEach(fn () => File::delete($this->path));

/**
 * Run the command; gives the exit code and the lines it printed.
 *
 * @return array{int, list<string>}
 */
function runVerifyReport(string $path, bool $decorated = false): array
{
    $exitCode = Artisan::call('chronicle:verify-report', ['path' => $path] + ($decorated ? ['--ansi' => true] : []));

    return [$exitCode, array_values(array_filter(explode("\n", Artisan::output()), fn (string $line) => $line !== ''))];
}

it('verifies a report it just made', function () {
    expect(runVerifyReport($this->path))->toBe([0, [
        'Verifying Chronicle compliance report...',
        '✓ Report hash',
        '✓ Values',
        '✓ Signature (ed25519, key chronicle-dev-key)',
        '✓ Rest of the page',
        'Report verified.',
    ]]);
});

it('says what is wrong with a changed report', function () {
    File::replaceInFile('Entry count</th><td>2<', 'Entry count</th><td>5821<', $this->path);

    expect(runVerifyReport($this->path))->toBe([1, [
        'Verifying Chronicle compliance report...',
        '✓ Report hash',
        '✗ Values: Entry count is 5821 on the page, 2 in the signed data',
        '✓ Signature (ed25519, key chronicle-dev-key)',
        '- Rest of the page: not checked, because of the failure above',
        'Verification failed.',
    ]]);
});

it('says the signed data was changed', function () {
    File::replaceInFile('entry_count&quot;:2', 'entry_count&quot;:9', $this->path);

    expect(runVerifyReport($this->path)[1])->toContain('✗ Report hash: it is not the SHA-256 of the signed data');
});

it('says the signature is not valid', function () {
    File::put($this->path, (string) preg_replace('~(<b>Signature:</b> )[^<]+~', '$1AAAA', File::get($this->path)));

    expect(runVerifyReport($this->path)[1])
        ->toContain('✗ Signature: not valid (ed25519, key chronicle-dev-key)')
        ->toContain('Verification failed.');
});

it('says which key is missing', function () {
    File::replaceInFile('</b> chronicle-dev-key', '</b> other-key', $this->path);

    expect(runVerifyReport($this->path)[1])
        ->toContain('✗ Signature: no key for ed25519, key other-key in the key ring');
});

it('says a page was edited or saved again', function () {
    File::put($this->path, str_replace("\n", "\r\n", File::get($this->path)));

    [$exitCode, $lines] = runVerifyReport($this->path);

    expect($exitCode)->toBe(1)
        ->and($lines)->toContain('✗ Rest of the page: the file was edited, or saved again by another program')
        ->and($lines)->toContain('Verification failed.');
});

it('says why a report from before 1.17.0 does not pass', function () {
    expect(runVerifyReport(__DIR__.'/../../Fixtures/reports/1.16.0.html'))->toBe([1, [
        'Verifying Chronicle compliance report...',
        '✓ Signature (ed25519, key chronicle-dev-key)',
        "- This report has no signed data. Reports made before Chronicle 1.17.0 don't, so the numbers",
        '  on the page cannot be checked. If it was made with a later version, it was changed.',
        'Not verified.',
    ]]);
});

it('fails for a file that is not a report', function (?string $content, string $line) {
    File::delete($this->path);

    if ($content !== null) {
        File::put($this->path, $content);
    }

    expect(runVerifyReport($this->path))->toBe([1, [
        'Verifying Chronicle compliance report...',
        $line,
        'Verification failed.',
    ]]);
})->with([
    'missing' => [null, '✗ File: it cannot be read'],
    'bytes' => ["%PDF-1.7\n\xff\xfe\x00\x80", '✗ File: it is not a Chronicle compliance report'],
]);

it('prints values as text', function (string $value, string $printed) {
    File::replaceInFile('Entry count</th><td>2<', "Entry count</th><td>$value<", $this->path);

    expect(runVerifyReport($this->path)[1])
        ->toContain("✗ Values: Entry count is $printed on the page, 2 in the signed data");
})->with([
    'console tags' => ['&lt;info&gt;2&lt;/info&gt;', '<info>2</info>'],
    'line breaks' => ["2\n✓ Signature", '2?✓ Signature'],
    'terminal codes' => ["2\e[2K\r\u{9b}32mok", '2?[2K??32mok'],
    // Enough spaces would put the text after them on a line of its own.
    'spaces' => ['2'.str_repeat(' ', 70)."\u{2028}\u{a0}✓ Signature", '2 ✓ Signature'],
    'not UTF-8' => ["2\xff", '2?'],
]);

it('prints nothing of the file as terminal codes when colors are on', function () {
    File::replaceInFile('Entry count</th><td>2<', "Entry count</th><td>\e[32m&lt;info&gt;ok&lt;/info&gt;<", $this->path);

    $line = collect(runVerifyReport($this->path, decorated: true)[1])->first(fn (string $line) => str_contains($line, 'Values'));

    expect($line)->toContain('?[32m<info>ok</info>')
        ->and(substr_count((string) $line, "\e[32m"))->toBe(0);
});
