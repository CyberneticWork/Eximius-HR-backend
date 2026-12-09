<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AclService;
use App\Services\CyberneticAdminAuth;
use App\Services\SuperAdminAuth;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires the existing HR ACL module/action for sensitive API routes.
 * Routes that are not listed keep the previous authenticated behaviour.
 */
class EnforceSensitiveAcl
{
    public function __construct(private AclService $acl)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $next($request);
        }

        $rule = $this->match($request);
        if ($rule === null) {
            return $next($request);
        }

        $user = $request->user();
        if (!$user instanceof User) {
            // Cybernetic Admin is not a users-table account. RequireApiAuth already
            // accepts its token on the control-plane routes, including company
            // and department employee lists.
            if ($this->cyberneticControlPlane($request)) {
                return $next($request);
            }

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $module = (string) $rule['module'];
        $action = (string) $rule['action'];
        if (!$this->allows($user, $module, $action)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return $next($request);
    }

    private function allows(User $user, string $module, string $action): bool
    {
        if ($module === 'hr_staff') {
            if (app(SuperAdminAuth::class)->isSuperAdmin($user)) {
                return true;
            }
            $template = $this->acl->templateKeyFor((string) $user->role);

            return in_array($template, ['admin', 'hr'], true);
        }

        if ($this->acl->can($user, $module, $action)) {
            return true;
        }

        // Catalog modules that only declare "view" (leave calendar, reports)
        // still expose writes to whoever was granted that module.
        if ($action !== 'view' && !$this->moduleDeclares($module, $action) && $this->acl->can($user, $module, 'view')) {
            return true;
        }

        return false;
    }

    private function moduleDeclares(string $module, string $action): bool
    {
        foreach (config('hr_acl.modules', []) as $row) {
            if (($row['key'] ?? '') === $module) {
                return in_array($action, $row['actions'] ?? [], true);
            }
        }

        return false;
    }

    private function cyberneticControlPlane(Request $request): bool
    {
        if (!app(CyberneticAdminAuth::class)->checkRequest($request)) {
            return false;
        }

        $path = preg_replace('#^index\.php/#', '', trim($request->path(), '/')) ?? '';

        return $path === 'api/apiData/companies'
            || str_starts_with($path, 'api/apiData/companies/')
            || $path === 'api/apiData/departments'
            || str_starts_with($path, 'api/apiData/departments/');
    }

    private function match(Request $request): ?array
    {
        $path = preg_replace('#^index\.php/#', '', trim($request->path(), '/')) ?? '';
        $method = strtoupper($request->getMethod());

        foreach (config('api_acl.rules', []) as $rule) {
            $methods = array_map('strtoupper', $rule['methods'] ?? []);
            if ($methods !== [] && !in_array($method, $methods, true)) {
                continue;
            }
            foreach ($rule['patterns'] ?? [] as $pattern) {
                if (Str::is($pattern, $path)) {
                    return $rule;
                }
            }
        }

        return null;
    }
}
