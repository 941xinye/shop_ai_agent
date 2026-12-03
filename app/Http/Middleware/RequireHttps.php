<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isSecure()) {
            return response('凭证接口只允许 HTTPS 连接。', 400);
        }

        return $next($request);
    }
}
