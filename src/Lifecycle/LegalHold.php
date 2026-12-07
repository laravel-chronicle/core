<?php

declare(strict_types=1);

namespace Chronicle\Lifecycle;

use Chronicle\Streams\StreamName;
use Chronicle\Support\MorphTypes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;

/**
 * A litigation/legal hold on a subject. While an active hold exists
 * (released_at is null), the subject cannot be erased or pruned.
 *
 * A hold may be limited to one stream: it then protects the subject's entries
 * in that stream only, and pruning leaves other streams alone. A hold without
 * a stream covers every stream, which is how holds placed before streams
 * existed behave. Erasure destroys a subject's key for every stream, so a hold
 * in any stream blocks it.
 *
 * @property string $id
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $stream
 * @property string|null $reason
 * @property string|null $placed_by
 * @property Carbon $placed_at
 * @property Carbon|null $released_at
 */
class LegalHold extends Model
{
    use HasUlids;

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'id',
        'subject_type',
        'subject_id',
        'stream',
        'reason',
        'placed_by',
        'placed_at',
        'released_at',
    ];

    public function getConnectionName(): ?string
    {
        /** @var string|null $configured */
        $configured = Config::get('chronicle.connection');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return parent::getConnectionName();
    }

    public function getTable(): string
    {
        return Config::string('chronicle.tables.legal_holds', 'chronicle_legal_holds');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return string[]
     */
    protected function casts(): array
    {
        return [
            'placed_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
        ];
    }

    /**
     * Active holds on a subject, placed under its class name or its morph alias.
     *
     * With a stream, only the holds that protect that stream: the ones placed
     * on it and the ones placed on every stream. Without, any active hold.
     *
     * @param  Builder<LegalHold>  $query
     * @return Builder<LegalHold>
     */
    public function scopeActiveFor(Builder $query, string $subjectType, string $subjectId, ?string $stream = null): Builder
    {
        return $query
            ->whereIn('subject_type', MorphTypes::variants($subjectType))
            ->where('subject_id', $subjectId)
            ->whereNull('released_at')
            ->when($stream !== null, fn (Builder $holds) => $holds->where(
                fn (Builder $either) => $either->whereNull('stream')->orWhere('stream', $stream)
            ));
    }

    /**
     * Whether the subject is held: in the given stream, or, without one, in any.
     */
    public static function isHeld(string $subjectType, string $subjectId, ?string $stream = null): bool
    {
        return self::query()->activeFor($subjectType, $subjectId, $stream)->exists();
    }

    /**
     * Place a hold on a subject, on one stream or, without $stream, on all of
     * them. Placing a hold that is already covered returns the one that covers it.
     */
    public static function place(
        string $subjectType,
        string $subjectId,
        ?string $reason = null,
        ?string $by = null,
        ?string $stream = null,
    ): self {
        if ($stream !== null) {
            StreamName::validate($stream);
        }

        $existing = $stream === null
            ? self::query()->activeFor($subjectType, $subjectId)->whereNull('stream')->first()
            : self::query()->activeFor($subjectType, $subjectId, $stream)->first();

        if ($existing !== null) {
            return $existing;
        }

        return self::create([
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'stream' => $stream,
            'reason' => $reason,
            'placed_by' => $by,
            'placed_at' => Carbon::now('UTC'),
        ]);
    }

    /**
     * Release the subject's active holds: the one on $stream only, or, without
     * it, every one. A hold on all streams is not released by naming a stream.
     */
    public static function release(string $subjectType, string $subjectId, ?string $stream = null): int
    {
        return self::query()
            ->activeFor($subjectType, $subjectId)
            ->when($stream !== null, fn (Builder $holds) => $holds->where('stream', $stream))
            ->update(['released_at' => Carbon::now('UTC')]);
    }
}
