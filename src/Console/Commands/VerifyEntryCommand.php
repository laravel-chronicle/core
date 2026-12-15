<?php

declare(strict_types=1);

namespace Chronicle\Console\Commands;

use Carbon\CarbonInterface;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Console\Concerns\ChecksStream;
use Chronicle\Events\VerificationFailed;
use Chronicle\Events\VerificationPassed;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Facades\Chronicle;
use Chronicle\Signing\KeyRing;
use Chronicle\Streams\StreamName;
use Chronicle\Support\ConsoleText;
use Chronicle\Verification\AnchorVerifier;
use Chronicle\Verification\CheckpointChainVerifier;
use Chronicle\Verification\EntryVerifier;
use Chronicle\Verification\IntegrityVerifier;
use Chronicle\Verification\PrunedStream;
use Chronicle\Verification\VerificationEvents;
use Chronicle\Verification\VerificationFailure;
use Chronicle\Verification\VerificationResult;
use Chronicle\Verification\VerificationRun;
use Chronicle\Verification\VerificationScope;
use Chronicle\Verification\VerifiesCheckpointSignature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use JsonException;

/**
 * Verifies the integrity of the Chronicle ledger.
 *
 * Default: full from-genesis verification. Incremental modes trade scope for
 * speed and fall back to full verification (with a warning) when checkpoints
 * are not yet backfilled.
 */
final class VerifyEntryCommand extends Command
{
    use ChecksStream;
    use VerifiesCheckpointSignature;

    protected $signature = 'chronicle:verify
        {--entry= : ULID of a single entry to verify (omit to verify the full ledger)}
        {--stream= : Verify this stream instead of the default one}
        {--all-streams : Verify every stream, each as its own chain, and report them one by one}
        {--checkpoints-only : Verify only the checkpoint chain (fast 0(checkpoints) attestation)}
        {--from-checkpoint= : Verify the segment seeded from this checkpoint}
        {--to-checkpoint= : With --from-checkpoint, the checkpoint that ends the segment (default: current head)}
        {--from= : ULID of the first entry in a range to verify (requires --to)}
        {--to= : ULID of the last entry in a range to verify (requires --from)}
        {--since-last-checkpoint : Trust the latest checkpoint and verify only the trail after it}
        {--anchors : Additionally verify external anchors for the checkpoints in scope}
        {--resume : Continue verification from the last recorded run (full verify if none)}';

    protected $description = 'Verify the integrity of the Chronicle ledger (full, single-entry, or incremental modes)';

    /**
     * The stream being verified. Every incremental mode works inside one.
     */
    protected string $stream = StreamName::DEFAULT;

    /**
     * When verification of the current stream began, for the run it records.
     */
    protected ?CarbonInterface $startedAt = null;

    /**
     * The latest checkpoint of the current stream when its verification began,
     * the resume point of a run that passes. One created while the run is
     * going covers entries past the head the walk pinned, which it never read.
     */
    protected ?string $latestCheckpointId = null;

    /**
     * With --resume, the checkpoint of the last passed walk of the stream:
     * the one the resume continues from, or would have, had a failure not
     * made it walk the whole stream. Null when there is none.
     */
    protected ?Checkpoint $resumePoint = null;

    /**
     * Set when an anchor check of the stream failed and none has passed since:
     * the resume then checks the anchors whether or not --anchors was given,
     * so that the walk it records as passed is not one that skipped them.
     */
    protected bool $anchorsOwed = false;

    /**
     * Where the owed anchor check starts: the earliest checkpoint a failed
     * check stopped at. Null when that is not known, and every checkpoint is
     * checked.
     */
    protected ?Checkpoint $owedAnchorsFrom = null;

    /**
     * Set when a checkpoint mode fell back to a walk of the whole stream
     * because the checkpoints are not backfilled: the anchors of all of them
     * are then in scope, as the bounds of the mode cannot be told.
     */
    protected bool $fellBackToFull = false;

    /**
     * The passed run of a walk an anchor check still follows. It is written
     * once that check has finished, never before: were the check to throw, or
     * the process to die, a pass already on record would be the stream's last
     * verification, and would clear a failed anchor check it never repeated.
     * Its event waits with it.
     *
     * @var array{mode: string, result: VerificationResult, run: array<string, mixed>|null}|null
     */
    protected ?array $pendingPass = null;

