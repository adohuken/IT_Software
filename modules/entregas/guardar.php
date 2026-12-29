<?php
/**
 * Procesador de datos para el módulo de Recepción y Entregas de Equipos
 * Zero Trust: POST estricto, auth.php, CSRF obligatorio y Throwable.
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/conexion.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Location: index.php');
    exit;
}

require_login();
csrf_require();

$db = Database::getConexion();
$accion = trim((string) ($_POST['accion'] ?? ($_GET['accion'] ?? '')));

try {
    if ($accion === 'crear') {
        $equipo_tipo    = trim((string) ($_POST['equipo_tipo'] ?? 'Laptop'));
        $equipo_marca   = trim((string) ($_POST['equipo_marca'] ?? ''));
        $equipo_modelo  = trim((string) ($_POST['equipo_modelo'] ?? ''));
        $service_tag_sn = trim((string) ($_POST['service_tag_sn'] ?? ''));
        $entregado_por  = trim((string) ($_POST['entregado_por'] ?? ''));
        $receptor_final = trim((string) ($_POST['receptor_final'] ?? ''));
        $accesorios     = trim((string) ($_POST['accesorios'] ?? 'Cargador.+'));
        $observaciones  = trim((string) ($_POST['observaciones'] ?? ''));
        $recibido_por   = (string) ($_SESSION['user_nombre'] ?? 'Técnico IT');

        $stmt = $db->prepare("
            INSERT INTO recepciones_equipos
            (equipo_tipo, equipo_marca, equipo_modelo, service_tag_sn, entregado_por, recibido_por, receptor_final, accesorios, observaciones, estado, fecha_ingreso)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'En Proceso', NOW())
        ");
        $stmt->execute([$equipo_tipo, $equipo_marca, $equipo_modelo, $service_tag_sn, $entregado_por, $recibido_por, $receptor_final, $accesorios, $observaciones]);

        $_SESSION['flash_success'] = 'Registro de ingreso de equipo creado con éxito.';
        header('Location: index.php');
        exit;
    }

    if ($accion === 'entregar') {
        $id             = (int) ($_POST['id'] ?? 0);
        $receptor_final = trim((string) ($_POST['receptor_final'] ?? ''));
        $observaciones  = trim((string) ($_POST['observaciones'] ?? ''));

        if ($id <= 0) {
            $_SESSION['flash_error'] = 'ID de registro no válido.';
            header('Location: index.php');
            exit;
        }

        $stmt = $db->prepare("
            UPDATE recepciones_equipos
            SET receptor_final = ?, observaciones = ?, estado = 'Entregado', fecha_entrega = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$receptor_final, $observaciones, $id]);

        $_SESSION['flash_success'] = 'Entrega registrada con éxito. Generando Constancia de Entrega...';
        header('Location: imprimir_acta.php?id=' . $id);
        exit;
    }

    if ($accion === 'editar') {
        $id             = (int) ($_POST['id'] ?? 0);
        $equipo_tipo    = trim((string) ($_POST['equipo_tipo'] ?? 'Laptop'));
        $equipo_marca   = trim((string) ($_POST['equipo_marca'] ?? ''));
        $equipo_modelo  = trim((string) ($_POST['equipo_modelo'] ?? ''));
        $service_tag_sn = trim((string) ($_POST['service_tag_sn'] ?? ''));
        $entregado_por  = trim((string) ($_POST['entregado_por'] ?? ''));
        $receptor_final = trim((string) ($_POST['receptor_final'] ?? ''));
        $accesorios     = trim((string) ($_POST['accesorios'] ?? ''));
        $estado         = trim((string) ($_POST['estado'] ?? 'En Proceso'));
        $observaciones  = trim((string) ($_POST['observaciones'] ?? ''));

        if ($id <= 0) {
            $_SESSION['flash_error'] = 'ID de registro no válido.';
            header('Location: index.php');
            exit;
        }

        $stmt = $db->prepare("
            UPDATE recepciones_equipos
            SET equipo_tipo = ?, equipo_marca = ?, equipo_modelo = ?, service_tag_sn = ?, entregado_por = ?, receptor_final = ?, accesorios = ?, estado = ?, observaciones = ?
            WHERE id = ?
        ");
        $stmt->execute([$equipo_tipo, $equipo_marca, $equipo_modelo, $service_tag_sn, $entregado_por, $receptor_final, $accesorios, $estado, $observaciones, $id]);

        $_SESSION['flash_success'] = 'Registro actualizado correctamente.';
        header('Location: index.php');
        exit;
    }

    if ($accion === 'eliminar') {
        require_admin();
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $_SESSION['flash_error'] = 'ID de registro no válido.';
            header('Location: index.php');
            exit;
        }

        $stmt = $db->prepare("DELETE FROM recepciones_equipos WHERE id = ?");
        $stmt->execute([$id]);

        $_SESSION['flash_success'] = 'Registro eliminado correctamente.';
        header('Location: index.php');
        exit;
    }

    $_SESSION['flash_error'] = 'Acción no reconocida.';
} catch (Throwable $e) {
    error_log('Error en modules/entregas/guardar.php: ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Ocurrió un error interno al procesar la solicitud.';
}

header('Location: index.php');
exit;
