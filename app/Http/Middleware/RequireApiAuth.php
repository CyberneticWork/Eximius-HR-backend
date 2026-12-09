<?php

namespace App\Http\Middleware;

use App\Services\CyberneticAdminAuth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireApiAuth
{
    public function __construct(private CyberneticAdminAuth $cybernetic)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('OPTIONS') || $this->isPublic($request)) {
            return $next($request);
        }

        if ($this->cybernetic->checkRequest($request) && $this->isCyberneticRoute($request)) {
            return $next($request);
        }

        if ($this->pathIs($request, 'api/cybernetic-admin/*')) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        app(AuthenticateJwtOrSanctum::class)->authenticate($request);

        if (!$request->user()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
    }

    private function isPublic(Request $request): bool
    {
        return $this->pathIs($request, [
            'api/login',
            'api/send-otp',
            'api/login/otp',
            'api/public/*',
            'api/register',
            'api/cybernetic-admin/login',
            'api/hikvision/webhook/*',
            'api/hikvision/punches/*',
            'api/hikvision/cloud-base',
        ]);
    }

    private function pathIs(Request $request, array|string $patterns): bool
    {
        if ($request->is($patterns)) {
            return true;
        }

        $path = preg_replace('#^index\.php/#', '', trim($request->path(), '/')) ?? '';
        foreach ((array) $patterns as $pattern) {
            if ($pattern !== '/') {
                $pattern = trim($pattern, '/');
            }
            if ($pattern !== '' && \Illuminate\Support\Str::is($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    private function isCyberneticRoute(Request $request): bool
    {
        $path = preg_replace('#^index\.php/#', '', trim($request->path(), '/'));

        return str_starts_with($path, 'api/cybernetic-admin')
            || $path === 'api/companies'
            || str_starts_with($path, 'api/companies/')
            || $path === 'api/apiData/companies'
            || str_starts_with($path, 'api/apiData/companies/')
            || $path === 'api/apiData/departments'
            || str_starts_with($path, 'api/apiData/departments/')
            || $path === 'api/media/firebase'
            || $path === 'api/media/firebase-base64'
            || $request->is([
                'api/cybernetic-admin',
                'api/cybernetic-admin/*',
                'api/companies',
                'api/companies/*',
                'api/apiData/companies',
                'api/apiData/companies/*',
                'api/apiData/departments',
                'api/apiData/departments/*',
                'api/media/firebase',
                'api/media/firebase-base64',
            ]);
    }
}
