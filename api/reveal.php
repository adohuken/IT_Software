<?php
/**
 * Endpoint Seguro para Revelación de Contraseñas bajo Demanda
 * Sistema de Gestión IT - Arquitectura Zero Trust
 * 
 * - Solo acepta solicitudes POST autenticadas con sesión activa.
 * - Registra cada consulta en la tabla `auditoria_accesos`.
 * - Descifra en memoria en el momento de la petición y devuelve JSON.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// 1. Validar Método HTTP
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido. Solo se acepta POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. Validar Sesión de Usuario y Cookies Seguras
require_once __DIR__ . '/../config/auth.php';

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['error' => 'No autorizado. Sesión inactiva o expirada.'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/../config/conexion.php';
require_once __DIR__ . '/../config/security.php';

try {
    // 3. Procesar datos de entrada (JSON o POST tradicional)
    $inputRaw = file_get_contents('php://input');
    $data = [];
    if (!empty($inputRaw)) {
        $json = json_decode($inputRaw, true);
        if (is_array($json)) {
            $data = $json;
        }
    }
    if (empty($data)) {
        $data = $_POST;
    }

    $tipo = strtolower(trim((string)($data['tipo'] ?? '')));
    $id = filter_var($data['id'] ?? 0, FILTER_VALIDATE_INT);
    $csrfToken = (string)($data['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));

    // 4. Validación estricta de CSRF (obligatoria en toda petición)
    if (!csrf_verify($csrfToken)) {
        http_response_code(403);
        echo json_encode(['error' => 'Token CSRF inválido o ausente.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!$id || $id <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Identificador inválido.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 5. Mapeo estricto de tipos autorizados y sus tablas/columnas
    $whitelist = [
        'm365' => ['tabla' => 'cuentas_m365', 'campo' => 'password_cifrado', 'pk' => 'id'],
        'tenant' => ['tabla' => 'tenants', 'campo' => 'password_cifrado', 'pk' => 'id'],
        'equipo' => ['tabla' => 'credenciales_equipos', 'campo' => 'password_cifrado', 'pk' => 'id'],
        'equipo_bitlocker' => ['tabla' => 'credenciales_equipos', 'campo' => 'clave_bitlocker', 'pk' => 'id'],
        'bitlocker' => ['tabla' => 'credenciales_equipos', 'campo' => 'clave_bitlocker', 'pk' => 'id'],
        'web' => ['tabla' => 'credenciales_web', 'campo' => 'password_cifrado', 'pk' => 'id'],
        'personal' => ['tabla' => 'credenciales_personales', 'campo' => 'password_cifrado', 'pk' => 'id'],
        'infraestructura' => ['tabla' => 'infraestructura_red', 'campo' => 'password_cifrado', 'pk' => 'id'],
        'wifi' => ['tabla' => 'redes_wifi', 'campo' => 'password_cifrado', 'pk' => 'id'],
        'impresora' => ['tabla' => 'impresoras', 'campo' => 'password_cifrado', 'pk' => 'id'],
    ];

    if (!array_key_exists($tipo, $whitelist)) {
        http_response_code(400);
        echo json_encode(['error' => 'Tipo de recurso no válido.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $target = $whitelist[$tipo];
    $db = Database::getConexion();
    $userId = (int) $_SESSION['user_id'];
    $ipCliente = substr((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), 0, 45);

    // 5.1 Revalidar en BD que el operador IT siga Activo y sincronizar su rol real
    $stmtUser = $db->prepare("SELECT rol, estado FROM equipo_it WHERE id = :uid LIMIT 1");
    $stmtUser->execute([':uid' => $userId]);
    $liveUser = $stmtUser->fetch(PDO::FETCH_ASSOC);
    if (!$liveUser || ($liveUser['estado'] ?? '') !== 'Activo') {
        logout_user();
        http_response_code(401);
        echo json_encode(['error' => 'Sesión revocada o usuario inactivo.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $userRol = (string) ($liveUser['rol'] ?? '');
    $_SESSION['user_rol'] = $userRol;
    $esAdmin = ($userRol === 'Administrador');

    // 5.2 Control de Acceso Basado en Roles (RBAC): Tenants Cloud solo Administrador
    if ($tipo === 'tenant' && !$esAdmin) {
        error_log("RBAC api/reveal.php bloqueado: user_id={$userId} ({$userRol}) intentó revelar tenant #{$id} desde IP={$ipCliente}");
        http_response_code(403);
        echo json_encode(['error' => 'Acceso denegado: solo Administradores pueden revelar credenciales de Tenants Cloud.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 5.3 Rate-limit anti-exfiltración masiva (máx. 25 revelaciones en 5 minutos por usuario)
    ensure_security_tables($db);
    try {
        $stmtRate = $db->prepare("
            SELECT COUNT(*) FROM auditoria_accesos
            WHERE user_id = :uid AND fecha >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
        ");
        $stmtRate->execute([':uid' => $userId]);
        $recentReveals = (int) $stmtRate->fetchColumn();
        if ($recentReveals >= 25) {
            error_log("RATE-LIMIT api/reveal.php excedido: user_id={$userId} ({$recentReveals} revelaciones en 5 min) IP={$ipCliente}");
            http_response_code(429);
            echo json_encode(['error' => 'Demasiadas consultas de contraseñas en poco tiempo. Espera unos minutos antes de continuar.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    } catch (Throwable $rateErr) {
        error_log("Error verificando rate-limit en api/reveal.php: " . $rateErr->getMessage());
    }

    // 6. Consultar el registro cifrado (incluyendo propietario para bóveda web)
    $selectCols = ($tipo === 'web')
        ? "`{$target['campo']}`, `usuario_it_id`"
        : "`{$target['campo']}`";
    $stmt = $db->prepare("SELECT {$selectCols} FROM `{$target['tabla']}` WHERE `{$target['pk']}` = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        http_response_code(404);
        echo json_encode(['error' => 'Recurso no encontrado.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 6.1 En bóveda web, impedir que un no-administrador revele credenciales privadas de otro integrante IT
    if ($tipo === 'web' && !$esAdmin && !empty($row['usuario_it_id']) && (int) $row['usuario_it_id'] !== $userId) {
        error_log("RBAC api/reveal.php bloqueado: user_id={$userId} intentó revelar credencial web #{$id} de usuario_it_id={$row['usuario_it_id']}");
        http_response_code(403);
        echo json_encode(['error' => 'Acceso denegado: esta credencial pertenece a otro integrante de IT.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $cifrado = $row[$target['campo']] ?? '';
    if (empty($cifrado)) {
        // El registro existe pero no tiene contraseña asignada
        echo json_encode(['success' => true, 'password' => ''], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 7. Descifrar con Sodium / AES fallback
    $passwordPlano = Security::decrypt($cifrado);

    // 8. Registrar evento en auditoria_accesos
    try {
        $auditStmt = $db->prepare("
            INSERT INTO auditoria_accesos (user_id, tipo, target_id, ip, fecha) 
            VALUES (:user_id, :tipo, :target_id, :ip, NOW())
        ");
        $auditStmt->execute([
            ':user_id' => $userId,
            ':tipo' => $tipo,
            ':target_id' => $id,
            ':ip' => $ipCliente
        ]);
    } catch (Throwable $auditErr) {
        // Registrar error en log sin bloquear la revelación si la auditoría falla
        error_log("Error guardando auditoria_accesos: " . $auditErr->getMessage());
    }

    // 9. Devolver respuesta segura
    echo json_encode([
        'success' => true,
        'password' => $passwordPlano
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    error_log("api/reveal.php error crítico: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Ocurrió un error interno procesando la solicitud.'], JSON_UNESCAPED_UNICODE);
}
