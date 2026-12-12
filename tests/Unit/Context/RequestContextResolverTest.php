<?php

declare(strict_types=1);

use Chronicle\Context\RequestContextResolver;
use Chronicle\Entry\PendingEntry;
use Chronicle\Pipeline\ExtensionStage;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

function makeRequestPending(mixed $context = []): PendingEntry
{
    return new PendingEntry([
        'id' => '01J2Q5M2M8M0P0X2A9BTD3M7D1',
        'actor_type' => 'App\\Models\\User',
        'actor_id' => '42',
        'action' => 'order.placed',
        'subject_type' => 'App\\Models\\Order',
        'subject_id' => '7',
        'metadata' => [],
        'context' => $context,
        'diff' => null,
        'tags' => [],
        'correlation_id' => null,
        'created_at' => Carbon::parse('2026-01-01 00:00:00', 'UTC'),
    ]);
}

// Helper: resolver that bypasses console detection (simulates HTTP context in tests).
function makeHttpResolver(): RequestContextResolver
{
    return new class(app(Request::class)) extends RequestContextResolver
    {
        protected function isRunningInConsole(): bool
        {
            return false;
        }
    };
}

it('returns request as the context key', function () {
    expect(app(RequestContextResolver::class)->contextKey())->toBe('request');
});

it('runs in the resolve_context stage', function () {
    expect(app(RequestContextResolver::class)->stage())->toBe(ExtensionStage::RESOLVE_CONTEXT);
});

it('returns the entry unmodified when running in console', function () {
    $resolver = new class(app(Request::class)) extends RequestContextResolver
    {
        protected function isRunningInConsole(): bool
        {
            return true;
        }
    };
    $entry = makeRequestPending();

    $result = $resolver->process($entry);

    expect($result)->toBe($entry)
        ->and($result->attribute('context'))->toBe([]);
});

it('attaches request data when an http request is active', function () {
    $request = Request::create('https://example.com/path', 'POST', [], [], [], [
        'HTTP_USER_AGENT' => 'TestAgent/1.0',
        'REMOTE_ADDR' => '127.0.0.1',
    ]);
    app()->instance('request', $request);

    $entry = makeRequestPending();
    makeHttpResolver()->process($entry);

    $resolved = $entry->attribute('context')['request'];

    expect($resolved)->toHaveKey('ip_address')
        ->toHaveKey('user_agent', 'TestAgent/1.0')
        ->toHaveKey('url')
        ->toHaveKey('method', 'POST')
        ->toHaveKey('request_id');
});

it('uses the x-request-id header when present', function () {
    $request = Request::create('https://example.com/', 'GET', [], [], [], [
        'HTTP_X_REQUEST_ID' => 'custom-request-id-123',
    ]);
    app()->instance('request', $request);

    $entry = makeRequestPending();
    makeHttpResolver()->process($entry);

    expect($entry->attribute('context')['request']['request_id'])->toBe('custom-request-id-123');
});

it('generates a uuid when x-request-id header is absent', function () {
    $request = Request::create('https://example.com/', 'GET');
    app()->instance('request', $request);

    $entry = makeRequestPending();
    makeHttpResolver()->process($entry);

    $requestId = $entry->attribute('context')['request']['request_id'];

    expect($requestId)->toBeString()->not->toBeEmpty();
});

it('returns the same request_id for two entries within the same request', function () {
    $request = Request::create('https://example.com/', 'GET');
    app()->instance('request', $request);

    $resolver = makeHttpResolver();
    $entry1 = makeRequestPending();
    $entry2 = makeRequestPending();

    $resolver->process($entry1);
    $resolver->process($entry2);

    $id1 = $entry1->attribute('context')['request']['request_id'];
    $id2 = $entry2->attribute('context')['request']['request_id'];

    expect($id1)->toBe($id2);
});

it('preserves existing context keys', function () {
    $request = Request::create('https://example.com/', 'GET');
    app()->instance('request', $request);

    $entry = makeRequestPending(['tenant_id' => 5]);
    makeHttpResolver()->process($entry);

    expect($entry->attribute('context'))->toHaveKey('tenant_id', 5)
        ->and($entry->attribute('context'))->toHaveKey('request');
});

it('truncates user agent strings longer than 512 characters', function () {
    $longUserAgent = str_repeat('A', 600);

    $request = Request::create('https://example.com/', 'GET', [], [], [], [
        'HTTP_USER_AGENT' => $longUserAgent,
    ]);
    app()->instance('request', $request);

    $result = makeHttpResolver()->resolve(makeRequestPending());

    expect(strlen($result['user_agent']))->toBeLessThanOrEqual(512);
});

