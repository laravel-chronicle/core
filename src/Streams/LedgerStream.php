<?php

declare(strict_types=1);

namespace Chronicle\Streams;

use Chronicle\ChronicleManager;
use Chronicle\Entry\EntryBuilder;
use Chronicle\Query\LedgerQuery;

/**
 * A handle on one named stream of the ledger.
 *
 * Example:
 *
 * Chronicle::stream('tenant:12')->record()
 *      ->actor($user)
 *      ->action('invoice.sent')
 *      ->subject($invoice)
 *      ->commit();
 */
final readonly class LedgerStream
{
    public function __construct(
        protected ChronicleManager $manager,
        protected string $name,
    ) {
        //
    }

    public function name(): string
    {
        return $this->name;
    }

    public function isDefault(): bool
    {
        return StreamName::isDefault($this->name);
    }

    /**
     * Start an entry that is appended to this stream.
     */
    public function record(): EntryBuilder
    {
        return $this->manager->record()->stream($this->name);
    }

    /**
     * Query only this stream's entries.
     */
    public function query(): LedgerQuery
    {
        return $this->manager->query()->inStream($this->name);
    }
}
