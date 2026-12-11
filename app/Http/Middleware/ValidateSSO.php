<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Auth;
use App\Models\User;

class ValidateSSO
{
    public function handle(Request $request, Closure $next): Response
    {
        $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'mercadeo_sso_token');
        $xsrfCookieName = (string) config('services.app_madre.xsrf_cookie', 'mercadeo_xsrf_token');

        $cookieToken = $request->cookie($ssoCookieName);
        $bearerToken = $request->bearerToken();
        $usingCookie = is_string($cookieToken) && $cookieToken !== '';
        $token = $usingCookie ? $cookieToken : $bearerToken;

        if (!$token) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        // Protección CSRF cuando la autenticación proviene de cookie HttpOnly
        if ($usingCookie && !in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $xsrfCookie = (string) $request->cookie($xsrfCookieName, '');
            $xsrfHeader = urldecode((string) $request->header('X-XSRF-TOKEN', ''));

            if ($xsrfCookie === '' || $xsrfHeader === '' || !hash_equals($xsrfCookie, $xsrfHeader)) {
                return response()->json(['message' => 'CSRF token inválido o ausente.'], 419);
            }
        }

        try {
            // Cargar la llave pública almacenada localmente
            $publicKeyPath = storage_path('oauth-public.key');

            if (!file_exists($publicKeyPath)) {
                throw new \Exception("Falta la llave pública oauth-public.key en el servidor hijo");
            }

            $publicKey = file_get_contents($publicKeyPath);
            JWT::$leeway = 60; // Mitigar desincronizaciones de reloj entre servidores

            // 1. Decodificar el Token en memoria de forma local (RS256)
            $decoded = JWT::decode($token, new Key($publicKey, 'RS256'));

            // 2. Carga rápida pasiva desde la base de datos local
            $dbUser = User::where('id', $decoded->sub)->first();

            if ($dbUser) {
                Auth::setUser($dbUser);
            } else {
                // 3. Fallback temporal (el usuario aún no se ha sincronizado en DB local; /api/me hará el JIT sync)
                $user = new User([
                    'id' => $decoded->sub,
                    'roles_list' => $decoded->roles ?? [],
                    'permissions_list' => $decoded->permissions ?? [],
                    'agencia_id' => $decoded->idagencia ?? $decoded->agencia_id ?? null,
                ]);
                Auth::setUser($user);
            }

            // 4. Puerta de entrada: exigir rol 'Super Admin' o permiso 'app_mercadeo'
            //    (en /api/me se valida justo después de sincronizar JIT con App Madre)
            if (!$request->is('api/me')) {
                $currentUser = Auth::user();
                $roles = is_array($currentUser?->roles_list) ? $currentUser->roles_list : [];
                $perms = is_array($currentUser?->permissions_list) ? $currentUser->permissions_list : [];

                $hasAccess = in_array('Super Admin', $roles, true) || in_array('app_mercadeo', $perms, true);

                if (!$hasAccess) {
                    return response()->json([
                        'message' => 'Acceso denegado. Se requiere el rol Super Admin o el permiso app_mercadeo.',
                    ], 403);
                }
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('SSO Unauthorized Access', [
                'error' => $e->getMessage(),
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Sesión inválida o expirada.'], 401);
        }

        return $next($request);
    }
}
