<?php

declare(strict_types=1);

namespace Chronicle\Console\Commands;

use Chronicle\Anchoring\AnchorManager;
use Chronicle\Anchoring\CheckpointAnchorer;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Facades\Chronicle;
use Chronicle\Streams\StreamName;
use Illuminate\Console\Command;
use Throwable;

/**
 * Class CreateCheckpointCommand
 *
 * Creates a cryptographic checkpoint anchoring the current
 * Chronicle ledger head.
 */
final class CreateCheckpointCommand extends Command
{
    /**
     * Command signature.
     */
    protected $signature = 'chronicle:checkpoint
        {--anchor : Anchor the new checkpoint synchronously}
        {--stream= : Checkpoint this stream instead of the default one}
        {--all-streams : Checkpoint every stream}';

    /**
     * Command description.
     */
    protected $description = 'Create a cryptographic checkpoint for the Chronicle ledger';

    /**
     * Execute the command.
     */
    public function handle(CheckpointCreator $creator): int
    {
        /** @var string|null $stream */
        $stream = $this->option('stream');

        if ($this->option('all-streams') && $stream !== null) {
            $this->error('Pass either --stream or --all-streams, not both.');

            return self::FAILURE;
        }

        try {
            $streams = match (true) {
                (bool) $this->option('all-streams') => Chronicle::streams(),
                default => [StreamName::normalize($stream)],
            };
        } catch (Throwable $e) {
            $this->error('Checkpoint creation failed.');
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($streams === []) {
            $this->warn('No streams yet; nothing to checkpoint.');

            return self::SUCCESS;
        }

        $exit = self::SUCCESS;

        foreach ($streams as $name) {
            // A registered stream whose entries were all pruned has no head to anchor.
            if ($this->option('all-streams') && ! Chronicle::newEntryQuery()->where('stream', $name)->exists()) {
                $this->line("Skipping stream [$name]: it has no entries.");

                continue;
            }

            if (! $this->checkpointStream($creator, $name, labelled: count($streams) > 1 || $this->option('all-streams'))) {
                $exit = self::FAILURE;
            }
        }

        return $exit;
    }

    protected function checkpointStream(CheckpointCreator $creator, string $stream, bool $labelled): bool
    {
        $label = $labelled || ! StreamName::isDefault($stream) ? " for stream [$stream]" : '';

        $this->info("Creating Chronicle checkpoint{$label}...");

        try {
            $checkpoint = $creator->create($stream);

            $this->info('Checkpoint created successfully.');

            $this->line('ID: '.$checkpoint->id);

            if ($label !== '') {
                $this->line('Stream: '.$checkpoint->stream);
            }

            $this->line('Chain Hash: '.$checkpoint->chain_hash);
            $this->line('Algorithm: '.$checkpoint->algorithm);
            $this->line('Key ID: '.$checkpoint->key_id);
            $this->line('Created At: '.$checkpoint->created_at);

            if ($this->option('anchor')) {
                $manager = app(AnchorManager::class);
                $anchorer = app(CheckpointAnchorer::class);

                foreach ($manager->providerNames() as $providerName) {
                    try {
                        $anchorer->anchor($checkpoint, $providerName);
                        $this->line("Anchored via [$providerName].");
                    } catch (Throwable $e) {
                        $this->error("Anchor via [$providerName] failed: {$e->getMessage()}");
                    }
                }
            }

            return true;
        } catch (Throwable $e) {
            $this->error('Checkpoint creation failed.');
            $this->error($e->getMessage());

            return false;
        }
    }
}
