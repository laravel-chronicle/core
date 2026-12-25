<?php

declare(strict_types=1);

use Chronicle\Encryption\LocalKeyEncryptionProvider;
use Chronicle\Entry\Entry;
use Chronicle\Signing\Ed25519SigningProvider;
use Chronicle\Validation\ActionValidator;
use Chronicle\Validation\ActorPresenceValidator;
use Chronicle\Validation\CorrelationValidator;
use Chronicle\Validation\DiffStructureValidator;
use Chronicle\Validation\PayloadSerializableValidator;
use Chronicle\Validation\PayloadSizeValidator;
use Chronicle\Validation\SubjectValidator;
use Chronicle\Validation\TagLimitValidator;
use Chronicle\Validation\TagsValidator;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;

return [
    /*
    |--------------------------------------------------------------------------
    | Default Storage Driver
    |--------------------------------------------------------------------------
    |
    | The driver Chronicle uses to persist audit entries. Built-in drivers:
    |
    | 'eloquent' / 'database' - Synchronous write via Laravel's database layer. Default.
    | 'queued' - Async write via queue (single worker, or a FIFO queue).
    | 'array' - In-memory. For testing only.
    | 'null' - Discards all entries silently. For testing or local dev.
    |
    */
    'driver' => env('CHRONICLE_DRIVER', 'eloquent'),

    /*
    |--------------------------------------------------------------------------
    | Database Connection
    |--------------------------------------------------------------------------
    |
    | The named database connection Chronicle uses for its tables. Set this if
    | you want Chronicle to use a dedicated database separate from your
    | application - the recommended production setup.
    |
    | When null, the default Laravel connection is used.
    |
    */
    'connection' => env('CHRONICLE_DB_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Async Queue Configuration
    |--------------------------------------------------------------------------
    |
    | Used when driver = 'queued'. Chronicle chain hashes are order-sensitive,
    | so entries MUST be persisted in dispatch order. On a queue that cannot
    | guarantee ordering, that means a single worker:
    |
    |   php artisan queue:work --queue=chronicle --tries=1
    |
    | Concurrent workers on such a queue cannot fork the chain. On PostgreSQL
    | each write takes an advisory lock on the entries table before reading
    | the head, so they serialise. On other engines `sequence` and `chain_hash`
    | are uniquely indexed and the head is taken with a row lock, but depending
    | on the engine and its isolation level a losing write can fail on that
    | unique index. Because the job runs with tries = 1 it is not retried: it
    | lands in failed_jobs, missing from the ledger until replayed. Either way,
    | entries are chained in the order workers pick them up, not the order they
    | were dispatched.
    |
    | A FIFO queue removes the race. Every entry is dispatched under one message
    | group (see message_group below) and SQS keeps at most one message per group
    | in flight, so ordering holds no matter how many workers run - at the cost
    | of one entry in flight at a time. On Laravel Cloud, create a managed FIFO
    | queue and set:
    |
    |   QUEUE_CONNECTION=cloud
    |   CHRONICLE_QUEUE=chronicle.fifo
    |
    | Laravel Cloud appends the '.fifo' suffix when it provisions the queue, so
    | a managed FIFO queue named 'chronicle' must be dispatched to as
    | 'chronicle.fifo'. Name it explicitly: SQS derives the FIFO message
    | attributes from the queue name, so leaving `name` blank - dispatching to
    | the connection's default queue - is only safe when that connection's own
    | default queue name carries the suffix.
    |
    | `name` and `connection` must each be a string, or blank to fall back to
    | the queue connection's own default.
    |
    */
    'queue' => [
        'connection' => env('CHRONICLE_QUEUE_CONNECTION'),
        'name' => env('CHRONICLE_QUEUE', 'chronicle'),

        /*
        |----------------------------------------------------------------------
        | FIFO Message Group
        |----------------------------------------------------------------------
        |
        | The SQS message group entries are dispatched under on a FIFO queue.
        | FIFO queues order messages only within a group, and a hash chain is one
        | sequence, so this MUST be a single stable value per stream - anything
        | that varies per entry would let entries persist out of order. Entries of
        | the default stream are dispatched under exactly this value; entries of
        | any other stream under this value, ":" and the stream name, so streams
        | are ordered independently and persist in parallel. Change it only to
        | namespace separate ledgers that share one queue.
        |
        | Must satisfy SQS's own rules for a group ID: at most 128 characters of
        | alphanumerics and punctuation, with no whitespace.
        |
        | Sent on standard SQS queues too: the real target queue is resolved
        | after the job supplies its group, so Chronicle cannot tell the two
        | apart. Real SQS treats it as a fair-queue tenant marker, imposing no
        | ordering. Ignored by every non-SQS queue driver.
        |
        */
        'message_group' => env('CHRONICLE_QUEUE_MESSAGE_GROUP', 'chronicle'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Streams
    |--------------------------------------------------------------------------
    |
    | Every entry belongs to a stream, and every stream is its own hash chain
    | with its own sequence, checkpoints, exports and verification. Entries
    | written without naming one go to the `default` stream, the single chain of
    | a ledger without streams. Name one with Chronicle::stream('tenant:12').
    |
    | `resolver` is an optional class implementing
    | Chronicle\Contracts\StreamResolver. It picks the stream of every entry
    | recorded without an explicit one, from application context such as the
    | current tenant. Leave it null to write to the default stream.
    |
    */
    'streams' => [
        'resolver' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Data Retention
    |--------------------------------------------------------------------------
    |
    | Used by `chronicle:prune`. Set default_retention_days to null to
    | disable automatic pruning, or to a whole number of days from 1.
    |
    */
    'prune' => [
        'default_retention_days' => env('CHRONICLE_RETENTION_DAYS'),
        'respect_checkpoints' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Table Names
    |--------------------------------------------------------------------------
    |
    | The database table names used by Chronicle. Change these before running
    | migrations if the defaults conflict with your schema.
    |
    */
    'tables' => [
        'entries' => env('CHRONICLE_TABLE_ENTRIES', 'chronicle_entries'),
        'checkpoints' => env('CHRONICLE_TABLE_CHECKPOINTS', 'chronicle_checkpoints'),
        'checkpoint_anchors' => env('CHRONICLE_TABLE_CHECKPOINT_ANCHORS', 'chronicle_checkpoint_anchors'),
        'verification_runs' => env('CHRONICLE_TABLE_VERIFICATION_RUNS', 'chronicle_verification_runs'),
        'subject_keys' => env('CHRONICLE_TABLE_SUBJECT_KEYS', 'chronicle_subject_keys'),
        'legal_holds' => env('CHRONICLE_TABLE_LEGAL_HOLDS', 'chronicle_legal_holds'),
        'streams' => env('CHRONICLE_TABLE_STREAMS', 'chronicle_streams'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Eloquent Models
    |--------------------------------------------------------------------------
    |
    | The Eloquent model Chronicle uses for audit entries. Point this at your
    | own subclass of Chronicle\Entry\Entry to add accessors, relationships, or
    | casts. The override MUST extend Chronicle\Entry\Entry so the immutability
    | guarantee and hash-chain contract are preserved. Leave as the default for
    | identical behavior to previous versions.
    |
    */
    'models' => [
        'entry' => Entry::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Reference Resolution
    |--------------------------------------------------------------------------
    |
    | Controls how stored (type, id) references are turned back into display
    | labels. label_attribute is the model attribute read when a label is
    | requested with hydration (Chronicle::referenceLabel($type, $id, true)).
    | Reverse resolution honours Relation::morphMap() and never queries the
    | database unless hydration is explicitly requested.
    |
    | use_morph_map stores a model's morph alias (Relation::morphMap()) as its
    | actor_type / subject_type instead of its class name. Lookups by type -
    | forActor(), forSubject(), subject keys, legal holds, pruning - match
    | both names, so a ledger with entries from before and after turning it
    | on keeps working. Turning it off again is safe for the same reason.
    |
    */
    'references' => [
        'label_attribute' => 'name',
        'use_morph_map' => env('CHRONICLE_USE_MORPH_MAP', false),
    ],

    'signing' => [
        /*
        |----------------------------------------------------------------------
        | Signing Enforcement
        |----------------------------------------------------------------------
        |
        | When true, Chronicle will throw a RuntimeException at boot if the
        | active signing key cannot be resolved (e.g. missing private key).
        | Only the active key is validated - verify-only keys are not checked.
        |
        */
        'enforce_on_boot' => env('CHRONICLE_SIGNING_ENFORCE_ON_BOOT', false),

        /*
        |----------------------------------------------------------------------
        | Active Key
        |----------------------------------------------------------------------
        |
        | The ID of the key used to sign new checkpoints and exports.
        | Must match a key defined in `signing.keys`.
        |
        */
        'active' => env('CHRONICLE_ACTIVE_KEY', 'chronicle-dev-key'),

        /*
        |----------------------------------------------------------------------
        | Key Ring
        |----------------------------------------------------------------------
        |
        | All signing keys, past and present. Chronicle resolves the correct
        | verifier from this ring using the (algorithm, key_id) stored in each
        | checkpoint/export, so retired keys must remain here with at least
        | their public_key to allow historic verification.
        |
        | Each entry requires:
        |   provider   - a class implementing Chronicle\Contracts\SigningProvider
        |   algorithm  - e.g. 'ed25519', 'ecdsa-p256'
        |   public_key - base64-encoded public key (always required)
        |   private_key - base64-encoded private key (omit or null for verify-only)
        |
        */
        'keys' => [
            'chronicle-dev-key' => [
                'provider' => Ed25519SigningProvider::class,
                'algorithm' => 'ed25519',
                'private_key' => env('CHRONICLE_PRIVATE_KEY'),
                'public_key' => env('CHRONICLE_PUBLIC_KEY'),
            ],
        ],
    ],

    'anchoring' => [
        /*
        |----------------------------------------------------------------------
        | External Anchoring
        |----------------------------------------------------------------------
        |
        | Opt-in. When enabled, each new checkpoint is anchored with every
        | configured provider after the checkpoint transaction commits. Anchor
        | failures never roll a checkpoint back.
        |
        */
        'enabled' => env('CHRONICLE_ANCHORING_ENABLED', false),

        // Optional queue/connection for AnchorCheckpointJob (null = default).
        // Anchoring is not order-sensitive, so a standard queue is fine here. A
        // FIFO queue also works: anchors are grouped by checkpoint, so different
        // checkpoints still anchor in parallel.
        'queue' => env('CHRONICLE_ANCHORING_QUEUE'),

        // name => ['provider' => class, ...provider config]
        //
        // A provider that keeps its own record (an IndexedAnchorProvider, such
        // as laravel-chronicle/anchor-s3) is checked from that record, and
        // verification fails on an anchor in it whose checkpoint is gone. List
        // checkpoints known to be gone, such as after a database restore, in
        // its 'missing_checkpoints' => ['01J...'].
        'providers' => [
            // 'rfc3161' => [
            //     'provider' => \Chronicle\Anchoring\Rfc3161TimestampAnchor::class,
            //     'tsa_url' => env('CHRONICLE_TSA_URL'),
            //     'tsa_certificate' => env('CHRONICLE_TSA_CERTIFICATE'), // path to PEM
            //     'max_delay_days' => 7, // a token issued later than this after its checkpoint fails verification
            // ],
        ],
    ],

    'encryption' => [
        /*
        |----------------------------------------------------------------------
        | Payload Encryption (Crypto-Shredding)
        |----------------------------------------------------------------------
        |
        | Opt-in. When enabled, the configured payload fields are encrypted
        | under a per-subject DEK before hashing, so destroying a subject's
        | key (GDPR Art. 17 erasure) renders their content permanently
        | unreadable while the ledger still verifies. Disabled => behaviour is
        | identical to pre-1.12.
        |
        */
        'enabled' => env('CHRONICLE_ENCRYPTION_ENABLED', false),

        // PII-bearing payload fields encrypted per subject DEK (decision D3).
        'fields' => ['metadata', 'context', 'diff'],

        /*
        | The Key Encryption Key. The default local provider derives the KEK
        | from CHRONICLE_ENCRYPTION_KEY (a dedicated base64 32-byte key - NOT
        | the app key). Swap `provider` for a KMS-backed implementation to keep
        | the KEK outside the app. `id` is recorded per subject key for KEK
        | rotation.
        */
        'kek' => [
            'provider' => LocalKeyEncryptionProvider::class,
            'key' => env('CHRONICLE_ENCRYPTION_KEY'),
            'id' => env('CHRONICLE_ENCRYPTION_KEK_ID', 'local'),
        ],
    ],

    'validation' => [
        'action_max_length' => env('CHRONICLE_ACTION_MAX_LENGTH', 255),
        'tag_max_length' => env('CHRONICLE_TAG_MAX_LENGTH', 50),
        'tag_limit' => env('CHRONICLE_TAG_LIMIT', 10),
        'correlation_id_max_length' => env('CHRONICLE_CORRELATION_ID_MAX_LENGTH', 255),
        'max_payload_size' => env('CHRONICLE_MAX_PAYLOAD_SIZE', 65536),
    ],

    'policy' => [
        'allowed_actions' => [],
        'forbidden_actions' => [],
        'rate_limit' => [
            'max_entries' => 60,
            'decay_seconds' => 60,
        ],
        'time_window' => [
            'start' => '00:00',
            'end' => '23:59:59',
            'days' => [],
            'timezone' => null,
        ],
        'required_context_keys' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Entry Extensions
    |--------------------------------------------------------------------------
    |
    | Optional extension classes that execute before Chronicle's built-in
    | canonicalize/hash/chain/persist processors.
    |
    | Extensions must implement Chronicle\Contracts\EntryExtension.
    |
    */
    'extensions' => [
        ActorPresenceValidator::class,
        SubjectValidator::class,
        ActionValidator::class,
        CorrelationValidator::class,
        TagLimitValidator::class,
        TagsValidator::class,
        DiffStructureValidator::class,
        PayloadSerializableValidator::class,
        PayloadSizeValidator::class,

        // Optional context resolvers - uncomment to enable:
        // \Chronicle\Context\EnvironmentContextResolver::class,
        // \Chronicle\Context\RequestContextResolver::class,
        // \Chronicle\Context\HostContextResolver::class,
        // \Chronicle\Context\ProcessContextResolver::class,
        // \Chronicle\Context\QueueContextResolver::class,

        // Optional policies - uncomment to enable:
        // \Chronicle\Policy\OnlyAuthenticatedUsersPolicy::class,
        // \Chronicle\Policy\AllowedActionsPolicy::class,
        // \Chronicle\Policy\ForbiddenActionsPolicy::class,
        // \Chronicle\Policy\RateLimitPolicy::class,
        // \Chronicle\Policy\TimeWindowPolicy::class,
        // \Chronicle\Policy\ContextPolicy::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Auth Events
    |--------------------------------------------------------------------------
    |
    | Opt-in. Records Laravel's own authentication events: auth.login,
    | auth.logout, auth.failed, auth.lockout, auth.password_reset,
    | auth.registered and auth.verified. Set CHRONICLE_AUTH_EVENTS=true to
    | turn it on, and remove the events you do not want from `events`.
    |
    | An entry that cannot be written is reported to your exception handler
    | and the request goes on: nobody is locked out when the ledger is down.
    |
    */
    'auth_events' => [
        'enabled' => env('CHRONICLE_AUTH_EVENTS', false),

        'events' => [
            Login::class,
            Logout::class,
            Failed::class,
            Lockout::class,
            PasswordReset::class,
            Registered::class,
            Verified::class,
        ],

        // Login fields to keep from failed logins and lockouts, for example
        // ['email']. What people type there is personal data, so none is kept
        // unless you list it. The account of a failed login is recorded by its
        // id either way, when there is one.
        'identifiers' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Web UI
    |--------------------------------------------------------------------------
    |
    | Chronicle ships an optional read-only Blade interface. It is disabled
    | by default. Set CHRONICLE_UI_ENABLED=true to activate it.
    |
    | Routes are registered under `prefix` and protected by `middleware`.
    | The default middleware stack requires an authenticated web session.
    | Add your own guards (e.g. 'can:view-chronicle') to the array.
    | Note: `middleware` is a plain PHP array - it is not driven by an env var
    | so that arbitrary middleware class names can be added.
    |
    | `per_page` controls how many entries appear per page on the index.
    |
    */
    'ui' => [
        'enabled' => env('CHRONICLE_UI_ENABLED', false),
        'prefix' => env('CHRONICLE_UI_PREFIX', 'chronicle'),
        /*
        |--------------------------------------------------------------------------
        | UI Middleware
        |--------------------------------------------------------------------------
        | The 'can:view-chronicle' gate must be defined in your AuthServiceProvider.
        | Example:
        |   Gate::define('view-chronicle', fn ($user) => $user->isAdmin());
        |
        | Set to ['web', 'auth'] to allow any authenticated user.
        */
        'middleware' => ['web', 'auth', 'can:view-chronicle'],
        'per_page' => env('CHRONICLE_UI_PER_PAGE', 25),
    ],
];
