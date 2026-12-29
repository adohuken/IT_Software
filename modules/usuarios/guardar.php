<?php
/**
 * Controlador de Usuarios de IT y Bóveda Compartida
 * Zero Trust: POST estricto, auth.php, CSRF obligatorio y Throwable.
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/security.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Location: index.php');
    exit;
}

require_login();
csrf_require();

$db = Database::getConexion();
$action = trim((string) ($_POST['action'] ?? ($_GET['action'] ?? '')));

try {
    // 1. Eliminar Credencial Web (POST + CSRF)
    if ($action === 'delete_web') {
        $web_id = (int) ($_POST['id'] ?? 0);
        if ($web_id <= 0) {
            $_SESSION['flash_error'] = 'ID de credencial no válido.';
            header('Location: index.php?tab=boveda');
            exit;
        }
        $stmt = $db->prepare("DELETE FROM credenciales_web WHERE id = ?");
        $stmt->execute([$web_id]);
        $_SESSION['flash_success'] = 'Credencial de portal web eliminada correctamente.';
        header('Location: index.php?tab=boveda');
        exit;
    }

    // 2. Guardar o Editar Credencial Web en Bóveda IT
    if ($action === 'save_web') {
        $web_id         = !empty($_POST['web_id']) ? (int) $_POST['web_id'] : null;
        $plataforma     = trim((string) ($_POST['plataforma'] ?? ''));
        $url_acceso     = trim((string) ($_POST['url_acceso'] ?? ''));
        $usuario        = trim((string) ($_POST['usuario'] ?? ''));
        $usuario_it_id  = !empty($_POST['usuario_it_id']) ? (int) $_POST['usuario_it_id'] : null;
        $password_plano = (string) ($_POST['password'] ?? '');
        $notas          = trim((string) ($_POST['notas'] ?? ''));

        if ($plataforma === '' || $usuario === '') {
            $_SESSION['flash_error'] = 'Debe especificar al menos la plataforma/portal y el usuario.';
            header('Location: index.php?tab=boveda');
            exit;
        }

        if ($web_id) {
            if ($password_plano !== '') {
                $password_cifrado = Security::encrypt($password_plano);
                $stmt = $db->prepare("UPDATE credenciales_web SET plataforma = ?, url_acceso = ?, usuario = ?, usuario_it_id = ?, password_cifrado = ?, notas = ? WHERE id = ?");
                $stmt->execute([$plataforma, $url_acceso, $usuario, $usuario_it_id, $password_cifrado, $notas, $web_id]);
            } else {
                $stmt = $db->prepare("UPDATE credenciales_web SET plataforma = ?, url_acceso = ?, usuario = ?, usuario_it_id = ?, notas = ? WHERE id = ?");
                $stmt->execute([$plataforma, $url_acceso, $usuario, $usuario_it_id, $notas, $web_id]);
            }
            $_SESSION['flash_success'] = "Credencial de portal web \"{$plataforma}\" actualizada correctamente.";
        } else {
            if ($password_plano === '') {
                $_SESSION['flash_error'] = 'La contraseña es requerida para nuevas credenciales web.';
                header('Location: index.php?tab=boveda');
                exit;
            }
            $password_cifrado = Security::encrypt($password_plano);
            $stmt = $db->prepare("INSERT INTO credenciales_web (plataforma, url_acceso, usuario, usuario_it_id, password_cifrado, notas) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$plataforma, $url_acceso, $usuario, $usuario_it_id, $password_cifrado, $notas]);
            $_SESSION['flash_success'] = "Credencial de portal web \"{$plataforma}\" guardada en la bóveda de IT.";
        }

        header('Location: index.php?tab=boveda' . ($usuario_it_id ? '&user_it=' . $usuario_it_id : ''));
        exit;
    }

    // 2.5 Eliminar Integrante del Equipo IT (requiere rol Administrador)
    if ($action === 'delete_user') {
        require_admin();
        $user_id = (int) ($_POST['id'] ?? 0);
        if ($user_id <= 1 || $user_id === (int) ($_SESSION['user_id'] ?? 0)) {
            $_SESSION['flash_error'] = 'No es posible eliminar al administrador principal ni a tu propia cuenta activa.';
            header('Location: index.php?tab=equipo');
            exit;
        }
        $stmt = $db->prepare("DELETE FROM equipo_it WHERE id = ?");
        $stmt->execute([$user_id]);
        $_SESSION['flash_success'] = 'Integrante eliminado del equipo de IT.';
        header('Location: index.php?tab=equipo');
        exit;
    }

    // 3. Procesar Usuarios de IT (equipo_it — requiere rol Administrador)
    require_admin();

    $user_id  = !empty($_POST['user_id']) ? (int) $_POST['user_id'] : null;
    $nombre   = trim((string) ($_POST['nombre'] ?? ''));
    $email    = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $rol      = (string) ($_POST['rol'] ?? 'Soporte');
    $estado   = (string) ($_POST['estado'] ?? 'Activo');

    if ($nombre === '' || $email === '') {
        $_SESSION['flash_error'] = 'Por favor, completa los campos obligatorios (nombre y correo).';
        header('Location: index.php');
        exit;
    }

    if ($user_id) {
        $stmt_old = $db->prepare("SELECT nombre, email FROM equipo_it WHERE id = ?");
        $stmt_old->execute([$user_id]);
        $old_user = $stmt_old->fetch(PDO::FETCH_ASSOC);
        if ($old_user) {
            $isMainAdmin = ($user_id === 1 || strtolower(trim((string) $old_user['nombre'])) === 'administrador it' || $old_user['email'] === 'admin@mastertec.com.ni' || $old_user['email'] === 'test@empresa.com.ni');
            if ($isMainAdmin) {
                $_SESSION['flash_error'] = 'El usuario Administrador IT principal está protegido y no se puede editar.';
                header('Location: index.php');
                exit;
            }
        }

        $stmt_check = $db->prepare("SELECT id FROM equipo_it WHERE email = ? AND id != ? LIMIT 1");
        $stmt_check->execute([$email, $user_id]);
        if ($stmt_check->fetch()) {
            $_SESSION['flash_error'] = "El correo electrónico '{$email}' ya pertenece a otro usuario.";
            header('Location: index.php');
            exit;
        }

        if ($password !== '') {
            if (mb_strlen($password, 'UTF-8') < 12) {
                $_SESSION['flash_error'] = 'La contraseña de operadores IT debe tener al menos 12 caracteres.';
                header('Location: index.php');
                exit;
            }
            $password_hash = password_hash($password, PASSWORD_BCRYPT);
            $stmt = $db->prepare("UPDATE equipo_it SET nombre = ?, email = ?, password_hash = ?, rol = ?, estado = ? WHERE id = ?");
            $stmt->execute([$nombre, $email, $password_hash, $rol, $estado, $user_id]);
        } else {
            $stmt = $db->prepare("UPDATE equipo_it SET nombre = ?, email = ?, rol = ?, estado = ? WHERE id = ?");
            $stmt->execute([$nombre, $email, $rol, $estado, $user_id]);
        }

        if ($user_id === (int) ($_SESSION['user_id'] ?? 0)) {
            $_SESSION['user_nombre'] = $nombre;
            $_SESSION['user_email']  = $email;
            $_SESSION['user_rol']    = $rol;
        }

        $_SESSION['flash_success'] = "El usuario de IT \"{$nombre}\" ha sido actualizado.";
    } else {
        if ($password === '' || mb_strlen($password, 'UTF-8') < 12) {
            $_SESSION['flash_error'] = 'La contraseña es obligatoria y debe tener al menos 12 caracteres para nuevos usuarios de IT.';
            header('Location: index.php');
            exit;
        }

        $stmt_check = $db->prepare("SELECT id FROM equipo_it WHERE email = ? LIMIT 1");
        $stmt_check->execute([$email]);
        if ($stmt_check->fetch()) {
            $_SESSION['flash_error'] = 'El correo electrónico ya está registrado por otro usuario de IT.';
            header('Location: index.php');
            exit;
        }

        $password_hash = password_hash($password, PASSWORD_BCRYPT);
        $stmt = $db->prepare("INSERT INTO equipo_it (nombre, email, password_hash, rol, estado) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$nombre, $email, $password_hash, $rol, $estado]);

        $_SESSION['flash_success'] = "El nuevo usuario de IT \"{$nombre}\" ha sido incorporado al equipo.";
    }
} catch (Throwable $e) {
    error_log('Error en modules/usuarios/guardar.php: ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Ocurrió un error interno al procesar la solicitud.';
}

header('Location: index.php');
exit;