    /**
     * @throws JsonException
     */
    public function handle(
        IntegrityVerifier $verifier,
        EntryVerifier $entryVerifier,
        CheckpointChainVerifier $chainVerifier,
        KeyRing $keyRing,
        AnchorVerifier $anchorVerifier,
    ): int {
        /** @var string|null $id */
        $id = $this->option('entry');

        if ($id !== null) {
            return $this->verifySingleEntry($id, $entryVerifier);
        }

        $streams = $this->streamsToVerify();

        if ($streams === null) {
            return self::FAILURE;
        }

        if (! $this->option('all-streams')) {
            $this->stream = $streams[0];

            if (! $this->streamCanBeVerified()) {
                return self::FAILURE;
            }

            return $this->verifyStream($verifier, $chainVerifier, $keyRing, $anchorVerifier);
        }

        $failed = [];

        foreach ($streams as $stream) {
            $this->stream = $stream;

            $this->newLine();
            $this->line("<comment>Stream [$stream]</comment>");

            if ($this->verifyStream($verifier, $chainVerifier, $keyRing, $anchorVerifier) !== self::SUCCESS) {
                $failed[] = $stream;
            }
        }

        $this->newLine();

        if ($failed !== []) {
            $this->error(sprintf('%d of %d stream(s) failed verification: %s', count($failed), count($streams), implode(', ', $failed)));

            return self::FAILURE;
        }

        $this->info(sprintf('All %d stream(s) verified.', count($streams)));

        return self::SUCCESS;
    }

    /**
     * The streams to verify: the one named, every one with --all-streams, the
     * default one otherwise. Null (after printing why) when the options clash
     * or the name is not valid.
     *
     * @return non-empty-list<string>|null
     */
    protected function streamsToVerify(): ?array
    {
        /** @var string|null $stream */
        $stream = $this->option('stream');

        if ($this->option('all-streams')) {
            if ($stream !== null) {
                $this->error('Pass either --stream or --all-streams, not both.');

                return null;
            }

            $all = Chronicle::streams();

            return $all === [] ? [StreamName::DEFAULT] : $all;
        }

        try {
            return [StreamName::normalize($stream)];
        } catch (InvalidStreamException $e) {
            $this->error($e->getMessage());

            return null;
        }
    }

    /**
     * Whether there is anything to verify in the stream.
     *
     * A plain run verifies the default stream only; say so when others exist,
     * so an operator is not left thinking the whole ledger was checked.
     */
    protected function streamCanBeVerified(): bool
    {
        $missing = $this->whyStreamIsMissing($this->stream);

        if ($missing !== null) {
            $this->error("Nothing was verified: $missing ".(StreamName::isDefault($this->stream)
                ? 'Use --stream=<name> or --all-streams.'
                : 'Use --all-streams to verify every stream.'));

            return false;
        }

        $others = count(array_diff(Chronicle::streams(), [$this->stream]));

        if ($others > 0 && $this->option('stream') === null) {
            $this->comment("Verifying the default stream only; $others other stream(s) exist. Use --stream=<name> or --all-streams.");
        }

        return true;
    }

    /**
     * @throws JsonException
     */
    protected function verifyStream(
        IntegrityVerifier $verifier,
        CheckpointChainVerifier $chainVerifier,
        KeyRing $keyRing,
        AnchorVerifier $anchorVerifier,
    ): int {
        $this->startedAt = now();
        $this->latestCheckpointId = $this->newestCheckpoint()?->id;
        $this->resumePoint = null;
        $this->anchorsOwed = false;
        $this->owedAnchorsFrom = null;
        $this->fellBackToFull = false;
        $this->pendingPass = null;

        // Their events are fired here instead, once the run is recorded.
        $verifier = $verifier->forStream($this->stream)->withoutEvents();
        $anchorVerifier = $anchorVerifier->withoutEvents();
        $chainVerifier = $chainVerifier->forStream($this->stream);

        $baseExit = $this->option('resume')
            ? $this->verifyResume($verifier)
            : $this->verifyMode($verifier, $chainVerifier, $keyRing);

        if ($baseExit !== self::SUCCESS || ! $this->anchorCheckDue()) {
            return $baseExit;
        }

        return $this->verifyAnchors($anchorVerifier);
    }

