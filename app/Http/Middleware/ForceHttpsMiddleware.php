<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ForceHttpsMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->runningUnitTests()) {
            return $next($request);
        }

        $host = $request->getHost();
        $isLocalLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        $shouldRedirect = ! $isLocalLoopback && (
            app()->environment('production')
            || (bool) env('FORCE_HTTPS', false)
        );

        if ($shouldRedirect && ! $request->isSecure()) {
            return redirect()->secure($request->getRequestUri(), 301);
        }

        return $next($request);
    }
}
