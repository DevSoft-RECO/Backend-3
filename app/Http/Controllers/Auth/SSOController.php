<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SSOController extends Controller
{
    /**
     * Intercambia el authorization code PKCE contra App Madre desde el servidor (S2S)
     * y emite la cookie cifrada HttpOnly `{prefix}sso_token` + `{prefix}xsrf_token`.
     */
    public function exchange(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:4096',
            'code_verifier' => 'required|string|min:43|max:128',
        ]);

        $motherUrl = rtrim((string) config('services.app_madre.url'), '/');
        $clientId = (string) config('services.app_madre.client_id');
        $redirectUri = (string) config('services.app_madre.redirect_uri');

        if ($motherUrl === '' || $clientId === '' || $redirectUri === '') {
            Log::error('SSO Exchange (Mercadeo): Configuración incompleta de APP_MADRE.');

            return response()->json([
                'message' => 'Configuración SSO incompleta en el servidor.',
            ], 500);
        }

        try {
            $response = Http::acceptJson()
                ->timeout(15)
                ->post("{$motherUrl}/oauth/token", [
                    'grant_type' => 'authorization_code',
                    'client_id' => $clientId,
                    'redirect_uri' => $redirectUri,
                    'code_verifier' => $validated['code_verifier'],
                    'code' => $validated['code'],
                ]);

            if ($response->failed()) {
                $oauthError = $response->json();
                Log::warning('SSO Exchange (Mercadeo): Falló el canje PKCE con App Madre.', [
                    'status' => $response->status(),
                    'oauth_error' => is_array($oauthError) ? ($oauthError['error'] ?? null) : null,
                    'oauth_hint' => is_array($oauthError) ? ($oauthError['hint'] ?? $oauthError['message'] ?? null) : null,
                ]);

                return response()->json([
                    'message' => 'No se pudo completar el intercambio de credenciales SSO.',
                ], $response->status() === 400 ? 401 : $response->status());
            }

            $tokenData = $response->json();
            $accessToken = $tokenData['access_token'] ?? null;

            if (!is_string($accessToken) || $accessToken === '') {
                return response()->json([
                    'message' => 'Respuesta de autenticación inválida desde App Madre.',
                ], 502);
            }

            $expiresIn = (int) ($tokenData['expires_in'] ?? 43200);
            $minutes = max(1, (int) floor($expiresIn / 60));

            $path = (string) config('session.path', '/');
            $domain = config('session.domain');
            $secure = (bool) config('session.secure', false);
            $sameSite = (string) config('session.same_site', 'lax');

            $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'mercadeo_sso_token');
            $xsrfCookieName = (string) config('services.app_madre.xsrf_cookie', 'mercadeo_xsrf_token');
            $xsrfToken = Str::random(40);

            $ssoCookie = cookie(
                $ssoCookieName,
                $accessToken,
                $minutes,
                $path,
                $domain,
                $secure,
                true,  // HttpOnly
                false,
                $sameSite
            );

            $xsrfCookie = cookie(
                $xsrfCookieName,
                $xsrfToken,
                $minutes,
                $path,
                $domain,
                $secure,
                false, // Legible por Axios para enviar X-XSRF-TOKEN
                false,
                $sameSite
            );

            return response()->json([
                'status' => 'authenticated',
            ])->withCookie($ssoCookie)->withCookie($xsrfCookie);
        } catch (\Throwable $e) {
            Log::error('SSO Exchange (Mercadeo): Excepción conectando con App Madre.', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Error interno al validar credenciales SSO.',
            ], 500);
        }
    }

    /**
     * Expira únicamente las cookies de sesión SSO de Mercadeo.
     */
    public function logout(): JsonResponse
    {
        $path = (string) config('session.path', '/');
        $domain = config('session.domain');
        $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'mercadeo_sso_token');
        $xsrfCookieName = (string) config('services.app_madre.xsrf_cookie', 'mercadeo_xsrf_token');

        return response()->json(['status' => 'logged_out'])
            ->withCookie(Cookie::forget($ssoCookieName, $path, $domain))
            ->withCookie(Cookie::forget($xsrfCookieName, $path, $domain));
    }

    /**
     * Proxy S2S para autenticar canales privados de Reverb en App Madre.
     */
    public function broadcastingAuth(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'socket_id' => 'required|string|max:255',
            'channel_name' => 'required|string|max:255',
        ]);

        $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'mercadeo_sso_token');
        $token = $request->cookie($ssoCookieName) ?? $request->bearerToken();
        $motherUrl = rtrim((string) config('services.app_madre.url'), '/');

        if (!$token || $motherUrl === '') {
            return response()->json(['message' => 'No autorizado.'], 401);
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->post("{$motherUrl}/api/broadcasting/auth", $validated);

            return response()->json(
                $response->json() ?? ['message' => 'Error autorizando canal'],
                $response->status()
            );
        } catch (\Throwable $e) {
            Log::error('SSO Broadcasting Auth Proxy Error (Mercadeo)', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Error de comunicación con servidor de sockets.'], 502);
        }
    }

    /**
     * Proxy S2S para renovar la sesión por inactividad en App Madre.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'required|string|max:255',
        ]);

        $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'mercadeo_sso_token');
        $token = $request->cookie($ssoCookieName) ?? $request->bearerToken();
        $motherUrl = rtrim((string) config('services.app_madre.url'), '/');

        if (!$token || $motherUrl === '') {
            return response()->json(['message' => 'No autorizado.'], 401);
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->post("{$motherUrl}/api/sso/heartbeat", $validated);

            return response()->json(
                $response->json() ?? ['message' => 'Error enviando heartbeat'],
                $response->status()
            );
        } catch (\Throwable $e) {
            Log::error('SSO Heartbeat Proxy Error (Mercadeo)', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Error renovando sesión con App Madre.'], 502);
        }
    }

    /**
     * Endpoint JIT para obtener el perfil y sincronizar base de datos local.
     */
    public function me(Request $request): JsonResponse
    {
        $ssoCookieName = (string) config('services.app_madre.sso_cookie', 'mercadeo_sso_token');
        $xsrfCookieName = (string) config('services.app_madre.xsrf_cookie', 'mercadeo_xsrf_token');
        $token = $request->cookie($ssoCookieName) ?? $request->bearerToken();
        $motherUrl = rtrim((string) config('services.app_madre.url'), '/');

        if (!$token || $motherUrl === '') {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        try {
            // 1. Consultar perfil en App Madre
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->get("{$motherUrl}/api/me");

            if (!$response->successful()) {
                $response = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(10)
                    ->get("{$motherUrl}/api/user");
            }

            if (!$response->successful()) {
                return response()->json([
                    'message' => 'Fallo en la comunicación con el ecosistema central (Madre)',
                ], $response->status() === 401 ? 401 : 502);
            }

            $userData = $response->json();

            if (isset($userData['data'])) {
                $userData = $userData['data'];
            }

            $username = $userData['username'] ?? 'unknown';

            // 2. APLANAMIENTO Y FILTRADO POR CATEGORÍA "Mercadeo"
            $roles = $this->flatten($userData['roles'] ?? $userData['roles_list'] ?? []);

            if (isset($userData['permissions_detailed']) && is_array($userData['permissions_detailed'])) {
                $filteredPermissions = array_filter($userData['permissions_detailed'], function ($perm) {
                    return isset($perm['category']) && $perm['category'] === 'Mercadeo';
                });
                $permisos = array_values(array_map(function ($perm) {
                    return $perm['name'] ?? '';
                }, $filteredPermissions));
            } else {
                $permisos = $this->flatten($userData['permisos'] ?? $userData['permissions'] ?? $userData['permissions_list'] ?? []);
            }

            // 3. Obtener JTI (Identificador único de sesión en ecosistema)
            $jti = null;
            $tokenParts = explode('.', $token);
            if (count($tokenParts) === 3) {
                $payload = json_decode(base64_decode(str_replace(['-', '_'], ['+', '/'], $tokenParts[1])), true);
                $jti = $payload['jti'] ?? null;
            }

            // 4. SINCRONIZACIÓN JIT DEL USUARIO
            $user = User::where('id', $userData['id'])
                ->orWhereRaw('LOWER(username) = ?', [strtolower($username)])
                ->first();

            $updateData = [
                'id'               => $userData['id'],
                'name'             => $userData['name'],
                'email'            => $userData['email'],
                'telefono'         => $userData['telefono'] ?? null,
                'agencia_id'       => $userData['idagencia'] ?? $userData['agencia']['id'] ?? null,
                'puesto'           => $userData['puesto']['nombre'] ?? $userData['puesto'] ?? null,
                'avatar'           => $userData['avatar'] ?? null,
                'roles_list'       => $roles,
                'permissions_list' => $permisos,
                'jti'              => $jti,
            ];

            if ($user) {
                $user->update($updateData);
            } else {
                $updateData['username'] = strtoupper($username);
                $user = User::create($updateData);
            }

            // 5. Puerta de entrada: validar rol 'Super Admin' o permiso 'app_mercadeo'
            $hasAccess = in_array('Super Admin', $roles, true) || in_array('app_mercadeo', $permisos, true);
            if (!$hasAccess) {
                return response()->json([
                    'message' => 'Acceso denegado. Se requiere el rol Super Admin o el permiso app_mercadeo.',
                ], 403);
            }

            // 6. Mapear y estandarizar la respuesta para el Frontend de APP3
            $userData['id'] = $user->id;
            $userData['agencia_id'] = $user->agencia_id;
            $userData['puesto'] = $user->puesto;
            $userData['avatar'] = $user->avatar;

            $userData['roles'] = $roles;
            $userData['roles_list'] = $roles;
            $userData['permisos'] = $permisos;
            $userData['permissions'] = $permisos;
            $userData['_source'] = 'madre_sync_jit';

            $jsonResponse = response()->json($userData);

            // Auto-regenera la cookie CSRF prefijada si el usuario entró con cookie HttpOnly pero falta XSRF
            if ($request->cookie($ssoCookieName) && !$request->cookie($xsrfCookieName)) {
                $jsonResponse->withCookie(cookie(
                    $xsrfCookieName,
                    Str::random(40),
                    (int) config('session.lifetime', 120),
                    (string) config('session.path', '/'),
                    config('session.domain'),
                    (bool) config('session.secure', false),
                    false,
                    false,
                    (string) config('session.same_site', 'lax')
                ));
            }

            return $jsonResponse;
        } catch (\Exception $e) {
            Log::error('SSO JIT Sync Error (Mercadeo)', ['error' => $e->getMessage()]);

            return response()->json([
                'message' => 'Error interno de sincronización JIT en App Mercadeo',
            ], 500);
        }
    }

    private function flatten($items): array
    {
        if (!is_array($items)) return [];

        return array_map(function ($item) {
            return is_array($item) ? ($item['name'] ?? $item) : $item;
        }, $items);
    }
}