    /**
     * Every mode but --resume.
     *
     * @throws JsonException
     */
    protected function verifyMode(
        IntegrityVerifier $verifier,
        CheckpointChainVerifier $chainVerifier,
        KeyRing $keyRing,
    ): int {
        /** @var string|null $fromCheckpoint */
        $fromCheckpoint = $this->option('from-checkpoint');

        /** @var string|null $fromEntry */
        $fromEntry = $this->option('from');
        /** @var string|null $toEntry */
        $toEntry = $this->option('to');
        $rangeMode = $fromEntry !== null || $toEntry !== null;

        $checkpointMode = $this->option('checkpoints-only')
            || $this->option('since-last-checkpoint')
            || $fromCheckpoint !== null
            || $rangeMode;

        if ($checkpointMode && $this->checkpointsNotBackfilled()) {
            $this->warn('Checkpoints are not backfilled (run chronicle:checkpoints:backfill); falling back to full verification');

            $this->fellBackToFull = true;

            return $this->verifyLedger($verifier);
        }

        return match (true) {
            (bool) $this->option('checkpoints-only') => $this->reportIncremental($chainVerifier->verify(), 'checkpoints-only'),
            $rangeMode => $this->verifyRange($verifier, $fromEntry, $toEntry),
            $fromCheckpoint !== null => $this->verifySegmentRange($verifier, $keyRing, $fromCheckpoint),
            (bool) $this->option('since-last-checkpoint') => $this->verifySinceLastCheckpoint($verifier),
            default => $this->verifyLedger($verifier),
        };
    }

    /**
     * Whether the anchors are checked once the mode has passed: asked for, or
     * owed after a failed check (see {@see self::$anchorsOwed}).
     */
    protected function anchorCheckDue(): bool
    {
        return $this->option('anchors') || $this->anchorsOwed;
    }

    protected function checkpointsNotBackfilled(): bool
    {
        return Checkpoint::query()->where('stream', $this->stream)->whereNull('head_id')->exists();
    }

    /**
     * @throws JsonException
     */
    protected function verifySegmentRange(IntegrityVerifier $verifier, KeyRing $keyRing, string $fromId): int
    {
        $from = Checkpoint::query()->where('stream', $this->stream)->find($fromId);
        if ($from === null) {
            $this->error("From-checkpoint [$fromId] not found".$this->inStreamSuffix().'.');

            return self::FAILURE;
        }

        $fromFailure = $this->checkpointSignatureFailure($from, $keyRing, $unusable);
        if ($fromFailure !== null) {
            $this->error($this->badBoundSignature('From-checkpoint', $fromFailure, $unusable?->getMessage()));
            $this->recordBadCheckpoint($fromFailure, $from);

            return self::FAILURE;
        }

        $fromSequence = $this->headSequence($from);
        if ($fromSequence === null) {
            $this->error('From-checkpoint head entry not found (was the ledger pruned?).');

            return self::FAILURE;
        }

        /** @var string|null $toId */
        $toId = $this->option('to-checkpoint');

        if ($toId === null) {
            // From the checkpoint to the current head.
            return $this->reportIncremental($verifier->verifyFrom($from), 'from-checkpoint');
        }

        $to = Checkpoint::query()->where('stream', $this->stream)->find($toId);
        if ($to === null) {
            $this->error("To-checkpoint [$toId] not found".$this->inStreamSuffix().'.');

            return self::FAILURE;
        }

        $toFailure = $this->checkpointSignatureFailure($to, $keyRing, $unusable);
        if ($toFailure !== null) {
            $this->error($this->badBoundSignature('To-checkpoint', $toFailure, $unusable?->getMessage()));
            $this->recordBadCheckpoint($toFailure, $to);

            return self::FAILURE;
        }

        $toSequence = $this->headSequence($to);
        if ($toSequence === null) {
            $this->error('To-checkpoint head entry not found (was the ledger pruned?).');

            return self::FAILURE;
        }

        $result = $verifier->verifySegment(
            previousChain: $from->chain_hash,
            afterSequence: $fromSequence,
            throughSequence: $toSequence,
            expectedEndingChain: $to->chain_hash,
        );

        return $this->reportIncremental($result, 'from-checkpoint');
    }

