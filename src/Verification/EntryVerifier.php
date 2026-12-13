<?php

declare(strict_types=1);

namespace Chronicle\Verification;

use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Hashing\ChainHasher;
use Chronicle\Streams\StreamSchema;
use Chronicle\Support\CanonicalPayloadSerializer;
use JsonException;

/**
 * Verifies a single entry's payload hash and chain link to its predecessor.
 *
 * Fires VerificationPassed or VerificationFailed, unless the verifier comes
 * from withoutEvents().
 */
final class EntryVerifier
{
    use ComparesEntryColumns, FiresVerificationEvents;

    public function __construct(
        protected readonly CanonicalPayloadSerializer $serializer,
        protected readonly ChainHasher $chainHasher,
    ) {
        //
    }

    /**
     * @throws JsonException
     */
    public function verify(string $id): EntryVerificationResult
    {
        StreamSchema::assertReadable();

        $result = $this->check($id);

        $this->fire(VerificationEvents::forEntry($result));

        return $result;
    }

    /**
     * @throws JsonException
     */
    protected function check(string $id): EntryVerificationResult
    {
        $entry = Chronicle::newEntryQuery()->find($id);

        if ($entry === null) {
            return EntryVerificationResult::notFound($id);
        }

        $canonical = $this->serializer->serialize($entry->payload);
        $expectedPayloadHash = hash('sha256', $canonical);

        if (! hash_equals($expectedPayloadHash, (string) $entry->payload_hash)) {
            return EntryVerificationResult::failure($entry, VerificationFailure::PayloadHashMismatch->value);
        }

        if (! $this->columnsMatchPayload($entry, $entry->payload, $this->serializer)) {
            return EntryVerificationResult::failure($entry, VerificationFailure::ColumnPayloadDivergence->value);
        }

        /** @var string $previousChainHash */
        $previousChainHash = Chronicle::newEntryQuery()
            ->where('stream', $entry->stream)
            ->where('sequence', '<', $entry->sequence)
            ->orderByDesc('sequence')
            ->value('chain_hash') ?? ChainHasher::genesis($entry->stream);

        $expectedChainHash = $this->chainHasher->hash($previousChainHash, $entry->payload_hash);

        if (! hash_equals($expectedChainHash, (string) $entry->chain_hash)) {
            return EntryVerificationResult::failure($entry, VerificationFailure::ChainHashMismatch->value);
        }

        return EntryVerificationResult::ok($entry);
    }
}
