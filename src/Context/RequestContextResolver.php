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
    protected const SENSITIVE_PARAMS = ['password', 'secret', 'token', 'api_token', 'key', 'access_token'];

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

    protected function sanitizeUrl(string $url): string
    {
        $parsed = parse_url($url);

        if (! is_array($parsed)) {
            return $url;
        }

        if (isset($parsed['query'])) {
            parse_str($parsed['query'], $params);

            foreach (self::SENSITIVE_PARAMS as $sensitive) {
                if (array_key_exists($sensitive, $params)) {
                    $params[$sensitive] = '[redacted]';
                }
            }

            $parsed['query'] = http_build_query($params);
        }

        if (isset($parsed['fragment'])) {
            parse_str($parsed['fragment'], $fragmentParams);

            foreach (self::SENSITIVE_PARAMS as $sensitive) {
                if (array_key_exists($sensitive, $fragmentParams)) {
                    $fragmentParams[$sensitive] = '[redacted]';
                }
            }
            $parsed['fragment'] = http_build_query($fragmentParams);
        }

        return $this->rebuildUrl($parsed);
    }

    /**
     * @param  array<string, int|string>  $parts
     */
    protected function rebuildUrl(array $parts): string
    {
        $url = '';

        if (isset($parts['scheme'])) {
            $url .= $parts['scheme'].'://';
        }
        if (isset($parts['host'])) {
            $url .= $parts['host'];
        }
        if (isset($parts['port'])) {
            $url .= ':'.$parts['port'];
        }
        if (isset($parts['path'])) {
            $url .= $parts['path'];
        }
        if (isset($parts['query']) && $parts['query'] !== '') {
            $url .= '?'.$parts['query'];
        }
        if (isset($parts['fragment'])) {
            $url .= '#'.$parts['fragment'];
        }

        return $url;
    }
}
