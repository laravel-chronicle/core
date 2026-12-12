<?php

declare(strict_types=1);

namespace Chronicle\Contracts;

/**
 * Chooses the stream (hash chain) an entry is appended to when the caller did
 * not name one with Chronicle::stream() or EntryBuilder::stream().
 *
 * Configure the implementation with `chronicle.streams.resolver`. It is
 * resolved from the container and called once per recorded entry, in the
 * context of the code that records it - for the queued driver that is when
 * the entry is dispatched, not when the job runs - so it may read the
 * current request, authenticated user or tenant. Nobody is signed in when a
 * failed login or a lockout is recorded, so allow for a missing user.
 */
interface StreamResolver
{
    /**
     * Resolve the stream for an entry.
     *
     * Return null (or the string 'default') to append to the default stream.
     * Any other value must be a valid stream name: at most 100 characters from
     * letters, digits and ":", ".", "_", "-".
     *
     * @param  array<string, mixed>  $entry  The built entry attributes: actor_type, actor_id, action, subject_type, subject_id, metadata, context, diff, tags, correlation_id.
     */
    public function resolve(array $entry): ?string;
}
