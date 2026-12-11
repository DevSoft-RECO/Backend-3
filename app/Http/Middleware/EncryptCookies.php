<?php

namespace App\Http\Middleware;

use Illuminate\Cookie\Middleware\EncryptCookies as Middleware;

class EncryptCookies extends Middleware
{
    /**
     * Excluye dinámicamente la cookie CSRF prefijada de esta App Hija
     * (compatible con `php artisan config:cache`).
     */
    public function isDisabled($name): bool
    {
        $xsrfCookie = (string) config('services.app_madre.xsrf_cookie', 'mercadeo_xsrf_token');

        if ($name === $xsrfCookie) {
            return true;
        }

        return parent::isDisabled($name);
    }
}
