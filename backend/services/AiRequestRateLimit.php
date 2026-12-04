<?php

final class AiRequestRateLimit
{
    public static function consume(int $limit = 10, int $windowSeconds = 300): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $windowStarted = (int) ($_SESSION['ai_request_window_started'] ?? 0);
        $requests = (int) ($_SESSION['ai_requests'] ?? 0);
        $now = time();

        if ($windowStarted < ($now - $windowSeconds)) {
            $windowStarted = $now;
            $requests = 0;
        }
        if ($requests >= $limit) {
            return false;
        }

        $_SESSION['ai_request_window_started'] = $windowStarted;
        $_SESSION['ai_requests'] = $requests + 1;
        return true;
    }

    /**
     * Consumes a request slot using the administrator-configured ai_rate_limit_per_minute setting.
     */
    public static function consumeConfigured(?PDO $conn = null): bool
    {
        $limit = 15;
        try {
            require_once __DIR__ . '/../models/Setting.php';
            $configured = (int) Setting::getSetting('ai_rate_limit_per_minute', '15', $conn);
            if ($configured >= 5 && $configured <= 60) {
                $limit = $configured;
            }
        } catch (Throwable) {
            $limit = 15;
        }

        return self::consume($limit, 60);
    }
}
