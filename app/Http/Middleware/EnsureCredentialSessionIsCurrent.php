<?php

namespace App\Http\Middleware;

use BadMethodCallException;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;

class EnsureCredentialSessionIsCurrent extends AuthenticateSession
{
    /**
     * Handle an incoming request.
     *
     * @param  Request  $request
     * @param  Closure(Request): (Response)  $next
     */
    public function handle($request, Closure $next): mixed
    {
        $user = $request->user();

        if ($request->hasSession() && $user !== null && $user->getAuthPassword()) {
            $guard = $this->auth->guard();
            $isSessionAuthenticated = method_exists($guard, 'getName')
                && $request->session()->has($guard->getName());

            if ($isSessionAuthenticated && ! $request->session()->has($this->fingerprintKey())) {
                $this->logoutMissingFingerprint($request);
            }
        }

        return parent::handle($request, $next);
    }

    public static function storeFingerprint(Request $request, AuthFactory $auth, string $guard): void
    {
        $user = $auth->guard($guard)->user();

        if (! $request->hasSession() || $user === null || ! $user->getAuthPassword()) {
            return;
        }

        $passwordHash = $user->getAuthPassword();

        try {
            $passwordHash = $auth->guard($guard)->hashPasswordForCookie($passwordHash);
        } catch (BadMethodCallException) {
        }

        $request->session()->put('password_hash_'.$guard, $passwordHash);
    }

    private function fingerprintKey(): string
    {
        return 'password_hash_'.$this->auth->getDefaultDriver();
    }

    private function logoutMissingFingerprint(Request $request): never
    {
        $this->guard()->logoutCurrentDevice();
        $request->session()->flush();

        throw new AuthenticationException(
            'Unauthenticated.',
            [$this->auth->getDefaultDriver()],
            $this->loginUrl($request),
        );
    }

    private function loginUrl(Request $request): string
    {
        $referer = $request->headers->get('referer');
        $refererPath = is_string($referer) ? parse_url($referer, PHP_URL_PATH) : null;
        $isEmployeePortalRequest = $request->is('pegawai')
            || $request->is('pegawai/*')
            || (is_string($refererPath) && str_starts_with($refererPath, '/pegawai/'));

        return route($isEmployeePortalRequest ? 'employee.login' : 'login');
    }
}
