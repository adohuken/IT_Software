<?php
/**
 * Script de Alertas y Vencimientos (Cron Job / Tarea Programada)
 * Evalúa tareas IT críticas y pagos M365 próximos.
 * Acceso restringido a CLI o mediante token secreto configurado en .env.
 */

// Cargar variables desde .env en la raíz del proyecto si existe
$env_file = __DIR__ . '/../../.env';
if (is_readable($env_file)) {
    $env_lines = file($env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($env_lines)) {
        foreach ($env_lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || strpos($trimmed, '=') === false) {
                continue;
            }
            [$k, $v] = explode('=', $trimmed, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if ($k !== '' && getenv($k) === false) {
                putenv("{$k}={$v}");
                $_ENV[$k] = $v;
            }
        }
    }
}

// Restricción de acceso: solo CLI o token secreto válido (CRON_SECRET_TOKEN)
if (PHP_SAPI !== 'cli') {
    $cron_secret = getenv('CRON_SECRET_TOKEN') ?: '';
    $provided_token = (string) ($_GET['token'] ?? '');
    if ($cron_secret === '' || $provided_token === '' || !hash_equals($cron_secret, $provided_token)) {
        http_response_code(403);
        die('Acceso denegado.');
    }
}

// Incluir conexión y zona horaria
require_once __DIR__ . '/../../config/conexion.php';

