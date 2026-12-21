<?php

namespace App\Foundation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use App\Foundation\RolesPermissions\Services\PlatformAdminAllowlist;

/**
 * The /api/v1/admin/* family's gate (alias platform.admin) — runs directly
 * after auth:sanctum, deliberately with NO auth.company (the family is
 * cross-tenant by design; cd-foundation-http §3). Any caller off the
 * config/platform.php allowlist gets the generic 404 — never a 403 — so the
 * admin surface never acknowledges its existence (the s143 no-information rule).
 *
 * Staff are the config/platform.php list (SLICE-platform-admin PA2); the staff
 * panel's gate is AuthenticatePlatformAdmin, beside this one.
 */
class EnsurePlatformAdmin
{
    public function __construct(private readonly PlatformAdminAllowlist $platformAdminAllowlist) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isAllowlisted($request)) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }

    /**
     * Strict membership over the normalized allowlist, so blank segments fail
     * closed.
     */
    protected function isAllowlisted(Request $request): bool
    {
        return $this->platformAdminAllowlist->includes($request->user()?->getKey() ?? '');
    }
}
