<?php

declare(strict_types=1);

namespace Chronicle\Exports;

use Chronicle\Contracts\SigningProvider;
use Chronicle\Exceptions\ExportWriteException;
use Chronicle\Streams\StreamName;
use JsonException;

/**
 * Signs Chronicle export datasets.
 */
final class ExportSigner
{
    protected SigningProvider $signer;

    public function __construct(SigningProvider $signer)
    {
        $this->signer = $signer;
    }

    /**
     * Sign a canonical payload containing all manifest fields.
     *
     * The export of a non-default stream also signs its stream name, so it
     * cannot be passed off as another stream's. The default stream's payload is
     * the one exports always signed, which keeps every existing export valid.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    public function sign(
        string $datasetHash,
        int $entryCount,
        ?string $firstEntryId,
        ?string $lastEntryId,
        ?string $chainHead,
        string $stream = StreamName::DEFAULT,
    ): array {
        $canonical = self::canonicalPayload($datasetHash, $entryCount, $firstEntryId, $lastEntryId, $chainHead, $stream);

        $signature = $this->signer->sign($canonical);

        return [
            'signature' => $signature,
            'algorithm' => $this->signer->algorithm(),
            'key_id' => $this->signer->keyId(),
        ];
    }

    /**
     * The exact bytes an export signature covers. Shared with ExportVerifier so
     * signing and verification never drift.
     *
     * @throws JsonException
     */
    public static function canonicalPayload(
        string $datasetHash,
        int $entryCount,
        ?string $firstEntryId,
        ?string $lastEntryId,
        ?string $chainHead,
        string $stream = StreamName::DEFAULT,
    ): string {
        return json_encode([
            'dataset_hash' => $datasetHash,
            'entry_count' => $entryCount,
            'first_entry_id' => $firstEntryId,
            'last_entry_id' => $lastEntryId,
            'chain_head' => $chainHead,
            ...(StreamName::isDefault($stream) ? [] : ['stream' => $stream]),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Write the signature file.
     *
     * @param  array<string, mixed>  $signature
     */
    public function write(string $path, array $signature): void
    {
        try {
            $json = json_encode(
                $signature,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw ExportWriteException::encodeFailed('signature');
        }

        if (@file_put_contents($path, $json) === false) {
            throw ExportWriteException::writeFailed($path);
        }
    }
}
