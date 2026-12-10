<?php

declare(strict_types=1);

namespace Chronicle\Entry;

use Chronicle\Streams\StreamName;
use Chronicle\Streams\StreamSchema;

/**
 * Represents an audit entry currently being processed
 * through the Chronicle pipeline.
 *
 * A PendingEntry is mutable while inside the pipeline.
 * Once persisted, it becomes an immutable Entry record.
 */
final class PendingEntry
{
    /**
     * Base entry attributes produced by EntryBuilder.
     *
     * @var array<string, mixed>
     */
    protected array $attributes;

    /**
     * Canonical payload representation.
     *
     * @var array<string, mixed>
     */
    protected array $payload = [];

    /**
     * SHA-256 hash of the canonical payload.
     */
    protected ?string $payloadHash = null;

    /**
     * Chain hash linking this entry with the previous one.
     */
    protected ?string $chainHash = null;

    /**
     * Monotonic ledger sequence assigned at chain time.
     */
    protected ?int $sequence = null;

    /**
     * Checkpoint identifier.
     */
    protected ?string $checkpointId = null;

    /**
     * The schema to write to while a streams migration is still to run. Null
     * on a migrated ledger, and until a write found otherwise.
     */
    protected ?StreamSchema $streamSchema = null;

    /**
     * Create a new pending entry.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(array $attributes)
    {
        $this->attributes = $attributes;
    }

    /**
     * Get entry attributes.
     *
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /**
     * Get a single attribute.
     */
    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /**
     * The stream this entry is appended to. Entries of the default stream
     * carry no `stream` attribute, so their hashed payload is unchanged.
     */
    public function stream(): string
    {
        $stream = $this->attributes['stream'] ?? null;

        return is_string($stream) && $stream !== '' ? $stream : StreamName::DEFAULT;
    }

    /**
     * Set a single attribute.
     */
    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    /**
     * Set a canonical payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public function setPayload(array $payload): void
    {
        $this->payload = $payload;
    }

    /**
     * Get canonical payload.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }

    /**
     * Set the payload hash.
     */
    public function setPayloadHash(string $hash): void
    {
        $this->payloadHash = $hash;
    }

    /**
     * Get payload hash.
     */
    public function payloadHash(): ?string
    {
        return $this->payloadHash;
    }

    /**
     * Set chain hash.
     */
    public function setChainHash(string $hash): void
    {
        $this->chainHash = $hash;
    }

    /**
     * Get chain hash.
     */
    public function chainHash(): ?string
    {
        return $this->chainHash;
    }

    /**
     * Set the monotonic ledger sequence.
     */
    public function setSequence(int $sequence): void
    {
        $this->sequence = $sequence;
    }

    /**
     * Get the monotonic ledger sequence.
     */
    public function sequence(): ?int
    {
        return $this->sequence;
    }

    /**
     * Set checkpoint id.
     */
    public function setCheckpointId(string $checkpointId): void
    {
        $this->checkpointId = $checkpointId;
    }

    /**
     * Write this entry to the schema as it is while a streams migration is
     * still to run, or (null) to the migrated schema.
     *
     * @internal
     */
    public function onStreamSchema(?StreamSchema $schema): void
    {
        $this->streamSchema = $schema;
    }

    /**
     * @internal
     */
    public function streamSchema(): ?StreamSchema
    {
        return $this->streamSchema;
    }

    /**
     * Convert a pending entry into a database payload.
     *
     * `without_stream_column` is present, and true, only while the entries
     * table has no `stream` column yet: the database driver then leaves the
     * column out of the insert.
     *
     * @return array<string, mixed>
     */
    public function toDatabasePayload(): array
    {
        $payload = $this->databasePayload();

        if ($this->streamSchema !== null && ! $this->streamSchema->streamColumn) {
            $payload['without_stream_column'] = true;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function databasePayload(): array
    {
        return array_merge($this->attributes, [
            'payload' => $this->payload,
            'payload_hash' => $this->payloadHash,
            'chain_hash' => $this->chainHash,
            'stream' => $this->stream(),
            'sequence' => $this->sequence,
            'checkpoint_id' => $this->checkpointId,
        ]);
    }
}
