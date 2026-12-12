<?php

declare(strict_types=1);

namespace Chronicle\Doctor;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Whether the ledger has the tables and columns of this version. Made for one
 * run of the doctor, as it remembers the answer.
 *
 * @internal
 */
final class LedgerSchema
{
    /**
     * The columns of every table, by its key in `chronicle.tables`.
     *
     * @var array<string, list<string>>
     */
    public const TABLES = [
        'entries' => ['id', 'actor_type', 'actor_id', 'action', 'subject_type', 'subject_id', 'payload', 'payload_hash', 'chain_hash', 'sequence', 'checkpoint_id', 'metadata', 'tags', 'correlation_id', 'diff', 'context', 'created_at', 'stream'],
        'checkpoints' => ['id', 'chain_hash', 'signature', 'algorithm', 'key_id', 'metadata', 'created_at', 'head_id', 'entry_count', 'previous_checkpoint_id', 'stream'],
        'checkpoint_anchors' => ['id', 'checkpoint_id', 'provider', 'reference', 'proof', 'status', 'anchored_at', 'created_at'],
        'verification_runs' => ['id', 'mode', 'last_checkpoint_id', 'verified_count', 'status', 'created_at', 'updated_at', 'stream', 'started_at', 'finished_at', 'failure_code', 'failure_id', 'failure_sequence'],
        'subject_keys' => ['id', 'subject_type', 'subject_id', 'wrapped_dek', 'kek_id', 'status', 'created_at', 'erased_at'],
        'legal_holds' => ['id', 'subject_type', 'subject_id', 'reason', 'placed_by', 'placed_at', 'released_at', 'stream'],
        'streams' => ['stream', 'created_at'],
    ];

    protected ?bool $complete = null;

    /**
     * What is not there, each as "table x" or "column y of x".
     *
     * @return list<string>
     */
    public function missing(): array
    {
        /** @var string|null $connection */
        $connection = Config::get('chronicle.connection');
        $schema = Schema::connection($connection);
        $missing = [];

        foreach (self::TABLES as $key => $columns) {
            $table = Config::string("chronicle.tables.$key", "chronicle_$key");
            $existing = array_map(strtolower(...), $schema->getColumnListing($table));

            if ($existing === []) {
                $missing[] = "table $table";

                continue;
            }

            $absent = array_diff($columns, $existing);

            if ($absent !== []) {
                $missing[] = (count($absent) === 1 ? 'column ' : 'columns ').implode(', ', $absent)." of $table";
            }
        }

        return $missing;
    }

    /**
     * Whether the checks that read the tables can run.
     */
    public function isComplete(): bool
    {
        if ($this->complete === null) {
            try {
                $this->complete = $this->missing() === [];
            } catch (Throwable) {
                $this->complete = false;
            }
        }

        return $this->complete;
    }
}
