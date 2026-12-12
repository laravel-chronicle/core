<?php

declare(strict_types=1);

namespace Chronicle\Verification;

use Chronicle\Events\ExportVerificationFailed;
use Chronicle\Events\ExportVerificationPassed;
use Chronicle\Events\VerificationFailed;
use Chronicle\Events\VerificationPassed;
use Chronicle\Streams\StreamName;
use Illuminate\Support\Facades\Event;
use Throwable;
use WeakMap;

/**
 * Builds and fires the verification events.
 *
 * @internal
 */
final class VerificationEvents
{
    /**
     * The verifiers that fire nothing. Kept here as some of them are readonly
     * classes, which cannot be copied with a property changed on PHP 8.2.
     *
     * @var WeakMap<object, true>|null
     */
    private static ?WeakMap $silent = null;

    public static function silence(object $verifier): void
    {
        self::$silent ??= new WeakMap;
        self::$silent[$verifier] = true;
    }

    public static function isSilent(object $verifier): bool
    {
        return isset(self::$silent[$verifier]);
    }

    /**
     * Fire an event without letting a listener get in the way: what it throws
     * is reported. A broken alert must not hide the result it was about, nor
     * keep the streams after it from being verified.
     */
    public static function fire(object $event): void
    {
        try {
            Event::dispatch($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The event for the result of a ledger verification.
     */
    public static function forResult(
        VerificationResult $result,
        VerificationScope $scope,
        string $stream,
        ?string $runId = null,
    ): VerificationPassed|VerificationFailed {
        if ($result->isValid()) {
            return new VerificationPassed(
                scope: $scope,
                stream: $stream,
                checked: $result->checked(),
                fromSequence: $result->fromSequence(),
                toSequence: $result->toSequence(),
                runId: $runId,
            );
        }

        // Only a failure at an entry has a sequence; the id is a checkpoint's
        // otherwise, and empty when there was nothing to stop at.
        $atEntry = $result->failureSequence() !== null;
        $id = $result->entryId() === '' ? null : $result->entryId();

        return new VerificationFailed(
            scope: $scope,
            stream: $stream,
            failureCode: $result->failureType() ?? 'unknown',
            entryId: $atEntry ? $id : null,
            sequence: $result->failureSequence(),
            checkpointId: $atEntry ? null : $id,
            fromSequence: $result->fromSequence(),
            toSequence: $result->toSequence(),
            runId: $runId,
        );
    }

    /**
     * The event for the result of verifying a single entry.
     */
    public static function forEntry(EntryVerificationResult $result): VerificationPassed|VerificationFailed
    {
        $entry = $result->entry;

        if ($entry !== null && $result->isValid()) {
            return new VerificationPassed(
                scope: VerificationScope::Entry,
                stream: $entry->stream,
                checked: 1,
                fromSequence: $entry->sequence,
                toSequence: $entry->sequence,
            );
        }

        return new VerificationFailed(
            scope: VerificationScope::Entry,
            stream: $entry?->stream,
            failureCode: $result->failureCode() ?? 'unknown',
            entryId: $entry->id ?? $result->missingId,
            sequence: $entry?->sequence,
            checkpointId: null,
            fromSequence: $entry?->sequence,
            toSequence: $entry?->sequence,
        );
    }

    /**
     * The event for the result of verifying the export at a path.
     */
    public static function forExport(ExportVerificationResult $result, string $path): ExportVerificationPassed|ExportVerificationFailed
    {
        if (! $result->isValid()) {
            return new ExportVerificationFailed(path: $path, failureCode: $result->failureCode() ?? 'unknown');
        }

        return new ExportVerificationPassed(
            path: $path,
            stream: $result->stream() ?? StreamName::DEFAULT,
            entryCount: $result->entryCount() ?? 0,
            datasetHash: $result->datasetHash() ?? '',
            chainHead: $result->chainHead(),
        );
    }
}
