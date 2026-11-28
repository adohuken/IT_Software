<?php
/**
 * Migración 002: Re-encriptación de contraseñas con Sodium
 * Transforma datos cifrados previamente con AES-256-CBC al formato moderno y autenticado Sodium (crypto_secretbox).
 * Solo ejecutable por línea de comandos (CLI).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die("Acceso denegado: este script solo puede ejecutarse por CLI.\n");
}

require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/security.php';

echo "=== INICIANDO MIGRACIÓN A SODIUM ===\n";

try {
    $db = Database::getConexion();
} catch (Throwable $e) {
    die("Error de conexión a BD: " . $e->getMessage() . "\n");
}

$targets = [
    ['tabla' => 'cuentas_m365', 'campo' => 'password_cifrado', 'pk' => 'id'],
    ['tabla' => 'tenants', 'campo' => 'password_cifrado', 'pk' => 'id'],
    ['tabla' => 'credenciales_equipos', 'campo' => 'password_cifrado', 'pk' => 'id'],
    ['tabla' => 'credenciales_equipos', 'campo' => 'clave_bitlocker', 'pk' => 'id'],
    ['tabla' => 'credenciales_web', 'campo' => 'password_cifrado', 'pk' => 'id'],
    ['tabla' => 'credenciales_personales', 'campo' => 'password_cifrado', 'pk' => 'id'],
    ['tabla' => 'redes_wifi', 'campo' => 'password_cifrado', 'pk' => 'id'],
    ['tabla' => 'infraestructura_red', 'campo' => 'password_cifrado', 'pk' => 'id'],
    ['tabla' => 'impresoras', 'campo' => 'password_cifrado', 'pk' => 'id']
];

$totalMigrados = 0;
$totalOmitidos = 0;
$totalErrores = 0;

foreach ($targets as $target) {
    $tabla = $target['tabla'];
    $campo = $target['campo'];
    $pk = $target['pk'];

    // Verificar si la tabla existe
    try {
        $check = $db->query("SHOW TABLES LIKE '{$tabla}'");
        if ($check->rowCount() === 0) {
            echo "[-] Tabla {$tabla} no existe en la base de datos. Omitiendo.\n";
            continue;
        }
    } catch (Throwable $e) {
        echo "[-] Error comprobando tabla {$tabla}: " . $e->getMessage() . "\n";
        continue;
    }

    echo "[*] Procesando {$tabla}.{$campo}...\n";

    try {
        $stmt = $db->query("SELECT `{$pk}`, `{$campo}` FROM `{$tabla}` WHERE `{$campo}` IS NOT NULL AND `{$campo}` != ''");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $updateStmt = $db->prepare("UPDATE `{$tabla}` SET `{$campo}` = :nuevo_cifrado WHERE `{$pk}` = :id");

        $migradosEnTabla = 0;
        $omitidosEnTabla = 0;

        foreach ($rows as $row) {
            $id = $row[$pk];
            $valorActual = $row[$campo];

            // Si ya tiene prefijo 'sod:', ya fue migrado
            if (str_starts_with($valorActual, 'sod:')) {
                $omitidosEnTabla++;
                $totalOmitidos++;
                continue;
            }

            // Descifrar con Security (fallback AES)
            $textoPlano = Security::decrypt($valorActual);
            if ($textoPlano === '') {
                echo "    [!] Advertencia: Registro ID {$id} en {$tabla} no pudo descifrarse o estaba vacío.\n";
                $totalErrores++;
                continue;
            }

            // Re-encriptar con Sodium
            $nuevoCifrado = Security::encrypt($textoPlano);
            if (empty($nuevoCifrado) || !str_starts_with($nuevoCifrado, 'sod:')) {
                echo "    [!] Error al re-encriptar registro ID {$id} en {$tabla}.\n";
                $totalErrores++;
                continue;
            }

            // Guardar en la base de datos
            $updateStmt->execute([
                ':nuevo_cifrado' => $nuevoCifrado,
                ':id' => $id
            ]);

            $migradosEnTabla++;
            $totalMigrados++;
        }

        echo "    -> Migrados: {$migradosEnTabla} | Ya estaban en Sodium: {$omitidosEnTabla}\n";

    } catch (Throwable $e) {
        echo "    [!] Excepción procesando {$tabla}.{$campo}: " . $e->getMessage() . "\n";
        $totalErrores++;
    }
}

echo "\n=== RESUMEN DE MIGRACIÓN ===\n";
echo "Total registros migrados a Sodium: {$totalMigrados}\n";
echo "Total registros ya en formato Sodium: {$totalOmitidos}\n";
echo "Total errores / advertencias: {$totalErrores}\n";
echo "=== MIGRACIÓN FINALIZADA ===\n";
