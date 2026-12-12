<?php

declare(strict_types=1);

namespace Chronicle\Console\Commands;

use Carbon\CarbonInterface;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Facades\Chronicle;
use Chronicle\Signing\KeyRing;
use Chronicle\Streams\StreamName;
use Chronicle\Verification\AnchorVerifier;
use Chronicle\Verification\CheckpointChainVerifier;
use Chronicle\Verification\EntryVerifier;
use Chronicle\Verification\IntegrityVerifier;
use Chronicle\Verification\VerificationFailure;
use Chronicle\Verification\VerificationResult;
use Chronicle\Verification\VerificationRun;
use Chronicle\Verification\VerifiesCheckpointSignature;
use Illuminate\Console\Command;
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
     * The checkpoint a resume continued from; null when the stream was walked
     * from its start. Bounds the anchors a resume checks.
     */
    protected ?Checkpoint $resumedFrom = null;

    /**
     * Set when an anchor check of the stream failed and none has passed since:
     * the resume then checks the anchors whether or not --anchors was given,
     * so that the walk it records as passed is not one that skipped them.
     */
    protected bool $anchorsOwed = false;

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
            $this->noteOtherStreams();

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
     * A plain run verifies the default stream only; say so when others exist,
     * so an operator is not left thinking the whole ledger was checked.
     */
    protected function noteOtherStreams(): void
    {
        if ($this->option('stream') !== null) {
            return;
        }

        $others = array_values(array_filter(
            Chronicle::streams(),
            fn (string $name): bool => ! StreamName::isDefault($name),
        ));

        if ($others !== []) {
            $this->comment(sprintf(
                'Verifying the default stream only; %d other stream(s) exist. Use --stream=<name> or --all-streams.',
                count($others),
            ));
        }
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
        $this->resumedFrom = null;
        $this->anchorsOwed = false;

        $verifier = $verifier->forStream($this->stream);
        $chainVerifier = $chainVerifier->forStream($this->stream);

        if ($this->option('resume')) {
            $resumeExit = $this->verifyResume($verifier);

            if ($resumeExit !== self::SUCCESS || ! ($this->option('anchors') || $this->anchorsOwed)) {
                return $resumeExit;
            }

            return $this->verifyAnchors($anchorVerifier);
        }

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

            return $this->verifyLedger($verifier);
        }

        $baseExit = match (true) {
            (bool) $this->option('checkpoints-only') => $this->reportIncremental($chainVerifier->verify(), 'checkpoints-only'),
            $rangeMode => $this->verifyRange($verifier, $fromEntry, $toEntry),
            $fromCheckpoint !== null => $this->verifySegmentRange($verifier, $keyRing, $fromCheckpoint),
            (bool) $this->option('since-last-checkpoint') => $this->verifySinceLastCheckpoint($verifier),
            default => $this->verifyLedger($verifier),
        };

        if ($baseExit !== self::SUCCESS || ! $this->option('anchors')) {
            return $baseExit;
        }

        return $this->verifyAnchors($anchorVerifier);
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

        $fromFailure = $this->checkpointSignatureFailure($from, $keyRing);
        if ($fromFailure !== null) {
            $this->error("From-checkpoint signature invalid [$fromFailure].");
            $this->recordRun('from-checkpoint', 0, $fromFailure, $from->id);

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

        $toFailure = $this->checkpointSignatureFailure($to, $keyRing);
        if ($toFailure !== null) {
            $this->error("To-checkpoint signature invalid [$toFailure].");
            $this->recordRun('from-checkpoint', 0, $toFailure, $to->id);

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
        $last = Checkpoint::query()
            ->where('stream', $this->stream)
            ->orderByDesc('entry_count')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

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

    protected function reportIncremental(VerificationResult $result, string $mode): int
    {
        $this->info("Verifying Chronicle ledger ($mode)...");
        $this->newLine();

        if ($result->hasFailed()) {
            $this->error('Integrity violation detected.');
            $this->line('Type: '.$result->failureType());
            $this->line('Record: '.$result->entryId());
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
            $this->error('Integrity violation detected.');

            $this->line('Type: '.$result->failureType());
            $this->line('Entry: '.$result->entryId());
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

        if ($lastRun !== null && ! $lastRun->isPassed()) {
            $this->warn('A verification failed since the last full pass; running full verification.');

            // The walk reads entries and checkpoints, not anchors. When what
            // failed was an anchor check, passing without it would leave a
            // pass as the stream's last verification with the anchors unread.
            if (VerificationRun::anchorCheckFailedSinceFullPass($this->stream)) {
                $this->anchorsOwed = true;

                if (! $this->option('anchors')) {
                    $this->warn('An anchor check failed since the last full pass; checking the anchors as well.');
                }
            }

            return $this->verifyLedger($verifier);
        }

        $checkpoint = $lastRun?->last_checkpoint_id === null
            ? null
            : Checkpoint::query()->where('stream', $this->stream)->find($lastRun->last_checkpoint_id);

        if ($checkpoint === null) {
            $this->warn('Resume found no previous run; running full verification.');

            return $this->verifyLedger($verifier);
        }

        $this->resumedFrom = $checkpoint;

        return $this->reportIncremental($verifier->verifyFrom($checkpoint), 'resume');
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

    protected function recordResult(string $mode, VerificationResult $result): void
    {
        $this->recordRun(
            $mode,
            $result->checked(),
            $result->hasFailed() ? ($result->failureType() ?? 'unknown') : null,
            $result->entryId(),
        );
    }

    /**
     * Record how verification of the stream went: a pass, or with a failure
     * code a failure and where it stopped. Only a pass of a mode that walks the
     * stream from its start carries a checkpoint, the one `--resume` continues from.
     *
     * When the code is deployed before the outcome migration, the run is
     * written with the columns the table had before it: `status` still says
     * whether it passed, and the timing and the place of a failure are left out.
     */
    protected function recordRun(string $mode, int $verifiedCount, ?string $failureCode = null, ?string $failureId = null): void
    {
        if (! $this->resumeTableAvailable()) {
            return;
        }

        $passed = $failureCode === null;
        $lastCheckpointId = null;

        if ($passed && in_array($mode, VerificationRun::RESUMABLE_MODES, true)) {
            /** @var string|null $lastCheckpointId */
            $lastCheckpointId = Checkpoint::query()
                ->where('stream', $this->stream)
                ->orderByDesc('entry_count')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->value('id');
        }

        $run = [
            'mode' => $mode,
            'stream' => $this->stream,
            'last_checkpoint_id' => $lastCheckpointId,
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

        VerificationRun::create($run);
    }

    protected function verifyAnchors(AnchorVerifier $anchorVerifier): int
    {
        $result = $anchorVerifier->verify($this->checkpointsInScope());

        if ($result->hasFailed()) {
            $this->error('Anchor verification failed.');
            $this->line('Type: '.$result->failureType());
            $this->line('Checkpoint: '.$result->entryId());
            $this->recordRun(VerificationRun::MODE_ANCHORS, 0, $result->failureType() ?? 'unknown', $result->entryId());

            return self::FAILURE;
        }

        $this->line("✓ Anchors verified: {$result->checked()}");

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

        $query = Checkpoint::query()->where('stream', $this->stream)->orderBy('entry_count');

        if ($this->option('resume')) {
            // The checkpoints of the part the resume read: from the one it
            // continued from, or all of them when it walked the whole stream.
            if ($this->resumedFrom !== null) {
                $query->where('entry_count', '>=', $this->resumedFrom->entry_count);
            }

            /** @var Collection<int, Checkpoint> $resumed */
            $resumed = $query->get();

            return $resumed;
        }

        if ($this->option('since-last-checkpoint')) {
            return (clone $query)->reorder()->orderByDesc('entry_count')->limit(1)->get();
        }

        if ($fromId !== null) {
            $from = Checkpoint::query()->where('stream', $this->stream)->find($fromId);
            if ($from !== null) {
                $query->where('entry_count', '>=', $from->entry_count);
            }
            if ($toId !== null) {
                $to = Checkpoint::query()->where('stream', $this->stream)->find($toId);
                if ($to !== null) {
                    $query->where('entry_count', '<=', $to->entry_count);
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