    /**
     * @throws JsonException
     */
    protected function verifySinceLastCheckpoint(IntegrityVerifier $verifier): int
    {
        $last = $this->newestCheckpoint();

        if ($last === null) {
            $this->warn('No checkpoints exist; falling back to full verification.');

            return $this->verifyLedger($verifier);
        }

        return $this->reportIncremental($verifier->verifyFrom($last), 'since-last-checkpoint');
    }

    protected function headSequence(Checkpoint $checkpoint): ?int
    {
        if ($checkpoint->head_id === null) {
            return null;
        }

        $sequence = Chronicle::newEntryQuery()->where('stream', $this->stream)->whereKey($checkpoint->head_id)->value('sequence');

        return is_numeric($sequence) ? (int) $sequence : null;
    }

    protected function inStreamSuffix(): string
    {
        return StreamName::isDefault($this->stream) ? '' : " in stream [{$this->stream}]";
    }

    /**
     * A key that cannot be used leaves a signature unchecked: that is not
     * an integrity violation, the data may be fine.
     */
    protected function reportFailure(VerificationResult $result, string $at): void
    {
        $this->error($result->failureType() === VerificationFailure::KeyUnusable->value
            ? 'A signature could not be checked.'
            : 'Integrity violation detected.');
        $this->line('Type: '.$result->failureType());
        $this->line("$at: ".$result->entryId());

        if ($result->failureDetail() !== null) {
            $this->line('Reason: '.ConsoleText::plain($result->failureDetail()));
        }
    }

    /**
     * The line for a checkpoint that bounds a range and does not pass.
     */
    protected function badBoundSignature(string $bound, string $failure, ?string $detail): string
    {
        return $failure === VerificationFailure::KeyUnusable->value
            ? "$bound signature could not be checked [$failure]: ".ConsoleText::plain((string) $detail)
            : "$bound signature invalid [$failure].";
    }

    protected function reportIncremental(VerificationResult $result, string $mode): int
    {
        $this->info("Verifying Chronicle ledger ($mode)...");
        $this->newLine();

        if ($result->hasFailed()) {
            $this->reportFailure($result, 'Record');
            $this->recordResult($mode, $result);

            return self::FAILURE;
        }

        $this->line('✓ Integrity verified');
        $this->line("Records checked: {$result->checked()}");
        $this->info('Ledger integrity OK');
        $this->recordResult($mode, $result);

        return self::SUCCESS;
    }

    /**
     * @throws JsonException
     */
    protected function verifyLedger(IntegrityVerifier $verifier): int
    {
        $this->info('Verifying Chronicle ledger...');
        $this->newLine();
        $this->line('Verifying entries');

        $total = Chronicle::newEntryQuery()->where('stream', $this->stream)->count();
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $result = $verifier->verify(function (int $processed) use ($bar): void {
            $bar->setProgress($processed);
        });

        $bar->finish();
        $this->newLine();

        $this->newLine();
        if ($result->hasFailed()) {
            $this->reportFailure($result, 'Entry');
            $this->recordResult('full', $result);

            return self::FAILURE;
        }

        $this->line('✓ Chain integrity verified');
        $this->line('✓ Entry count validated');
        $this->line('✓ Dataset boundaries verified');
        $this->newLine();
        $this->line("Entries checked: {$result->checked()}");
        $this->info('Ledger integrity OK');

        $this->recordResult('full', $result);

        return self::SUCCESS;
    }

