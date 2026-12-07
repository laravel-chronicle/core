<?php

declare(strict_types=1);

namespace Chronicle\Console\Commands;

use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Lifecycle\LegalHold;
use Chronicle\Streams\StreamName;
use Illuminate\Console\Command;

/**
 * Artisan command that places or releases a legal hold on a subject, blocking erasure and pruning.
 */
final class LegalHoldCommand extends Command
{
    protected $signature = 'chronicle:legal-hold
        {action : place or release}
        {type : Subject type}
        {id : Subject id}
        {--reason= : Reason for the hold}
        {--by= : Who placed the hold}
        {--stream= : Limit the hold to this stream (default: every stream)}';

    protected $description = 'Place or release a legal hold on a subject (blocks erasure/pruning)';

    public function handle(): int
    {
        /** @var string $action */
        $action = $this->argument('action');
        /** @var string $type */
        $type = $this->argument('type');
        /** @var string $id */
        $id = $this->argument('id');

        /** @var string|null $reason */
        $reason = $this->option('reason');
        /** @var string|null $by */
        $by = $this->option('by');

        /** @var string|null $stream */
        $stream = $this->option('stream');

        if ($stream !== null) {
            try {
                StreamName::validate($stream);
            } catch (InvalidStreamException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        return match ($action) {
            'place' => $this->place($type, $id, $reason, $by, $stream),
            'release' => $this->release($type, $id, $stream),
            default => $this->unknown($action),
        };
    }

    protected function place(string $type, string $id, ?string $reason, ?string $by, ?string $stream): int
    {
        LegalHold::place($type, $id, $reason, $by, $stream);
        $this->info("Legal hold placed on [$type:$id]".($stream !== null ? " in stream [$stream]." : '.'));

        return self::SUCCESS;
    }

    protected function release(string $type, string $id, ?string $stream): int
    {
        $released = LegalHold::release($type, $id, $stream);
        $this->info($released > 0
            ? "Legal hold released on [$type:$id]".($stream !== null ? " in stream [$stream]." : '.')
            : "No active legal hold on [$type:$id]".($stream !== null ? " in stream [$stream]." : '.'));

        return self::SUCCESS;
    }

    protected function unknown(string $action): int
    {
        $this->error("Unknown action \"$action\". Use \"place\" or \"release\".");

        return self::FAILURE;
    }
}