// Cargar PHPMailer si está instalado vía Composer
$phpmailer_available = false;
if (file_exists(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
    $phpmailer_available = class_exists('PHPMailer\\PHPMailer\\PHPMailer');
}

use PHPMailer\PHPMailer\PHPMailer;

// Configuración SMTP desde variables de entorno (.env) - sin credenciales quemadas
$smtp_host       = getenv('SMTP_HOST') ?: '';
$smtp_port       = (int) (getenv('SMTP_PORT') ?: 587);
$smtp_user       = getenv('SMTP_USER') ?: '';
$smtp_pass       = getenv('SMTP_PASS') ?: '';
$smtp_from_email = getenv('SMTP_FROM_EMAIL') ?: $smtp_user;
$smtp_from_name  = getenv('SMTP_FROM_NAME') ?: 'Alertas Gestión IT';
$smtp_to_email   = getenv('SMTP_TO_EMAIL') ?: '';

try {
    $db = Database::getConexion();
    $fecha_actual = date('Y-m-d H:i:s');

    // 0. Actualizar automáticamente tareas pendientes vencidas
    $db->exec("UPDATE tareas_it SET estado = 'Vencida' WHERE estado = 'Pendiente' AND fecha_limite < CURDATE()");

    // 1. Obtener Tareas IT Críticas (Vencidas o por vencer en 24 horas)
    $stmt_tareas = $db->query("
        SELECT t.*, e.nombre AS asignado_nombre, e.email AS asignado_email
        FROM tareas_it t
        LEFT JOIN equipo_it e ON t.asignado_a = e.id
        WHERE t.estado IN ('Pendiente', 'En Progreso', 'Vencida')
          AND (t.fecha_limite <= DATE_ADD(CURDATE(), INTERVAL 1 DAY) OR t.estado = 'Vencida')
        ORDER BY t.fecha_limite ASC
    ");
    $tareas_alertas = $stmt_tareas->fetchAll(PDO::FETCH_ASSOC);

    // 2. Obtener Cuentas M365 Próximas a Pagar (En los siguientes 7 días o ya vencidas)
    $stmt_m365 = $db->query("
        SELECT c.id, c.correo, c.licencia_tipo, c.ciclo_facturacion, c.fecha_proximo_pago,
               emp.nombre AS empleado_nombre
        FROM cuentas_m365 c
        LEFT JOIN empleados emp ON c.empleado_id = emp.id
        WHERE c.estado = 'Activa'
          AND c.fecha_proximo_pago <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
        ORDER BY c.fecha_proximo_pago ASC
    ");
    $m365_alertas = $stmt_m365->fetchAll(PDO::FETCH_ASSOC);

    $hay_alertas = (!empty($tareas_alertas) || !empty($m365_alertas));

    // 3. Generar cuerpo HTML del reporte (incluye FontAwesome y marca Gestión IT)
    $html_body = '<!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
        <style>
            body { font-family: Arial, sans-serif; background-color: #f8fafc; color: #0f172a; margin: 0; padding: 20px; }
            .container { max-width: 640px; background-color: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 28px; margin: 0 auto; box-shadow: 0 4px 16px rgba(15,23,42,0.06); }
            .header { text-align: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 18px; margin-bottom: 22px; }
            .logo { font-size: 22px; font-weight: bold; color: #2563eb; text-decoration: none; }
            .title { font-size: 17px; color: #0f172a; font-weight: bold; margin: 6px 0 4px 0; }
            .subtitle { font-size: 11px; color: #64748b; text-transform: uppercase; letter-spacing: 1px; }
            .section-title { font-size: 13px; font-weight: bold; text-transform: uppercase; color: #475569; border-left: 3px solid #2563eb; padding-left: 10px; margin: 22px 0 12px 0; letter-spacing: 0.5px; }
            .table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
            .table th { background-color: #f8fafc; color: #64748b; font-size: 11px; text-transform: uppercase; padding: 10px; text-align: left; border-bottom: 1px solid #e2e8f0; }
            .table td { padding: 11px 10px; font-size: 13px; color: #334155; border-bottom: 1px solid #f1f5f9; }
            .table tr:last-child td { border-bottom: none; }
            .badge { display: inline-block; padding: 3px 8px; border-radius: 9999px; font-size: 10px; font-weight: bold; }
            .badge-danger { background-color: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
            .badge-warning { background-color: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
            .footer { font-size: 11px; color: #64748b; text-align: center; margin-top: 26px; border-top: 1px solid #e2e8f0; padding-top: 14px; }
            .no-data { font-style: italic; color: #64748b; font-size: 12px; padding: 12px 0; }
        </style>
    </head>
    <body>
        <div class="container">
            <div class="header">
                <span class="logo"><i class="fa-solid fa-server"></i> Gestión IT</span>
                <div class="title">Reporte Diario de Alertas y Vencimientos</div>
                <div class="subtitle">Monitoreo de Infraestructura y Tareas IT</div>
            </div>';

    // Sección de Tareas
    $html_body .= '<div class="section-title"><i class="fa-solid fa-list-check"></i> Tareas IT Críticas / Mantenimientos</div>';
    if (empty($tareas_alertas)) {
        $html_body .= '<div class="no-data">No se registran tareas vencidas ni próximas a expirar en las siguientes 24 horas.</div>';
    } else {
        $html_body .= '<table class="table">
            <thead>
                <tr>
                    <th>Tarea</th>
                    <th>Asignado A</th>
                    <th>Vencimiento</th>
                    <th>Estado</th>
                </tr>
            </thead>
            <tbody>';
        foreach ($tareas_alertas as $ta) {
            $fecha_venc = date('d/m/Y', strtotime($ta['fecha_limite']));
            $badge_style = ($ta['estado'] === 'Vencida') ? 'badge-danger' : 'badge-warning';
            $html_body .= '<tr>
                <td><b>' . htmlspecialchars((string) $ta['titulo'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</b></td>
                <td>' . htmlspecialchars((string) ($ta['asignado_nombre'] ?? 'Sin asignar'), ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</td>
                <td>' . $fecha_venc . '</td>
                <td><span class="badge ' . $badge_style . '">' . htmlspecialchars((string) $ta['estado'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</span></td>
            </tr>';
        }
        $html_body .= '</tbody></table>';
    }

    // Sección de Microsoft 365
    $html_body .= '<div class="section-title"><i class="fa-solid fa-cloud"></i> Facturación Microsoft 365 (Próximos 7 días)</div>';
    if (empty($m365_alertas)) {
        $html_body .= '<div class="no-data">No hay renovaciones de licencias M365 pendientes en los próximos 7 días.</div>';
    } else {
        $html_body .= '<table class="table">
            <thead>
                <tr>
                    <th>Cuenta</th>
                    <th>Licencia</th>
                    <th>Renovación</th>
                    <th>Ciclo</th>
                </tr>
            </thead>
            <tbody>';
        $hoy_ts = strtotime(date('Y-m-d'));
        foreach ($m365_alertas as $m3) {
            $fecha_renov = date('d/m/Y', strtotime($m3['fecha_proximo_pago']));
            $dias_restantes = (int) round((strtotime($m3['fecha_proximo_pago']) - $hoy_ts) / 86400);
            if ($dias_restantes < 0) {
                $abs_dias = abs($dias_restantes);
                $etiqueta_dias = 'Vencido hace ' . $abs_dias . ($abs_dias === 1 ? ' día' : ' días');
                $badge_style = 'badge-danger';
            } elseif ($dias_restantes === 0) {
                $etiqueta_dias = 'Vence hoy';
                $badge_style = 'badge-danger';
            } else {
                $etiqueta_dias = 'En ' . $dias_restantes . ($dias_restantes === 1 ? ' día' : ' días');
                $badge_style = ($dias_restantes <= 3) ? 'badge-danger' : 'badge-warning';
            }
            $html_body .= '<tr>
                <td><b>' . htmlspecialchars((string) $m3['correo'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</b></td>
                <td>' . htmlspecialchars((string) $m3['licencia_tipo'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</td>
                <td>' . $fecha_renov . ' <span class="badge ' . $badge_style . '">' . $etiqueta_dias . '</span></td>
                <td>' . htmlspecialchars((string) $m3['ciclo_facturacion'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</td>
            </tr>';
        }
        $html_body .= '</tbody></table>';
    }

    $html_body .= '
            <div class="footer">
                Este reporte fue generado de forma automática por el sistema Gestión IT.<br>
                Hora de generación (Nicaragua): ' . date('d/m/Y H:i:s') . '
            </div>
        </div>
    </body>
    </html>';

    // 4. Guardar copia local del log en storage/logs/alertas_log.html (permisos seguros 0775)
    $log_dir = __DIR__ . '/../../storage/logs';
    if (!is_dir($log_dir)) {
        mkdir($log_dir, 0775, true);
    }
    file_put_contents($log_dir . '/alertas_log.html', $html_body);

    // 5. Intentar enviar correo SMTP solo si hay alertas y credenciales configuradas en .env
    $mail_sent = false;
    $mail_status_msg = '';

    if (!$hay_alertas) {
        $mail_status_msg = 'No se encontraron alertas críticas pendientes. No se requiere enviar notificaciones.';
    } elseif ($smtp_host === '' || $smtp_user === '' || $smtp_pass === '' || $smtp_to_email === '') {
        $mail_status_msg = 'Variables SMTP no configuradas en .env. Reporte guardado únicamente en storage/logs/alertas_log.html.';
        error_log('[Gestión IT Cron] ' . $mail_status_msg);
    } elseif ($phpmailer_available) {
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = $smtp_host;
            $mail->SMTPAuth   = true;
            $mail->Username   = $smtp_user;
            $mail->Password   = $smtp_pass;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = $smtp_port;
            $mail->CharSet    = 'UTF-8';

            $mail->setFrom($smtp_from_email, $smtp_from_name);
            $mail->addAddress($smtp_to_email);

            $mail->isHTML(true);
            $mail->Subject = 'Gestión IT - Alertas Críticas de Infraestructura';
            $mail->Body    = $html_body;

            $mail->send();
            $mail_sent = true;
            $mail_status_msg = 'Correo de alerta enviado con éxito a ' . $smtp_to_email;
        } catch (Throwable $e) {
            $mail_sent = false;
            error_log('[Gestión IT Cron] Error SMTP: ' . $e->getMessage());
            $mail_status_msg = 'No se pudo enviar el correo SMTP. Revisa el registro de errores del servidor.';
        }
    } else {
        $mail_status_msg = 'PHPMailer no está instalado (vendor/autoload.php ausente). Reporte guardado en storage/logs/alertas_log.html.';
        error_log('[Gestión IT Cron] ' . $mail_status_msg);
    }

    // Salida limpia en CLI
    if (PHP_SAPI === 'cli') {
        echo "[Gestión IT Cron] {$fecha_actual} | Tareas=" . count($tareas_alertas) . " | M365=" . count($m365_alertas) . " | {$mail_status_msg}\n";
        exit(0);
    }

    // Salida HTML para ejecución web autorizada mediante token
    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <title>Ejecución Script Alertas - Gestión IT</title>
        <script src="https://cdn.tailwindcss.com"></script>
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    </head>
    <body class="bg-slate-50 text-slate-800 font-sans p-6 min-h-screen flex flex-col items-center justify-center">
        <div class="max-w-2xl w-full bg-white border border-slate-200 rounded-2xl p-8 shadow-sm space-y-6">
            <div class="flex items-center gap-4 border-b border-slate-100 pb-4">
                <div class="h-12 w-12 rounded-xl bg-blue-50 border border-blue-200 flex items-center justify-center text-blue-600 text-xl">
                    <i class="fa-solid fa-clock-rotate-left"></i>
                </div>
                <div>
                    <h1 class="text-lg font-bold text-slate-800">Cron Job: Procesador de Alertas</h1>
                    <p class="text-xs text-slate-500">Gestión IT · Ejecución del script programado</p>
                </div>
            </div>

            <div class="bg-slate-50 border border-slate-200 rounded-xl p-5 space-y-3 text-sm">
                <div>
                    <span class="text-slate-500 font-medium">Hora de Ejecución:</span>
                    <span class="font-mono text-slate-800 ml-2"><?= htmlspecialchars($fecha_actual, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?> (Managua)</span>
                </div>
                <div>
                    <span class="text-slate-500 font-medium">Alertas Encontradas:</span>
                    <span class="<?= $hay_alertas ? 'text-rose-600 font-bold' : 'text-emerald-600 font-semibold' ?> ml-2">
                        <?= $hay_alertas ? 'Sí (' . count($tareas_alertas) . ' tareas, ' . count($m365_alertas) . ' M365)' : 'No se detectaron novedades críticas' ?>
                    </span>
                </div>
                <div>
                    <span class="text-slate-500 font-medium">Estado del Envío:</span>
                    <span class="ml-2 text-slate-700"><?= htmlspecialchars($mail_status_msg, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></span>
                </div>
            </div>

            <div class="flex gap-3">
                <a href="../../storage/logs/alertas_log.html" target="_blank" class="flex-1 py-2.5 text-center rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm transition">
                    <i class="fa-regular fa-file-lines mr-1.5"></i> Ver Reporte Generado
                </a>
                <button type="button" onclick="window.close();" class="flex-1 py-2.5 rounded-xl bg-white hover:bg-slate-50 text-slate-700 font-semibold text-sm transition border border-slate-200">
                    Cerrar Ventana
                </button>
            </div>
        </div>
    </body>
    </html>
    <?php
} catch (Throwable $e) {
    error_log('Error crítico en alertas_cron.php: ' . $e->getMessage());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "[Gestión IT Cron] Error interno ejecutando alertas.\n");
        exit(1);
    }
    http_response_code(500);
    echo 'Ocurrió un error interno al ejecutar el procesador de alertas.';
}
