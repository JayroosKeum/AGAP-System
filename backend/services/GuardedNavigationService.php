<?php
declare(strict_types=1);

/** Keep guarded HTML POSTs on the current page until a redirect is confirmed. */
final class GuardedNavigationService
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered || PHP_SAPI === 'cli'
            || ($_SERVER['HTTP_X_AGAP_NAVIGATION'] ?? '') !== '1'
            || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return;
        }
        self::$registered = true;
        if (session_status() !== PHP_SESSION_ACTIVE) {
            require_once __DIR__ . '/SecurityBootstrap.php';
            SecurityBootstrap::startSession();
        }
        $key = (string) ($_SERVER['HTTP_X_AGAP_IDEMPOTENCY_KEY'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9._:-]{8,96}$/', $key)) {
            return;
        }
        // Scope to endpoint AND payload, so edits never replay a different action.
        $files = $_FILES;
        foreach ($files as &$file) unset($file['tmp_name']);
        unset($file);
        $payload = $_POST;
        unset($payload['csrf_token'], $payload['_agap_idempotency_key']);
        ksort($payload);
        // Keep the scope stable across authentication's session ID rotation.
        $_SESSION['agap_navigation_scope'] ??= bin2hex(random_bytes(32));
        $scope = hash('sha256', __DIR__ . $_SESSION['agap_navigation_scope'] . $key . ($_SERVER['REQUEST_URI'] ?? '') . serialize($payload) . serialize($files));
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agap-navigation-replays';
        if (!is_dir($directory)) @mkdir($directory, 0700, true);
        $file = $directory . DIRECTORY_SEPARATOR . 'nav_' . $scope . '.json';
        $handle = @fopen($file, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            if (is_resource($handle)) fclose($handle);
            http_response_code(503);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Unable to protect this submission. Please try again shortly.']);
            exit;
        }
        $cached = json_decode((string) stream_get_contents($handle), true);
        if (is_array($cached) && ($cached['expires'] ?? 0) > time()) {
            flock($handle, LOCK_UN);
            fclose($handle);
            header('X-Agap-Redirect: ' . $cached['location']);
            header('Cache-Control: no-store');
            http_response_code(204);
            exit;
        }
        // Only hashes, expiry and redirect destinations are stored, never form values.
        // File locking covers the brief gap after PHP releases its session lock.
        header_register_callback(static function () use ($handle): void {
            foreach (headers_list() as $header) {
                if (stripos($header, 'Location:') !== 0) continue;
                $location = trim(substr($header, 9));
                rewind($handle);
                ftruncate($handle, 0);
                fwrite($handle, json_encode(['location' => $location, 'expires' => time() + 300]));
                fflush($handle);
                header_remove('Location');
                header('X-Agap-Redirect: ' . $location);
                header('Cache-Control: no-store');
                http_response_code(204);
                break;
            }
            flock($handle, LOCK_UN);
            fclose($handle);
        });
        // Bounded cleanup of expired cache entries from previous requests.
        $removed = 0;
        foreach (glob($directory . DIRECTORY_SEPARATOR . 'nav_*.json') ?: [] as $expired) {
            if ($expired !== $file && (int) @filemtime($expired) < time() - 300) {
                @unlink($expired);
                if (++$removed >= 20) break;
            }
        }
    }
}
