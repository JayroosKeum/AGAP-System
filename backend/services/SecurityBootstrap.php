<?php

final class SecurityBootstrap
{
    private static bool $headersSent = false;

    public static function applyHttpHeaders(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent() || self::$headersSent) {
            return;
        }
        self::$headersSent = true;

        header_remove('X-Powered-By');
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=(self), microphone=(self), camera=()');
        header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none';");
    }

    public static function startSession(): void
    {
        self::applyHttpHeaders();

        if (session_status() === PHP_SESSION_ACTIVE) {
            self::enforceInactivityTimeout();
            require_once __DIR__ . '/GuardedNavigationService.php';
            GuardedNavigationService::register();
            return;
        }

        if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_NONE || headers_sent()) {
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);

        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.cookie_httponly', '1');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
        self::enforceInactivityTimeout();
        require_once __DIR__ . '/GuardedNavigationService.php';
        GuardedNavigationService::register();
    }

    public static function enforceInactivityTimeout(): void
    {
        if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['user_id'])) {
            return;
        }

        $timeoutMin = 15;
        try {
            require_once __DIR__ . '/../models/Setting.php';
            $configured = (int) Setting::getSetting('session_inactivity_timeout_min', 15);
            if ($configured >= 5 && $configured <= 240) {
                $timeoutMin = $configured;
            }
        } catch (Throwable) {
            // Keep default 15-minute timeout when DB is unavailable
        }

        $now = time();
        $last = (int) ($_SESSION['last_activity'] ?? 0);
        if ($last > 0 && ($now - $last) > ($timeoutMin * 60)) {
            $isResident = (($_SESSION['role_name'] ?? '') === 'Resident' || (int) ($_SESSION['role_id'] ?? 0) === 5);
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $p['path'] ?: '/', $p['domain'] ?? '', (bool) ($p['secure'] ?? false), (bool) ($p['httponly'] ?? true));
            }
            @session_destroy();

            $reqUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
            $isApi = str_contains($reqUri, '/backend/api/')
                || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
            if ($isApi) {
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=utf-8');
                }
                http_response_code(401);
                echo json_encode(['success' => false, 'code' => 'SESSION_EXPIRED', 'message' => 'Session expired due to inactivity.']);
                exit;
            }
            $target = $isResident ? '../resident/login.php?notice=session_expired' : '../auth/login.php?error=session_expired';
            if (!headers_sent()) {
                header('Location: ' . $target, true, 303);
            }
            exit;
        }

        $_SESSION['last_activity'] = $now;
    }
}
