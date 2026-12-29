<?php
/**
 * Módulo de Automatización y Tareas IT
 * Gestión de tickets, mantenimientos preventivos, prioridades y recurrencia.
 * Seguridad Zero Trust (POST + CSRF), SweetAlert2 y Clean SaaS UI.
 */

require_once __DIR__ . '/../../includes/header.php';

$db = Database::getConexion();

// Migración automática segura si falta alguna columna nueva en BD remota
try {
    $colsExistentes = $db->query("SHOW COLUMNS FROM tareas_it")->fetchAll(PDO::FETCH_COLUMN);
    $alterParts = [];
    if (!in_array('prioridad', $colsExistentes, true)) {
        $alterParts[] = "ADD COLUMN prioridad ENUM('Baja','Media','Alta','Crítica') NOT NULL DEFAULT 'Media' AFTER descripcion";
    }
    if (!in_array('categoria', $colsExistentes, true)) {
        $alterParts[] = "ADD COLUMN categoria VARCHAR(50) NOT NULL DEFAULT 'Soporte' AFTER prioridad";
    }
    if (!in_array('fecha_completada', $colsExistentes, true)) {
        $alterParts[] = "ADD COLUMN fecha_completada DATETIME NULL AFTER fecha_limite";
    }
    if (!in_array('notas_resolucion', $colsExistentes, true)) {
        $alterParts[] = "ADD COLUMN notas_resolucion TEXT NULL AFTER fecha_completada";
    }
    if (!empty($alterParts)) {
        $db->exec('ALTER TABLE tareas_it ' . implode(', ', $alterParts));
    }
} catch (Throwable $e) {
    error_log('Verificación de esquema tareas_it: ' . $e->getMessage());
}

// Actualizar automáticamente tareas pendientes cuya fecha límite ya venció
try {
    $db->exec("UPDATE tareas_it SET estado = 'Vencida' WHERE estado = 'Pendiente' AND fecha_limite < CURDATE()");
} catch (Throwable $e) {
    error_log('Error actualizando tareas vencidas: ' . $e->getMessage());
}

