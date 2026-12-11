<?php

declare(strict_types=1);

namespace Chronicle\Contracts;

use Chronicle\Entry\Entry;

/**
 * Contract for all Chronicle storage backends.
 *
 * A driver receives a PendingEntry (the fully-built, validated entry value
 * object) and is responsible for persisting it and returning a hydrated Entry
 * model.
 *
 * Drivers must be stateless - each store() call is independent.
 */
interface StorageDriver
{
    /**
     * Persist the pending entry and return the stored Entry model.
     *
     * Implementations must guarantee that the returned Entry reflects
     * exactly what was stored - no field may be silently altered.
     *
     * The array may carry `without_stream_column => true`. It is not a field
     * of the entry: it says the ledger's `stream` column is still to be
     * migrated, and that an entry of the default stream is being written the
     * way the schema as it is expects. A driver that writes to the ledger's
     * tables must then leave `stream` out of the row; any other driver can
     * ignore the key, and must not store it.
     *
     * @param  array<string, mixed>  $entry
     */
    public function store(array $entry): Entry;
}
