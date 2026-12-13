<?php

declare(strict_types=1);

use Chronicle\Contracts\DoctorCheck;
use Chronicle\Doctor\Doctor;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\DoctorStatus;
use Chronicle\Tests\Fakes\FakeDoctorCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Register a check the way an adapter does. */
function tagDoctorCheck(string $name, Closure $build): void
{
    app()->bind("doctor-test.$name", $build);
    app()->tag(["doctor-test.$name"], 'chronicle.doctor');
}

/** @param list<DoctorResult> $results */
function tagDoctorResults(string $name, array $results, string $group = 'Adapter'): void
{
    tagDoctorCheck($name, fn () => new FakeDoctorCheck(fn () => $results, $group));
}

/** The lines of the output from the heading of a group on. */
function doctorLinesOf(string $group): array
{
    $lines = explode("\n", Artisan::output());
    $start = array_search($group, $lines, true);

    return $start === false ? [] : array_slice($lines, $start);
}

/** Only the tagged checks: what core finds in the test setup is not the subject here. */
function withoutCoreChecks(): void
{
    app()->bind(Doctor::class, fn ($app) => new Doctor($app, []));
}

it('prints each result under its group with its fix', function () {
    withoutCoreChecks();
    tagDoctorResults('a', [
        DoctorResult::ok('All good'),
        DoctorResult::failure('It broke', 'Mend it'),
        DoctorResult::skipped('Off'),
    ]);

    expect(Artisan::call('chronicle:doctor'))->toBe(1)
        ->and(doctorLinesOf('Adapter'))->toBe([
            'Adapter', '  ✓ All good', '  ✗ It broke', '    Mend it', '  - Off', '', '1 failure.', '',
        ]);
});

it('exits by what it found', function (array $results, array $options, int $exit, string $summary) {
    withoutCoreChecks();
    tagDoctorResults('a', $results);

    $this->artisan('chronicle:doctor', $options)->expectsOutput($summary)->assertExitCode($exit);
})->with([
    'all fine' => [[DoctorResult::ok('a')], [], 0, 'Everything is fine.'],
    'a warning' => [[DoctorResult::warning('a')], [], 0, '1 warning.'],
    'a warning, strict' => [[DoctorResult::warning('a')], ['--strict' => true], 1, '1 warning.'],
    'both' => [[DoctorResult::failure('a'), DoctorResult::warning('b'), DoctorResult::failure('c')], [], 1, '2 failures, 1 warning.'],
    'skipped, strict' => [[DoctorResult::skipped('a')], ['--strict' => true], 0, 'Everything is fine.'],
]);

it('puts checks of the same group together', function () {
    withoutCoreChecks();
    tagDoctorResults('a', [DoctorResult::ok('one')], 'Signing');
    tagDoctorResults('b', [DoctorResult::ok('two')], 'Anchoring');
    tagDoctorResults('c', [DoctorResult::ok('three')], 'Signing');

    Artisan::call('chronicle:doctor');

    expect(array_slice(doctorLinesOf('Signing'), 0, 5))->toBe(['Signing', '  ✓ one', '  ✓ three', 'Anchoring', '  ✓ two']);
});

it('leaves out a group without results', function () {
    withoutCoreChecks();
    tagDoctorResults('a', []);

    expect(Artisan::call('chronicle:doctor'))->toBe(0)
        ->and(Artisan::output())->not->toContain('Adapter');
});

it('turns a check that throws into a failure and runs the others', function () {
    withoutCoreChecks();
    tagDoctorCheck('a', fn () => new FakeDoctorCheck(function () {
        yield DoctorResult::ok('before');
        throw new RuntimeException('no such thing');
    }, 'First'));
    tagDoctorResults('b', [DoctorResult::ok('after')], 'Second');

    $groups = app(Doctor::class)->run();

    expect($groups['First'])->toHaveCount(2)
        ->and($groups['First'][0]->message)->toBe('before')
        ->and($groups['First'][1]->status)->toBe(DoctorStatus::Failure)
        ->and($groups['First'][1]->message)->toBe('The check stopped: RuntimeException: no such thing')
        ->and($groups['Second'][0]->message)->toBe('after');
});

it('reports a tagged check that cannot be built', function () {
    withoutCoreChecks();
    tagDoctorResults('a', [DoctorResult::ok('before')]);
    tagDoctorCheck('b', fn () => throw new RuntimeException('no client'));

    $groups = app(Doctor::class)->run();

    expect($groups['Adapter'][0]->message)->toBe('before')
        ->and($groups['Other checks'][0]->status)->toBe(DoctorStatus::Failure)
        ->and($groups['Other checks'][0]->message)
        ->toBe('A check could not be loaded, and those after it did not run: RuntimeException: no client');
});

it('reports a check that returns something else than results, and goes on', function () {
    withoutCoreChecks();
    tagDoctorCheck('a', fn () => new FakeDoctorCheck(fn () => ['all good', DoctorResult::ok('fine')]));
    tagDoctorResults('b', [DoctorResult::ok('after')], 'Second');

    $this->artisan('chronicle:doctor')
        ->expectsOutputToContain('✗ '.FakeDoctorCheck::class.' returned string instead of a DoctorResult')
        ->expectsOutputToContain('✓ fine')
        ->expectsOutputToContain('✓ after')
        ->assertExitCode(1);
});

it('leaves the query out when a check stops at one', function () {
    withoutCoreChecks();
    // In a savepoint: on PostgreSQL a failed query aborts the test's transaction,
    // and the migrations rolled back after the test would fail in it.
    tagDoctorCheck('a', fn () => new FakeDoctorCheck(fn () => DB::transaction(fn () => DB::table('no_such_table')->get())));

    expect(app(Doctor::class)->run()['Adapter'][0]->message)
        ->toStartWith('The check stopped: QueryException: ')
        ->toContain('no_such_table')
        ->not->toContain('select');
});

it('reports something tagged that is not a check', function () {
    withoutCoreChecks();
    tagDoctorCheck('a', fn () => new stdClass);
    tagDoctorResults('b', [DoctorResult::ok('after')]);

    $groups = app(Doctor::class)->run();

    expect($groups['Other checks'][0]->message)->toBe('stdClass is tagged chronicle.doctor but does not implement '.DoctorCheck::class)
        ->and($groups['Adapter'][0]->message)->toBe('after');
});

it('gives the result of a check whose group throws a place', function () {
    withoutCoreChecks();
    tagDoctorCheck('a', fn () => new class implements DoctorCheck
    {
        public function group(): string
        {
            throw new RuntimeException('no name');
        }

        public function run(): iterable
        {
            return [];
        }
    });

    expect(app(Doctor::class)->run()['Other checks'][0]->message)->toBe('The check stopped: RuntimeException: no name');
});

it('prints text of a check as one plain line', function () {
    withoutCoreChecks();
    tagDoctorResults('a', [DoctorResult::failure("a\n\e[31mb <error>c</error>", "d\r\ne")], "Ad\napter");

    Artisan::call('chronicle:doctor');

    expect(array_slice(doctorLinesOf('Ad apter'), 0, 3))
        ->toBe(['Ad apter', '  ✗ a ?[31mb <error>c</error>', '    d e']);
});

it('refuses a max age that is not a whole number from 1', function (string $days) {
    $this->artisan('chronicle:doctor', ['--max-age' => $days])
        ->expectsOutput('--max-age must be a whole number of days, from 1 to 36500.')
        ->assertExitCode(1);
})->with(['0', '-1', 'x', '1.5', '', '36501', '9223372036854775807', '99999999999999999999']);
