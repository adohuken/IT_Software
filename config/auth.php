<?php
/**
 * Módulo Central de Autenticación, Seguridad de Sesiones y Protección CSRF
 * Sistema de Gestión IT - Arquitectura Zero Trust
 */

declare(strict_types=1);

// 1. Configuración de parámetros de cookies seguras de sesión
if (session_status() === PHP_SESSION_NONE) {
    $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443)
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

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

if (!defined('SESSION_IDLE_TIMEOUT')) {
    define('SESSION_IDLE_TIMEOUT', 1800); // 30 minutos de inactividad
}
if (!defined('SESSION_REVALIDATE_INTERVAL')) {
    define('SESSION_REVALIDATE_INTERVAL', 60); // Revalidar estado/rol en BD cada 60s
}

$GLOBALS['__it_auth_reason'] = '';

/**
 * Verifica si existe una sesión activa válida:
 * - Valida expiración por inactividad (30 min)
 * - Revalida periódicamente en BD que el usuario siga Activo y sincroniza su rol
 */
function is_logged_in(bool $forceDbCheck = false): bool {
    if (empty($_SESSION['user_id'])) {
        return false;
    }

    $now = time();
    $lastAccess = (int) ($_SESSION['ultimo_acceso'] ?? $now);
    if (($now - $lastAccess) > SESSION_IDLE_TIMEOUT) {
        $GLOBALS['__it_auth_reason'] = 'timeout';
        logout_user();
        return false;
    }

    $lastVerified = (int) ($_SESSION['auth_verified_at'] ?? 0);
    if ($forceDbCheck || ($now - $lastVerified) >= SESSION_REVALIDATE_INTERVAL) {
        try {
            if (!class_exists('Database')) {
                $connFile = __DIR__ . '/conexion.php';
                if (is_readable($connFile)) {
                    require_once $connFile;
                }
            }
            if (class_exists('Database')) {
                $db = Database::getConexion();
                $stmt = $db->prepare("SELECT nombre, rol, estado FROM equipo_it WHERE id = :id LIMIT 1");
                $stmt->execute([':id' => (int) $_SESSION['user_id']]);
                $live = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$live || ($live['estado'] ?? '') !== 'Activo') {
                    $GLOBALS['__it_auth_reason'] = 'revoked';
                    logout_user();
                    return false;
                }
                $_SESSION['user_nombre'] = $live['nombre'];
                $_SESSION['user_rol'] = $live['rol'];
                $_SESSION['auth_verified_at'] = $now;
            }
        } catch (Throwable $e) {
            error_log('Error revalidando sesión en equipo_it: ' . $e->getMessage());
            if ($forceDbCheck) {
                return false;
            }
        }
    }

    $_SESSION['ultimo_acceso'] = $now;
    return true;
}

/**
 * Exige que el usuario haya iniciado sesión; si no, redirige a login.php
 */
function require_login(bool $forceDbCheck = false): void {
    if (!is_logged_in($forceDbCheck)) {
        // Determinar ruta relativa a login.php
        $loginUrl = defined('BASE_URL') ? BASE_URL . 'login.php' : '/it_software/login.php';
        $reason = (string) ($GLOBALS['__it_auth_reason'] ?? '');
        if ($reason === 'timeout') {
            $loginUrl .= '?timeout=1';
        } elseif ($reason === 'revoked') {
            $loginUrl .= '?revoked=1';
        }
        header("Location: {$loginUrl}");
        exit;
    }
}

/**
 * Exige que el usuario autenticado tenga rol Administrador (siempre revalida en BD)
 */
function require_admin(): void {
    require_login(true);
    if (($_SESSION['user_rol'] ?? '') !== 'Administrador') {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'desconocida';
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        error_log("Alerta de Seguridad: Acceso denegado (requiere Administrador) para user_id={$uid} desde IP={$ip}");
        http_response_code(403);
        $_SESSION['flash_error'] = 'Acceso denegado: esta acción requiere permisos de Administrador.';
        $fallback = defined('BASE_URL') ? BASE_URL . 'index.php' : '/it_software/index.php';
        header("Location: {$fallback}");
        exit;
    }
}

/**
 * Garantiza que las tablas de seguridad (login_attempts y auditoria_accesos) existan
 */
