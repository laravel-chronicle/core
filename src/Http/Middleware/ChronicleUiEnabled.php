<?php

declare(strict_types=1);

namespace Chronicle\Http\Middleware;

use Chronicle\Support\ConfigFlag;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware that gates the Chronicle UI routes behind the chronicle.ui.enabled flag.
 */
final class ChronicleUiEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! ConfigFlag::enabled('chronicle.ui.enabled')) {
            abort(404);
        }

        $response = $next($request);

        assert($response instanceof Response);

        return $response;
    }
}
