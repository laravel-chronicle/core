<?php

declare(strict_types=1);

namespace Chronicle\Verification;

/**
 * What a ledger verification looked at. Where the verification is recorded,
 * the value is the `mode` of its {@see VerificationRun}.
 */
enum VerificationScope: string
{
    /** The whole stream. */
    case Full = 'full';

    /** From the checkpoint of the last full or resumed pass to the head. */
    case Resume = 'resume';

    case SinceLastCheckpoint = 'since-last-checkpoint';

    /** From a given checkpoint to another one, or to the head. */
    case FromCheckpoint = 'from-checkpoint';

    /** A range of entries, read from the checkpoint before it to the one after. */
    case EntryRange = 'entry-range';

    /** A segment whose bounds the caller passed to the verifier. */
    case Segment = 'segment';

    /** The checkpoint chain, without the entries. */
    case CheckpointsOnly = 'checkpoints-only';

    /** A single entry. */
    case Entry = 'entry';
}
