<?php

declare(strict_types=1);

namespace Chronicle\Verification;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;

/**
 * The outcome of one `chronicle:verify` run on one stream, passed or failed.
 *
 * A passed run of a full or resumed verification also marks progress: it
 * records the last fully-verified checkpoint so `--resume` can continue from
 * there instead of re-walking from genesis. A failed run, and the runs of the
 * partial modes, never do (see {@see self::scopeResumable()}).
 *
 * @property string $id
 * @property string $mode
 * @property string $stream
 * @property string|null $last_checkpoint_id
 * @property int $verified_count
 * @property string $status `completed` (passed) or `failed`
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $finished_at
 * @property string|null $failure_code The verifier's failure code, e.g. `chain_hash_mismatch`
 * @property string|null $failure_id Entry (or checkpoint) the run stopped at
 * @property int|null $failure_sequence Sequence of that entry in the stream, when it is one
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class VerificationRun extends Model
{
    use HasUlids;

    /**
     * Status of a run that passed. The only value written before failures were.
     */
    public const STATUS_PASSED = 'completed';

    public const STATUS_FAILED = 'failed';

    /**
     * Modes that verify the whole stream from its genesis, so a run in one of
     * them vouches for everything up to its checkpoint.
     */
    public const RESUMABLE_MODES = ['full', 'resume'];

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'mode',
        'stream',
        'last_checkpoint_id',
        'verified_count',
        'status',
        'started_at',
        'finished_at',
        'failure_code',
        'failure_id',
        'failure_sequence',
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
        $table = Config::string('chronicle.tables.verification_runs', 'chronicle_verification_runs');

        return $table;
    }

    /**
     * The latest run of a stream, passed or failed; null when it never ran.
     */
    public static function latestFor(string $stream): ?self
    {
        return self::query()->forStream($stream)->latestFirst()->first();
    }

    public function isPassed(): bool
    {
        return $this->status === self::STATUS_PASSED;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePassed(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PASSED);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeFailed(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_FAILED);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForStream(Builder $query, string $stream): Builder
    {
        return $query->where('stream', $stream);
    }

    /**
     * Newest first, the id breaking a tie between runs in the same second.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeLatestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * The runs `--resume` may continue from: passed, and of a mode that
     * verified the stream from its start. Anything else - a failed run, or a
     * partial mode that never looked at the entries before its checkpoint -
     * proves nothing about them.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeResumable(Builder $query): Builder
    {
        return $query->passed()->whereIn('mode', self::RESUMABLE_MODES);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return string[]
     */
    protected function casts(): array
    {
        return [
            'verified_count' => 'integer',
            'failure_sequence' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
