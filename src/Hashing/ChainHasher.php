<?php

declare(strict_types=1);

namespace Chronicle\Hashing;

use Chronicle\Streams\StreamName;

/**
 * Class ChainHasher
 *
 * Computes the hash linking entries together in the Chronicle ledger.
 *
 * chain_hash = SHA256(previous_chain_hash + payload_hash)
 *
 * Every stream is its own chain and starts from its own genesis seed.
 */
final class ChainHasher
{
    /**
     * Seed used as the "previous chain hash" for the first entry of the
     * default stream, the single chain of a ledger that predates streams.
     */
    public const GENESIS = '0';

    /**
     * Prefix that binds a non-default stream's name into its genesis seed.
     */
    public const STREAM_GENESIS_PREFIX = 'chronicle:stream:';

    /**
     * The "previous chain hash" for the first entry of a stream.
     *
     * The default stream keeps the original seed, so a ledger written before
     * streams existed verifies unchanged. Any other stream is seeded with
     * SHA-256('chronicle:stream:' + name): its first chain hash differs from
     * every other stream's even for an identical payload, and a stream cannot
     * be renamed or spliced into another without breaking its first link.
     */
    public static function genesis(string $stream = StreamName::DEFAULT): string
    {
        return StreamName::isDefault($stream)
            ? self::GENESIS
            : hash('sha256', self::STREAM_GENESIS_PREFIX.$stream);
    }

    /**
     * Generate the chain hash.
     */
    public function hash(string $previousChainHash, string $payloadHash): string
    {
        return hash('sha256', $previousChainHash.$payloadHash);
    }
}
