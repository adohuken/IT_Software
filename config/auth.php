<?php
/**
 * Módulo Central de Autenticación, Seguridad de Sesiones y Protección CSRF
 * Sistema de Gestión IT - Arquitectura Zero Trust
 */

declare(strict_types=1);

// 1. Configuración de parámetros de cookies seguras de sesión
if (session_status() === PHP_SESSION_NONE) {
    $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443);

    // Directivas de sesión en php.ini a nivel de ejecución
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_samesite', 'Strict');
    if ($isSecure) {
        ini_set('session.cookie_secure', '1');
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);

    session_start();
}

/**
 * Obtiene o genera el token CSRF criptográficamente seguro para la sesión actual
 */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Genera el campo oculto HTML con el token CSRF para incrustar en formularios POST
 */
function csrf_field(): string {
    $token = htmlspecialchars(csrf_token(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return '<input type="hidden" name="csrf_token" value="' . $token . '">';
}

/**
 * Verifica si el token CSRF enviado coincide con el de la sesión
 */
function csrf_verify(?string $token = null): bool {
    if (empty($_SESSION['csrf_token'])) {
        return false;
    }

    if ($token === null) {
        $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    }

    if (!is_string($token) || $token === '') {
        return false;
    }

    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Exige que la petición actual cuente con un token CSRF válido; de lo contrario aborta la ejecución
 */
function csrf_require(): void {
    if (!csrf_verify()) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'desconocida';
        error_log("Alerta de Seguridad: Violación de Token CSRF bloqueada desde IP: {$ip}");
        http_response_code(403);
        die("Acceso denegado: Token de seguridad CSRF inválido o expirado. Por favor, recarga la página.");
    }
}

/**
 * Verifica si existe una sesión activa de usuario
 */
function is_logged_in(): bool {
    return !empty($_SESSION['user_id']);
}

/**
 * Exige que el usuario haya iniciado sesión; si no, redirige a login.php
 */
function require_login(): void {
    if (!is_logged_in()) {
        // Determinar ruta relativa a login.php
        $loginUrl = defined('BASE_URL') ? BASE_URL . 'login.php' : '/IT_Software/login.php';
        header("Location: {$loginUrl}");
        exit;
    }
}

/**
 * Inicia la sesión de un usuario de forma segura con regeneración de ID
 */
function login_user(array $user): void {
    // Regenerar ID de sesión para prevenir Session Fixation
    session_regenerate_id(true);

    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['user_nombre'] = $user['nombre'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_rol'] = $user['rol'];
    $_SESSION['ultimo_acceso'] = time();

    // Renovar token CSRF al cambiar de contexto de sesión
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * Cierra la sesión de usuario de forma limpia y destruye cookies
 */
function logout_user(): void {
    $_SESSION = [];

    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params["path"],
            $params["domain"],
            $params["secure"],
            $params["httponly"]
        );
    }

    session_destroy();
}

/**
 * Comprueba si una IP ha superado el límite de intentos de inicio de sesión fallidos
 * (Límite: 5 intentos fallidos en los últimos 15 minutos)
 */
function check_login_rate_limit(PDO $db, string $ip): bool {
    try {
        $stmt = $db->prepare("
            SELECT COUNT(*) 
            FROM login_attempts 
            WHERE ip = :ip AND fecha >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
        ");
        $stmt->execute([':ip' => $ip]);
        $intentos = (int)$stmt->fetchColumn();
        return $intentos >= 5;
    } catch (Throwable $e) {
        error_log("Error comprobando login_rate_limit: " . $e->getMessage());
        return false;
    }
}

/**
 * Registra un intento fallido de login en la base de datos
 */
function record_login_failure(PDO $db, string $ip, string $email): void {
    try {
        $stmt = $db->prepare("
            INSERT INTO login_attempts (ip, email, fecha) 
            VALUES (:ip, :email, NOW())
        ");
        $stmt->execute([
            ':ip' => substr($ip, 0, 45),
            ':email' => substr($email, 0, 150)
        ]);
    } catch (Throwable $e) {
        error_log("Error registrando login_failure: " . $e->getMessage());
    }
}

/**
 * Limpia el historial de intentos fallidos de una IP tras un login exitoso
 */
function clear_login_failures(PDO $db, string $ip): void {
    try {
        $stmt = $db->prepare("DELETE FROM login_attempts WHERE ip = :ip");
        $stmt->execute([':ip' => $ip]);
    } catch (Throwable $e) {
        error_log("Error limpiando login_failures: " . $e->getMessage());
    }
}
