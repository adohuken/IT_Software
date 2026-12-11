<?php
/**
 * Controlador de Guardado para Módulo de Tareas IT
 * Zero Trust: POST estricto, sesión verificada, CSRF obligatorio, CRUD completo
 * y regeneración idempotente de tareas recurrentes sin deriva de fechas.
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/conexion.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    die('Método no permitido. Solo se aceptan solicitudes POST.');
}

require_login();
csrf_require();

$db = Database::getConexion();
$action = trim((string) ($_POST['action'] ?? ($_GET['action'] ?? '')));

$prioridades_validas = ['Baja', 'Media', 'Alta', 'Crítica'];
$estados_validos     = ['Pendiente', 'En Progreso', 'Completada', 'Vencida'];

try {
    // 1. Agregar Nueva Tarea / Ticket
    if ($action === 'add') {
        $titulo          = trim((string) ($_POST['titulo'] ?? ''));
        $descripcion     = trim((string) ($_POST['descripcion'] ?? ''));
        $prioridad       = (string) ($_POST['prioridad'] ?? 'Media');
        $categoria       = trim((string) ($_POST['categoria'] ?? 'Soporte'));
        $asignado_a      = !empty($_POST['asignado_a']) ? (int) $_POST['asignado_a'] : null;
        $fecha_limite    = trim((string) ($_POST['fecha_limite'] ?? ''));
        $es_repetitiva   = !empty($_POST['es_repetitiva']) ? 1 : 0;
        $frecuencia_dias = ($es_repetitiva && !empty($_POST['frecuencia_dias']))
            ? max(1, (int) $_POST['frecuencia_dias'])
            : null;

        if ($titulo === '' || $fecha_limite === '') {
            $_SESSION['flash_error'] = 'El título y la fecha límite son obligatorios.';
            header('Location: index.php');
            exit;
        }

        if (!in_array($prioridad, $prioridades_validas, true)) {
            $prioridad = 'Media';
        }
        if ($categoria === '') {
            $categoria = 'Soporte';
        }

        $estado_inicial = ($fecha_limite < date('Y-m-d')) ? 'Vencida' : 'Pendiente';

        $stmt = $db->prepare("
            INSERT INTO tareas_it
                (titulo, descripcion, prioridad, categoria, asignado_a, fecha_limite, es_repetitiva, frecuencia_dias, estado)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $titulo,
            $descripcion,
            $prioridad,
            $categoria,
            $asignado_a,
            $fecha_limite,
            $es_repetitiva,
            $frecuencia_dias,
            $estado_inicial,
        ]);

        $_SESSION['flash_success'] = 'Tarea registrada correctamente.';
        header('Location: index.php');
        exit;
    }

    // 2. Editar Tarea Existente
    if ($action === 'editar') {
        $id               = (int) ($_POST['id'] ?? 0);
        $titulo           = trim((string) ($_POST['titulo'] ?? ''));
        $descripcion      = trim((string) ($_POST['descripcion'] ?? ''));
        $prioridad        = (string) ($_POST['prioridad'] ?? 'Media');
        $categoria        = trim((string) ($_POST['categoria'] ?? 'Soporte'));
        $asignado_a       = !empty($_POST['asignado_a']) ? (int) $_POST['asignado_a'] : null;
        $fecha_limite     = trim((string) ($_POST['fecha_limite'] ?? ''));
        $notas_resolucion = trim((string) ($_POST['notas_resolucion'] ?? ''));
        $es_repetitiva    = !empty($_POST['es_repetitiva']) ? 1 : 0;
        $frecuencia_dias  = ($es_repetitiva && !empty($_POST['frecuencia_dias']))
            ? max(1, (int) $_POST['frecuencia_dias'])
            : null;

        if ($id <= 0 || $titulo === '' || $fecha_limite === '') {
            $_SESSION['flash_error'] = 'Datos incompletos para actualizar la tarea.';
            header('Location: index.php');
            exit;
        }

        if (!in_array($prioridad, $prioridades_validas, true)) {
            $prioridad = 'Media';
        }
        if ($categoria === '') {
            $categoria = 'Soporte';
        }

        $stmt_cur = $db->prepare("SELECT estado, fecha_completada FROM tareas_it WHERE id = ?");
        $stmt_cur->execute([$id]);
        $actual = $stmt_cur->fetch(PDO::FETCH_ASSOC);

        if (!$actual) {
            $_SESSION['flash_error'] = 'No se encontró la tarea solicitada.';
            header('Location: index.php');
            exit;
        }

        $estado_solicitado = (string) ($_POST['estado'] ?? $actual['estado']);
        if (!in_array($estado_solicitado, $estados_validos, true)) {
            $estado_solicitado = $actual['estado'];
        }

        // Si estaba vencida y se reprogramó a una fecha futura, volver a Pendiente
        if ($estado_solicitado === 'Vencida' && $fecha_limite >= date('Y-m-d')) {
            $estado_solicitado = 'Pendiente';
        }

        $fecha_completada = $actual['fecha_completada'];
        if ($estado_solicitado === 'Completada' && empty($fecha_completada)) {
            $fecha_completada = date('Y-m-d H:i:s');
        } elseif ($estado_solicitado !== 'Completada') {
            $fecha_completada = null;
        }

        $stmt = $db->prepare("
            UPDATE tareas_it
            SET titulo = ?,
                descripcion = ?,
                prioridad = ?,
                categoria = ?,
                asignado_a = ?,
                fecha_limite = ?,
                fecha_completada = ?,
                notas_resolucion = ?,
                es_repetitiva = ?,
                frecuencia_dias = ?,
                estado = ?
            WHERE id = ?
        ");
        $stmt->execute([
            $titulo,
            $descripcion,
            $prioridad,
            $categoria,
            $asignado_a,
            $fecha_limite,
            $fecha_completada,
            $notas_resolucion !== '' ? $notas_resolucion : null,
            $es_repetitiva,
            $frecuencia_dias,
            $estado_solicitado,
            $id,
        ]);

        $_SESSION['flash_success'] = 'Tarea actualizada correctamente.';
        header('Location: index.php');
        exit;
    }

    // 3. Cambiar Estado (Iniciar, Completar con recurrencia idempotente, o Reabrir)
    if ($action === 'status') {
        $id           = (int) ($_POST['id'] ?? 0);
        $nuevo_estado = trim((string) ($_POST['status'] ?? ''));

        if ($id <= 0 || !in_array($nuevo_estado, ['Pendiente', 'En Progreso', 'Completada'], true)) {
            $_SESSION['flash_error'] = 'Acción o estado de tarea no válido.';
            header('Location: index.php');
            exit;
        }

        $db->beginTransaction();

        $stmt_get = $db->prepare("SELECT * FROM tareas_it WHERE id = ? FOR UPDATE");
        $stmt_get->execute([$id]);
        $tarea = $stmt_get->fetch(PDO::FETCH_ASSOC);

        if (!$tarea) {
            $db->rollBack();
            $_SESSION['flash_error'] = 'No se encontró la tarea especificada.';
            header('Location: index.php');
            exit;
        }

        $recurrencia_creada = false;

        // Si se completa por primera vez una tarea recurrente, generar la siguiente instancia
        if (
            $nuevo_estado === 'Completada'
            && $tarea['estado'] !== 'Completada'
            && !empty($tarea['es_repetitiva'])
            && !empty($tarea['frecuencia_dias'])
        ) {
            $frecuencia = max(1, (int) $tarea['frecuencia_dias']);
            $base_ts = strtotime((string) $tarea['fecha_limite']);
            if ($base_ts === false) {
                $base_ts = strtotime(date('Y-m-d'));
            }
            // Sin deriva de fechas: sumar la frecuencia a la fecha_limite original
            $nueva_fecha_limite = date('Y-m-d', strtotime("+{$frecuencia} days", $base_ts));

            // Idempotencia: verificar si ya existe una copia idéntica Pendiente generada hoy
            $stmt_dup = $db->prepare("
                SELECT id FROM tareas_it
                WHERE titulo = ?
                  AND estado = 'Pendiente'
                  AND DATE(fecha_creacion) = CURDATE()
                  AND fecha_limite = ?
                LIMIT 1
            ");
            $stmt_dup->execute([$tarea['titulo'], $nueva_fecha_limite]);

            if (!$stmt_dup->fetchColumn()) {
                $stmt_new = $db->prepare("
                    INSERT INTO tareas_it
                        (titulo, descripcion, prioridad, categoria, asignado_a, fecha_limite, es_repetitiva, frecuencia_dias, estado)
                    VALUES (?, ?, ?, ?, ?, ?, 1, ?, 'Pendiente')
                ");
                $stmt_new->execute([
                    $tarea['titulo'],
                    $tarea['descripcion'],
                    $tarea['prioridad'] ?? 'Media',
                    $tarea['categoria'] ?? 'Soporte',
                    $tarea['asignado_a'],
                    $nueva_fecha_limite,
                    $frecuencia,
                ]);
                $recurrencia_creada = true;
            }
        }

        $fecha_completada = ($nuevo_estado === 'Completada') ? date('Y-m-d H:i:s') : null;

        // Si se reabre y su fecha límite ya pasó, marcarla como Pendiente igual para gestión manual
        $stmt_update = $db->prepare("
            UPDATE tareas_it
            SET estado = ?,
                fecha_completada = ?
            WHERE id = ?
        ");
        $stmt_update->execute([$nuevo_estado, $fecha_completada, $id]);

        $db->commit();

        if ($nuevo_estado === 'Completada') {
            $_SESSION['flash_success'] = $recurrencia_creada
                ? 'Tarea completada y próxima recurrencia programada automáticamente.'
                : 'Tarea marcada como completada.';
        } elseif ($nuevo_estado === 'En Progreso') {
            $_SESSION['flash_success'] = 'Tarea marcada como En Progreso.';
        } else {
            $_SESSION['flash_success'] = 'Tarea reabierta correctamente.';
        }

        header('Location: index.php');
        exit;
    }

    // 4. Eliminar Tarea
    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $_SESSION['flash_error'] = 'ID de tarea no válido.';
            header('Location: index.php');
            exit;
        }

        $stmt_del = $db->prepare("DELETE FROM tareas_it WHERE id = ?");
        $stmt_del->execute([$id]);

        $_SESSION['flash_success'] = 'Tarea eliminada correctamente.';
        header('Location: index.php');
        exit;
    }

    $_SESSION['flash_error'] = 'Acción no reconocida.';
    header('Location: index.php');
    exit;
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Error en modules/tareas/guardar.php: ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Ocurrió un error interno al procesar la tarea.';
    header('Location: index.php');
    exit;
}
