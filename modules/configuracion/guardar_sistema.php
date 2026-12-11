<?php
/**
 * Actualización del nombre del sistema (Solo Administrador, POST + CSRF)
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
    $system_name = trim((string) ($_POST['system_name'] ?? 'Gestión IT'));
    $system_name = mb_substr(strip_tags($system_name), 0, 60, 'UTF-8');
    if ($system_name === '') {
        $system_name = 'Gestión IT';
    }

    $config_content = "<?php\n// Configuración del Nombre de Sistema\nreturn [\n    'system_name' => " . var_export($system_name, true) . ",\n];\n";
    $config_path = __DIR__ . '/../../config/system_config.php';

    if (file_put_contents($config_path, $config_content) !== false) {
        $_SESSION['flash_success'] = 'Nombre del sistema actualizado correctamente.';
    } else {
        $_SESSION['flash_error'] = 'No se pudo guardar la configuración del sistema. Verifica permisos de escritura.';
    }
} catch (Throwable $e) {
    error_log('Error en modules/configuracion/guardar_sistema.php: ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Ocurrió un error interno al actualizar la configuración.';
}

header('Location: index.php');
exit;
