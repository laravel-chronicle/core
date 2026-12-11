<?php

declare(strict_types=1);

namespace Chronicle\Entry;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Encryption\EntryDecryptor;
use Chronicle\Exceptions\ImmutabilityViolationException;
use Chronicle\Support\MorphTypes;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\LazyCollection;
use JsonException;
use SodiumException;

/**
 * The Chronicle audit entry.
 *
 * This model is READ-ONLY after creation.
 * Any attempt to update or delete a persisted
 * entry throws ImmutabilityViolationException.
 *
 * Do not call Entry::create() or new Entry()
 * directly in the application code.
 * Use Chronicle::record()->...->commit() exclusively.
 *
 * Stable, subclassable public API. Point `chronicle.models.entry` at a subclass
 * to extend this model; the subclass must not relax immutability or alter the
 * hashed columns. See InvalidEntryModelException.
 *
 * @property string $id
 * @property string $actor_type
 * @property string $actor_id
 * @property string $action
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property array<string, mixed> $payload
 * @property string $payload_hash
 * @property string $chain_hash
 * @property string $stream
 * @property int $sequence
 * @property string|null $checkpoint_id
 * @property array<int, string> $tags
 * @property string|null $correlation_id
 * @property array<string, array{old: mixed, new: mixed}>|null $diff
 * @property CarbonImmutable $created_at
 * @property array<string,mixed> $metadata
 * @property array<string,mixed> $context
 */
class Entry extends Model
{
    use HasUlids;

    /**
     * The connection used by Chronicle at runtime.
     */
    public function getConnectionName(): ?string
    {
        /** @var string|null $configured */
        $configured = Config::get('chronicle.connection');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return parent::getConnectionName();
    }

    /**
     * The table associated with the model.
     * Reads from config so it can be overridden.
     */
    public function getTable(): string
    {
        return Config::string('chronicle.tables.entries', 'chronicle_entries');
    }

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * Chronicle entries have created_at only - no updated_at.
     */
    public $timestamps = false;

