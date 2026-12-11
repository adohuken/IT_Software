<?php
/**
 * Generación y descarga de respaldo completo de Base de Datos (Solo Administrador)
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/conexion.php';

require_login();
require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_require();
}

try {
    $pdo = Database::getConexion();

    $tables = [];
    $stmt = $pdo->query('SHOW TABLES');
    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
        $tables[] = $row[0];
    }

    $sqlScript  = "-- Respaldo de Base de Datos Gestión IT\n";
    $sqlScript .= "-- Generado el: " . date('Y-m-d H:i:s') . "\n\n";
    $sqlScript .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

    foreach ($tables as $table) {
        $safeTable = str_replace('`', '', (string) $table);
        $stmtCreate = $pdo->query("SHOW CREATE TABLE `{$safeTable}`");
        $row = $stmtCreate->fetch(PDO::FETCH_NUM);

        $sqlScript .= "\n-- --------------------------------------------------------\n";
        $sqlScript .= "-- Estructura de la tabla `{$safeTable}`\n";
        $sqlScript .= "-- --------------------------------------------------------\n";
        $sqlScript .= "DROP TABLE IF EXISTS `{$safeTable}`;\n";
        $sqlScript .= ($row[1] ?? '') . ";\n\n";

        $stmtData = $pdo->query("SELECT * FROM `{$safeTable}`");
        $rows = $stmtData->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $sqlScript .= "-- Volcando datos para la tabla `{$safeTable}`\n";
            foreach ($rows as $data) {
                $keysString = implode('`, `', array_keys($data));
                $valuesEscaped = array_map(static function ($val) use ($pdo): string {
                    if ($val === null) {
                        return 'NULL';
                    }
                    return $pdo->quote((string) $val);
                }, array_values($data));

                $valuesString = implode(', ', $valuesEscaped);
                $sqlScript .= "INSERT INTO `{$safeTable}` (`{$keysString}`) VALUES ({$valuesString});\n";
            }
            $sqlScript .= "\n";
        }
    }

    $sqlScript .= "SET FOREIGN_KEY_CHECKS=1;\n";

    $filename = 'respaldo_gestion_it_' . date('Y_m_d_H_i') . '.sql';

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    echo $sqlScript;
    exit;
} catch (Throwable $e) {
    error_log('Error en modules/configuracion/backup.php: ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Ocurrió un error interno al generar el respaldo.';
    header('Location: index.php');
    exit;
}
