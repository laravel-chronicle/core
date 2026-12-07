<?php

declare(strict_types=1);

namespace Chronicle\Checkpoints;

use Chronicle\Anchoring\AnchorManager;
use Chronicle\Contracts\SigningProvider;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Jobs\AnchorCheckpointJob;
use Chronicle\Streams\StreamName;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Class CheckpointCreator
 *
 * Responsible for creating cryptographic checkpoints
 * that anchor the Chronicle ledger.
 */
final class CheckpointCreator
{
    protected SigningProvider $signer;

    protected AnchorManager $anchors;

    public function __construct(SigningProvider $signer, AnchorManager $anchors)
    {
        $this->signer = $signer;
        $this->anchors = $anchors;
    }

    /**
     * Create a checkpoint for the current head of a stream (the default
     * stream when none is given).
     *
     * Each stream has its own checkpoint chain: the checkpoint covers that
     * stream's entries only, and links to that stream's previous checkpoint.
     *
     * @throws Throwable
     */
    public function create(string $stream = StreamName::DEFAULT): Checkpoint
    {
        StreamName::validate($stream);

        $connection = Config::get('chronicle.connection');
        $connection = is_string($connection) ? $connection : null;

        $created = false;

        $checkpoint = DB::connection($connection)->transaction(function () use (&$created, $stream) {
            // Resolve the head by sequence (the canonical ledger order), not id.
            /** @var Entry|null $head */
            $head = Chronicle::newEntryQuery()
                ->where('stream', $stream)
                ->orderByDesc('sequence')
                ->lockForUpdate()
                ->first(['id', 'sequence', 'chain_hash']);

            if ($head === null) {
                throw new RuntimeException(
                    StreamName::isDefault($stream)
                        ? 'Cannot create checkpoint: ledger is empty.'
                        : "Cannot create checkpoint: stream [$stream] is empty."
                );
            }

            $chainHash = $head->chain_hash;

            $existing = Checkpoint::where('chain_hash', $chainHash)->first();

            if ($existing) {
                return $existing;
            }

            $id = (string) Str::ulid();
            $createdAt = now();

            $entryCount = Chronicle::newEntryQuery()
                ->where('stream', $stream)
                ->where('sequence', '<=', $head->sequence)
                ->count();

            // value('id') returns mixed; it is only stored into the create()
            // attributes array (no cast), so no narrowing annotation is needed.
            $previousCheckpointId = Checkpoint::query()
                ->where('stream', $stream)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->value('id');

            $signaturePayload = $this->signaturePayload(
                id: $id,
                chainHash: $chainHash,
                algorithm: $this->signer->algorithm(),
                keyId: $this->signer->keyId(),
                createdAt: $createdAt->getTimestamp(),
                stream: $stream,
            );

            $signature = $this->signer->sign($signaturePayload);

            $checkpoint = Checkpoint::create([
                'id' => $id,
                'chain_hash' => $chainHash,
                'stream' => $stream,
                'signature' => $signature,
                'algorithm' => $this->signer->algorithm(),
                'key_id' => $this->signer->keyId(),
                'head_id' => $head->id,
                'entry_count' => $entryCount,
                'previous_checkpoint_id' => $previousCheckpointId,
                'created_at' => $createdAt,
            ]);

            // Stamp checkpoint_id on covered, still-unanchored entries. This is a
            // query-builder UPDATE, so it bypasses the Entry model immutability
            // guard by design; checkpoint_id is NOT part of any hashed payload,
            // so no payload_hash/chain_hash is affected.
            Chronicle::newEntryQuery()
                ->where('stream', $stream)
                ->whereNull('checkpoint_id')
                ->where('sequence', '<=', $head->sequence)
                ->update(['checkpoint_id' => $id]);

            $created = true;

            return $checkpoint;
        });

        if ($created) {
            $this->dispatchAnchoring($checkpoint);
        }

        return $checkpoint;
    }

    /**
     * The exact bytes a checkpoint signature covers. Shared with IntegrityVerifier
     * so signing and verification never drift.
     *
     * A checkpoint of a non-default stream also signs its stream, so it cannot
     * be presented as another stream's. The default stream's payload is the one
     * checkpoints always signed, which keeps every existing signature valid.
     *
     * @throws JsonException
     */
    public static function signaturePayload(
        string $id,
        string $chainHash,
        string $algorithm,
        ?string $keyId,
        int $createdAt,
        string $stream = StreamName::DEFAULT,
    ): string {
        return json_encode([
            'id' => $id,
            'chain_hash' => $chainHash,
            'algorithm' => $algorithm,
            'key_id' => $keyId,
            'created_at' => $createdAt,
            ...(StreamName::isDefault($stream) ? [] : ['stream' => $stream]),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    protected function dispatchAnchoring(Checkpoint $checkpoint): void
    {
        if (! $this->anchors->enabled()) {
            return;
        }

        $queue = Config::get('chronicle.anchoring.queue');
        $queue = is_string($queue) && $queue !== '' ? $queue : null;

        foreach ($this->anchors->providerNames() as $providerName) {
            $job = new AnchorCheckpointJob($checkpoint->id, $providerName);

            if ($queue !== null) {
                $job->onQueue($queue);
            }

            dispatch($job);
        }
    }
}
