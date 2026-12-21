<?php

declare(strict_types=1);

namespace Igniter\Broadcast\Http\Middleware;

use Closure;
use Igniter\Broadcast\Classes\Manager;
use Illuminate\Http\Request;

/**
 * Answers the broadcasting routes only while broadcasting is configured, using the settings
 * of the current request.
 */
class EnsureBroadcastingIsConfigured
{
    public function handle(Request $request, Closure $next): mixed
    {
        abort_unless(resolve(Manager::class)->applySettings(), 404);

        return $next($request);
    }
}