// Catálogo de personal IT activo
$equipo_it = $db->query("SELECT id, nombre, rol FROM equipo_it WHERE estado = 'Activo' ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);

// Categorías base sugeridas
$categorias_base = ['Soporte', 'Mantenimiento', 'Respaldo', 'Infraestructura', 'Seguridad', 'Otro'];

// Filtro opcional inicial por URL (?estado=...)
$filtro_estado_url = trim((string) ($_GET['estado'] ?? ''));

// Consultar todas las tareas (con KPIs y filtros en tiempo real)
$sql = "
    SELECT t.id, t.titulo, t.descripcion, t.prioridad, t.categoria, t.asignado_a,
           t.fecha_creacion, t.fecha_limite, t.fecha_completada, t.notas_resolucion,
           t.es_repetitiva, t.frecuencia_dias, t.estado,
           e.nombre AS asignado_nombre, e.email AS asignado_email
    FROM tareas_it t
    LEFT JOIN equipo_it e ON t.asignado_a = e.id
    ORDER BY
        CASE t.estado
            WHEN 'Vencida' THEN 1
            WHEN 'En Progreso' THEN 2
            WHEN 'Pendiente' THEN 3
            ELSE 4
        END ASC,
        CASE t.prioridad
            WHEN 'Crítica' THEN 1
            WHEN 'Alta' THEN 2
            WHEN 'Media' THEN 3
            ELSE 4
        END ASC,
        t.fecha_limite ASC
";
$tareas = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

// Calcular KPIs y categorías dinámicas sin consultas extra
$kpis_tareas = [
    'Pendiente'   => 0,
    'En Progreso' => 0,
    'Vencida'     => 0,
    'Completada'  => 0,
];
$categorias_disponibles = $categorias_base;

foreach ($tareas as $rowT) {
    $est = (string) ($rowT['estado'] ?? 'Pendiente');
    if (isset($kpis_tareas[$est])) {
        $kpis_tareas[$est]++;
    }
    $cat = trim((string) ($rowT['categoria'] ?? ''));
    if ($cat !== '' && !in_array($cat, $categorias_disponibles, true)) {
        $categorias_disponibles[] = $cat;
    }
}

$hoy_ymd = date('Y-m-d');
$manana_ymd = date('Y-m-d', strtotime('+1 day'));
?>

<div class="space-y-6 pb-8">

    <!-- 1. Encabezado de Página -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h2 class="text-xl font-bold text-slate-900 tracking-tight">Tareas y Automatización IT</h2>
            <p class="text-slate-500 text-xs mt-0.5">Gestión de tickets de soporte, mantenimientos preventivos y tareas periódicas.</p>
        </div>
        <div class="flex items-center gap-2.5">
            <button type="button" onclick="abrirModalNuevaTarea()"
                class="px-4 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold text-xs shadow-sm flex items-center gap-2 transition">
                <i class="fa-solid fa-plus text-xs"></i>
                <span>Nueva Tarea / Ticket</span>
            </button>
        </div>
    </div>

    <!-- 2. Tarjetas KPI Superiores (4 Tarjetas Clean UI) -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <!-- KPI 1: Pendientes -->
        <button type="button" onclick="seleccionarKpiEstado('Pendiente')"
            class="text-left bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm hover:shadow-md hover:border-amber-200 transition flex items-start justify-between gap-3 group">
            <div>
                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Pendientes</p>
                <p class="text-3xl font-bold text-slate-800 tabular-nums mt-1.5"><?= $kpis_tareas['Pendiente'] ?></p>
                <p class="text-[11px] text-slate-400 mt-1">Por iniciar atención</p>
            </div>
            <div class="h-11 w-11 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center text-lg shrink-0 group-hover:scale-105 transition">
                <i class="fa-solid fa-hourglass-half"></i>
            </div>
        </button>

        <!-- KPI 2: En Progreso -->
        <button type="button" onclick="seleccionarKpiEstado('En Progreso')"
            class="text-left bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm hover:shadow-md hover:border-blue-200 transition flex items-start justify-between gap-3 group">
            <div>
                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider">En Progreso</p>
                <p class="text-3xl font-bold text-slate-800 tabular-nums mt-1.5"><?= $kpis_tareas['En Progreso'] ?></p>
                <p class="text-[11px] text-slate-400 mt-1">En ejecución activa</p>
            </div>
            <div class="h-11 w-11 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center text-lg shrink-0 group-hover:scale-105 transition">
                <i class="fa-solid fa-spinner"></i>
            </div>
        </button>

        <!-- KPI 3: Vencidas -->
        <button type="button" onclick="seleccionarKpiEstado('Vencida')"
            class="text-left bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm hover:shadow-md hover:border-rose-200 transition flex items-start justify-between gap-3 group">
            <div>
                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Vencidas</p>
                <p class="text-3xl font-bold <?= $kpis_tareas['Vencida'] > 0 ? 'text-rose-600' : 'text-slate-800' ?> tabular-nums mt-1.5"><?= $kpis_tareas['Vencida'] ?></p>
                <p class="text-[11px] text-slate-400 mt-1">Atención inmediata</p>
            </div>
            <div class="h-11 w-11 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center text-lg shrink-0 group-hover:scale-105 transition">
                <i class="fa-solid fa-triangle-exclamation"></i>
            </div>
        </button>

        <!-- KPI 4: Completadas -->
        <button type="button" onclick="seleccionarKpiEstado('Completada')"
            class="text-left bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm hover:shadow-md hover:border-emerald-200 transition flex items-start justify-between gap-3 group">
            <div>
                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Completadas</p>
                <p class="text-3xl font-bold text-slate-800 tabular-nums mt-1.5"><?= $kpis_tareas['Completada'] ?></p>
                <p class="text-[11px] text-slate-400 mt-1">Cerradas con éxito</p>
            </div>
            <div class="h-11 w-11 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-lg shrink-0 group-hover:scale-105 transition">
                <i class="fa-solid fa-circle-check"></i>
            </div>
        </button>
    </div>

    <!-- 3. Barra de Filtros Combinables -->
    <div class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-sm space-y-3.5">
        <div class="flex flex-wrap items-center justify-between gap-2 pb-2.5 border-b border-slate-100">
            <span class="text-xs font-bold text-slate-700 flex items-center gap-1.5">
                <i class="fa-solid fa-sliders text-blue-600 text-[11px]"></i> Filtros de Tareas
            </span>
            <button type="button" onclick="limpiarFiltrosTareas()"
                class="text-xs text-rose-500 hover:text-rose-700 font-semibold inline-flex items-center gap-1.5 transition">
                <i class="fa-solid fa-arrow-rotate-left text-[11px]"></i> Limpiar Filtros
            </button>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
            <!-- Buscador -->
            <div class="sm:col-span-2 lg:col-span-2">
                <label for="buscar_tarea" class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Buscador Rápido</label>
                <div class="relative flex items-center">
                    <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs pointer-events-none"></i>
                    <input type="text" id="buscar_tarea"
                        oninput="toggleClearBtn('buscar_tarea', 'btn_clear_tarea'); aplicarFiltrosTareas();"
                        onkeydown="if(event.key === 'Escape'){ limpiarBuscador('buscar_tarea', 'btn_clear_tarea', aplicarFiltrosTareas); }"
                        placeholder="Buscar por título, descripción, técnico o categoría..."
                        class="w-full pl-8 pr-9 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-800 font-medium focus:outline-none focus:border-blue-500 focus:bg-white transition">
                    <button type="button" id="btn_clear_tarea"
                        onclick="limpiarBuscador('buscar_tarea', 'btn_clear_tarea', aplicarFiltrosTareas)"
                        class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 hover:bg-slate-200/60 p-1 rounded-full transition hidden items-center justify-center cursor-pointer"
                        title="Limpiar búsqueda">
                        <i class="fa-solid fa-circle-xmark text-sm"></i>
                    </button>
                </div>
            </div>

            <!-- Filtro Estado -->
            <div>
                <label for="filtro_estado" class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Estado</label>
                <select autocomplete="off" id="filtro_estado" onchange="aplicarFiltrosTareas()"
                    class="w-full px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                    <option value="">Todos los estados</option>
                    <option value="Pendiente" <?= $filtro_estado_url === 'Pendiente' ? 'selected' : '' ?>>Pendiente</option>
                    <option value="En Progreso" <?= $filtro_estado_url === 'En Progreso' ? 'selected' : '' ?>>En Progreso</option>
                    <option value="Vencida" <?= $filtro_estado_url === 'Vencida' ? 'selected' : '' ?>>Vencida</option>
                    <option value="Completada" <?= $filtro_estado_url === 'Completada' ? 'selected' : '' ?>>Completada</option>
                </select>
            </div>

            <!-- Filtro Prioridad -->
            <div>
                <label for="filtro_prioridad" class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Prioridad</label>
                <select autocomplete="off" id="filtro_prioridad" onchange="aplicarFiltrosTareas()"
                    class="w-full px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                    <option value="">Todas las prioridades</option>
                    <option value="Crítica">Crítica</option>
                    <option value="Alta">Alta</option>
                    <option value="Media">Media</option>
                    <option value="Baja">Baja</option>
                </select>
            </div>

            <!-- Filtro Categoría -->
            <div>
                <label for="filtro_categoria" class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Categoría</label>
                <select autocomplete="off" id="filtro_categoria" onchange="aplicarFiltrosTareas()"
                    class="w-full px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                    <option value="">Todas las categorías</option>
                    <?php foreach ($categorias_disponibles as $catOpt): ?>
                        <option value="<?= htmlspecialchars($catOpt, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                            <?= htmlspecialchars($catOpt, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="flex items-center justify-between text-xs text-slate-500 pt-2 border-t border-slate-100">
            <span>Mostrando <strong id="countTareasVisibles" class="text-blue-600 font-bold"><?= count($tareas) ?></strong> de <strong class="text-slate-800"><?= count($tareas) ?></strong> tareas</span>
        </div>
    </div>

    <!-- 4. Tabla Moderna de Tareas IT -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full min-w-[820px] text-left border-collapse" id="tablaTareas">
                <thead class="bg-slate-50 border-b border-slate-200/80">
                    <tr class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">
                        <th class="py-3.5 px-6">Tarea / Categoría</th>
                        <th class="py-3.5 px-4">Prioridad</th>
                        <th class="py-3.5 px-4">Técnico Asignado</th>
                        <th class="py-3.5 px-4">Fecha Límite</th>
                        <th class="py-3.5 px-4 text-center">Estado</th>
                        <th class="py-3.5 px-6 text-right">Acciones</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-sm bg-white">
                    <?php if (empty($tareas)): ?>
                        <tr>
                            <td colspan="6" class="py-14 px-6 text-center">
                                <div class="flex flex-col items-center justify-center gap-2 text-slate-400">
                                    <div class="h-12 w-12 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center text-xl">
                                        <i class="fa-solid fa-list-check"></i>
                                    </div>
                                    <p class="text-sm font-semibold text-slate-600">No hay tareas registradas todavía</p>
                                    <p class="text-xs text-slate-400">Crea tu primera tarea o mantenimiento preventivo con el botón superior.</p>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($tareas as $t):
                            $prioridad = (string) ($t['prioridad'] ?? 'Media');
                            $categoria = (string) ($t['categoria'] ?? 'Soporte');
                            $estado    = (string) ($t['estado'] ?? 'Pendiente');

                            // Estilos de Prioridad (Rojo=Crítica, Naranja=Alta, Azul=Media, Gris=Baja)
                            if ($prioridad === 'Crítica') {
                                $prioClass = 'bg-rose-50 text-rose-700 border border-rose-200';
                                $prioDot   = 'bg-rose-500';
                            } elseif ($prioridad === 'Alta') {
                                $prioClass = 'bg-orange-50 text-orange-700 border border-orange-200';
                                $prioDot   = 'bg-orange-500';
                            } elseif ($prioridad === 'Baja') {
                                $prioClass = 'bg-slate-100 text-slate-600 border border-slate-200';
                                $prioDot   = 'bg-slate-400';
                            } else {
                                $prioClass = 'bg-blue-50 text-blue-700 border border-blue-200';
                                $prioDot   = 'bg-blue-500';
                            }

                            // Estilos de Estado
                            if ($estado === 'Completada') {
                                $estClass = 'bg-emerald-50 text-emerald-700 border border-emerald-200';
                                $estDot   = 'bg-emerald-500';
                            } elseif ($estado === 'En Progreso') {
                                $estClass = 'bg-blue-50 text-blue-700 border border-blue-200';
                                $estDot   = 'bg-blue-500';
                            } elseif ($estado === 'Vencida') {
                                $estClass = 'bg-rose-50 text-rose-700 border border-rose-200';
                                $estDot   = 'bg-rose-500';
                            } else {
                                $estClass = 'bg-amber-50 text-amber-700 border border-amber-200';
                                $estDot   = 'bg-amber-500';
                            }

                            // Avatar del técnico con iniciales
                            $tecNombre = trim((string) ($t['asignado_nombre'] ?? ''));
                            if ($tecNombre !== '') {
                                $partesTec = preg_split('/\s+/', $tecNombre);
                                $tecInit = mb_strtoupper(mb_substr($partesTec[0] ?? 'T', 0, 1, 'UTF-8') . mb_substr($partesTec[1] ?? '', 0, 1, 'UTF-8'), 'UTF-8');
                                if (mb_strlen($tecInit, 'UTF-8') < 2) {
                                    $tecInit = mb_strtoupper(mb_substr($tecNombre, 0, 2, 'UTF-8'), 'UTF-8');
                                }
                            } else {
                                $tecInit = '--';
                            }

                            $fechaLim = (string) ($t['fecha_limite'] ?? '');
                            $esAtrasada = ($estado !== 'Completada' && $fechaLim !== '' && $fechaLim < $hoy_ymd);
                            $esProxima  = ($estado !== 'Completada' && ($fechaLim === $hoy_ymd || $fechaLim === $manana_ymd));

                            $searchStr = mb_strtolower(
                                ($t['titulo'] ?? '') . ' ' . ($t['descripcion'] ?? '') . ' ' . $tecNombre . ' ' . $categoria . ' ' . $prioridad . ' ' . $estado,
                                'UTF-8'
                            );
                            $tareaJson = json_encode($t, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                        ?>
                            <tr class="bg-white hover:bg-slate-50 transition-colors cursor-pointer"
                                data-search="<?= htmlspecialchars($searchStr, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                data-estado="<?= htmlspecialchars($estado, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                data-prioridad="<?= htmlspecialchars($prioridad, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                data-categoria="<?= htmlspecialchars($categoria, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                data-action="call-json"
                                data-fn="verDetalleTarea"
                                data-payload='<?= $tareaJson ?>'>

                                <!-- 1. Tarea / Categoría -->
                                <td class="py-4 px-6 max-w-sm">
                                    <div class="min-w-0">
                                        <p class="text-sm font-bold text-slate-800 leading-snug truncate">
                                            <?= htmlspecialchars($t['titulo'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                        </p>
                                        <?php if (!empty($t['descripcion'])): ?>
                                            <p class="text-xs text-slate-500 truncate mt-0.5">
                                                <?= htmlspecialchars($t['descripcion'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                            </p>
                                        <?php endif; ?>
                                        <div class="flex flex-wrap items-center gap-1.5 mt-1.5">
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 text-[10px] font-semibold">
                                                <i class="fa-solid fa-tag text-[9px] text-slate-400"></i>
                                                <?= htmlspecialchars($categoria, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                            </span>
                                            <?php if (!empty($t['es_repetitiva'])): ?>
                                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-blue-50 text-blue-700 border border-blue-200/70 text-[10px] font-semibold"
                                                    title="Tarea recurrente">
                                                    <i class="fa-solid fa-rotate text-[9px]"></i>
                                                    Cada <?= (int) $t['frecuencia_dias'] ?> d
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>

                                <!-- 2. Prioridad -->
                                <td class="py-4 px-4 whitespace-nowrap">
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold <?= $prioClass ?>">
                                        <span class="h-1.5 w-1.5 rounded-full <?= $prioDot ?>"></span>
                                        <?= htmlspecialchars($prioridad, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                    </span>
                                </td>

                                <!-- 3. Técnico Asignado -->
                                <td class="py-4 px-4 whitespace-nowrap">
                                    <div class="flex items-center gap-2.5">
                                        <div class="w-8 h-8 rounded-lg <?= $tecNombre !== '' ? 'bg-slate-100 text-slate-700' : 'bg-slate-50 text-slate-400 border border-slate-200' ?> font-bold text-xs flex items-center justify-center shrink-0">
                                            <?= htmlspecialchars($tecInit, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                        </div>
                                        <span class="text-xs font-semibold <?= $tecNombre !== '' ? 'text-slate-700' : 'text-slate-400 italic' ?>">
                                            <?= htmlspecialchars($tecNombre !== '' ? $tecNombre : 'Sin asignar', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                        </span>
                                    </div>
                                </td>

                                <!-- 4. Fecha Límite -->
                                <td class="py-4 px-4 whitespace-nowrap">
                                    <p class="text-xs font-bold tabular-nums <?= $esAtrasada ? 'text-rose-600' : ($esProxima ? 'text-amber-600' : 'text-slate-700') ?>">
                                        <i class="fa-regular fa-calendar mr-1 text-[11px] opacity-75"></i>
                                        <?= $fechaLim !== '' ? date('d/m/Y', strtotime($fechaLim)) : '--' ?>
                                    </p>
                                    <p class="text-[10px] text-slate-400 mt-0.5 tabular-nums">
                                        Creada: <?= date('d/m/Y', strtotime((string) $t['fecha_creacion'])) ?>
                                    </p>
                                </td>

                                <!-- 5. Estado -->
                                <td class="py-4 px-4 text-center whitespace-nowrap">
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold <?= $estClass ?>">
                                        <span class="h-1.5 w-1.5 rounded-full <?= $estDot ?>"></span>
                                        <?= htmlspecialchars($estado, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                    </span>
                                </td>

                                <!-- 6. Acciones (POST + CSRF + SweetAlert2) -->
                                <td class="py-4 px-6 text-right whitespace-nowrap" onclick="event.stopPropagation();">
                                    <div class="inline-flex items-center justify-end gap-1.5">
                                        <?php if ($estado === 'Completada'): ?>
                                            <button type="button"
                                                data-action="cambiar-estado-tarea"
                                                data-stop-propagation="1"
                                                data-id="<?= (int) $t['id'] ?>"
                                                data-estado="Pendiente"
                                                class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-amber-50 text-slate-600 hover:text-amber-700 border border-slate-200 hover:border-amber-200 text-[11px] font-semibold transition"
                                                title="Reabrir tarea">
                                                <i class="fa-solid fa-rotate-left text-[10px]"></i>
                                                <span>Reabrir</span>
                                            </button>
                                        <?php else: ?>
                                            <?php if ($estado === 'Pendiente' || $estado === 'Vencida'): ?>
                                                <button type="button"
                                                    data-action="cambiar-estado-tarea"
                                                    data-stop-propagation="1"
                                                    data-id="<?= (int) $t['id'] ?>"
                                                    data-estado="En Progreso"
                                                    class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200/80 text-[11px] font-semibold transition"
                                                    title="Iniciar tarea">
                                                    <i class="fa-solid fa-play text-[9px]"></i>
                                                    <span>Iniciar</span>
                                                </button>
                                            <?php endif; ?>
                                            <button type="button"
                                                data-action="cambiar-estado-tarea"
                                                data-stop-propagation="1"
                                                data-id="<?= (int) $t['id'] ?>"
                                                data-estado="Completada"
                                                class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200/80 text-[11px] font-semibold transition"
                                                title="Marcar como completada">
                                                <i class="fa-solid fa-check text-[10px]"></i>
                                                <span>Completar</span>
                                            </button>
                                        <?php endif; ?>

                                        <!-- Editar -->
                                        <button type="button"
                                            data-action="call-json"
                                            data-stop-propagation="1"
                                            data-fn="abrirEditarTarea"
                                            data-payload='<?= $tareaJson ?>'
                                            class="p-2 rounded-lg text-slate-400 hover:bg-slate-100 hover:text-blue-600 transition-colors"
                                            title="Editar tarea">
                                            <i class="fa-solid fa-pen text-xs"></i>
                                        </button>

                                        <!-- Eliminar (SweetAlert2 + POST + CSRF) -->
                                        <button type="button"
                                            data-action="confirm-delete-tarea"
                                            data-stop-propagation="1"
                                            data-id="<?= (int) $t['id'] ?>"
                                            data-titulo="<?= htmlspecialchars($t['titulo'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                            class="p-2 rounded-lg text-rose-400 hover:bg-rose-50 hover:text-rose-600 transition-colors"
                                            title="Eliminar tarea">
                                            <i class="fa-regular fa-trash-can text-xs"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div id="paginacionTareas"></div>
    </div>
</div>

<!-- Formularios POST ocultos con CSRF para acciones rápidas (Estado y Eliminación) -->
<form id="form-estado-tarea" method="POST" action="guardar.php" class="hidden">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="status">
    <input type="hidden" name="id" id="post_status_id" value="">
    <input type="hidden" name="status" id="post_status_val" value="">
</form>

<form id="form-eliminar-tarea" method="POST" action="guardar.php" class="hidden">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="id" id="post_delete_id" value="">
</form>

<!-- ========================================================
     1. MODAL NUEVA TAREA / TICKET
     ======================================================== -->
<div id="modal-nueva-tarea" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[100] flex items-center justify-center hidden p-4">
    <div class="bg-white border border-slate-200 rounded-3xl w-full max-w-xl overflow-hidden shadow-2xl animate-fade-in flex flex-col max-h-[90vh]">
        <div class="p-6 border-b border-slate-100 bg-slate-50/80 flex items-center justify-between shrink-0">
            <div class="flex items-center gap-3">
                <div class="h-10 w-10 rounded-xl bg-blue-50 border border-blue-200 text-blue-600 flex items-center justify-center text-base">
                    <i class="fa-solid fa-list-check"></i>
                </div>
                <div>
                    <h3 class="font-bold text-slate-800 text-base">Registrar Tarea / Ticket IT</h3>
                    <p class="text-xs text-slate-500">Programa mantenimientos, respaldos o incidencias de soporte.</p>
                </div>
            </div>
            <button type="button" onclick="cerrarModal('modal-nueva-tarea')"
                class="h-8 w-8 rounded-full hover:bg-slate-200 text-slate-400 hover:text-slate-700 flex items-center justify-center transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form id="form-nueva-tarea" autocomplete="off" action="guardar.php" method="POST" class="p-6 space-y-4 overflow-y-auto flex-1">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">

            <div>
                <label for="t_title" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Título de la Tarea *</label>
                <input type="text" name="titulo" id="t_title" required placeholder="Ej: Mantenimiento Preventivo de Firewall Kerio"
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
            </div>

            <div>
                <label for="t_desc" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Descripción detallada</label>
                <textarea name="descripcion" id="t_desc" rows="3" placeholder="Pasos a seguir, alcance o detalles técnicos..."
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition"></textarea>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="t_prio" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Prioridad</label>
                    <select autocomplete="off" name="prioridad" id="t_prio" required
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <option value="Baja">Baja</option>
                        <option value="Media" selected>Media</option>
                        <option value="Alta">Alta</option>
                        <option value="Crítica">Crítica</option>
                    </select>
                </div>
                <div>
                    <label for="t_cat" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Categoría</label>
                    <select autocomplete="off" name="categoria" id="t_cat" required
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <?php foreach ($categorias_base as $cat): ?>
                            <option value="<?= htmlspecialchars($cat, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"><?= htmlspecialchars($cat, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="t_asig" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Técnico Asignado</label>
                    <select autocomplete="off" name="asignado_a" id="t_asig"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <option value="">-- Sin asignar --</option>
                        <?php foreach ($equipo_it as $it): ?>
                            <option value="<?= (int) $it['id'] ?>">
                                <?= htmlspecialchars($it['nombre'] . ' (' . $it['rol'] . ')', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="t_date" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Fecha Límite *</label>
                    <input type="date" name="fecha_limite" id="t_date" required value="<?= date('Y-m-d') ?>"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                </div>
            </div>

            <div class="border border-slate-200 rounded-2xl p-4 bg-slate-50 space-y-3">
                <label class="flex items-center justify-between cursor-pointer select-none">
                    <span class="text-xs font-semibold text-slate-700 flex items-center gap-2">
                        <i class="fa-solid fa-rotate text-blue-500"></i> ¿Es una Tarea Repetitiva / Periódica?
                    </span>
                    <input type="checkbox" name="es_repetitiva" id="t_rep" value="1" onchange="toggleFrecuencia('t_rep', 'div-frecuencia')"
                        class="h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-500">
                </label>
                <div id="div-frecuencia" class="hidden pt-2 border-t border-slate-200">
                    <label for="t_frec" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Frecuencia (Días)</label>
                    <input type="number" name="frecuencia_dias" id="t_frec" value="30" min="1"
                        class="w-full bg-white border border-slate-200 rounded-xl py-2 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500">
                    <span class="text-[11px] text-slate-400 block mt-1">Al completarse, se generará la siguiente sumando estos días a la fecha límite original.</span>
                </div>
            </div>

            <div class="pt-3 border-t border-slate-100 flex gap-3">
                <button type="button" onclick="cerrarModal('modal-nueva-tarea')"
                    class="flex-1 py-2.5 rounded-xl bg-white hover:bg-slate-50 text-slate-700 font-semibold text-sm border border-slate-200 transition">
                    Cancelar
                </button>
                <button type="submit"
                    class="flex-1 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-sm shadow-sm transition">
                    Guardar Tarea
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================
     2. MODAL EDITAR TAREA
     ======================================================== -->
<div id="modal-editar-tarea" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[100] flex items-center justify-center hidden p-4">
    <div class="bg-white border border-slate-200 rounded-3xl w-full max-w-xl overflow-hidden shadow-2xl animate-fade-in flex flex-col max-h-[90vh]">
        <div class="p-6 border-b border-slate-100 bg-amber-50/60 flex items-center justify-between shrink-0">
            <div class="flex items-center gap-3">
                <div class="h-10 w-10 rounded-xl bg-amber-100 border border-amber-200 text-amber-700 flex items-center justify-center text-base">
                    <i class="fa-solid fa-pen"></i>
                </div>
                <div>
                    <h3 class="font-bold text-slate-800 text-base">Editar Tarea IT</h3>
                    <p class="text-xs text-slate-500">Actualiza prioridad, asignación, fecha límite o notas de resolución.</p>
                </div>
            </div>
            <button type="button" onclick="cerrarModal('modal-editar-tarea')"
                class="h-8 w-8 rounded-full hover:bg-slate-200 text-slate-400 hover:text-slate-700 flex items-center justify-center transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form autocomplete="off" action="guardar.php" method="POST" class="p-6 space-y-4 overflow-y-auto flex-1">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="editar">
            <input type="hidden" name="id" id="et_id">

            <div>
                <label for="et_title" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Título *</label>
                <input type="text" name="titulo" id="et_title" required
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
            </div>

            <div>
                <label for="et_desc" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Descripción</label>
                <textarea name="descripcion" id="et_desc" rows="3"
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition"></textarea>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                    <label for="et_prio" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Prioridad</label>
                    <select autocomplete="off" name="prioridad" id="et_prio" required
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <option value="Baja">Baja</option>
                        <option value="Media">Media</option>
                        <option value="Alta">Alta</option>
                        <option value="Crítica">Crítica</option>
                    </select>
                </div>
                <div>
                    <label for="et_cat" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Categoría</label>
                    <select autocomplete="off" name="categoria" id="et_cat" required
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <?php foreach ($categorias_disponibles as $cat): ?>
                            <option value="<?= htmlspecialchars($cat, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"><?= htmlspecialchars($cat, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="et_estado" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Estado</label>
                    <select autocomplete="off" name="estado" id="et_estado" required
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <option value="Pendiente">Pendiente</option>
                        <option value="En Progreso">En Progreso</option>
                        <option value="Vencida">Vencida</option>
                        <option value="Completada">Completada</option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="et_asig" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Técnico Asignado</label>
                    <select autocomplete="off" name="asignado_a" id="et_asig"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <option value="">-- Sin asignar --</option>
                        <?php foreach ($equipo_it as $it): ?>
                            <option value="<?= (int) $it['id'] ?>">
                                <?= htmlspecialchars($it['nombre'] . ' (' . $it['rol'] . ')', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="et_date" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Fecha Límite *</label>
                    <input type="date" name="fecha_limite" id="et_date" required
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                </div>
            </div>

            <div>
                <label for="et_notas" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Notas de Resolución (Opcional)</label>
                <textarea name="notas_resolucion" id="et_notas" rows="2" placeholder="Resumen de la solución aplicada o comentarios..."
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition"></textarea>
            </div>

            <div class="border border-slate-200 rounded-2xl p-4 bg-slate-50 space-y-3">
                <label class="flex items-center justify-between cursor-pointer select-none">
                    <span class="text-xs font-semibold text-slate-700 flex items-center gap-2">
                        <i class="fa-solid fa-rotate text-blue-500"></i> Tarea Repetitiva / Periódica
                    </span>
                    <input type="checkbox" name="es_repetitiva" id="et_rep" value="1" onchange="toggleFrecuencia('et_rep', 'div-et-frecuencia')"
                        class="h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-500">
                </label>
                <div id="div-et-frecuencia" class="hidden pt-2 border-t border-slate-200">
                    <label for="et_frec" class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Frecuencia (Días)</label>
                    <input type="number" name="frecuencia_dias" id="et_frec" value="30" min="1"
                        class="w-full bg-white border border-slate-200 rounded-xl py-2 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500">
                </div>
            </div>

            <div class="pt-3 border-t border-slate-100 flex gap-3">
                <button type="button" onclick="cerrarModal('modal-editar-tarea')"
                    class="flex-1 py-2.5 rounded-xl bg-white hover:bg-slate-50 text-slate-700 font-semibold text-sm border border-slate-200 transition">
                    Cancelar
                </button>
                <button type="submit"
                    class="flex-1 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-sm shadow-sm transition">
                    Guardar Cambios
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================
     3. MODAL DETALLE DE TAREA IT
     ======================================================== -->
<div id="modal-detalle-tarea" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[100] flex items-center justify-center hidden p-4">
    <div class="bg-white border border-slate-200 rounded-3xl w-full max-w-lg overflow-hidden shadow-2xl animate-fade-in">
        <div class="p-6 border-b border-slate-100 bg-slate-50/80 flex items-center justify-between gap-3">
            <div class="flex items-center gap-3 min-w-0">
                <div class="h-11 w-11 rounded-2xl bg-blue-50 border border-blue-200 text-blue-600 flex items-center justify-center text-lg shrink-0">
                    <i class="fa-solid fa-list-check"></i>
                </div>
                <div class="min-w-0">
                    <h3 class="font-bold text-slate-800 text-base leading-tight truncate" id="dt_titulo">Detalle de Tarea</h3>
                    <p class="text-xs text-slate-500 mt-0.5" id="dt_creada">Creada: --</p>
                </div>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <span id="dt_badge_estado" class="px-3 py-1 rounded-full text-xs font-bold bg-amber-50 text-amber-700 border border-amber-200">Pendiente</span>
                <button type="button" onclick="cerrarModal('modal-detalle-tarea')"
                    class="h-8 w-8 rounded-full hover:bg-slate-200 text-slate-400 hover:text-slate-700 flex items-center justify-center transition">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
        </div>

        <div class="p-6 space-y-4 text-sm">
            <div class="flex flex-wrap items-center gap-2">
                <span id="dt_badge_prioridad" class="px-2.5 py-1 rounded-full text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-200">Media</span>
                <span id="dt_badge_categoria" class="px-2.5 py-1 rounded-lg text-xs font-semibold bg-slate-100 text-slate-600">Soporte</span>
                <span id="dt_badge_frec" class="hidden px-2.5 py-1 rounded-lg text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-200">Recurrente</span>
            </div>

            <div>
                <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider block mb-1">Descripción</span>
                <div class="bg-slate-50 p-4 rounded-2xl border border-slate-200 text-xs text-slate-700 leading-relaxed whitespace-pre-wrap" id="dt_descripcion">--</div>
            </div>

            <div class="grid grid-cols-2 gap-3 bg-slate-50 p-4 rounded-2xl border border-slate-200 text-xs">
                <div>
                    <span class="text-[11px] text-slate-400 block font-semibold">Técnico Asignado</span>
                    <span class="font-bold text-slate-800 block mt-0.5" id="dt_asignado">--</span>
                </div>
                <div>
                    <span class="text-[11px] text-slate-400 block font-semibold">Fecha Límite</span>
                    <span class="font-bold text-slate-800 tabular-nums block mt-0.5" id="dt_limite">--</span>
                </div>
                <div id="dt_row_completada" class="hidden col-span-2 pt-2 border-t border-slate-200">
                    <span class="text-[11px] text-slate-400 block font-semibold">Completada el</span>
                    <span class="font-bold text-emerald-700 tabular-nums block mt-0.5" id="dt_completada">--</span>
                </div>
            </div>

            <div id="dt_row_notas" class="hidden">
                <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider block mb-1">Notas de Resolución</span>
                <div class="bg-emerald-50/60 p-3.5 rounded-2xl border border-emerald-200 text-xs text-slate-700 leading-relaxed whitespace-pre-wrap" id="dt_notas">--</div>
            </div>
        </div>

        <div class="p-4 border-t border-slate-100 bg-slate-50 flex flex-wrap items-center justify-between gap-2">
            <button type="button" onclick="if (window.currentTareaDet) { cerrarModal('modal-detalle-tarea'); abrirEditarTarea(window.currentTareaDet); }"
                class="px-3.5 py-2 rounded-xl bg-white hover:bg-slate-100 text-slate-700 border border-slate-200 text-xs font-bold transition inline-flex items-center gap-1.5">
                <i class="fa-solid fa-pen text-[11px]"></i> Editar
            </button>
            <div class="flex items-center gap-2 ml-auto" id="dt_action_btns"></div>
        </div>
    </div>
</div>

<script>
    window.currentTareaDet = null;

    function cerrarModal(id) {
        const modal = document.getElementById(id);
        if (modal) modal.classList.add('hidden');
    }

    function toggleFrecuencia(checkId, divId) {
        const chk = document.getElementById(checkId);
        const div = document.getElementById(divId);
        if (!chk || !div) return;
        if (chk.checked) {
            div.classList.remove('hidden');
        } else {
            div.classList.add('hidden');
        }
    }

    function abrirModalNuevaTarea() {
        const form = document.getElementById('form-nueva-tarea');
        if (form) form.reset();
        const divFrec = document.getElementById('div-frecuencia');
        if (divFrec) divFrec.classList.add('hidden');
        const modal = document.getElementById('modal-nueva-tarea');
        if (modal) modal.classList.remove('hidden');
    }

    function abrirEditarTarea(t) {
        document.getElementById('et_id').value     = t.id || '';
        document.getElementById('et_title').value  = t.titulo || '';
        document.getElementById('et_desc').value   = t.descripcion || '';
        document.getElementById('et_prio').value   = t.prioridad || 'Media';
        document.getElementById('et_cat').value    = t.categoria || 'Soporte';
        document.getElementById('et_estado').value = t.estado || 'Pendiente';
        document.getElementById('et_asig').value   = t.asignado_a || '';
        document.getElementById('et_date').value   = t.fecha_limite || '';
        document.getElementById('et_notas').value  = t.notas_resolucion || '';

        const chkRep = document.getElementById('et_rep');
        const inpFrec = document.getElementById('et_frec');
        const divFrec = document.getElementById('div-et-frecuencia');
        const esRep = Boolean(Number(t.es_repetitiva));
        if (chkRep) chkRep.checked = esRep;
        if (inpFrec) inpFrec.value = t.frecuencia_dias || 30;
        if (divFrec) divFrec.classList.toggle('hidden', !esRep);

        const modal = document.getElementById('modal-editar-tarea');
        if (modal) modal.classList.remove('hidden');
    }

    function cambiarEstadoTarea(id, nuevoEstado) {
        const form = document.getElementById('form-estado-tarea');
        if (!form) return;
        document.getElementById('post_status_id').value = String(parseInt(id, 10) || 0);
        document.getElementById('post_status_val').value = nuevoEstado;
        form.submit();
    }

    function confirmarEliminarTarea(id, titulo) {
        const taskId = parseInt(id, 10) || 0;
        if (taskId <= 0) return;

        const ejecutarBorrado = () => {
            document.getElementById('post_delete_id').value = String(taskId);
            document.getElementById('form-eliminar-tarea').submit();
        };

        if (typeof Swal === 'undefined') {
            ejecutarBorrado();
            return;
        }

        Swal.fire({
            title: '¿Eliminar tarea?',
            text: 'Se eliminará "' + (titulo || 'esta tarea') + '". Esta acción no se puede deshacer.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Sí, eliminar',
            cancelButtonText: 'Cancelar',
            customClass: {
                popup: 'rounded-2xl shadow-xl border border-slate-200',
                title: 'text-xl font-bold text-slate-800',
                htmlContainer: 'text-sm text-slate-500'
            }
        }).then((result) => {
            if (result.isConfirmed) {
                ejecutarBorrado();
            }
        });
    }

    function verDetalleTarea(t) {
        window.currentTareaDet = t;
        document.getElementById('dt_titulo').innerText      = t.titulo || 'Detalle de Tarea';
        document.getElementById('dt_creada').innerText      = 'Creada: ' + (t.fecha_creacion || '--');
        document.getElementById('dt_descripcion').innerText = t.descripcion || 'Sin descripción registrada.';
        document.getElementById('dt_asignado').innerText    = t.asignado_nombre || 'Sin asignar';
        document.getElementById('dt_limite').innerText      = t.fecha_limite || '--';

        const badgeEst = document.getElementById('dt_badge_estado');
        badgeEst.innerText = t.estado || 'Pendiente';
        if (t.estado === 'Completada') {
            badgeEst.className = 'px-3 py-1 rounded-full text-xs font-bold bg-emerald-50 text-emerald-700 border border-emerald-200';
        } else if (t.estado === 'En Progreso') {
            badgeEst.className = 'px-3 py-1 rounded-full text-xs font-bold bg-blue-50 text-blue-700 border border-blue-200';
        } else if (t.estado === 'Vencida') {
            badgeEst.className = 'px-3 py-1 rounded-full text-xs font-bold bg-rose-50 text-rose-700 border border-rose-200';
        } else {
            badgeEst.className = 'px-3 py-1 rounded-full text-xs font-bold bg-amber-50 text-amber-700 border border-amber-200';
        }

        const badgePrio = document.getElementById('dt_badge_prioridad');
        const prio = t.prioridad || 'Media';
        badgePrio.innerText = 'Prioridad: ' + prio;
        if (prio === 'Crítica') {
            badgePrio.className = 'px-2.5 py-1 rounded-full text-xs font-semibold bg-rose-50 text-rose-700 border border-rose-200';
        } else if (prio === 'Alta') {
            badgePrio.className = 'px-2.5 py-1 rounded-full text-xs font-semibold bg-orange-50 text-orange-700 border border-orange-200';
        } else if (prio === 'Baja') {
            badgePrio.className = 'px-2.5 py-1 rounded-full text-xs font-semibold bg-slate-100 text-slate-600 border border-slate-200';
        } else {
            badgePrio.className = 'px-2.5 py-1 rounded-full text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-200';
        }

        document.getElementById('dt_badge_categoria').innerText = t.categoria || 'Soporte';

        const badgeFrec = document.getElementById('dt_badge_frec');
        if (Number(t.es_repetitiva)) {
            badgeFrec.innerText = 'Recurrente cada ' + (parseInt(t.frecuencia_dias, 10) || 30) + ' días';
            badgeFrec.classList.remove('hidden');
        } else {
            badgeFrec.classList.add('hidden');
        }

        const rowComp = document.getElementById('dt_row_completada');
        if (t.fecha_completada) {
            document.getElementById('dt_completada').innerText = t.fecha_completada;
            rowComp.classList.remove('hidden');
        } else {
            rowComp.classList.add('hidden');
        }

        const rowNotas = document.getElementById('dt_row_notas');
        if (t.notas_resolucion) {
            document.getElementById('dt_notas').innerText = t.notas_resolucion;
            rowNotas.classList.remove('hidden');
        } else {
            rowNotas.classList.add('hidden');
        }

        // Botones de acción POST seguros (sin inyectar strings sin sanitizar)
        const actionBtns = document.getElementById('dt_action_btns');
        actionBtns.innerHTML = '';
        const safeId = parseInt(t.id, 10) || 0;

        if (t.estado === 'Completada') {
            const btnReabrir = document.createElement('button');
            btnReabrir.type = 'button';
            btnReabrir.className = 'px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold transition shadow-sm';
            btnReabrir.textContent = 'Reabrir Tarea';
            btnReabrir.onclick = () => cambiarEstadoTarea(safeId, 'Pendiente');
            actionBtns.appendChild(btnReabrir);
        } else {
            if (t.estado === 'Pendiente' || t.estado === 'Vencida') {
                const btnIniciar = document.createElement('button');
                btnIniciar.type = 'button';
                btnIniciar.className = 'px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold transition shadow-sm';
                btnIniciar.textContent = 'Iniciar Tarea';
                btnIniciar.onclick = () => cambiarEstadoTarea(safeId, 'En Progreso');
                actionBtns.appendChild(btnIniciar);
            }
            const btnComp = document.createElement('button');
            btnComp.type = 'button';
            btnComp.className = 'px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition shadow-sm';
            btnComp.textContent = 'Completar Tarea';
            btnComp.onclick = () => cambiarEstadoTarea(safeId, 'Completada');
            actionBtns.appendChild(btnComp);
        }

        const btnCerrar = document.createElement('button');
        btnCerrar.type = 'button';
        btnCerrar.className = 'px-4 py-2 rounded-xl bg-slate-200 hover:bg-slate-300 text-slate-700 text-xs font-bold transition';
        btnCerrar.textContent = 'Cerrar';
        btnCerrar.onclick = () => cerrarModal('modal-detalle-tarea');
        actionBtns.appendChild(btnCerrar);

        document.getElementById('modal-detalle-tarea')?.classList.remove('hidden');
    }

    // ===== FILTROS Y PAGINACIÓN =====
    let paginadorTareas = null;

    function seleccionarKpiEstado(estado) {
        const sel = document.getElementById('filtro_estado');
        if (!sel) return;
        sel.value = (sel.value === estado) ? '' : estado;
        aplicarFiltrosTareas();
    }

    function limpiarFiltrosTareas() {
        ['buscar_tarea', 'filtro_estado', 'filtro_prioridad', 'filtro_categoria'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.value = '';
        });
        toggleClearBtn('buscar_tarea', 'btn_clear_tarea');
        aplicarFiltrosTareas();
    }

    function aplicarFiltrosTareas() {
        const q     = (document.getElementById('buscar_tarea')?.value || '').toLowerCase().trim();
        const est   = document.getElementById('filtro_estado')?.value || '';
        const prio  = document.getElementById('filtro_prioridad')?.value || '';
        const cat   = document.getElementById('filtro_categoria')?.value || '';

        if (window.paginadorTareas) {
            window.paginadorTareas.setFilter(row => {
                const txt   = (row.getAttribute('data-search') || '').toLowerCase();
                const rEst  = row.getAttribute('data-estado') || '';
                const rPrio = row.getAttribute('data-prioridad') || '';
                const rCat  = row.getAttribute('data-categoria') || '';
                return (!q || txt.includes(q))
                    && (!est || rEst === est)
                    && (!prio || rPrio === prio)
                    && (!cat || rCat === cat);
            });
        }
    }

    function initTareasPage() {
        if (typeof TablePaginator !== 'undefined' && document.getElementById('tablaTareas')) {
            paginadorTareas = new TablePaginator({
                table: '#tablaTareas',
                container: '#paginacionTareas',
                itemLabel: 'tareas',
                pageSize: 15,
                counterEl: '#countTareasVisibles'
            });
            window.paginadorTareas = paginadorTareas;
        }
        aplicarFiltrosTareas();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initTareasPage);
    } else {
        initTareasPage();
    }
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