function ensure_security_tables(PDO $db): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS login_attempts (
                id INT AUTO_INCREMENT PRIMARY KEY,
                ip VARCHAR(45) NOT NULL,
                email VARCHAR(150) NOT NULL,
                fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_ip_fecha (ip, fecha)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $db->exec("
            CREATE TABLE IF NOT EXISTS auditoria_accesos (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NULL,
                tipo VARCHAR(50) NOT NULL,
                target_id INT NOT NULL,
                ip VARCHAR(45) NOT NULL,
                fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user (user_id),
                INDEX idx_tipo_target (tipo, target_id),
                INDEX idx_fecha (fecha)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
        error_log("Error verificando tablas de seguridad: " . $e->getMessage());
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
    $_SESSION['auth_verified_at'] = time();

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
 * Comprueba si una IP o una cuenta (email) ha superado el límite de intentos fallidos
 * - Por IP: máx. 5 intentos fallidos en 15 minutos
 * - Por cuenta (email): máx. 8 intentos fallidos en 15 minutos (mitiga fuerza bruta distribuida)
 */
function check_login_rate_limit(PDO $db, string $ip, string $email = ''): bool {
    ensure_security_tables($db);
    try {
        $stmt = $db->prepare("
            SELECT COUNT(*) 
            FROM login_attempts 
            WHERE ip = :ip AND fecha >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
        ");
        $stmt->execute([':ip' => $ip]);
        if ((int) $stmt->fetchColumn() >= 5) {
            return true;
        }

        $emailClean = strtolower(trim($email));
        if ($emailClean !== '') {
            $stmtEmail = $db->prepare("
                SELECT COUNT(*)
                FROM login_attempts
                WHERE LOWER(email) = :email AND fecha >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
            ");
            $stmtEmail->execute([':email' => $emailClean]);
            if ((int) $stmtEmail->fetchColumn() >= 8) {
                return true;
            }
        }
        return false;
    } catch (Throwable $e) {
        error_log("Error comprobando login_rate_limit: " . $e->getMessage());
        return false;
    }
}

/**
 * Registra un intento fallido de login en la base de datos
 */
function record_login_failure(PDO $db, string $ip, string $email): void {
    ensure_security_tables($db);
    try {
        $stmt = $db->prepare("
            INSERT INTO login_attempts (ip, email, fecha) 
            VALUES (:ip, :email, NOW())
        ");
        $stmt->execute([
            ':ip' => substr($ip, 0, 45),
            ':email' => substr(strtolower(trim($email)), 0, 150)
        ]);
    } catch (Throwable $e) {
        error_log("Error registrando login_failure: " . $e->getMessage());
    }
}

/**
 * Limpia el historial de intentos fallidos de una IP (y opcionalmente cuenta) tras login exitoso
 */
function clear_login_failures(PDO $db, string $ip, string $email = ''): void {
    try {
        $emailClean = strtolower(trim($email));
        if ($emailClean !== '') {
            $stmt = $db->prepare("DELETE FROM login_attempts WHERE ip = :ip OR LOWER(email) = :email");
            $stmt->execute([':ip' => $ip, ':email' => $emailClean]);
        } else {
            $stmt = $db->prepare("DELETE FROM login_attempts WHERE ip = :ip");
            $stmt->execute([':ip' => $ip]);
        }
    } catch (Throwable $e) {
        error_log("Error limpiando login_failures: " . $e->getMessage());
    }
}

/**
 * Valida estrictamente una subida de archivo CSV (o XLSX opcionalmente):
 * - Error de carga PHP y archivo subido legítimo
 * - Tamaño máximo de 5 MB (5 * 1024 * 1024) y archivo no vacío
 * - Extensión permitida y MIME-Type real mediante finfo_file()
 *
 * @return string|null Mensaje de error legible si falla, o null si es válido.
 */
function validate_csv_upload(?array $file, bool $allowXlsx = false, int $maxBytes = 5242880): ?string {
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return 'Debe seleccionar un archivo válido.';
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0) {
        return 'El archivo subido está vacío.';
    }
    if ($size > $maxBytes) {
        $maxMb = (int) round($maxBytes / (1024 * 1024));
        return "El archivo supera el límite máximo permitido ({$maxMb} MB).";
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        return 'Carga de archivo no válida.';
    }

    $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowedExts = $allowXlsx ? ['csv', 'xlsx'] : ['csv'];
    if (!in_array($ext, $allowedExts, true)) {
        return $allowXlsx
            ? 'Formato inválido. Solo se permiten archivos .csv o .xlsx.'
            : 'Formato inválido. Solo se permiten archivos .csv.';
    }

    $csvMimes = [
        'text/csv',
        'application/vnd.ms-excel',
        'text/plain',
        'application/csv',
        'text/x-csv',
        'text/comma-separated-values',
    ];
    $xlsxMimes = [
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/zip',
        'application/octet-stream',
    ];

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? (string) finfo_file($finfo, $tmpPath) : '';
        if ($finfo) {
            finfo_close($finfo);
        }
        $allowedMimes = ($ext === 'xlsx') ? $xlsxMimes : $csvMimes;
        if ($mime !== '' && !in_array($mime, $allowedMimes, true)) {
            error_log("CSV upload bloqueado por MIME inválido: ext={$ext}, mime={$mime}");
            return 'Formato de archivo inválido (contenido no coincide con CSV).';
        }
    }

    if ($ext === 'csv') {
        $sample = @file_get_contents($tmpPath, false, null, 0, 2048);
        if ($sample !== false && strpos($sample, "\0") !== false) {
            return 'El archivo contiene datos binarios no permitidos.';
        }
    }

    return null;
}

/**
 * Valida y sanitiza URLs externas para prevenir Stored XSS vía esquemas javascript:/data:/vbscript:.
 * Solo permite URLs con esquema http:// o https://.
 */
function safe_url(?string $url): string {
    $url = trim((string) $url);
    if ($url === '') {
        return '';
    }
    // Eliminar caracteres de control que navegadores pueden ignorar antes de "javascript:"
    $clean = preg_replace('/[\x00-\x1F\x7F]+/', '', $url);
    if ($clean === null || $clean === '') {
        return '';
    }
    $scheme = strtolower((string) parse_url($clean, PHP_URL_SCHEME));
    if ($scheme === '') {
        // Si el usuario guardó un dominio/IP sin esquema y sin ":", anteponer https://
        if (strpos($clean, ':') === false && preg_match('/^[a-zA-Z0-9.-]+(\/.*)?$/', $clean)) {
            $clean = 'https://' . $clean;
            $scheme = 'https';
        } else {
            return '';
        }
    }
    if (!in_array($scheme, ['http', 'https'], true)) {
        return '';
    }
    return $clean;
}