    /**
     * @throws JsonException
     */
    protected function verifySingleEntry(string $id, EntryVerifier $entryVerifier): int
    {
        $this->line("Verifying entry <comment>$id</comment>...");
        $this->newLine();

        $result = $entryVerifier->verify($id);

        if ($result->failureCode() === VerificationFailure::NotFound->value) {
            $this->error("Entry [$id] not found.");

            return self::FAILURE;
        }

        $entry = $result->entry;
        if ($entry === null) {
            $this->error("Unexpected: result has no entry for code [{$result->failureCode()}].");

            return self::FAILURE;
        }

        $this->line("  Action:   <comment>$entry->action</comment>");
        $this->line("  Subject:  <comment>$entry->subject_type#$entry->subject_id</comment>");
        $this->line("  Actor:    <comment>$entry->actor_type#$entry->actor_id</comment>");
        $this->line("  Created:  <comment>{$entry->created_at->toDateTimeString()}</comment>");
        $this->newLine();

        if ($result->isValid()) {
            $this->line('  ✓ Payload hash OK');
            $this->line('  ✓ Chain hash OK');
            $this->newLine();
            $this->info('Entry integrity verified.');

            return self::SUCCESS;
        }

        $messages = [
            'payload_hash_mismatch' => 'Payload hash MISMATCH - entry data has been altered',
            'chain_hash_mismatch' => 'Chain hash MISMATCH - entry position has been manipulated',
        ];

        $code = $result->failureCode() ?? 'unknown';
        $label = $messages[$code] ?? 'Unknown integrity failure.';

        $this->line("  ✗ $label [$code]");
        $this->newLine();
        $this->error('Integrity violation detected.');

        return self::FAILURE;
    }

    /**
     * @throws JsonException
     */
    protected function verifyResume(IntegrityVerifier $verifier): int
    {
        if (! $this->resumeTableAvailable()) {
            $this->warn('Verification-run table is absent; running full verification.');

            return $this->verifyLedger($verifier);
        }

        // What decides is the latest run that either walked the stream from
        // its start or failed, in whatever mode. A failure holds until a walk
        // of the whole stream passes: resuming past it would read only the
        // entries after an earlier checkpoint, pass, and leave a pass as the
        // stream's last recorded verification.
        $lastRun = VerificationRun::query()
            ->forStream($this->stream)
            ->decidingResume()
            ->latestFirst()
            ->first();

        $failed = $lastRun !== null && ! $lastRun->isPassed();

        // With --anchors the resume point also bounds the anchor check, so it
        // is looked up after a failure too: the walk then reads the whole
        // stream, but the anchors before that point are no more in scope than
        // they were for the resumes before the failure.
        $this->resumePoint = match (true) {
            ! $failed => $this->checkpointOf($lastRun),
            (bool) $this->option('anchors') => $this->checkpointOf(
                VerificationRun::query()->forStream($this->stream)->resumable()->latestFirst()->first()
            ),
            default => null,
        };

        if ($failed) {
            // A pruned stream cannot pass a walk from its start any more, and
            // the failure would hold for good: what is left is verified
            // instead, when a checkpoint is left to hold it against. Only what
            // the chain binds counts, from the entry after the first one left,
            // see IntegrityVerifier::verifyRetained().
            $pruned = new PrunedStream($this->stream);
            $completeFrom = $pruned->completeFrom();
            $oldest = $completeFrom === null ? null : $pruned->oldestCheckpointFrom($completeFrom);

            // Only the oldest entry is left: nothing ties it to the chain, so
            // there is nothing to verify, which is not a violation either. The
            // failure holds until an entry after it can be.
            if ($oldest !== null && ! Chronicle::newEntryQuery()->where('stream', $this->stream)->where('sequence', '>', $completeFrom)->exists()) {
                $this->error("A verification failed since the last full pass, and entries before sequence $completeFrom are gone. Nothing after sequence $completeFrom is left, and nothing the chain binds can be verified before the next entry is recorded.");

                return self::FAILURE;
            }

            $this->warn($oldest === null
                ? 'A verification failed since the last full pass; running full verification.'
                : "A verification failed since the last full pass, and entries before sequence $completeFrom are gone; verifying what is left from sequence ".($completeFrom + 1).', the first entry the chain binds.');

            // The walk reads entries and checkpoints, not anchors. When what
            // failed was an anchor check, passing without it would leave a
            // pass as the stream's last verification with the anchors unread.
            $failedChecks = VerificationRun::anchorFailuresSinceFullPass($this->stream);

            if ($failedChecks !== []) {
                $this->anchorsOwed = true;
                $this->owedAnchorsFrom = $this->earliestFailedCheckpoint($failedChecks);

                if (! $this->option('anchors')) {
                    $this->warn('An anchor check failed since the last full pass; checking the anchors as well.');
                }
            }

            return $oldest === null
                ? $this->verifyLedger($verifier)
                : $this->reportIncremental($verifier->verifyRetained(), 'resume');
        }

        if ($this->resumePoint === null) {
            $this->warn('Resume found no previous run; running full verification.');

            return $this->verifyLedger($verifier);
        }

        return $this->reportIncremental($verifier->verifyFrom($this->resumePoint), 'resume');
    }

