<?php
/**
 * Cambio de estado operativo de usuarios IT (Solo Administrador, POST + CSRF)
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
    $target_user_id = (int) ($_POST['user_id'] ?? 0);
    $nuevo_estado   = trim((string) ($_POST['nuevo_estado'] ?? ''));

    if ($target_user_id > 0 && in_array($nuevo_estado, ['Activo', 'Inactivo'], true)) {
        if ($target_user_id === (int) ($_SESSION['user_id'] ?? 0)) {
            $_SESSION['flash_error'] = 'No puedes desactivar tu propia sesión activa por motivos de seguridad.';
            header('Location: index.php');
            exit;
        }

        $db = Database::getConexion();
        $stmt_check = $db->prepare("SELECT nombre, email FROM equipo_it WHERE id = ?");
        $stmt_check->execute([$target_user_id]);
        $target_user = $stmt_check->fetch(PDO::FETCH_ASSOC);

        if ($target_user) {
            $isMainAdmin = ($target_user_id === 1 || strtolower(trim((string) $target_user['nombre'])) === 'administrador it' || $target_user['email'] === 'admin@mastertec.com.ni' || $target_user['email'] === 'test@empresa.com.ni');
            if ($isMainAdmin) {
                $_SESSION['flash_error'] = 'El usuario Administrador IT principal está protegido y no se puede desactivar.';
                header('Location: index.php');
                exit;
            }
        }

        $stmt = $db->prepare("UPDATE equipo_it SET estado = ? WHERE id = ?");
        $stmt->execute([$nuevo_estado, $target_user_id]);

        $_SESSION['flash_success'] = "El estado del usuario ha sido actualizado a {$nuevo_estado}.";
    }
} catch (Throwable $e) {
    error_log('Error en modules/usuarios/estado.php: ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Ocurrió un error interno al actualizar el estado del usuario.';
}

header('Location: index.php');
exit;
