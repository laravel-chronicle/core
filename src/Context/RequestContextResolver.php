<?php

declare(strict_types=1);

namespace Chronicle\Context;

use Chronicle\Entry\PendingEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Context resolver that captures inbound HTTP request metadata (IP, method, path).
 */
class RequestContextResolver extends AbstractContextResolver
{
    /** @var string[] */
    protected const SENSITIVE_PARAMS = [
        'password', 'password_confirmation', 'secret', 'token', 'api_token', 'access_token', 'key', 'api_key', 'signature',
    ];

    protected const USER_AGENT_MAX_LENGTH = 512;

    public function __construct(
        protected readonly Request $request,
    ) {
        //
    }

    public function contextKey(): string
    {
        return 'request';
    }

    public function resolve(PendingEntry $entry): ?array
    {
        if ($this->isRunningInConsole()) {
            return null;
        }

        $requestId = $this->request->header('X-Request-ID');

        if ($requestId === null) {
            $requestId = $this->request->attributes->get('_chronicle_request_id');

            if ($requestId === null) {
                $requestId = (string) Str::uuid();
                $this->request->attributes->set('_chronicle_request_id', $requestId);
            }
        }

        $userAgent = $this->request->userAgent();

        if (is_string($userAgent)) {
            $userAgent = mb_strcut($this->scrub($userAgent), 0, self::USER_AGENT_MAX_LENGTH, 'UTF-8');
        }

        return [
            'ip_address' => $this->request->ip(),
            'user_agent' => $userAgent,
            'url' => $this->scrub($this->sanitizeUrl($this->request->fullUrl())),
            'method' => $this->request->method(),
            'request_id' => is_string($requestId) ? $this->scrub($requestId) : $requestId,
        ];
    }

    /**
     * Replace bytes that are not valid UTF-8. They cannot be written to the
     * ledger, so a client sending one would keep its own entry out of it.
     */
    protected function scrub(string $value): string
    {
        return mb_scrub($value, 'UTF-8');
    }

    protected function isRunningInConsole(): bool
    {
        return app()->runningInConsole();
    }

    /**
     * Replace the values of sensitive parameters in the query and the fragment.
     *
     * The rest stays as it is. The URL is not parsed as a whole: `parse_url()`
     * gives up on some URLs, and nothing in those would be redacted.
     */
    protected function sanitizeUrl(string $url): string
    {
        $fragment = explode('#', $url, 2);
        $query = explode('?', $fragment[0], 2);

        return $query[0]
            .(isset($query[1]) ? '?'.$this->redactParameters($query[1]) : '')
            .(isset($fragment[1]) ? '#'.$this->redactParameters($fragment[1]) : '');
    }

    protected function redactParameters(string $query): string
    {
        $parameters = array_map(function (string $parameter): string {
            $pair = explode('=', $parameter, 2);

            return isset($pair[1]) && $this->isSensitive($pair[0])
                ? $pair[0].'='.rawurlencode('[redacted]')
                : $parameter;
        }, explode('&', $query));

        return implode('&', $parameters);
    }

    /**
     * Whether a parameter name, or any part of a nested one such as
     * `user[password]`, is on the list. Case and separators don't matter, so
     * `API_TOKEN`, `api-token` and `apiToken` all count as `api_token`.
     */
    protected function isSensitive(string $name): bool
    {
        foreach (explode('[', urldecode($name)) as $part) {
            $part = preg_replace('/[^a-z0-9]/', '', strtolower($part));

            foreach (self::SENSITIVE_PARAMS as $sensitive) {
                if ($part === str_replace('_', '', $sensitive)) {
                    return true;
                }
            }
        }

        return false;
    }
}