    /**
     * The checkpoint a run recorded as its resume point, if it still exists.
     */
    protected function checkpointOf(?VerificationRun $run): ?Checkpoint
    {
        if ($run?->last_checkpoint_id === null) {
            return null;
        }

        return Checkpoint::query()->where('stream', $this->stream)->find($run->last_checkpoint_id);
    }

    /**
     * The earliest checkpoint the failed anchor checks stopped at. Null as
     * soon as one of them cannot be placed - a run written before the outcome
     * columns or a checkpoint that is gone - so that nothing a failed check may
     * have covered is left out.
     *
     * @param  list<VerificationRun>  $failedChecks
     */
    protected function earliestFailedCheckpoint(array $failedChecks): ?Checkpoint
    {
        $failed = [];

        foreach ($failedChecks as $run) {
            // Read past the accessor: before the outcome migration the column
            // is not there, and a strict model throws on a missing attribute.
            $failureId = $run->getAttributes()['failure_id'] ?? null;

            $checkpoint = $failureId === null
                ? null
                : Checkpoint::query()->where('stream', $this->stream)->whereKey($failureId)->first();

            if ($checkpoint === null) {
                return null;
            }

            $failed[] = $checkpoint;
        }

        return $this->earliest($failed);
    }

    /**
     * The checkpoint the anchor check of a resume starts at; null for every
     * checkpoint. With --anchors it is the resume point; a check that is owed
     * starts where the failed one stopped; with both, the earlier.
     */
    protected function resumeAnchorsFrom(): ?Checkpoint
    {
        $bounds = [];

        if ($this->option('anchors')) {
            $bounds[] = $this->resumePoint;
        }

        if ($this->anchorsOwed) {
            $bounds[] = $this->owedAnchorsFrom;
        }

        $known = array_values(array_filter($bounds));

        return count($known) === count($bounds) ? $this->earliest($known) : null;
    }

    /**
     * @param  list<Checkpoint>  $checkpoints
     */
    protected function earliest(array $checkpoints): ?Checkpoint
    {
        usort($checkpoints, fn (Checkpoint $a, Checkpoint $b): int => [$a->created_at->getTimestamp(), $a->id] <=> [$b->created_at->getTimestamp(), $b->id]);

        return $checkpoints[0] ?? null;
    }

    /**
     * The checkpoints of the stream, oldest first: the order they were created
     * in, as in their chain. Never by `entry_count`. It dropped after a prune
     * before 1.18, and the signature of a checkpoint covers when it was
     * created but not its count.
     *
     * @return Builder<Checkpoint>
     */
    protected function checkpointsOldestFirst(): Builder
    {
        return Checkpoint::query()
            ->where('stream', $this->stream)
            ->orderBy('created_at')
            ->orderBy('id');
    }

