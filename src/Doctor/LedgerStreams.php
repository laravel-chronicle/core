<?php

declare(strict_types=1);

namespace Chronicle\Doctor;

use Chronicle\Facades\Chronicle;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The streams the doctor looks at.
 *
 * @internal
 */
final class LedgerStreams
{
    /**
     * The most streams to name one by one; the rest is counted.
     */
    public const NAMED = 5;

    /**
     * The streams that have entries. One whose entries were all pruned has
     * nothing left to checkpoint or verify.
     *
     * @return list<string>
     */
    public function withEntries(): array
    {
        $streams = Config::string('chronicle.tables.streams', 'chronicle_streams');
        $entries = Chronicle::newEntryQuery()->getModel()->getTable();
        /** @var string|null $connection */
        $connection = Config::get('chronicle.connection');

        $names = DB::connection($connection)->table($streams)
            ->whereExists(fn (Builder $query) => $query
                ->selectRaw('1')
                ->from($entries)
                ->whereColumn("$entries.stream", "$streams.stream"))
            ->orderBy("$streams.stream")
            ->pluck("$streams.stream");

        return array_values(array_filter($names->all(), is_string(...)));
    }
}
