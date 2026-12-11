<?php
/**
 * Restauración de Base de Datos desde respaldo .sql (Solo Administrador, POST + CSRF)
 * Valida tamaño máximo (5 MB), extensión y MIME real antes de modificar tablas.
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

set_time_limit(300);
ini_set('memory_limit', '256M');

if (!isset($_FILES['sql_file']) || ($_FILES['sql_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $errorMsg = 'No se ha subido ningún archivo o ocurrió un error en la carga.';
    if (isset($_FILES['sql_file']['error'])) {
        switch ($_FILES['sql_file']['error']) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                $errorMsg = 'El archivo supera el tamaño máximo permitido por el servidor.';
                break;
            case UPLOAD_ERR_NO_FILE:
                $errorMsg = 'Debes seleccionar un archivo .sql.';
                break;
        }
    }
    $_SESSION['flash_error'] = $errorMsg;
    header('Location: index.php');
    exit;
}

$file     = $_FILES['sql_file'];
$fileName = (string) ($file['name'] ?? '');
$fileTmp  = (string) ($file['tmp_name'] ?? '');
$fileSize = (int) ($file['size'] ?? 0);

// 1. Validar tamaño máximo (5 MB)
$maxBytes = 5 * 1024 * 1024;
if ($fileSize <= 0 || $fileSize > $maxBytes) {
    $_SESSION['flash_error'] = 'El archivo .sql debe estar entre 1 byte y 5 MB como máximo.';
    header('Location: index.php');
    exit;
}

// 2. Validar extensión estricta .sql
$extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
if ($extension !== 'sql') {
    $_SESSION['flash_error'] = 'Formato inválido. El archivo debe tener extensión .sql.';
    header('Location: index.php');
    exit;
}

// 3. Validar MIME real con finfo y verificar que sea texto SQL válido (sin bytes nulos)
if (function_exists('finfo_open')) {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = $finfo ? (string) finfo_file($finfo, $fileTmp) : '';
    if ($finfo) {
        finfo_close($finfo);
    }
    $mimesPermitidos = ['text/plain', 'text/x-sql', 'application/sql', 'text/x-c', 'text/x-algol68'];
    if ($mime !== '' && !in_array($mime, $mimesPermitidos, true)) {
        $_SESSION['flash_error'] = 'El tipo real del archivo no corresponde a un respaldo SQL de texto válido.';
        header('Location: index.php');
        exit;
    }
}

try {
    $sqlContent = file_get_contents($fileTmp);
    if ($sqlContent === false || trim($sqlContent) === '') {
        throw new RuntimeException('El archivo de respaldo está vacío.');
    }

    // Rechazar archivos binarios disfrazados de .sql
    if (strpos($sqlContent, "\0") !== false) {
        $_SESSION['flash_error'] = 'Archivo inválido: contiene datos binarios no permitidos.';
        header('Location: index.php');
        exit;
    }

    // Limpiar BOM UTF-8 si existe
    $sqlContent = (string) preg_replace('/^\xEF\xBB\xBF/', '', $sqlContent);

    // Verificar que realmente contenga sentencias SQL reconocibles antes de borrar tablas
    if (!preg_match('/\b(CREATE\s+TABLE|INSERT\s+INTO|DROP\s+TABLE|SET\s+FOREIGN_KEY_CHECKS)\b/i', $sqlContent)) {
        $_SESSION['flash_error'] = 'El archivo subido no parece ser un respaldo SQL válido de Gestión IT.';
        header('Location: index.php');
        exit;
    }

    $pdo = Database::getConexion();
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, 1);

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0;');

    $tables = [];
    $stmt = $pdo->query('SHOW TABLES');
    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
        $tables[] = $row[0];
    }
    foreach ($tables as $tbl) {
        $safeTbl = str_replace('`', '', (string) $tbl);
        $pdo->exec("DROP TABLE IF EXISTS `{$safeTbl}`;");
    }

    $pdo->exec($sqlContent);
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');

    // Garantizar que las tablas de seguridad existan incluso tras restaurar un respaldo antiguo
    ensure_security_tables($pdo);

    $_SESSION['flash_success'] = 'Base de datos restaurada correctamente desde ' . basename($fileName) . '.';
} catch (Throwable $e) {
    try {
        if (isset($pdo) && $pdo instanceof PDO) {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
        }
    } catch (Throwable $ignored) {}

    error_log('Error en modules/configuracion/restore.php: ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Ocurrió un error interno al restaurar la base de datos. Verifica el respaldo SQL.';
}

header('Location: index.php');
exit;
