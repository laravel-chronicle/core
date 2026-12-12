# Chronicle – Verifiable Audit Logging for Laravel

<!--
keywords:
laravel audit log
laravel audit trail
append only log
immutable audit log
tamperproof audit log
cryptographic audit log
-->

⭐ If you find Chronicle useful, please consider starring the repository.

![Packagist Version](https://img.shields.io/packagist/v/laravel-chronicle/core)
![Packagist Downloads](https://img.shields.io/packagist/dt/laravel-chronicle/core)
[![Live demo](https://img.shields.io/badge/demo-live-b25c2c)](https://demo.laravel-chronicle.dev)
[![Tests](https://github.com/laravel-chronicle/core/actions/workflows/run-tests.yml/badge.svg)](https://github.com/laravel-chronicle/core/actions)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)
[![Sponsor](https://img.shields.io/badge/sponsor-GitHub%20Sponsors-ea4aaa?logo=githubsponsors)](https://github.com/sponsors/ntoufoudis)
[![All Contributors](https://img.shields.io/github/all-contributors/laravel-chronicle/core?color=ee8449)](#contributors)

<!-- Partners ($300/month sponsor tier): logos go here, once the first partner joins. -->

**Chronicle** is a cryptographically verifiable audit ledger for Laravel.

Unlike traditional activity log packages, Chronicle records events in an **append-only ledger protected by hash chaining**, allowing audit history to be **verified for tampering**.

Chronicle is designed for systems that require reliable audit trails such as:

- security logging
- financial systems
- compliance and regulatory reporting
- forensic analysis
- operational observability

📚 **Full documentation:** https://laravel-chronicle.dev

---

## Why Chronicle?

Most activity-log packages store events in a database table. Those records can usually be modified, deleted, or reordered - which makes them unreliable for security auditing or compliance.

Chronicle takes a different approach. Events are recorded in an **append-only ledger protected by cryptographic hashing**, and each entry is linked to the previous one through a **hash chain**. If any entry is modified, deleted, or reordered, ledger verification fails. This makes Chronicle logs **tamper-detectable**.

| Feature            | Chronicle | Traditional Activity Logs |
|--------------------|-----------|---------------------------|
| Append-only ledger | ✓         | ✗                         |
| Immutable entries  | ✓         | ✗                         |
| Hash chaining      | ✓         | ✗                         |
| Tamper detection   | ✓         | ✗                         |
| Verifiable exports | ✓         | ✗                         |
| Signed checkpoints | ✓         | ✗                         |
| Key rotation       | ✓         | ✗                         |
| External anchoring | ✓         | ✗                         |
| GDPR erasure       | ✓         | ✗                         |

---

## Professional setup

Need Chronicle running before an audit? The maintainer sets it up in your app for a fixed price: Review, Standard (production setup) and Compliance (KMS signing, external anchoring, auditor handover). See [Services](https://laravel-chronicle.dev/services).

---

## Requirements

- PHP `^8.2`
- Laravel `^12.0`, or `^13.0`
- The `ext-sodium` extension (Ed25519 signing)
- The `ext-openssl` extension (ECDSA P-256 signing and verification)

---

## Installation

```bash
composer require laravel-chronicle/core
php artisan chronicle:install
```

`chronicle:install` publishes the config file and migrations and offers to run them. See the [Installation guide](https://laravel-chronicle.dev/docs/installation) for signing-key setup and the recommended production configuration.

Then check the setup, also in your deploy script:

```bash
php artisan chronicle:doctor
```

It checks the tables, signing keys, checkpoints, last verification, anchoring and encryption, and says how to fix what is wrong. It exits with an error when something is broken, with `--strict` on a warning too. It writes nothing. Packages can [add checks of their own](https://laravel-chronicle.dev/docs/doctor#write-your-own-check).

---

## Recording an entry

Every entry requires an `actor`, an `action`, and a `subject`:

```php
use Chronicle\Facades\Chronicle;

Chronicle::record()
    ->actor($user)
    ->action('order.created')
    ->subject($order)
    ->metadata([
        'total' => 1000,
        'currency' => 'USD',
    ])
    ->tags(['orders', 'billing'])
    ->commit();
```

Chronicle generates a ULID, resolves the actor and subject, canonicalizes the payload, computes the payload and chain hashes, and persists an immutable entry inside a database transaction.

### Automatic model auditing

Add the `HasChronicle` trait to audit an Eloquent model's lifecycle events automatically:

```php
use Chronicle\Eloquent\HasChronicle;

class Invoice extends Model
{
    use HasChronicle;
}
```

`created`, `updated`, and `deleted` events are recorded automatically, with a structured diff for updates. For models you don't own, register an observer instead with `Chronicle::observe(Invoice::class)`. See [Auditing Eloquent Models](https://laravel-chronicle.dev/docs/auditing-eloquent-models).

### Auditing sign-ins

Record Laravel's own authentication events with one line in `.env`:

```dotenv
CHRONICLE_AUTH_EVENTS=true
```

Logins, logouts, failed logins, lockouts, password resets, registrations and email verifications are then recorded as `auth.login`, `auth.logout`, `auth.failed`, `auth.lockout`, `auth.password_reset`, `auth.registered` and `auth.verified`. Remove the ones you don't want from `chronicle.auth_events.events`.

A failed login is recorded as the act of a guest on the account, by its id when the account exists. What was typed is not kept unless you list the login field, for example `'identifiers' => ['email']`. An entry that cannot be written is reported to your exception handler, and the sign-in goes on. See [Auditing Auth Events](https://laravel-chronicle.dev/docs/auditing-auth-events).

---

## Hash chaining

Chronicle protects the ledger with a cryptographic hash chain. Each entry references the previous one:

`chain_hash(n) = SHA256(chain_hash(n-1) + payload_hash(n))`

If any entry is modified or removed, the chain becomes invalid. A ledger can hold several independent chains, one per [stream](#streams-one-chain-per-tenant). See [Hashing](https://laravel-chronicle.dev/docs/hashing).

---

## Streams: one chain per tenant

By default a ledger is one hash chain: `sequence` and `chain_hash` run across the whole table, every
write appends to the same head, and an export or a verification covers everyone's entries. A
multi-tenant application usually wants the opposite. Each tenant should be able to verify and export
its own trail without seeing anyone else's, and one tenant's writes should not wait on another's.

A **stream** is a named, independent hash chain inside one ledger. Every stream has its own
`sequence` (1, 2, 3, ...), its own genesis, its own checkpoints and its own exports, and appends to
different streams never wait on each other. Entries written without naming a stream go to the
`default` stream, which is the single chain every existing ledger already has.

```php
Chronicle::stream('tenant:12')->record()
    ->actor($user)
    ->action('invoice.sent')
    ->subject($invoice)
    ->commit();

// or on the builder
Chronicle::record()->stream('tenant:12')->actor($user)->action('invoice.sent')->subject($invoice)->commit();
```

A stream name is 1 to 100 characters from letters, digits and `: . _ -`, and is case-sensitive. A
name outside that set throws `InvalidStreamException`. Streams need no set-up: the first entry
creates the stream.

### Choosing the stream for the whole application

Naming the stream at every call site is easy to forget, so configure a resolver instead. It is
called for every entry recorded without an explicit stream - including the ones `HasChronicle` and
`ChronicleModelObserver` record - and decides from application context:

```php
use Chronicle\Contracts\StreamResolver;

final class TenantStreamResolver implements StreamResolver
{
    public function __construct(private TenantContext $tenants) {}

    public function resolve(array $entry): ?string
    {
        $tenant = $this->tenants->current();

        // Operator actions outside any tenant go to one platform-wide stream.
        if ($tenant === null) {
            return 'platform';
        }

        // One chain per tenant and environment: "tenant:12:live", "tenant:12:test".
        return "tenant:{$tenant->id}:{$tenant->environment}";
    }
}
```

```php
// config/chronicle.php
'streams' => [
    'resolver' => App\Chronicle\TenantStreamResolver::class,
],
```

`resolve()` receives the built entry (actor, action, subject, metadata, context, tags) and returns a
stream name, or `null` for the `default` stream. The resolver comes from the container, so it can
take dependencies; bind it as a singleton if it is expensive to build. An explicit
`Chronicle::stream()` always wins over the resolver, and so does `->stream('default')`. With the
queued driver the resolver runs when the entry is dispatched, in the request that recorded it.

### Verifying, checkpointing and exporting a stream

Everything that works on the ledger works on one stream, and a stream is checked on its own: tampering
with one stream fails that stream and no other.

```bash
php artisan chronicle:verify --stream=tenant:12:live
php artisan chronicle:verify --all-streams          # each stream independently, reported one by one
php artisan chronicle:checkpoint --stream=tenant:12:live
php artisan chronicle:checkpoint --all-streams
php artisan chronicle:export storage/app/tenant-12 --stream=tenant:12:live
php artisan chronicle:verify-export storage/app/tenant-12
php artisan chronicle:report report.html --stream=tenant:12:live
php artisan chronicle:stats --stream=tenant:12:live    # or --by-stream for a count per stream
php artisan chronicle:prune --older-than=365 --stream=tenant:12:test
php artisan chronicle:legal-hold place 'App\Models\User' 42 --stream=tenant:12:live
```

Without `--stream`, `chronicle:verify`, `chronicle:checkpoint`, `chronicle:export` and
`chronicle:report` work on the `default` stream, exactly as before streams existed, and
`chronicle:verify` says so when other streams exist. Verifying, exporting and reporting fail when there
is nothing to work on: when every entry is in other streams, or when the stream you name does not
exist. `chronicle:stats`,
`chronicle:prune` and `chronicle:legal-hold` cover every stream unless you name one, and
`chronicle:key:rotate` creates its boundary checkpoint in every stream. In code:

```php
use Chronicle\Verification\IntegrityVerifier;

app(IntegrityVerifier::class)->forStream('tenant:12:live')->verify();   // also CheckpointChainVerifier
app(CheckpointCreator::class)->create('tenant:12:live');
app(ExportManager::class)->export($path, 'tenant:12:live');
app(ComplianceReport::class)->generate($path, stream: 'tenant:12:live');

Chronicle::stream('tenant:12:live')->query()->action('invoice.sent')->get();   // or Chronicle::query()->inStream(...)
Entry::query()->inStream('tenant:12:live');
LedgerStats::compute(stream: 'tenant:12:live');
Chronicle::streams();                                                    // every stream written to, from the registry
```

A tenant's export holds only that stream's entries. Its manifest records the stream, and the export
signature covers the stream name, so `chronicle:verify-export` rejects an export whose stream was
relabelled or that has another stream's entry spliced in.

Retention and legal holds are per stream too. `chronicle:prune --stream=` prunes one stream and
leaves the others whole; a hold placed with `--stream` protects that subject in that stream only,
while a hold without one (and every hold placed before streams existed) covers all streams. Erasure
stays global: a subject has one key, destroying it makes the subject unreadable in every stream, and
every stream still verifies afterwards.

### How a stream is chained

The default stream is untouched: its first entry chains from the genesis `0`, its payloads carry no
stream, and its checkpoints and exports sign exactly what they always signed. A ledger written before
streams verifies as the `default` stream without re-hashing a single entry.

Any other stream is bound to its name twice, so its entries cannot be confused with another stream's:

- its genesis is `SHA256("chronicle:stream:" + name)` instead of `0`, so the first `chain_hash` of
  `tenant:1` differs from the one of `tenant:2` even for an identical payload, and a stream cannot be
  renamed or spliced under another name without breaking its first link;
- its name is part of every entry's hashed payload (`payload.stream`), and verification checks it
  against the `stream` column like every other column.

Checkpoints of a non-default stream sign their stream name as well, and a checkpoint, an entry's
`checkpoint_id` or an export that belongs to another stream fails verification (`stream_mismatch`).
`sequence` is unique per stream (`UNIQUE (stream, sequence)`); `chain_hash` stays unique across the
table, which the genesis binding makes true by construction.

### Concurrency

Appends are serialised per stream, not per ledger.

- **PostgreSQL** takes a transaction-level advisory lock keyed on the table and the stream. The
  default stream keeps the single-key lock it always had; other streams use the two-key form, which
  PostgreSQL keeps in a separate key space. Two streams only share a lock when both 32-bit hashes
  collide, which makes them take turns and is otherwise harmless.
- **MySQL, MariaDB and SQLite** lock the stream's row in the stream registry (`chronicle_streams`,
  one row per stream), then read the head of the stream with a row lock, so only writers of the
  same stream queue, and they queue on one row instead of deadlocking in the index of the entries.
  The first write to a stream upserts its registry row, so a new stream has a row to lock rather
  than an index gap: writers of streams that sort next to each other no longer wait on each other
  or deadlock; a tenant needs no provisioning.
  The row lock is taken inside the statement that reads the head, so a write costs no more
  statements than before once the process has seen the stream.
- The registry also answers `Chronicle::streams()`, `--all-streams` and the like with a read of
  the streams, not a scan of every entry. A stream stays in it after `chronicle:prune` removed all
  its entries (it keeps its checkpoints and its history); `chronicle:checkpoint --all-streams`
  skips such a stream.
- **The queued driver** dispatches each stream under its own SQS message group: the configured
  `queue.message_group`, `:` and the stream name (`chronicle:tenant:12:live`). Streams are ordered
  independently and persisted in parallel; each stream is still strictly in order. The default
  stream keeps the configured group exactly as before. With a single worker, streams share that
  worker as before.

### Upgrading an existing ledger

Publish and run the new migration (`php artisan chronicle:install --migrate`, or
`vendor:publish --tag=chronicle-migrations` and `migrate`):

- adds `stream` (`string(100)`, default `default`, not null) to the entries, checkpoints and
  verification-runs tables, and a nullable `stream` to legal holds (no stream means all streams);
  every existing row becomes `default`, which is a metadata-only change on PostgreSQL 11+ and
  MySQL 8.0.12+;
- replaces the table-wide unique index on `sequence` with `UNIQUE (stream, sequence)`, built before
  the old one is dropped (`CREATE UNIQUE INDEX CONCURRENTLY` on PostgreSQL), and indexes checkpoints
  by `(stream, created_at)`;
- re-hashes nothing, so every entry, checkpoint, anchor and export written before keeps verifying.

Two further migrations follow it. `create_chronicle_streams_table` creates the stream registry and
fills it from the streams of the entries and checkpoints that exist (`default` included), dated by
their oldest row; running it again is harmless. `add_stream_created_at_index_to_chronicle_entries`
indexes the entries by `(stream, created_at)`, which statistics of one stream over a date range
read (`CREATE INDEX CONCURRENTLY` on PostgreSQL). Run both with the first.
Writers still running the previous code during a rolling deploy remain safe: on PostgreSQL the
advisory lock of the default stream is unchanged, and on MySQL the head lock they take is still
taken by the new code too. They do not register a stream, so a *named* stream first written by
such a writer after the migration ran is missing from `Chronicle::streams()` until it is written
to by the new code on MySQL, or until the registry migration is run again on PostgreSQL.

Deploy the migration and the new package version together: code that predates streams does not
know about the per-stream index. `down()` restores the single-chain schema, but refuses while any
stream other than `default` holds entries, because their sequences repeat the default stream's.
The migration is safe to run again if it was interrupted.

A deploy that switches the code before it migrates keeps recording. A write that fails because the
`stream` column or the registry table is not there yet is made again the way the schema as it is
expects: an entry of the default stream is appended to the single chain the ledger has, exactly as
the previous release wrote it, and belongs to the `default` stream once the migrations ran. Each
such write costs a failed statement and a look at the schema first, so do not leave the ledger
there. An entry of a *named* stream cannot be written before the migrations and throws
`StreamsNotMigratedException`, which names the migrations to run; with the queued driver the job
fails with it. Only recording is covered: `chronicle:verify`, checkpoints, exports and the other
commands need the migrated schema.

To move to per-tenant streams after upgrading, point new writes at tenant streams with a resolver.
The entries already in the `default` stream stay there and keep verifying as one chain.

---

## Queued writes

Set `CHRONICLE_DRIVER=queued` to move entry persistence off the request. Because the chain
hash links each entry to the one before it, the queue must persist entries in the order they
were dispatched.

There are two ways to guarantee that.

### A single worker

On a queue with no ordering guarantee (`database`, `redis`, a standard SQS queue), run exactly
one worker:

```sh
php artisan queue:work --queue=chronicle --tries=1
```

The chain itself is safe with concurrent workers: on PostgreSQL every write takes an advisory
lock on the entries table before it reads the chain head, so writers queue up behind each other
and each one appends on the entry committed before it. On other engines `sequence` and
`chain_hash` carry a unique index and the head is taken with a row lock, so the chain cannot fork,
but depending on the engine and its isolation level a losing write can fail on that unique index
rather than serialise behind the lock. Because the job is dispatched with `tries = 1`, such an
entry is not retried: it lands in `failed_jobs` and is missing from the ledger until you replay it.

Concurrent workers on such a queue still persist entries in the order the workers pick them up,
not the order they were dispatched, so the chain order can differ from the order of events. One
worker keeps both.

### A FIFO queue

A FIFO queue removes the race instead of losing to it. Chronicle dispatches every entry under a
single SQS message group, and SQS keeps at most one message per group in flight, so entries are
persisted in dispatch order however many workers are running.

The trade-off is throughput: one message group means one entry in flight at a time, so extra
workers add no parallelism to the Chronicle queue. With [streams](#streams-one-chain-per-tenant),
each stream gets a message group of its own, so streams persist in parallel and only the entries of
one stream queue behind each other.

On [Laravel Cloud](https://laravel.com/cloud), add a **managed queue** and choose the **FIFO**
queue type. Laravel Cloud appends the `.fifo` suffix when it provisions the queue, so a managed
FIFO queue named `chronicle` is dispatched to as `chronicle.fifo`:

```dotenv
QUEUE_CONNECTION=cloud
CHRONICLE_DRIVER=queued
CHRONICLE_QUEUE=chronicle.fifo
```

Name the queue explicitly, including the `.fifo` suffix. SQS derives the FIFO message attributes
from the queue name, so a Chronicle queue left blank - dispatching to the connection's default
queue - is only safe when that connection's own default queue name carries the suffix.

Four notes on FIFO behaviour:

- **The message group must stay stable.** It defaults to `chronicle` and is configurable via
  `CHRONICLE_QUEUE_MESSAGE_GROUP`, but only so that separate ledgers can share one queue. A group
  that varies per entry would let entries persist out of order. Streams add the stream name after a
  `:` (`chronicle:tenant:12:live`); the default stream uses the configured group as it is.
- **Chronicle sets no deduplication ID.** Laravel generates a unique one per dispatch, so a
  redelivered entry is never silently discarded inside the queue's five minute deduplication
  window. Do not rely on the queue to deduplicate audit entries.
- **The group is attached on standard SQS queues too.** Chronicle cannot tell a FIFO queue from a
  standard one - the framework resolves the real target queue after the job has supplied its
  group - so it always supplies one, exactly as any other job with a message group does. Real SQS
  accepts this on a standard queue as a [fair queue](https://docs.aws.amazon.com/AWSSimpleQueueService/latest/SQSDeveloperGuide/sqs-fair-queues.html)
  tenant marker: it imposes no ordering and does not reduce throughput. SQS-compatible endpoints
  predating fair queues reject a group on a standard queue, so keep local emulators current.
- **Replaying a failed entry works.** `queue:retry` re-attaches the FIFO message attributes when
  it re-pushes the job, so a recovered entry lands back on the FIFO queue in order. Laravel Cloud
  managed queues do not support `queue:retry` - retry from the Queues dashboard instead.

Checkpoint anchoring (`AnchorCheckpointJob`) works on either queue type. Anchoring is not
order-sensitive, so anchors are grouped by checkpoint and different checkpoints anchor in parallel.

Already published `config/chronicle.php`? Add the `queue.message_group` key to pick up
`CHRONICLE_QUEUE_MESSAGE_GROUP`; without it Chronicle uses the default group name, which is what
existing setups already get.

---

## Signing and key rotation

Checkpoints, exports, and compliance reports are signed. Chronicle holds its signing keys in a **key ring**: one key is *active* and signs new artifacts, while every key (active or retired) remains available to **verify** the artifacts it produced. Each artifact records the `algorithm` and `key_id` it was signed with, and verification resolves the matching key from the ring - so **rotating keys never invalidates existing checkpoints or exports**.

```php
// config/chronicle.php
'signing' => [
    'active' => env('CHRONICLE_ACTIVE_KEY', 'chronicle-key-1'),

    'keys' => [
        'chronicle-key-1' => [
            'provider'    => Chronicle\Signing\Ed25519SigningProvider::class,
            'algorithm'   => 'ed25519',
            'private_key' => env('CHRONICLE_PRIVATE_KEY'), // null once retired
            'public_key'  => env('CHRONICLE_PUBLIC_KEY'),  // keep for verification
        ],
    ],
],
```

Chronicle ships two built-in providers: `Ed25519SigningProvider` (libsodium) and `EcdsaSigningProvider` (ECDSA P-256 via OpenSSL, verified locally against a cached public key).

### Rotating a key

```bash
php artisan chronicle:key:generate --id=chronicle-key-2   # mint a new keypair
# add the printed entry to signing.keys, then:
php artisan chronicle:key:rotate chronicle-key-2          # anchors a boundary checkpoint
# set CHRONICLE_ACTIVE_KEY=chronicle-key-2 and deploy
```

`chronicle:key:rotate` always creates a boundary checkpoint at the current ledger head, in every [stream](#streams-one-chain-per-tenant), before handing over, so the epoch boundary between keys is itself verifiable. When you eventually retire a key, **keep its `public_key`** in the ring - drop only the `private_key`. See [Signing and Keys](https://laravel-chronicle.dev/docs/signing-and-keys) and the [key rotation guide](https://laravel-chronicle.dev/docs/guide-rotate-signing-keys).

### External signing providers (KMS / HSM)

Signing providers are pluggable, so the private key can live outside the application entirely. Providers sign remotely and verify locally against a cached public key, keeping verification offline and fast. An official AWS KMS adapter is available as a companion package:

```bash
composer require laravel-chronicle/kms-aws
```

To build your own (GCP KMS, Vault, HSM, …), see [Custom Signing Providers](https://laravel-chronicle.dev/docs/custom-signing-providers).

> **Upgrading from 1.9.x?** The previous flat `signing` config (a single `provider` / `private_key` / `public_key` / `key_id`) continues to work unchanged - Chronicle adapts it to a single-key ring automatically. Migrating to the `signing.active` + `signing.keys` shape is recommended but not required.

---

## Querying the ledger

Chronicle provides an expressive query API with database-indexed scopes:

```php
use Chronicle\Entry\Entry;

Entry::forActor($user)->get();
Entry::forSubject($order)->get();
Entry::action('order.created')->get();
Entry::withTag('orders')->get();
```

For large ledgers, Chronicle supports cursor pagination and constant-memory streaming:

```php
Entry::stream()->each(fn ($entry) => /* process */);
Entry::cursorPaginateLedger(50);
```

See the [Query API reference](https://laravel-chronicle.dev/docs/query-api).

### Resolving references

Entries store actors and subjects as a `(type, id)` pair, where `type` is the
class name, or the model's morph alias with `references.use_morph_map` turned
on ([details](https://laravel-chronicle.dev/docs/reference-resolution#storing-morph-aliases)).
To turn one back into something
displayable, use the reverse resolver - it honours `Relation::morphMap()` and
**does not touch the database**:

```php
use Chronicle\Facades\Chronicle;

$ref = Chronicle::resolveReference($entry->subject_type, $entry->subject_id);
$ref->class;   // resolved FQCN, or null when unknown
$ref->label;   // e.g. "Order #123" - humanised basename + id
$ref->exists();

Chronicle::referenceLabel($entry->actor_type, $entry->actor_id); // "System", "User #5", …
```
When you actually want the row, opt in to hydration (this is the only path that
queries). The label can read a configurable attribute (`chronicle.references.label_attribute`,
default `name`):

```php
$model = Chronicle::referenceModel($entry->subject_type, $entry->subject_id); // ?Model
$name  = Chronicle::referenceLabel($entry->subject_type, $entry->subject_id, hydrate: true);
```

Bind your own `Chronicle\Contracts\ReferenceLookup` implementation in the
container to fully customise resolution or labelling.

---

### Seeding a ledger in tests

Building DB-backed test data one `Chronicle::record()->commit()` at a time is slow,
and raw factory inserts produce a ledger that fails verification (they skip the
hash chain and signing). `Chronicle\Testing\LedgerSeeder` drives the real write
path inside a single transaction, so the result verifies:

```php
use Chronicle\Testing\LedgerSeeder;

$seeded = LedgerSeeder::make()
    ->count(1000)
    ->checkpointEvery(100)            // periodic signed checkpoints (+ a final one)
    ->action(fn (int $i) => "order.$i")
    ->subject(fn (int $i) => Order::factory()->create())
    ->seed();

$seeded->entries;            // 1000
$seeded->checkpoints;        // 10
$seeded->lastCheckpointId;   // string|null
```

Requires the eloquent driver (`$this->useEloquentDriver()` in the package test
suite) and a configured signing key. The seeded chain passes both
`IntegrityVerifier::verify()` and `CheckpointChainVerifier::verify()`.

---

## Checkpoints

Chronicle can create cryptographic checkpoints that anchor the ledger. A checkpoint signs the current chain head along with an entry count and timestamp, so auditors can verify integrity even if the database is later compromised.

```bash
php artisan chronicle:checkpoint
```

See [Checkpoints](https://laravel-chronicle.dev/docs/checkpoints).

---

## External anchoring

Hash chaining and signed checkpoints detect tampering by anyone who can't forge a checkpoint signature. But an attacker holding **both** the database and the signing key could rewrite the chain and re-sign every checkpoint. External anchoring closes that gap: each checkpoint's digest is published to an **append-only sink in a separate trust domain**, so a rewritten ledger fails verification at the first anchored checkpoint - the attacker cannot forge the external attestation.

Chronicle ships an RFC 3161 trusted-timestamp anchor in core (standards-based, no cloud SDK; verified offline against the TSA certificate). Anchoring is **opt-in** and runs after each checkpoint commits - an anchor failure never invalidates the checkpoint.

```php
// config/chronicle.php
'anchoring' => [
    'enabled' => env('CHRONICLE_ANCHORING_ENABLED', false),
    'providers' => [
        'tsa' => [
            'provider' => Chronicle\Anchoring\Rfc3161TimestampAnchor::class,
            'tsa_url' => env('CHRONICLE_TSA_URL'),
            'tsa_certificate' => env('CHRONICLE_TSA_CERTIFICATE'),
        ],
    ],
],
```

```bash
php artisan chronicle:checkpoint --anchor   # anchor synchronously
php artisan chronicle:anchor:retry          # retry pending/failed anchors
php artisan chronicle:anchor:verify         # attest stored anchors against their sinks
```

An official AWS S3 Object Lock (WORM) adapter is available as a companion package:

```bash
composer require laravel-chronicle/anchor-s3
```

See [Anchoring](https://laravel-chronicle.dev/docs/anchoring).

---

## Scalable verification

A full `chronicle:verify` recomputes every entry's hash - the ground-truth check. On large, ever-growing ledgers you usually don't need to re-walk all history on every run. Because checkpoints now form a verifiable chain and record the entries they cover, Chronicle can verify incrementally:

```bash
php artisan chronicle:verify                        # full ledger (default)
php artisan chronicle:verify --since-last-checkpoint # trust the last checkpoint, verify only the tail
php artisan chronicle:verify --from-checkpoint=<id>  # verify a single segment (add --to-checkpoint=<id>)
php artisan chronicle:verify --checkpoints-only      # checkpoint-chain attestation, O(checkpoints)
php artisan chronicle:verify --resume                # continue from the last recorded run
```

Combine `--checkpoints-only` with `--anchors` for a fast, externally-rooted integrity proof: an **anchored** checkpoint is a trusted fast-forward point, so verifying the recent tail since one gives strong assurance without re-walking the whole ledger.

```bash
php artisan chronicle:verify --checkpoints-only --anchors
```

Upgrading an existing ledger? Run `chronicle:checkpoints:backfill` once so historical checkpoints gain their head/count/link metadata; until then the incremental modes safely fall back to a full verify. See [Scalable Verification](https://laravel-chronicle.dev/docs/scalable-verification).

### Did the last verification pass?

Every `chronicle:verify` that verifies a stream, in whole or in part, records its outcome, passed or failed, in `chronicle_verification_runs`: one row per stream, with the mode (`full`, `resume`, `since-last-checkpoint`, `from-checkpoint`, `checkpoints-only`, `entry-range`, or `anchors` for a failed `--anchors` check), the entries checked, when it started and finished and, for a failure, the verifier's failure code, the id of the entry (or checkpoint) it stopped at and that entry's sequence. No payload data is kept. `--all-streams` records one run per stream and still exits non-zero if any failed. A single-entry check (`--entry`) records nothing: one entry says nothing about the stream.

```php
use Chronicle\Facades\Chronicle;

$run = Chronicle::lastVerification();              // default stream; pass a name for another
$run = Chronicle::lastVerification('tenant:12');   // null if it never ran

$run->isPassed();       // false: the latest run failed
$run->failure_code;     // 'chain_hash_mismatch'
$run->failure_id;       // the entry it stopped at
$run->failure_sequence; // and its sequence in the stream
```

`VerificationRun` also offers the scopes `passed()`, `failed()`, `forStream($stream)` and `latestFirst()`, and `VerificationRun::latestFor($stream)`. `--resume` continues only from a **passed** run of a full or resumed verification; a failed run, or one of a partial mode, is never a resume point.

A failure holds until the whole stream verifies again. After a failed run, in any mode, the next `--resume` walks the stream from its start instead of continuing from an earlier checkpoint, and it keeps doing so until that walk passes. So an application that runs `--resume` on a schedule and checks `lastVerification()` goes on seeing the failure until the ledger is put right; a resume that skips the damaged part cannot replace it with a pass.

`--resume` takes `--anchors` like the other modes: it checks the anchors of the checkpoints from its resume point on, or of all of them when the stream has no resume point yet. A failed anchor check holds too. The walk reads entries and checkpoints, not anchors, so after a failed `--anchors` check the next `--resume` checks the anchors as well, with or without the option, until they verify. That check starts at the checkpoint the failed one stopped at, so a checkpoint from before anchoring was turned on is not drawn in. When an anchor check follows a walk, the pass of the walk is recorded only once the check has finished: if the check throws, nothing is recorded and the failure stays.

The hold is about `--resume` continuing past a failure. A plain `chronicle:verify` is an explicit walk of the whole stream: when it passes, it clears a failure, a failed anchor check included, without checking the anchors unless `--anchors` is given.

Rows written before failures were recorded all read as passed. The timing and failure columns come with the `add_outcome_to_chronicle_verification_runs` migration. If the code is deployed before it runs, `chronicle:verify` keeps working and still records whether each run passed; `started_at`, `finished_at` and the three `failure_*` attributes are null on those runs.

### Alerting on a failed verification

Chronicle fires an event when a verification passes or fails. Listen to the failures and alert however you like:

```php
use Chronicle\Events\VerificationFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

Event::listen(function (VerificationFailed $event) {
    Log::critical('Chronicle verification failed', [
        'stream' => $event->stream,
        'code' => $event->failureCode,   // 'chain_hash_mismatch'
        'entry' => $event->entryId,      // or $event->checkpointId
        'sequence' => $event->sequence,
    ]);
});
```

- `VerificationPassed` / `VerificationFailed` for the ledger, `ExportVerificationPassed` / `ExportVerificationFailed` for exports, `AnchorVerificationPassed` / `AnchorVerificationFailed` for anchors. They carry ids and codes, no entry content.
- The commands fire them, and so do `IntegrityVerifier`, `EntryVerifier`, `ExportVerifier` and `AnchorVerifier` when you call them yourself. `->withoutEvents()` gives you a verifier that fires none. `CheckpointChainVerifier` fires none of its own, as it is cheap enough to run on every page load; `chronicle:verify --checkpoints-only` does.
- What a listener throws is reported to your exception handler. The result and the exit code stay the same.
- A command that crashes, never starts, or is given a stream or checkpoint that does not exist fires no event. Keep an alert on the exit code of your scheduled runs as well, for example with `emailOutputOnFailure()`.

See [Events](https://laravel-chronicle.dev/docs/events).

### Verifying an arbitrary entry range

To verify a span of entries without working out checkpoint bounds yourself, pass
the first and last entry ULIDs:

```bash
php artisan chronicle:verify --from={first-entry-ulid} --to={last-entry-ulid}
```

Chronicle resolves the **signed** checkpoints that enclose the range, verifies
their signatures, and recomputes the chain between them - so the verification of
the requested rows rides on the signed checkpoint anchors, never on an entry's
own stored hash. Programmatically:

```php
use Chronicle\Verification\IntegrityVerifier;

$result = app(IntegrityVerifier::class)->verifyEntryRange($fromSequence, $toSequence);
```

If the range extends past the last checkpoint, the unanchored tail is recomputed
from the last enclosing signed checkpoint to the head - the same trust as
`--since-last-checkpoint`.

---

## GDPR erasure (crypto-shredding)

An append-only ledger seems to collide with the GDPR Article 17 right to erasure - you can't delete an entry without breaking the chain. Chronicle resolves this with **crypto-shredding**: PII-bearing payload fields are encrypted under a **per-subject key** *before* hashing, so the chain is computed over ciphertext. To honour an erasure request you destroy that subject's key. The ciphertext stays in place (the ledger still verifies, byte-for-byte), but the content is permanently unreadable. What remains is the pseudonymised *fact* that an event occurred - the evidence, not the personal data.

Encryption is **opt-in** and, when disabled, behaviour is identical to pre-1.12.

```php
// config/chronicle.php
'encryption' => [
    'enabled' => env('CHRONICLE_ENCRYPTION_ENABLED', false),
    'fields'  => ['metadata', 'context', 'diff'], // PII-bearing fields, per-subject DEK
    'kek' => [
        'provider' => Chronicle\Encryption\LocalKeyEncryptionProvider::class,
        'key'      => env('CHRONICLE_ENCRYPTION_KEY'),  // dedicated base64 32-byte key, NOT the app key
        'id'       => env('CHRONICLE_ENCRYPTION_KEK_ID', 'local'),
    ],
],
```

Fields are encrypted with the subject's data key (DEK) using XChaCha20-Poly1305-IETF, with the entry envelope bound in as associated data. Each DEK is wrapped by a key-encryption key (KEK); the default KEK is local, or you can keep it in a KMS, so it never lives in the app.

```bash
php artisan chronicle:subject:erase patient 01H...   # destroy the DEK; records a PII-free proof
php artisan chronicle:subject:keys --status=erased   # inspect subject key state (no key material)
php artisan chronicle:legal-hold place patient 01H... # block erasure/pruning under litigation hold
php artisan chronicle:encryption:rotate-kek --old-key=... # re-wrap all DEKs under a new KEK
```

Erasing a subject is itself recorded as a verifiable, PII-free `subject.erased` entry, so you can prove to a regulator that erasure happened and when. The cleartext envelope (actor, action, subject reference, timestamp, tags) stays queryable; reads of erased fields return a tombstone. Legal holds block erasure and pruning of subjects under litigation hold.

> Crypto-shredding guarantees erasure in the live store. Backups taken before erasure still contain recoverable data and are governed by your backup-retention policy. Whether retaining a pseudonymised event record satisfies a given erasure request is a legal/DPO determination - this is not legal advice.

See [Crypto-Shredding](https://laravel-chronicle.dev/docs/crypto-shredding) and the [GDPR erasure guide](https://laravel-chronicle.dev/docs/gdpr-erasure).

---

## Verifiable exports

Chronicle can export the ledger as a verifiable dataset (`entries.ndjson`, `manifest.json`, `signature.json`) that can be verified independently of the application:

```bash
php artisan chronicle:export storage/app/chronicle-export
php artisan chronicle:verify-export storage/app/chronicle-export
```

Verification checks the dataset hash, digital signature, hash-chain integrity, and dataset boundaries - resolving the signing key from the key ring, so exports signed by a now-retired key still verify. See [Exports](https://laravel-chronicle.dev/docs/exports) and the [Export Format](https://laravel-chronicle.dev/docs/export-format).

---

## Artisan commands

| Command                                     | Purpose                                                                                               |
|---------------------------------------------|-------------------------------------------------------------------------------------------------------|
| `chronicle:install`                         | Publish config and migrations (`--force`, `--migrate`)                                                |
| `chronicle:checkpoint`                      | Create a signed checkpoint (`--stream=`, `--all-streams`)                                             |
| `chronicle:export {path}`                   | Export the ledger as a verifiable dataset (`--stream=`)                                               |
| `chronicle:verify`                          | Verify the full ledger, one entry (`--entry=<ULID>`), or an entry range (`--from=<ULID> --to=<ULID>`); `--stream=`, `--all-streams` |
| `chronicle:verify-export {path}`            | Verify an exported dataset                                                                            |
| `chronicle:stats`                           | Display ledger statistics (`--json`, `--stream=`, `--by-stream`)                                      |
| `chronicle:show {id}`                       | Display a single entry by ULID                                                                        |
| `chronicle:prune`                           | Prune entries by retention policy (`--older-than`, `--before`, `--dry-run`, `--force`, `--stream=`)  |
| `chronicle:report {path}`                   | Generate a signed compliance report (`--from`, `--to`, `--stream=`)                                   |
| `chronicle:verify-report {path}`            | Check that a compliance report is unchanged and signed by one of your keys                            |
| `chronicle:checkpoints:backfill`            | Backfill head/count/link metadata on existing checkpoints (`--chunk`, `--dry-run`)                    |
| `chronicle:anchor:retry`                    | Re-attempt outstanding checkpoint anchors (`--status=pending\|failed`)                                |
| `chronicle:anchor:verify`                   | Verify stored checkpoint anchors against their providers (`--checkpoint=`)                            |
| `chronicle:key:generate`                    | Generate an Ed25519 keypair for `signing.keys` (`--id`)                                               |
| `chronicle:key:list`                        | List the signing keys in the key ring (`--with-counts`)                                               |
| `chronicle:key:rotate {keyId}`              | Create a boundary checkpoint and print activation instructions for a new key                          |
| `chronicle:subject:erase {type} {id}`       | Destroy a subject's encryption key (GDPR erasure); records a PII-free proof (`--reason`)              |
| `chronicle:subject:keys`                    | Inspect subject key state, never key material (`--subject`, `--status`, `--json`)                     |
| `chronicle:legal-hold {action} {type} {id}` | Place/release a litigation hold that blocks erasure and pruning (`--stream=`)                         |
| `chronicle:encryption:rotate-kek`           | Re-wrap all subject DEKs under a new KEK (`--old-key`, `--old-kek-id`, `--chunk`)                     |
| `chronicle:encrypt-backfill`                | Re-baseline migration: encrypt historical entries' PII (`--from`, `--chunk`, `--dry-run`, `--force`, `--stream=`, `--all-streams`) |

See the [Artisan Commands reference](https://laravel-chronicle.dev/docs/artisan-commands).

---

## Features at a glance

- **Append-only ledger** with immutable Eloquent entries
- **Hash chaining** and deterministic canonical-payload hashing
- **Streams** - one independent hash chain per tenant, with its own checkpoints, exports, verification, pruning and legal holds, written in parallel
- **Signing** with Ed25519 or ECDSA P-256; signed checkpoints, exports, and compliance reports
- **Key rotation** with a multi-key ring - retired keys keep verifying their own artifacts
- **External signing providers** (e.g. AWS KMS) with remote signing and local verification
- **External anchoring** of checkpoints (RFC 3161 timestamping in core; S3 Object Lock adapter) to detect tampering even under full internal compromise
- **Scalable verification** - incremental, segment, and checkpoint-only modes for large ledgers
- **GDPR erasure (crypto-shredding)** - per-subject payload encryption with key destruction; the ledger still verifies after erasure
- **Verifiable exports** with independent verification
- **Reference resolution** - turn stored `(type, id)` actors/subjects back into models or display labels, honouring morph maps
- **Automatic model auditing** via the `HasChronicle` trait or observers
- **Auth event auditing** - logins, failed logins, lockouts and password resets, with one line in `.env`
- **Transactions & correlation IDs** for grouping related events
- **Diff engine** for capturing field-level changes
- **Extensible pipeline** - validators, policies, and context resolvers
- **Storage drivers** - `eloquent`/`database`, `queued`, `array`, `null`
- **FIFO queue support** - order-preserving async writes on SQS FIFO and Laravel Cloud managed FIFO queues
- **Retention & pruning** with checkpoint-aware deletion
- **Read-only web UI** (optional Blade interface)
- **Events** - `EntryRecorded` and `EntryRejected`, and passed / failed events for ledger, export and anchor verification
- **Testing helpers** - `Chronicle::fake()` with fluent assertions, plus `LedgerSeeder` for verifiable DB-backed test ledgers

---

## Design principles

- **Append-only.** Entries cannot be modified or deleted; corrections are recorded as new entries.
- **Explicit intent.** Every entry names an actor, action, and subject - no ambiguous "something changed" logs.
- **Cryptographic integrity.** Entries are protected with hash chaining and signatures.
- **Low magic.** Automatic auditing is opt-in; nothing is logged behind your back.
- **Transport agnostic.** Works in HTTP requests, queue workers, CLI commands, and scheduled jobs.

Read more in [Philosophy](https://laravel-chronicle.dev/docs/philosophy) and the [Architecture](https://laravel-chronicle.dev/docs/architecture) and [Security Model](https://laravel-chronicle.dev/docs/security-model) docs.

---

## Extending Chronicle

Chronicle is designed to be extended. You can write custom validators, policies, and context resolvers, swap in custom storage drivers or signing providers (for example, AWS KMS), and listen to ledger events. See the [Extending Chronicle](https://laravel-chronicle.dev/docs/extending-chronicle) guide.

### Custom entry model

Chronicle resolves its Eloquent entry model from `chronicle.models.entry` (default `\Chronicle\Entry\Entry::class`). Point it at your own subclass to add accessors, relationships, or casts:

```php
// config/chronicle.php
'models' => [
    'entry' => \App\Models\AuditEntry::class,
],
```

```php
namespace App\Models;

use Chronicle\Entry\Entry;

class AuditEntry extends Entry
{
    // add accessors / relationships here
}
```

The override **must** extend `Chronicle\Entry\Entry` - Chronicle validates this and throws `InvalidEntryModelException` otherwise, so the append-only immutability guarantee and the hash-chain contract are always preserved. `Chronicle\Entry\Entry` is stable, subclassable public API: do not override `save()`, `update()`, `delete()`, the `$fillable` set, or the hashed columns.

---

## Roadmap

Planned for upcoming releases:

- additional anchor adapters (Sigstore/Rekor transparency log)
- additional external signing adapters (GCP KMS, HashiCorp Vault)
- a dedicated Filament admin integration

---

## Sponsors

Chronicle is free and MIT licensed. If your team relies on it for an audit trail, you can support its maintenance through [GitHub Sponsors](https://github.com/sponsors/ntoufoudis). Sponsorship pays for support for new Laravel and PHP releases, security fixes, and the documentation.

### Partners

<!-- $300/month tier: logo, linked to the sponsor's site. Also shown above the intro at the top of this README. -->

Your logo here. [Become a partner](https://github.com/sponsors/ntoufoudis).

### Company sponsors

<!-- $100/month tier: logo, linked to the sponsor's site -->

Your logo here. [Become a company sponsor](https://github.com/sponsors/ntoufoudis).

### Backers

<!-- $25/month tier: name or handle, linked to their GitHub profile -->

Your name here. [Become a backer](https://github.com/sponsors/ntoufoudis).

---

## Contributing

Contributions are welcome. Please read: [CONTRIBUTING](https://github.com/laravel-chronicle/.github/blob/main/CONTRIBUTING.md) before submitting pull requests.

---

# Contributors

<!-- ALL-CONTRIBUTORS-LIST:START - Do not remove or modify this section -->
<!-- prettier-ignore-start -->
<!-- markdownlint-disable -->
<table>
  <tbody>
    <tr>
      <td align="center" valign="top" width="14.28%"><a href="https://poornachandradinesh.netlify.app/"><img src="https://avatars.githubusercontent.com/u/69423861?v=4&size=100" width="100px" height="100px" alt="Poorna Chandra Dinesh"/><br /><sub><b>Poorna Chandra Dinesh</b></sub></a><br /><a href="#code-Poorna-Chandra-D" title="Code">💻</a> <a href="#test-Poorna-Chandra-D" title="Tests">⚠️</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://github.com/ntoufoudis"><img src="https://avatars.githubusercontent.com/u/93659348?v=4&size=100" width="100px" height="100px" alt="Vasileios Ntoufoudis"/><br /><sub><b>Vasileios Ntoufoudis</b></sub></a><br /><a href="#code-ntoufoudis" title="Code">💻</a> <a href="#bug-ntoufoudis" title="Bug reports">🐛</a> <a href="#doc-ntoufoudis" title="Documentation">📖</a> <a href="#ideas-ntoufoudis" title="Ideas, Planning, & Feedback">🤔</a> <a href="#infra-ntoufoudis" title="Infrastructure (Hosting, Build-Tools, etc)">🚇</a> <a href="#maintenance-ntoufoudis" title="Maintenance">🚧</a> <a href="#plugin-ntoufoudis" title="Plugin/utility libraries">🔌</a> <a href="#test-ntoufoudis" title="Tests">⚠️</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://jamesking.dev"><img src="https://avatars.githubusercontent.com/u/253237?v=4&size=100" width="100px" height="100px" alt="James King"/><br /><sub><b>James King</b></sub></a><br /><a href="#doc-Jamesking56" title="Documentation">📖</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://github.com/devc4rlos"><img src="https://avatars.githubusercontent.com/u/196385361?v=4&size=100" width="100px" height="100px" alt="Carlos Alexandre"/><br /><sub><b>Carlos Alexandre</b></sub></a><br /><a href="#code-devc4rlos" title="Code">💻</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://github.com/ShejaEddy"><img src="https://avatars.githubusercontent.com/u/49254767?v=4&size=100" width="100px" height="100px" alt="Sheja Eddy"/><br /><sub><b>Sheja Eddy</b></sub></a><br /><a href="#code-ShejaEddy" title="Code">💻</a> <a href="#bug-ShejaEddy" title="Bug reports">🐛</a> <a href="#test-ShejaEddy" title="Tests">⚠️</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://github.com/joelbutcher"><img src="https://avatars.githubusercontent.com/u/7163152?v=4&size=100" width="100px" height="100px" alt="Joel Butcher"/><br /><sub><b>Joel Butcher</b></sub></a><br /><a href="#code-joelbutcher" title="Code">💻</a> <a href="#doc-joelbutcher" title="Documentation">📖</a> <a href="#test-joelbutcher" title="Tests">⚠️</a></td>
      <td align="center" valign="top" width="14.28%"><a href="http://www.skylundy.io"><img src="https://avatars.githubusercontent.com/u/61801600?v=4&size=100" width="100px" height="100px" alt="Sky"/><br /><sub><b>Sky</b></sub></a><br /><a href="#code-SkyLundy" title="Code">💻</a> <a href="#ideas-SkyLundy" title="Ideas, Planning, & Feedback">🤔</a> <a href="#bug-SkyLundy" title="Bug reports">🐛</a> <a href="#test-SkyLundy" title="Tests">⚠️</a></td>
    </tr>
    <tr>
      <td align="center" valign="top" width="14.28%"><a href="https://github.com/Jaspur"><img src="https://avatars.githubusercontent.com/u/4254854?v=4&size=100" width="100px" height="100px" alt="Jaspur"/><br /><sub><b>Jaspur</b></sub></a><br /><a href="#code-Jaspur" title="Code">💻</a> <a href="#bug-Jaspur" title="Bug reports">🐛</a> <a href="#doc-Jaspur" title="Documentation">📖</a> <a href="#infra-Jaspur" title="Infrastructure (Hosting, Build-Tools, etc)">🚇</a> <a href="#test-Jaspur" title="Tests">⚠️</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://github.com/halyna-tech"><img src="https://avatars.githubusercontent.com/u/269947085?v=4&size=100" width="100px" height="100px" alt="halyna-tech"/><br /><sub><b>halyna-tech</b></sub></a><br /><a href="#code-halyna-tech" title="Code">💻</a> <a href="#test-halyna-tech" title="Tests">⚠️</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://github.com/nsengiyumva-pro"><img src="https://avatars.githubusercontent.com/u/335571042?v=4&size=100" width="100px" height="100px" alt="Nsengiyumva Pro"/><br /><sub><b>Nsengiyumva Pro</b></sub></a><br /><a href="#bug-nsengiyumva-pro" title="Bug reports">🐛</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://github.com/hackable"><img src="https://avatars.githubusercontent.com/u/824855?v=4&size=100" width="100px" height="100px" alt="rohan"/><br /><sub><b>rohan</b></sub></a><br /><a href="#code-hackable" title="Code">💻</a> <a href="#doc-hackable" title="Documentation">📖</a> <a href="#test-hackable" title="Tests">⚠️</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://kheeng.vercel.app"><img src="https://avatars.githubusercontent.com/u/69955065?v=4&size=100" width="100px" height="100px" alt="bloody kheeng"/><br /><sub><b>bloody kheeng</b></sub></a><br /><a href="#bug-bloodykheeng" title="Bug reports">🐛</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://www.yannicklynfatt.com"><img src="https://avatars.githubusercontent.com/u/19831?v=4&size=100" width="100px" height="100px" alt="Yannick Lyn Fatt"/><br /><sub><b>Yannick Lyn Fatt</b></sub></a><br /><a href="#bug-ylynfatt" title="Bug reports">🐛</a></td>
      <td align="center" valign="top" width="14.28%"><a href="https://github.com/JonathanWebNL"><img src="https://avatars.githubusercontent.com/u/24669267?v=4&size=100" width="100px" height="100px" alt="JonathanWebNL"/><br /><sub><b>JonathanWebNL</b></sub></a><br /><a href="#bug-JonathanWebNL" title="Bug reports">🐛</a></td>
    </tr>
    <tr>
      <td align="center" valign="top" width="14.28%"><a href="https://github.com/NimaAzizii"><img src="https://avatars.githubusercontent.com/u/133966281?v=4&size=100" width="100px" height="100px" alt="Nima__Azizii"/><br /><sub><b>Nima__Azizii</b></sub></a><br /><a href="#ideas-NimaAzizii" title="Ideas, Planning, & Feedback">🤔</a></td>
    </tr>
  </tbody>
</table>

<!-- markdownlint-restore -->
<!-- prettier-ignore-end -->

<!-- ALL-CONTRIBUTORS-LIST:END -->

---

# Security

If you discover a security vulnerability, please report it responsibly. See: [SECURITY](https://github.com/laravel-chronicle/core/security/policy) for details.

---

# License

Chronicle is open-source software licensed under the [MIT](LICENSE.md) license.

---

# Credits

Chronicle was created to provide **verifiable audit logging for Laravel applications**.

If you find Chronicle useful, consider starring the repository ⭐ or [sponsoring its maintenance](https://github.com/sponsors/ntoufoudis).