    /**
     * These columns may be mass-assigned on the initial insert.
     * After insertion, the model is immutable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'actor_type',
        'actor_id',
        'action',
        'subject_type',
        'subject_id',
        'payload',
        'payload_hash',
        'diff',
        'chain_hash',
        'stream',
        'sequence',
        'checkpoint_id',
        'metadata',
        'tags',
        'correlation_id',
        'context',
        'created_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return string[]
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'metadata' => 'array',
            'tags' => 'array',
            'diff' => 'array',
            'context' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Prevent updates to persisted entries.
     */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw ImmutabilityViolationException::onUpdate();
        }

        return parent::save($options);
    }

    /**
     * Prevent updates via fill and save patterns.
     */
    public function update(array $attributes = [], array $options = []): bool
    {
        if ($this->exists) {
            throw ImmutabilityViolationException::onUpdate();
        }

        return parent::update($attributes, $options);
    }

    /**
     * Prevent soft or hard deletes.
     */
    public function delete(): ?bool
    {
        throw ImmutabilityViolationException::onDelete();
    }

    /**
     * Prevent force deletes.
     */
    public function forceDelete(): bool
    {
        throw ImmutabilityViolationException::onDelete();
    }

    /**
     * Checkpoint anchoring this entry.
     *
     * @return BelongsTo<Checkpoint, $this>
     */
    public function checkpoint(): BelongsTo
    {
        return $this->belongsTo(Checkpoint::class, 'checkpoint_id');
    }

    /**
     * Decrypt the metadata field for display. Returns plaintext when the
     * subject DEK exists, the raw value when it was never encrypted, or an
     * erased tombstone when the DEK has been destroyed.
     *
     * @throws SodiumException
     * @throws JsonException
     */
    public function decryptedMetadata(): mixed
    {
        return $this->decryptor()->field($this, 'metadata');
    }

    /**
     * @throws SodiumException
     * @throws JsonException
     */
    public function decryptedContext(): mixed
    {
        return $this->decryptor()->field($this, 'context');
    }

    /**
     * @throws JsonException
     * @throws SodiumException
     */
    public function decryptedDiff(): mixed
    {
        return $this->decryptor()->field($this, 'diff');
    }

    /**
     * Whether this entry's subject has been erased (its DEK destroyed).
     */
    public function erased(): bool
    {
        return $this->decryptor()->isErased($this);
    }

    protected function decryptor(): EntryDecryptor
    {
        /** @var EntryDecryptor $decryptor */
        $decryptor = app(EntryDecryptor::class);

        return $decryptor;
    }

    /**
     * Scope entries for a specific actor, stored under its class name or its
     * morph alias.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    final public function scopeForActor(Builder $query, Model $actor): Builder
    {
        return $query
            ->whereIn('actor_type', MorphTypes::forModel($actor))
            ->where('actor_id', $actor->getKey());
    }

    /**
     * Scope entries for a specific subject, stored under its class name or its
     * morph alias.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    final public function scopeForSubject(Builder $query, Model $subject): Builder
    {
        return $query
            ->whereIn('subject_type', MorphTypes::forModel($subject))
            ->where('subject_id', $subject->getKey());
    }

    /**
     * Scope entries to one stream (hash chain).
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    final public function scopeInStream(Builder $query, string $stream): Builder
    {
        return $query->where('stream', $stream);
    }

    /**
     * Scope entries by action name.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    final public function scopeAction(Builder $query, string $action): Builder
    {
        return $query->where('action', $action);
    }

    /**
     * Scope entries for correlation identifier.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    final public function scopeCorrelation(Builder $query, string $id): Builder
    {
        return $query->where('correlation_id', $id);
    }

    /**
     * Scope entries belonging to a workflow tree.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    final public function scopeWorkflow(Builder $query, string $rootCorrelation): Builder
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $rootCorrelation);

        return $query->whereRaw(
            "correlation_id LIKE ? ESCAPE '!'",
            [$escaped.'%']
        );
    }

    /**
     * Scope entries by action prefix (dot-namespace pattern).
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    final public function scopeActionPrefix(Builder $query, string $prefix): Builder
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix);

        return $query->whereRaw("action LIKE ? ESCAPE '!'", [$escaped.'%']);
    }

    /**
     * Scope entries containing a tag.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    final public function scopeWithTag(Builder $query, string $tag): Builder
    {
        return $query->whereJsonContains('tags', $tag);
    }

    /**
     * Scope entries containing multiple tags.
     *
     * @param  Builder<$this>  $query
     * @param  list<string>  $tags
     * @return Builder<$this>
     */
    final public function scopeWithTags(Builder $query, array $tags): Builder
    {
        foreach ($tags as $tag) {
            $query->whereJsonContains('tags', $tag);
        }

        return $query;
    }

    /**
     * Scope entries within a time range.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    final public function scopeBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query->whereBetween('created_at', [$start, $end]);
    }

    /**
     * Scope entries in reverse chronological order.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    final public function scopeLatestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('id');
    }

    /**
     * Cursor paginate entries in ledger order.
     *
     * This ensures stable pagination for large ledgers
     * without using expensive OFFSET queries.
     *
     * @param  Builder<$this>  $query
     * @return CursorPaginator<int, $this>
     */
    final public function scopeCursorPaginateLedger(
        Builder $query,
        int $perPage = 50,
        ?string $cursor = null
    ): CursorPaginator {
        return $query
            ->orderBy('id')
            ->cursorPaginate(
                perPage: $perPage,
                cursor: $cursor,
            );
    }

    /**
     * Cursor paginate entries in reverse order.
     *
     * @param  Builder<$this>  $query
     * @return CursorPaginator<int, $this>
     */
    final public function scopeCursorPaginateLatest(
        Builder $query,
        int $perPage = 50,
        ?string $cursor = null
    ): CursorPaginator {
        return $query
            ->orderByDesc('id')
            ->cursorPaginate(
                perPage: $perPage,
                cursor: $cursor,
            );
    }

    /**
     * Stream entries in ledger order.
     *
     * This allows processing large audit datasets
     * without loading them fully into memory.
     *
     * @param  Builder<$this>  $query
     * @return LazyCollection<int, $this>
     */
    final public function scopeStream(Builder $query): LazyCollection
    {
        return $query
            ->orderBy('id')
            ->cursor();
    }

    /**
     * Stream entries in reverse ledger order.
     *
     * @param  Builder<$this>  $query
     * @return LazyCollection<int, $this>
     */
    final public function scopeStreamLatest(Builder $query): LazyCollection
    {
        return $query
            ->orderByDesc('id')
            ->cursor();
    }
}
