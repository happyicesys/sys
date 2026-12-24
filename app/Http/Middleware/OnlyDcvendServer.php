<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * The full dcvend voucher list, codes included, was readable by anyone (audit 2026-12-24). Only the dcvend
 * server ever fetched it, so only its address may (services.dcvend.server_ips, empty once it is closed).
 */
class OnlyDcvendServer
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(in_array($request->ip(), config('services.dcvend.server_ips', []), true), 403);

        return $next($request);
    }
}
