<?php
/**
 * Reinicio controlado de tablas operativas del sistema (Solo Administrador, POST + CSRF)
 * Preserva intacta la tabla `equipo_it` para no perder los usuarios administradores.
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/conexion.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Location: index.php');
    exit;
}

require_login();
require_admin();
csrf_require();

try {
    $pdo = Database::getConexion();

    $tables = [];
    $stmt = $pdo->query('SHOW TABLES');
    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
        $tables[] = $row[0];
    }

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    // Tablas críticas preservadas para mantener acceso administrativo y trazabilidad
    $tablas_protegidas = ['equipo_it', 'auditoria_accesos', 'login_attempts'];
    $resetCount = 0;

    foreach ($tables as $table) {
        if (!in_array($table, $tablas_protegidas, true)) {
            $safeTable = str_replace('`', '', (string) $table);
            $pdo->exec("TRUNCATE TABLE `{$safeTable}`");
            $resetCount++;
        }
    }

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    $_SESSION['flash_success'] = "El sistema fue reiniciado correctamente ({$resetCount} tablas limpiadas). Los usuarios administradores de equipo_it se mantuvieron intactos.";
} catch (Throwable $e) {
    try {
        if (isset($pdo) && $pdo instanceof PDO) {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    } catch (Throwable $ignored) {}

    error_log('Error en modules/configuracion/reset.php: ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Ocurrió un error interno al reiniciar la base de datos. Contacte a IT.';
}

header('Location: index.php');
exit;
