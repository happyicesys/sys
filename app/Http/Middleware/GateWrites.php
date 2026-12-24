<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Write gate for a whole route group: `gate.writes:banks` lets anyone signed in read, and asks for
 * 'create banks' / 'update banks' / 'delete banks' before a change. The resource is the one the menu
 * entry already uses, so whoever sees the page in the menu keeps working on it (audit 2026-12-24).
 *
 * A second argument names one ability for every write (`gate.writes:modem-imei,read`): used where a role
 * works on the page today without holding the update permission.
 */
class GateWrites
{
    public function handle(Request $request, Closure $next, string $resource, ?string $action = null)
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $last = last(explode('/', trim((string) $request->route()?->uri(), '/')));
        $action ??= match (true) {
            $request->isMethod('DELETE') => 'delete',
            in_array($last, ['create', 'store', $resource], true) => 'create',
            default => 'update',
        };

        abort_unless($request->user()?->can("{$action} {$resource}"), 403);

        return $next($request);
    }
}
