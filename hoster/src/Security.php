<?php
declare(strict_types=1);

require_once __DIR__ . '/Config.php';

final class Security
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = self::isHttps();
        $savePath = session_save_path();
        if ($savePath !== '' && !is_dir($savePath)) {
            $fallback = sys_get_temp_dir();
            if (is_dir($fallback)) {
                session_save_path($fallback);
            }
        }
        session_name('cms_php');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    public static function csrfToken(): string
    {
        self::start();
        $token = $_SESSION['_csrf_token'] ?? '';
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            $_SESSION['_csrf_token'] = $token;
        }
        return $token;
    }

    public static function orderCsrfToken(string $customerToken): string
    {
        return hash_hmac('sha256', 'storefront-order:' . $customerToken, Config::secretKey());
    }

    public static function cartCsrfToken(string $cartToken): string
    {
        return hash_hmac('sha256', 'storefront-cart:' . $cartToken, Config::secretKey());
    }

    public static function csrfField(?string $token = null): string
    {
        $token = $token ?? self::csrfToken();
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
    }

    /** Admin preview forms work in iframes even when Lax cookies are absent. */
    public static function adminCsrfToken(): string
    {
        if (Config::get('admin.auth_required', true)) {
            return self::csrfToken();
        }
        $nonce = bin2hex(random_bytes(16));
        $signature = hash_hmac('sha256', 'admin-form:' . $nonce, Config::secretKey());
        return $nonce . '.' . $signature;
    }

    public static function adminCsrfField(): string
    {
        return self::csrfField(self::adminCsrfToken());
    }

    public static function adminCsrfTokenValid(?string $token): bool
    {
        if (!is_string($token) || Config::get('admin.auth_required', true)) {
            return false;
        }
        if (!preg_match('/^([a-f0-9]{32})\\.([a-f0-9]{64})$/D', $token, $matches)) {
            return false;
        }
        $expected = hash_hmac('sha256', 'admin-form:' . $matches[1], Config::secretKey());
        return hash_equals($expected, $matches[2]);
    }

    private static function isAdminRequest(): bool
    {
        $path = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
        return $path === '/' || strpos($path, '/admin/') === 0
            || strpos($path, '/api/') === 0;
    }

    private static function isStoreRequest(): bool
    {
        $path = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
        return $path === '/store' || strpos($path, '/store/') === 0;
    }

    public static function csrfValid(?string $supplied, ?string $orderToken = null, bool $allowOrder = false, ?bool $allowCart = null): bool
    {
        if ($supplied === null || $supplied === '') {
            return false;
        }
        if (self::isAdminRequest() && self::adminCsrfTokenValid($supplied)) {
            return true;
        }
        self::start();
        $expected = $_SESSION['_csrf_token'] ?? '';
        if (is_string($expected) && $expected !== '' && hash_equals($expected, $supplied)) {
            return true;
        }
        if ($allowOrder && $orderToken !== null && $orderToken !== ''
            && hash_equals(self::orderCsrfToken($orderToken), $supplied)) {
            return true;
        }
        $allowCart = $allowCart ?? self::isStoreRequest();
        $cartToken = $_REQUEST['cart'] ?? ($_GET['cart'] ?? '');
        if ($allowCart && is_string($cartToken) && preg_match('/^[a-f0-9]{32}$/D', $cartToken)) {
            return hash_equals(self::cartCsrfToken($cartToken), $supplied);
        }
        return false;
    }

    public static function requireCsrf(?string $orderToken = null, bool $allowOrder = false, ?bool $allowCart = null): void
    {
        if (!Config::get('security.csrf_enabled', true)) {
            return;
        }
        $supplied = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        if (self::csrfValid(is_string($supplied) ? $supplied : '', $orderToken, $allowOrder, $allowCart)) {
            return;
        }
        $isApi = strpos((string)($_SERVER['REQUEST_URI'] ?? ''), '/api/') === 0;
        if ($isApi) {
            if (function_exists('apiError')) {
                apiError('Недействительный CSRF-токен', 400);
            }
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Недействительный CSRF-токен'], JSON_UNESCAPED_UNICODE) . "\n";
            exit;
        }
        if (function_exists('httpError')) {
            httpError(400, 'Недействительный CSRF-токен. Обновите страницу и попробуйте снова.');
        }
        http_response_code(400);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="ru"><meta charset="utf-8"><title>Ошибка формы</title><body><h1>Недействительный CSRF-токен</h1><p>Обновите страницу и попробуйте снова.</p></body></html>';
        exit;
    }

    public static function adminAuthenticated(): bool
    {
        self::start();
        if (!Config::get('admin.auth_required', true)) {
            return true;
        }
        return ($_SESSION['admin_authenticated'] ?? false) === true;
    }

    public static function requireAdmin(): void
    {
        if (self::adminAuthenticated()) {
            return;
        }
        $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        if (strpos($requestUri, '/api/') === 0 || $requestUri === '/api') {
            if (function_exists('apiError')) {
                apiError('Требуется авторизация администратора', 401);
            }
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Требуется авторизация администратора'], JSON_UNESCAPED_UNICODE) . "\n";
            exit;
        }
        $path = parse_url($requestUri, PHP_URL_PATH) ?: '/';
        $next = str_replace('%2F', '/', rawurlencode($path));
        $location = '/admin/login?next=' . $next;
        if (function_exists('redirectTo')) {
            redirectTo($location);
        }
        header('Location: ' . $location, true, 302);
        exit;
    }

    public static function adminPasswordValid(string $candidate): bool
    {
        if (!Config::get('admin.auth_required', true)) {
            return true;
        }
        if ($candidate === '') {
            return false;
        }
        $hash = (string)Config::get('admin.password_hash', '');
        if ($hash !== '') {
            return password_verify($candidate, $hash);
        }
        $password = (string)Config::get('admin.password', '');
        return $password !== '' && hash_equals($password, $candidate);
    }

    public static function login(string $password): bool
    {
        if (!self::adminPasswordValid($password)) {
            return false;
        }
        self::start();
        session_regenerate_id(true);
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        return true;
    }

    public static function logout(): void
    {
        self::start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
    }
}