    protected function newestCheckpoint(): ?Checkpoint
    {
        return $this->checkpointsOldestFirst()
            ->reorder()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Limit the checkpoints to those from one on (`>`) or up to one (`<`), the
     * one itself included.
     *
     * @param  Builder<Checkpoint>  $query
     * @param  '>'|'<'  $direction
     */
    protected function limitTo(Builder $query, string $direction, Checkpoint $checkpoint): void
    {
        $createdAt = $checkpoint->getRawOriginal('created_at');

        $query->where(fn (Builder $bound) => $bound
            ->where('created_at', $direction, $createdAt)
            ->orWhere(fn (Builder $same) => $same
                ->where('created_at', $createdAt)
                ->where('id', $direction.'=', $checkpoint->id)));
    }

    protected function resumeTableAvailable(): bool
    {
        $table = Config::string('chronicle.tables.verification_runs', 'chronicle_verification_runs');
        /** @var string|null $connection */
        $connection = Config::get('chronicle.connection');

        return Schema::connection($connection)->hasTable($table);
    }

    /**
     * Whether the runs table has the columns of the
     * `add_outcome_to_chronicle_verification_runs` migration. Looked at for
     * every run recorded, never remembered: the migration can land between two
     * streams of one invocation.
     */
    protected function outcomeColumnsAvailable(): bool
    {
        $table = Config::string('chronicle.tables.verification_runs', 'chronicle_verification_runs');
        /** @var string|null $connection */
        $connection = Config::get('chronicle.connection');

        return Schema::connection($connection)->hasColumns($table, VerificationRun::OUTCOME_COLUMNS);
    }

    /**
     * Record how verification of the stream went, then fire its event: a
     * listener finds the run, and cannot keep it from being written.
     *
     * A pass an anchor check still follows is kept back until that check has
     * finished (see {@see self::$pendingPass}).
     */
    protected function recordResult(string $mode, VerificationResult $result): void
    {
        $outcome = ['mode' => $mode, 'result' => $result, 'run' => $this->runOf(
            $mode,
            $result->checked(),
            $result->hasFailed() ? ($result->failureType() ?? 'unknown') : null,
            $result->entryId(),
        )];

        if ($result->isValid() && $this->anchorCheckDue()) {
            $this->pendingPass = $outcome;

            return;
        }

        VerificationEvents::fire($this->recordOutcome($outcome));
    }

    /**
     * A checkpoint given to start from or end at, whose signature is not valid.
     */
    protected function recordBadCheckpoint(string $failureCode, Checkpoint $checkpoint): void
    {
        $result = new VerificationResult;
        $result->fail($failureCode, $checkpoint->id);

        $this->recordResult('from-checkpoint', $result);
    }

    /**
     * Write the run of an outcome and return the event to fire for it.
     *
     * @param  array{mode: string, result: VerificationResult, run: array<string, mixed>|null}  $outcome
     */
    protected function recordOutcome(array $outcome): VerificationPassed|VerificationFailed
    {
        $run = $outcome['run'] === null ? null : VerificationRun::create($outcome['run']);

        return VerificationEvents::forResult(
            $outcome['result'],
            VerificationScope::from($outcome['mode']),
            $this->stream,
            $run?->id,
        );
    }

    /**
     * The run to record for the stream: a pass, or with a failure
     * code a failure and where it stopped. Only a pass of a mode that walks the
     * stream from its start carries a checkpoint, the one `--resume` continues
     * from: the latest when the run began (see {@see self::$latestCheckpointId}).
     *
     * When the code is deployed before the outcome migration, the run is
     * written with the columns the table had before it: `status` still says
     * whether it passed, and the timing and the place of a failure are left out.
     *
     * Null when there is no table to record it in.
     *
     * @return array<string, mixed>|null
     */
    protected function runOf(string $mode, int $verifiedCount, ?string $failureCode = null, ?string $failureId = null): ?array
    {
        if (! $this->resumeTableAvailable()) {
            return null;
        }

        $passed = $failureCode === null;
        $marksProgress = $passed && in_array($mode, VerificationRun::RESUMABLE_MODES, true);

        $run = [
            'mode' => $mode,
            'stream' => $this->stream,
            'last_checkpoint_id' => $marksProgress ? $this->latestCheckpointId : null,
            'verified_count' => $verifiedCount,
            'status' => $passed ? VerificationRun::STATUS_PASSED : VerificationRun::STATUS_FAILED,
        ];

        if ($this->outcomeColumnsAvailable()) {
            $run += [
                'started_at' => $this->startedAt,
                'finished_at' => now(),
                'failure_code' => $failureCode,
                'failure_id' => $failureId,
                'failure_sequence' => $failureId === null ? null : $this->sequenceForEntry($failureId),
            ];
        }

        return $run;
    }

    /**
     * Write the pass that waited for the anchor check, now that it finished,
     * and return the event to fire for it.
     */
    protected function recordPendingPass(): VerificationPassed|VerificationFailed|null
    {
        $event = $this->pendingPass === null ? null : $this->recordOutcome($this->pendingPass);

        $this->pendingPass = null;

        return $event;
    }

    protected function verifyAnchors(AnchorVerifier $anchorVerifier): int
    {
        // If this throws, nothing is recorded: the walk's pass with it.
        $checkpoints = $this->checkpointsInScope();
        $result = $anchorVerifier->verify($checkpoints);

        // The pass first: a failed check has to be the later of the two runs.
        $walkEvent = $this->recordPendingPass();

        if ($result->hasFailed()) {
            $this->error('Anchor verification failed.');
            $this->line('Type: '.$result->failureType());

            if (($result->entryId() ?? '') !== '') {
                $this->line('Checkpoint: '.$result->entryId());
            }

            if (($provider = $result->anchorFailure()?->provider) !== null) {
                $this->line("Provider: $provider");
            }

            $run = $this->runOf(VerificationRun::MODE_ANCHORS, 0, $result->failureType() ?? 'unknown', $result->entryId());

            if ($run !== null) {
                VerificationRun::create($run);
            }
        } else {
            $this->line("✓ Anchors verified: {$result->checked()}");
        }

        // Only now that both runs are written: a listener that ends the
        // process must not leave the pass on record without the failure.
        if ($walkEvent !== null) {
            VerificationEvents::fire($walkEvent);
        }

        VerificationEvents::fire(VerificationEvents::forAnchors($result, $checkpoints));

        if ($result->hasFailed()) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Checkpoint>
     */
    protected function checkpointsInScope(): Collection
    {
        /** @var string|null $fromId */
        $fromId = $this->option('from-checkpoint');
        /** @var string|null $toId */
        $toId = $this->option('to-checkpoint');

        // Oldest first: a failed check stops at the first bad one, and the
        // owed one starts there.
        $query = $this->checkpointsOldestFirst();

        if ($this->fellBackToFull) {
            /** @var Collection<int, Checkpoint> $every */
            $every = $query->get();

            return $every;
        }

        if ($this->option('resume')) {
            $from = $this->resumeAnchorsFrom();

            if ($from !== null) {
                $this->limitTo($query, '>', $from);
            }

            /** @var Collection<int, Checkpoint> $resumed */
            $resumed = $query->get();

            return $resumed;
        }

        if ($this->option('since-last-checkpoint')) {
            return Collection::make(array_filter([$this->newestCheckpoint()]));
        }

        if ($fromId !== null) {
            $from = Checkpoint::query()->where('stream', $this->stream)->find($fromId);
            if ($from !== null) {
                $this->limitTo($query, '>', $from);
            }
            if ($toId !== null) {
                $to = Checkpoint::query()->where('stream', $this->stream)->find($toId);
                if ($to !== null) {
                    $this->limitTo($query, '<', $to);
                }
            }
        }

        /** @var Collection<int, Checkpoint> $all */
        $all = $query->get();

        return $all;
    }

    /**
     * @throws JsonException
     */
    protected function verifyRange(IntegrityVerifier $verifier, ?string $fromId, ?string $toId): int
    {
        if ($fromId === null || $toId === null) {
            $this->error('Both --from and --to entry ULIDs are required for a range verification.');

            return self::FAILURE;
        }

        $fromSequence = $this->sequenceForEntry($fromId);
        if ($fromSequence === null) {
            $this->error("From-entry [$fromId] not found.");

            return self::FAILURE;
        }

        $toSequence = $this->sequenceForEntry($toId);
        if ($toSequence === null) {
            $this->error("To-entry [$toId] not found.");

            return self::FAILURE;
        }

        if ($fromSequence > $toSequence) {
            $this->error("From-entry sequence ($fromSequence) is after to-entry sequence ($toSequence).");

            return self::FAILURE;
        }

        return $this->reportIncremental(
            $verifier->verifyEntryRange($fromSequence, $toSequence),
            'entry-range',
        );
    }

    protected function sequenceForEntry(string $id): ?int
    {
        $sequence = Chronicle::newEntryQuery()->where('stream', $this->stream)->whereKey($id)->value('sequence');

        return is_numeric($sequence) ? (int) $sequence : null;
    }
}
