<?php

declare(strict_types=1);

namespace Chronicle\Verification;

/**
 * Enumerates the reasons an entry or ledger verification can fail.
 */
enum VerificationFailure: string
{
    // Entry-level
    case NotFound = 'not_found';
    case PayloadHashMismatch = 'payload_hash_mismatch';
    case ChainHashMismatch = 'chain_hash_mismatch';
    case ColumnPayloadDivergence = 'column_payload_divergence';

    // Ledger-level (IntegrityVerifier)
    case CheckpointMissing = 'checkpoint_missing';
    case CheckpointSignatureInvalid = 'checkpoint_signature_invalid';
    case UnknownKey = 'unknown_key';

    // The key is configured but cannot verify: the signature could not be checked.
    case KeyUnusable = 'key_unusable';

    // verifyRetained(): a pruned stream holds nothing the chain binds yet.
    case NothingBound = 'nothing_bound';

    // Checkpoint-chain / segment
    case CheckpointChainBroken = 'checkpoint_chain_broken';
    case CheckpointHeadMismatch = 'checkpoint_head_mismatch';
    case SegmentDiscontinuous = 'segment_discontinuous';
    case StreamMismatch = 'stream_mismatch';
    case AnchorInvalid = 'anchor_invalid';

    // A provider's own record holds an anchor of a checkpoint that is gone.
    case AnchorWithoutCheckpoint = 'anchor_without_checkpoint';

    // A provider's own record of anchors could not be listed.
    case AnchorIndexUnreadable = 'anchor_index_unreadable';

    // Export-level
    case EntriesMissing = 'entries_missing';
    case ManifestMissing = 'manifest_missing';
    case SignatureMissing = 'signature_missing';
    case ManifestUnreadable = 'manifest_unreadable';
    case ManifestInvalidJson = 'manifest_invalid_json';
    case ManifestInvalid = 'manifest_invalid';
    case SignatureUnreadable = 'signature_unreadable';
    case SignatureInvalidJson = 'signature_invalid_json';
    case SignatureInvalidFormat = 'signature_invalid_format';
    case SignatureInvalid = 'signature_invalid';
    case EntriesUnreadable = 'entries_unreadable';
    case EntriesInvalidJson = 'entries_invalid_json';
    case EntriesInvalidFormat = 'entries_invalid_format';
    case ChainInvalid = 'chain_invalid';
    case DatasetHashMismatch = 'dataset_hash_mismatch';
    case EntryCountMismatch = 'entry_count_mismatch';
    case FirstEntryMismatch = 'first_entry_mismatch';
    case LastEntryMismatch = 'last_entry_mismatch';
    case ChainHeadMismatch = 'chain_head_mismatch';
}