it('strips password and token query parameters from the stored URL', function () {
    $request = Request::create(
        'https://example.com/api?action=export&password=secret&api_token=abc123'
    );
    app()->instance('request', $request);

    $result = makeHttpResolver()->resolve(makeRequestPending());

    expect($result['url'])->not->toContain('secret')
        ->and($result['url'])->not->toContain('abc123')
        ->and($result['url'])->toContain('action=export');
});

// Fragments are stripped by the HTTP layer before they reach the server, so
// $request->fullUrl() never contains them. sanitizeUrl() is tested directly
// here to verify the fragment-redaction logic without relying on fullUrl().
function makeFragmentSanitizer(): RequestContextResolver
{
    return new class(app(Request::class)) extends RequestContextResolver
    {
        public function sanitize(string $url): string
        {
            return $this->sanitizeUrl($url);
        }
    };
}

it('redacts sensitive token parameters in the URL fragment', function () {
    $sanitizer = makeFragmentSanitizer();

    $result = $sanitizer->sanitize('https://example.com/callback#access_token=secret-token&state=abc');

    expect($result)->not->toContain('secret-token')
        ->and($result)->toContain('state=abc');
});

it('preserves the fragment when it contains no sensitive parameters', function () {
    $sanitizer = makeFragmentSanitizer();

    $result = $sanitizer->sanitize('https://example.com/page#section=overview&tab=details');

    expect($result)->toContain('section=overview')
        ->and($result)->toContain('tab=details');
});

it('replaces invalid UTF-8 from the client', function (string $header, string $key) {
    app(Request::class)->headers->set($header, "ok\xff");

    $context = makeHttpResolver()->resolve(makeRequestPending());

    expect($context[$key])->toBe('ok?');
})->with([
    'user agent' => ['User-Agent', 'user_agent'],
    'request id' => ['X-Request-ID', 'request_id'],
]);

it('does not cut the user agent inside a character', function () {
    app(Request::class)->headers->set('User-Agent', str_repeat('a', 511).'é');

    $context = makeHttpResolver()->resolve(makeRequestPending());

    expect($context['user_agent'])->toBe(str_repeat('a', 511));
});

it('replaces invalid UTF-8 in the path', function () {
    // Request::create() would encode it; a web server passes the path on as it came.
    $request = Request::create('http://localhost/');
    $request->server->set('REQUEST_URI', "/login/\xff");
    app()->instance(Request::class, $request);

    $context = makeHttpResolver()->resolve(makeRequestPending());

    expect($context['url'])->toContain('/login/')
        ->and(mb_check_encoding($context['url'], 'UTF-8'))->toBeTrue();
});

function storedUrl(string $query, string $host = 'example.com'): string
{
    $request = Request::create('http://example.com/p?'.$query);
    $request->headers->set('HOST', $host);
    app()->instance(Request::class, $request);

    return makeHttpResolver()->resolve(makeRequestPending())['url'];
}

it('redacts a sensitive query parameter however it is written', function (string $name) {
    expect(storedUrl("page=2&$name=hunter2"))
        ->not->toContain('hunter2')
        ->toContain('=%5Bredacted%5D')
        ->toContain('page=2');
})->with([
    'password', 'secret', 'token', 'api_token', 'key', 'access_token',
    'api_key', 'password_confirmation', 'signature',
    'other case' => 'Password',
    'upper case' => 'API_TOKEN',
    'camel case' => 'accessToken',
    'dashes' => 'api-token',
    'encoded letter' => 'pass%77ord',
    'leading space' => '%20password',
    'nested' => 'user[password]',
    'nested, encoded' => 'user%5Bpassword%5D',
    'deeply nested' => 'a[b][0][Token]',
    'list' => 'password[]',
    'below a sensitive name' => 'password[new]',
]);

it('redacts the query of a URL that PHP cannot parse', function () {
    expect(storedUrl('page=2&password=hunter2', 'example.com:99999'))
        ->toBe('http://example.com:99999/p?page=2&password=%5Bredacted%5D');
});

it('keeps a query without sensitive parameters', function (string $query) {
    expect(storedUrl($query))->toBe("http://example.com/p?$query");
})->with(['a%5B0%5D=1&a%5B1%5D=2&page=2', 'a=x%20y&b=1', 'keyboard=1&tokens=2', 'flag=', 'q=password', 'code=GR']);
