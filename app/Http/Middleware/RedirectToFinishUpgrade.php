<?php

namespace App\Http\Middleware;

use App\Domain\Platform\Upgrade\PlatformMeta;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * New release files on an old database: every admin page would run new code against old tables,
 * so send the admin to the "Finish upgrade" page until the database updates are applied.
 * Runs after RewriteAdminPath, so a custom admin address arrives here as /admin/*.
 */
class RedirectToFinishUpgrade
{
    public function handle(Request $request, Closure $next): Response
    {
        if (($request->is('admin') || $request->is('admin/*'))
            && ! $request->is('admin/finish-upgrade')
            && PlatformMeta::upgradePending()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Finish the WentoCart upgrade first.'], 503);
            }
            $target = '/'.\App\Domain\Security\AdminPath::segment().'/finish-upgrade';

            return $request->header('X-Inertia') ? response('', 409, ['X-Inertia-Location' => $target]) : redirect($target);
        }

        return $next($request);
    }
}
