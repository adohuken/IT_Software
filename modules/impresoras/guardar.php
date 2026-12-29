<?php
/**
 * Controlador de Gestión de Impresoras por Sucursal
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
    // 1. GUARDAR / EDITAR IMPRESORA
    if ($action === 'save_impresora') {
        $impresora_id   = !empty($_POST['impresora_id']) ? (int) $_POST['impresora_id'] : null;
        $sucursal_id    = !empty($_POST['sucursal_id']) ? (int) $_POST['sucursal_id'] : null;
        $nombre         = trim((string) ($_POST['nombre'] ?? ''));
        $marca          = trim((string) ($_POST['marca'] ?? ''));
        $modelo         = trim((string) ($_POST['modelo'] ?? ''));
        $numero_serie   = trim((string) ($_POST['numero_serie'] ?? ''));
        $tipo           = (string) ($_POST['tipo'] ?? 'Multifuncional Láser');
        $tipo_conexion  = (string) ($_POST['tipo_conexion'] ?? 'Red Cableada (LAN)');
        $ip_direccion   = trim((string) ($_POST['ip_direccion'] ?? ''));
        $usuario_admin  = trim((string) ($_POST['usuario_admin'] ?? ''));
        $password_admin = trim((string) ($_POST['password_admin'] ?? ''));
        $ubicacion_area = trim((string) ($_POST['ubicacion_area'] ?? ''));
        $estado         = (string) ($_POST['estado'] ?? 'Operativa');
        $toner_insumos  = trim((string) ($_POST['toner_insumos'] ?? ''));
        $notas          = trim((string) ($_POST['notas'] ?? ''));

        if (empty($sucursal_id) || $nombre === '') {
            $_SESSION['flash_error'] = 'La Sede/Sucursal y el Nombre de la Impresora son obligatorios.';
            header('Location: index.php');
            exit;
        }

        if ($impresora_id) {
            if ($password_admin !== '') {
                $password_cifrado = Security::encrypt($password_admin);
                $stmt = $db->prepare("
                    UPDATE impresoras SET
                        sucursal_id = ?, nombre = ?, marca = ?, modelo = ?, numero_serie = ?,
                        tipo = ?, tipo_conexion = ?, ip_direccion = ?, usuario_admin = ?,
                        password_cifrado = ?, ubicacion_area = ?, estado = ?, toner_insumos = ?, notas = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $sucursal_id, $nombre, $marca, $modelo, $numero_serie,
                    $tipo, $tipo_conexion, $ip_direccion ?: null, $usuario_admin ?: null,
                    $password_cifrado, $ubicacion_area ?: null, $estado, $toner_insumos ?: null, $notas ?: null,
                    $impresora_id
                ]);
            } else {
                $stmt = $db->prepare("
                    UPDATE impresoras SET
                        sucursal_id = ?, nombre = ?, marca = ?, modelo = ?, numero_serie = ?,
                        tipo = ?, tipo_conexion = ?, ip_direccion = ?, usuario_admin = ?,
                        ubicacion_area = ?, estado = ?, toner_insumos = ?, notas = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $sucursal_id, $nombre, $marca, $modelo, $numero_serie,
                    $tipo, $tipo_conexion, $ip_direccion ?: null, $usuario_admin ?: null,
                    $ubicacion_area ?: null, $estado, $toner_insumos ?: null, $notas ?: null,
                    $impresora_id
                ]);
            }
            $_SESSION['flash_success'] = "Impresora \"{$nombre}\" actualizada correctamente.";
        } else {
            $password_cifrado = $password_admin !== '' ? Security::encrypt($password_admin) : null;
            $stmt = $db->prepare("
                INSERT INTO impresoras (
                    sucursal_id, nombre, marca, modelo, numero_serie,
                    tipo, tipo_conexion, ip_direccion, usuario_admin,
                    password_cifrado, ubicacion_area, estado, toner_insumos, notas
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $sucursal_id, $nombre, $marca ?: null, $modelo ?: null, $numero_serie ?: null,
                $tipo, $tipo_conexion, $ip_direccion ?: null, $usuario_admin ?: null,
                $password_cifrado, $ubicacion_area ?: null, $estado, $toner_insumos ?: null, $notas ?: null
            ]);
            $_SESSION['flash_success'] = "Impresora \"{$nombre}\" registrada exitosamente.";
        }
        header('Location: index.php');
        exit;
    }

    // 2. ELIMINAR IMPRESORA (POST + CSRF)
    if ($action === 'delete_impresora') {
        require_admin();
        $impresora_id = (int) ($_POST['id'] ?? 0);
        if ($impresora_id <= 0) {
            $_SESSION['flash_error'] = 'ID de impresora no válido.';
            header('Location: index.php');
            exit;
        }
        $stmt = $db->prepare("DELETE FROM impresoras WHERE id = ?");
        $stmt->execute([$impresora_id]);
        $_SESSION['flash_success'] = 'Impresora eliminada correctamente del registro.';
        header('Location: index.php');
        exit;
    }

    $_SESSION['flash_error'] = 'Acción no reconocida.';
} catch (Throwable $e) {
    error_log('Error en modules/impresoras/guardar.php: ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Ocurrió un error interno al procesar la impresora.';
}

header('Location: index.php');
exit;
