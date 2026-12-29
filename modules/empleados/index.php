<?php
/**
 * Módulo de Empleados y Alta Consolidada (Onboarding IT)
 * Muestra personal, equipos y cuentas asociadas. Formulario de onboarding.
 */

require_once __DIR__ . '/../../includes/header.php';

$db = Database::getConexion();

// Filtros opcionales recibidos por URL (ej. desde Dashboard o módulo Microsoft 365)
$filtro_sucursal_url_id = isset($_GET['sucursal_id']) ? max(0, (int) $_GET['sucursal_id']) : 0;
$filtro_buscar_url      = isset($_GET['search'])
    ? trim((string) $_GET['search'])
    : (isset($_GET['buscar']) ? trim((string) $_GET['buscar']) : '');

$sql_empleados = "
    SELECT emp.*, s.nombre AS sucursal_nombre, e_corp.nombre AS empresa_nombre,
           (SELECT COUNT(*) FROM asignaciones WHERE empleado_id = emp.id AND fecha_devolucion IS NULL) AS cant_equipos,
           (SELECT GROUP_CONCAT(CONCAT(eq.id, ':', eq.tipo, ' - ', eq.marca, ' ', eq.modelo, ' (S/N: ', eq.service_tag_sn, ')') SEPARATOR '|') 
            FROM asignaciones a JOIN equipos eq ON a.equipo_id = eq.id 
            WHERE a.empleado_id = emp.id AND a.fecha_devolucion IS NULL) AS equipos_activos,
           (SELECT GROUP_CONCAT(CONCAT(eq.tipo, ' - ', eq.marca, ' ', eq.modelo, ' (S/N: ', eq.service_tag_sn, ')') SEPARATOR ', ')
            FROM asignaciones a 
            JOIN equipos eq ON a.equipo_id = eq.id 
            WHERE a.empleado_id = emp.id AND a.fecha_devolucion IS NULL) AS equipo_vinculado,
           (SELECT id FROM cuentas_m365 WHERE empleado_id = emp.id AND estado = 'Activa' LIMIT 1) AS m365_id,
           (SELECT correo FROM cuentas_m365 WHERE empleado_id = emp.id AND estado = 'Activa' LIMIT 1) AS correo_m365,
           (SELECT licencia_tipo FROM cuentas_m365 WHERE empleado_id = emp.id AND estado = 'Activa' LIMIT 1) AS licencia_m365,
           (SELECT (password_cifrado IS NOT NULL AND password_cifrado != '') FROM cuentas_m365 WHERE empleado_id = emp.id AND estado = 'Activa' LIMIT 1) AS tiene_m365_pass,
           (SELECT fecha_inicializacion FROM cuentas_m365 WHERE empleado_id = emp.id AND estado = 'Activa' LIMIT 1) AS m365_fecha_init,
           (SELECT ciclo_facturacion FROM cuentas_m365 WHERE empleado_id = emp.id AND estado = 'Activa' LIMIT 1) AS m365_ciclo,
           (SELECT fecha_proximo_pago FROM cuentas_m365 WHERE empleado_id = emp.id AND estado = 'Activa' LIMIT 1) AS m365_proximo_pago,
           (SELECT estado FROM cuentas_m365 WHERE empleado_id = emp.id AND estado = 'Activa' LIMIT 1) AS m365_estado,
           (SELECT id FROM credenciales_personales WHERE empleado_id = emp.id AND tipo = 'PC PIN' LIMIT 1) AS pc_pin_cred_id,
           (SELECT (password_cifrado IS NOT NULL AND password_cifrado != '') FROM credenciales_personales WHERE empleado_id = emp.id AND tipo = 'PC PIN' LIMIT 1) AS tiene_pin,
           (SELECT id FROM credenciales_personales WHERE empleado_id = emp.id AND tipo = 'Pass AG' LIMIT 1) AS ag_cred_id,
           (SELECT (password_cifrado IS NOT NULL AND password_cifrado != '') FROM credenciales_personales WHERE empleado_id = emp.id AND tipo = 'Pass AG' LIMIT 1) AS tiene_ag_pass,
           (SELECT id FROM credenciales_personales WHERE empleado_id = emp.id AND tipo = 'Gmail' LIMIT 1) AS gmail_cred_id,
           (SELECT usuario FROM credenciales_personales WHERE empleado_id = emp.id AND tipo = 'Gmail' LIMIT 1) AS correo_gmail,
           (SELECT (password_cifrado IS NOT NULL AND password_cifrado != '') FROM credenciales_personales WHERE empleado_id = emp.id AND tipo = 'Gmail' LIMIT 1) AS tiene_gmail_pass
    FROM empleados emp
    JOIN sucursales s ON emp.sucursal_id = s.id
    JOIN empresas e_corp ON s.empresa_id = e_corp.id
    WHERE emp.estado = 'Activo'
    ORDER BY emp.nombre ASC
";
$empleados = $db->query($sql_empleados)->fetchAll(PDO::FETCH_ASSOC);

// Cargar todos los equipos asignados con sus especificaciones de hardware (sin hashes cifrados)
$equipos_asignados_db = $db->query("
    SELECT a.empleado_id, eq.id, eq.tipo, eq.marca, eq.modelo, eq.service_tag_sn, eq.procesador, eq.ram, eq.disco, eq.ip_direccion,
           ce.id AS cred_eq_id, ce.usuario_local,
           (ce.password_cifrado IS NOT NULL AND ce.password_cifrado != '') AS tiene_password,
           (ce.clave_bitlocker IS NOT NULL AND ce.clave_bitlocker != '') AS tiene_bitlocker,
           ce.notas_acceso
    FROM asignaciones a
    JOIN equipos eq ON a.equipo_id = eq.id
    LEFT JOIN credenciales_equipos ce ON ce.equipo_id = eq.id
    WHERE a.fecha_devolucion IS NULL
")->fetchAll(PDO::FETCH_ASSOC);

$equipos_por_empleado = [];
foreach ($equipos_asignados_db as $eqItem) {
    $eqItem['tiene_password']  = (bool) ($eqItem['tiene_password'] ?? false);
    $eqItem['tiene_bitlocker'] = (bool) ($eqItem['tiene_bitlocker'] ?? false);
    unset($eqItem['password_cifrado'], $eqItem['eq_pass_cifrado'], $eqItem['clave_bitlocker']);
    $equipos_por_empleado[$eqItem['empleado_id']][] = $eqItem;
}

foreach ($empleados as &$eRow) {
    $eRow['tiene_pin']        = (bool) ($eRow['tiene_pin'] ?? false);
    $eRow['tiene_gmail_pass'] = (bool) ($eRow['tiene_gmail_pass'] ?? false);
    $eRow['tiene_ag_pass']    = (bool) ($eRow['tiene_ag_pass'] ?? false);
    $eRow['tiene_m365_pass']  = (bool) ($eRow['tiene_m365_pass'] ?? false);
    unset(
        $eRow['password_cifrado'],
        $eRow['m365_pass_cifrado'],
        $eRow['pc_pin_cifrado'],
        $eRow['pass_ag_cifrado'],
        $eRow['password_gmail_cifrado']
    );
    $eRow['equipos_lista'] = $equipos_por_empleado[$eRow['id']] ?? [];
}
unset($eRow);

// 2. Cargar catálogos agrupados por Empresa para los filtros
$empresas = $db->query("SELECT * FROM empresas ORDER BY nombre")->fetchAll();
$sucursales_raw = $db->query("
    SELECT s.*, e.nombre AS empresa_nombre 
    FROM sucursales s 
    JOIN empresas e ON s.empresa_id = e.id 
    ORDER BY e.nombre, s.nombre
")->fetchAll();
$sucursales = $sucursales_raw;
$equipos_disponibles = $db->query("SELECT id, tipo, marca, modelo, service_tag_sn FROM equipos WHERE estado = 'Disponible' ORDER BY tipo, marca")->fetchAll();
$m365_disponibles = $db->query("SELECT id, correo, licencia_tipo FROM cuentas_m365 WHERE estado = 'Activa' AND (empleado_id IS NULL OR empleado_id = 0) ORDER BY correo")->fetchAll();
$list_deptos = $db->query("SELECT DISTINCT departamento FROM empleados WHERE departamento IS NOT NULL AND departamento != '' ORDER BY departamento")->fetchAll(PDO::FETCH_COLUMN);
?>

<div class="space-y-6">
    <!-- Encabezado de Página -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h2 class="text-xl font-bold text-slate-900 tracking-tight">Colaboradores & Onboarding IT</h2>
            <p class="text-slate-500 text-xs">Directorio de personal, vinculación de hardware y cuentas corporativas.
            </p>
        </div>
        <div>
            <button onclick="abrirModal('modal-onboarding')"
                class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold text-xs shadow-xs flex items-center gap-2 transition duration-150">
                <i class="fa-solid fa-user-plus text-xs"></i> Iniciar Onboarding IT
            </button>
        </div>
    </div>

    <!-- PANEL DE FILTROS ROBUSTO DE NIVELES ORGANIZACIONALES -->
    <div class="bg-white p-5 rounded-2xl shadow-xs border border-slate-200/80 space-y-4">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100">
            <h3 class="text-xs font-bold uppercase tracking-wider text-slate-700 flex items-center gap-2">
                <i class="fa-solid fa-filter text-blue-600 text-xs"></i> Filtros por Empresa, Sucursal y Área
            </h3>
            <button onclick="limpiarFiltros()"
                class="text-xs text-rose-500 hover:text-rose-700 font-semibold flex items-center gap-1 transition">
                <i class="fa-solid fa-arrow-rotate-left"></i> Limpiar Filtros
            </button>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
            <!-- 1. Buscador General por Texto -->
            <div class="lg:col-span-1 relative">
                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Buscador
                    General</label>
                <div class="relative flex items-center">
                    <i
                        class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs pointer-events-none"></i>
                    <input type="text" id="filterText"
                        value="<?= htmlspecialchars($filtro_buscar_url, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                        oninput="toggleClearBtn('filterText', 'btn_clear_empleado'); aplicarFiltros();"
                        onkeydown="if(event.key === 'Escape'){ limpiarBuscador('filterText', 'btn_clear_empleado', aplicarFiltros); }"
                        placeholder="Nombre, serial..."
                        class="w-full pl-8 pr-9 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-800 font-medium focus:outline-none focus:border-blue-500 focus:bg-white transition">
                    <button type="button" id="btn_clear_empleado"
                        onclick="limpiarBuscador('filterText', 'btn_clear_empleado', aplicarFiltros)"
                        class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 hover:bg-slate-200/60 p-1 rounded-full transition-all duration-200 hidden items-center justify-center cursor-pointer"
                        title="Limpiar búsqueda">
                        <i class="fa-solid fa-circle-xmark text-sm"></i>
                    </button>
                </div>
            </div>

            <!-- 2. Filtro por Empresa -->
            <div>
                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Empresa</label>
                <select id="filterEmpresa" onchange="aplicarFiltros()"
                    class="w-full px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 transition">
                    <option value="">-- Todas las Empresas --</option>
                    <?php foreach ($empresas as $emp_c): ?>
                        <option value="<?= htmlspecialchars($emp_c['nombre']) ?>"><?= htmlspecialchars($emp_c['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- 3. Filtro por Sucursal (Agrupado en Optgroup sin duplicados) -->
            <div>
                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Sucursal /
                    Sede</label>
                <select id="filterSucursal" onchange="aplicarFiltros()"
                    class="w-full px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 transition">
                    <option value="">-- Todas las Sucursales --</option>
                    <?php
                    $curr_emp = '';
                    foreach ($sucursales_raw as $suc):
                        if ($suc['empresa_nombre'] !== $curr_emp):
                            if ($curr_emp !== '')
                                echo '</optgroup>';
                            $curr_emp = $suc['empresa_nombre'];
                            echo '<optgroup label="' . htmlspecialchars($curr_emp) . '">';
                        endif;
                        ?>
                        <option value="<?= htmlspecialchars($suc['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                            data-sucursal-id="<?= (int) $suc['id'] ?>"
                            data-empresa="<?= htmlspecialchars($suc['empresa_nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                            <?= ($filtro_sucursal_url_id > 0 && (int) $suc['id'] === $filtro_sucursal_url_id) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($suc['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                        </option>
                    <?php endforeach;
                    if ($curr_emp !== '')
                        echo '</optgroup>';
                    ?>
                </select>
            </div>

            <!-- 4. Filtro por Departamento -->
            <div>
                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Área /
                    Departamento</label>
                <select id="filterDepto" onchange="aplicarFiltros()"
                    class="w-full px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 transition">
                    <option value="">-- Todos los Departamentos --</option>
                    <?php foreach ($list_deptos as $dep): ?>
                        <option value="<?= htmlspecialchars($dep) ?>"><?= htmlspecialchars($dep) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- 5. Filtro por Estado de Recursos -->
            <div>
                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Recursos
                    Vinculados</label>
                <select id="filterRecursos" onchange="aplicarFiltros()"
                    class="w-full px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 transition">
                    <option value="">-- Todos los Recursos --</option>
                    <option value="con_equipo">Con Equipo Asignado</option>
                    <option value="sin_equipo">Sin Equipo Asignado</option>
                    <option value="con_m365">Con Cuenta M365</option>
                    <option value="sin_m365">Sin Cuenta M365</option>
                </select>
            </div>
        </div>

        <!-- Indicador Contador -->
        <div class="flex items-center justify-between text-xs text-slate-500 pt-2 border-t border-slate-100">
            <span>Mostrando <strong id="countVisibles" class="text-blue-600 font-bold"><?= count($empleados) ?></strong>
                de <strong class="text-slate-800"><?= count($empleados) ?></strong> colaboradores</span>
        </div>
    </div>

    <!-- Tabla General de Personal y Recursos -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left modern-table text-xs" id="tablaEmpleados">
                <thead>
                    <tr>
                        <th class="py-3 px-4 font-semibold text-slate-600">Colaborador</th>
                        <th class="py-3 px-4 font-semibold text-slate-600">Cargo / Área</th>
                        <th class="py-3 px-4 font-semibold text-slate-600">Sucursal</th>
                        <th class="py-3 px-4 font-semibold text-slate-600">Equipo Vinculado</th>
                        <th class="py-3 px-4 font-semibold text-slate-600">Cuenta M365 Activa</th>
                        <th class="py-3 px-4 text-center font-semibold text-slate-600">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($empleados)): ?>
                        <tr>
                            <td colspan="6" class="text-center py-10 text-slate-400">
                                No se encontraron colaboradores registrados en el sistema.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($empleados as $emp):
                            $empJson = json_encode($emp, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                        ?>
                            <tr class="hover:bg-blue-50/30 cursor-pointer transition border-b border-slate-100 group"
                                data-search="<?= htmlspecialchars(strtolower($emp['nombre'] . ' ' . ($emp['cargo'] ?? '') . ' ' . ($emp['departamento'] ?? '') . ' ' . $emp['empresa_nombre'] . ' ' . $emp['sucursal_nombre'] . ' ' . ($emp['equipo_vinculado'] ?? '') . ' ' . ($emp['correo_m365'] ?? ''))) ?>"
                                data-empresa="<?= htmlspecialchars(strtolower($emp['empresa_nombre'])) ?>"
                                data-sucursal="<?= htmlspecialchars(strtolower($emp['sucursal_nombre'])) ?>"
                                data-depto="<?= htmlspecialchars(strtolower($emp['departamento'] ?? '')) ?>"
                                data-equipos="<?= (int) $emp['cant_equipos'] ?>"
                                data-m365="<?= !empty($emp['correo_m365']) ? 'true' : 'false' ?>"
                                data-action="call-json"
                                data-fn="verFicha360"
                                data-payload='<?= $empJson ?>'>
                                <td
                                    class="py-3.5 px-4 font-semibold text-slate-800 group-hover:text-blue-600 transition flex items-center gap-2.5">
                                    <div
                                        class="h-8 w-8 rounded-lg bg-blue-50 border border-blue-200 text-blue-600 flex items-center justify-center text-xs font-bold shrink-0">
                                        <?= strtoupper(substr($emp['nombre'], 0, 1)) ?>
                                    </div>
                                    <span class="truncate"><?= htmlspecialchars($emp['nombre']) ?></span>
                                </td>
                                <td class="py-3.5 px-4 text-xs text-slate-600">
                                    <div class="font-semibold text-slate-800"><?= htmlspecialchars($emp['cargo']) ?></div>
                                    <span
                                        class="text-[11px] text-slate-400"><?= htmlspecialchars($emp['departamento']) ?></span>
                                </td>
                                <td class="py-3.5 px-4 text-xs font-medium text-slate-600">
                                    <?= htmlspecialchars($emp['sucursal_nombre']) ?>
                                </td>
                                <td class="py-3.5 px-4 text-xs">
                                    <?php if ($emp['cant_equipos'] > 0): ?>
                                        <div class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-blue-50 border border-blue-200/80 text-blue-700 font-semibold text-[11px]"
                                            title="<?= htmlspecialchars($emp['equipo_vinculado']) ?>">
                                            <i class="fa-solid fa-laptop text-blue-600 text-[10px] shrink-0"></i>
                                            <span><?= $emp['cant_equipos'] ?>
                                                <?= $emp['cant_equipos'] == 1 ? 'Equipo' : 'Equipos' ?></span>
                                        </div>
                                    <?php else: ?>
                                        <a href="../equipos/index.php" onclick="event.stopPropagation();"
                                            class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-slate-50 border border-slate-200 text-slate-400 hover:text-slate-600 text-[11px]">
                                            <i class="fa-solid fa-link-slash text-[10px] shrink-0"></i>
                                            <span>Sin equipos</span>
                                        </a>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 text-xs">
                                    <?php if (!empty($emp['correo_m365'])): ?>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-blue-50 text-blue-700 border border-blue-200/80 font-semibold text-[11px] max-w-[230px]"
                                            title="<?= htmlspecialchars($emp['correo_m365'] . (!empty($emp['licencia_m365']) ? ' · ' . $emp['licencia_m365'] : ''), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                                            <i class="fa-solid fa-cloud text-blue-500 text-[10px] shrink-0"></i>
                                            <span class="truncate"><?= htmlspecialchars($emp['correo_m365'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></span>
                                        </span>
                                    <?php else: ?>
                                        <a href="../credenciales/index.php?tab=m365" onclick="event.stopPropagation();"
                                            class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200/80 text-slate-500 border border-slate-200 font-medium text-[11px] transition">
                                            <i class="fa-solid fa-link-slash text-[10px] shrink-0"></i>
                                            <span>Sin M365</span>
                                        </a>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 text-center">
                                    <div class="flex items-center justify-center gap-1.5" onclick="event.stopPropagation();">
                                        <!-- Ver Ficha 360° Integral -->
                                        <button type="button"
                                            data-action="call-json"
                                            data-stop-propagation="1"
                                            data-fn="verFicha360"
                                            data-payload='<?= $empJson ?>'
                                            class="h-8 w-8 rounded-lg bg-slate-50 hover:bg-blue-50 border border-slate-200/70 hover:border-blue-200 flex items-center justify-center text-slate-500 hover:text-blue-600 transition"
                                            title="Ficha 360° Integral">
                                            <i class="fa-solid fa-id-card text-xs"></i>
                                        </button>
                                        <!-- Editar Empleado -->
                                        <button type="button"
                                            data-action="call-json"
                                            data-stop-propagation="1"
                                            data-fn="abrirEditarEmpleado"
                                            data-payload='<?= $empJson ?>'
                                            class="h-8 w-8 rounded-lg bg-slate-50 hover:bg-slate-100 border border-slate-200/70 flex items-center justify-center text-slate-500 hover:text-slate-800 transition"
                                            title="Editar Colaborador">
                                            <i class="fa-solid fa-pen text-xs"></i>
                                        </button>
                                        <!-- Dar de Baja -->
                                        <button type="button"
                                            data-action="confirm-baja-empleado"
                                            data-stop-propagation="1"
                                            data-id="<?= (int) $emp['id'] ?>"
                                            class="h-8 w-8 rounded-lg bg-rose-50 hover:bg-rose-100 border border-rose-200/80 flex items-center justify-center text-rose-600 hover:text-rose-700 transition"
                                            title="Dar de Baja Colaborador">
                                            <i class="fa-solid fa-user-minus text-xs"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <!-- Paginación de Colaboradores -->
        <div id="paginacionEmpleados"></div>
    </div>
</div>

<!-- ========================================================
     MODAL DE ALTA CONSOLIDADA (ONBOARDING IT - WIZARD 4 TABS)
     ======================================================== -->
<div id="modal-onboarding"
    class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-50 flex items-center justify-center hidden p-4">
    <div
        class="bg-white border border-slate-200 rounded-3xl w-full max-w-2xl overflow-hidden shadow-2xl animate-fade-in flex flex-col max-h-[90vh]">

        <!-- Encabezado Verde -->
        <div class="px-6 py-5 bg-gradient-to-r from-emerald-50 via-emerald-50/70 to-teal-50/40 border-b border-emerald-200/80 flex items-center justify-between shrink-0">
            <div class="flex items-center gap-3">
                <div class="h-10 w-10 rounded-xl bg-emerald-100 border border-emerald-200 text-emerald-600 flex items-center justify-center text-base">
                    <i class="fa-solid fa-user-check"></i>
                </div>
                <div>
                    <h3 class="font-bold text-slate-800 text-base">Registrar Onboarding de Colaborador</h3>
                    <p class="text-[11px] text-slate-500">Completa los datos personales y opcionalmente vincula equipo, licencia o credenciales.</p>
                </div>
            </div>
            <button type="button" onclick="cerrarModal('modal-onboarding')"
                class="h-8 w-8 rounded-full hover:bg-emerald-100 text-slate-400 hover:text-slate-700 flex items-center justify-center transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <!-- Barra de Pestañas (Wizard de Pasos) -->
        <div class="px-6 pt-4 pb-3 bg-slate-50/80 border-b border-slate-200/80 shrink-0">
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2" role="tablist">
                <button type="button" id="onb-tab-1" onclick="switchOnboardingTab(1)"
                    class="onb-tab-btn px-3 py-2 rounded-xl text-xs font-bold transition flex flex-col items-center justify-center gap-0.5 border border-emerald-600 bg-emerald-600 text-white shadow-xs">
                    <span class="flex items-center gap-1.5"><i class="fa-solid fa-user text-[10px]"></i> 1. Datos Personales</span>
                    <span class="text-[10px] font-medium opacity-90">Obligatorio</span>
                </button>
                <button type="button" id="onb-tab-2" onclick="switchOnboardingTab(2)"
                    class="onb-tab-btn px-3 py-2 rounded-xl text-xs font-semibold transition flex flex-col items-center justify-center gap-0.5 border border-slate-200 bg-white text-slate-600 hover:bg-slate-100">
                    <span class="flex items-center gap-1.5"><i class="fa-solid fa-laptop text-[10px] text-blue-500"></i> 2. Equipo</span>
                    <span class="text-[10px] font-normal text-slate-400">(Opcional)</span>
                </button>
                <button type="button" id="onb-tab-3" onclick="switchOnboardingTab(3)"
                    class="onb-tab-btn px-3 py-2 rounded-xl text-xs font-semibold transition flex flex-col items-center justify-center gap-0.5 border border-slate-200 bg-white text-slate-600 hover:bg-slate-100">
                    <span class="flex items-center gap-1.5"><i class="fa-solid fa-cloud text-[10px] text-sky-500"></i> 3. M365</span>
                    <span class="text-[10px] font-normal text-slate-400">(Opcional)</span>
                </button>
                <button type="button" id="onb-tab-4" onclick="switchOnboardingTab(4)"
                    class="onb-tab-btn px-3 py-2 rounded-xl text-xs font-semibold transition flex flex-col items-center justify-center gap-0.5 border border-slate-200 bg-white text-slate-600 hover:bg-slate-100">
                    <span class="flex items-center gap-1.5"><i class="fa-solid fa-key text-[10px] text-amber-500"></i> 4. Credenciales</span>
                    <span class="text-[10px] font-normal text-slate-400">(Opcional)</span>
                </button>
            </div>
        </div>

        <form id="form-onboarding" novalidate autocomplete="off" action="guardar.php?action=onboard" method="POST"
            onsubmit="return validarOnboardingForm(this)"
            class="flex flex-col flex-1 overflow-hidden">
            <?= csrf_field() ?>

            <!-- Cuerpo de Pestañas (Scrollable) -->
            <div class="p-6 overflow-y-auto flex-1 min-h-[270px]">

                <!-- PANEL 1: DATOS PERSONALES (OBLIGATORIO) -->
                <div id="onb-panel-1" class="onb-panel space-y-4">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label for="emp_nombre"
                                class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Nombre
                                Completo <span class="text-rose-500">*</span></label>
                            <input type="text" name="nombre" id="emp_nombre" required placeholder="Juan Pérez Alvarado"
                                class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-emerald-500 focus:bg-white focus:ring-1 focus:ring-emerald-400 transition">
                        </div>
                        <div>
                            <label for="emp_suc"
                                class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Sucursal <span class="text-rose-500">*</span></label>
                            <select autocomplete="off" name="sucursal_id" id="emp_suc" required
                                class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-emerald-500 focus:bg-white focus:ring-1 focus:ring-emerald-400 transition">
                                <option value="" disabled selected>Selecciona sucursal...</option>
                                <?php
                                $cur_emp = "";
                                foreach ($sucursales as $s):
                                    if ($s["empresa_nombre"] !== $cur_emp):
                                        if ($cur_emp !== "")
                                            echo "</optgroup>";
                                        $cur_emp = $s["empresa_nombre"];
                                        ?>
                                        <optgroup label="<?= htmlspecialchars($cur_emp) ?>">
                                        <?php endif; ?>
                                        <option value="<?= $s["id"] ?>"><?= htmlspecialchars($s["nombre"]) ?></option>
                                    <?php endforeach; ?>
                                    <?php if ($cur_emp !== "")
                                        echo "</optgroup>"; ?>
                                    <option value="NEW_SUC" class="font-bold text-blue-600 bg-blue-50">+ Agregar nueva
                                        sucursal...</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label for="emp_cargo"
                                class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Cargo /
                                Puesto <span class="text-rose-500">*</span></label>
                            <input type="text" name="cargo" id="emp_cargo" required placeholder="Analista de Crédito"
                                class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-emerald-500 focus:bg-white focus:ring-1 focus:ring-emerald-400 transition">
                        </div>
                        <div>
                            <label for="emp_depto"
                                class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Departamento <span class="text-rose-500">*</span></label>
                            <select autocomplete="off" name="departamento" id="emp_depto" required
                                class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-emerald-500 focus:bg-white focus:ring-1 focus:ring-emerald-400 transition">
                                <option value="" disabled selected>Selecciona departamento...</option>
                                <option value="Gerencia">Gerencia</option>
                                <option value="Administración">Administración</option>
                                <option value="IT">IT</option>
                                <option value="Ventas">Ventas</option>
                                <option value="Logística">Logística</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- PANEL 2: EQUIPO DE INVENTARIO (OPCIONAL) -->
                <div id="onb-panel-2" class="onb-panel hidden space-y-4">
                    <div class="flex items-center gap-2 bg-blue-50/70 border border-blue-200/70 rounded-xl px-3.5 py-2.5 text-xs text-slate-600">
                        <i class="fa-solid fa-laptop text-blue-500 shrink-0"></i>
                        <span><strong>Opcional:</strong> Selecciona un equipo disponible si ya vas a asignarle hardware al colaborador. Si no, puedes guardar directamente.</span>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label for="onb_eq"
                                class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Equipo
                                Disponible</label>
                            <select autocomplete="off" name="equipo_id" id="onb_eq"
                                class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                                <option value="">-- Sin asignar equipo por ahora --</option>
                                <?php foreach ($equipos_disponibles as $eq): ?>
                                    <option value="<?= $eq['id'] ?>">
                                        <?= htmlspecialchars("[{$eq['tipo']}] {$eq['marca']} {$eq['modelo']} ({$eq['service_tag_sn']})") ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="onb_eq_cond"
                                class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Condición
                                de Entrega</label>
                            <input type="text" name="condicion_entrega" id="onb_eq_cond"
                                placeholder="Ej: Cargador original, estuche, mouse."
                                class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        </div>
                    </div>
                </div>

                <!-- PANEL 3: CUENTA MICROSOFT 365 (OPCIONAL) -->
                <div id="onb-panel-3" class="onb-panel hidden space-y-4">
                    <div class="flex items-center gap-2 bg-sky-50/70 border border-sky-200/70 rounded-xl px-3.5 py-2.5 text-xs text-slate-600">
                        <i class="fa-solid fa-cloud text-sky-500 shrink-0"></i>
                        <span><strong>Opcional:</strong> Llena estos campos solo si deseas crear una licencia Microsoft 365 nueva durante el alta.</span>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div>
                            <label for="onb_m_correo"
                                class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Correo
                                Corporativo</label>
                            <input type="email" name="m365_correo" id="onb_m_correo" placeholder="correo@empresa.com.ni"
                                class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-emerald-500 focus:bg-white transition">
                        </div>
                        <div>
                            <label for="onb_m_lic"
                                class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Tipo de
                                Licencia</label>
                            <select autocomplete="off" name="m365_licencia" id="onb_m_lic"
                                class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-emerald-500 focus:bg-white transition">
                                <option value="Microsoft 365 Business Basic">M365 Business Basic</option>
                                <option value="Microsoft 365 Business Standard" selected>M365 Business Standard</option>
                                <option value="Microsoft 365 Business Premium">M365 Business Premium</option>
                                <option value="Exchange Online Plan 1">Exchange Online Plan 1</option>
                            </select>
                        </div>
                        <div>
                            <label for="onb_m_pass"
                                class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Contraseña
                                de Correo</label>
                            <input type="password" name="m365_password" id="onb_m_pass"
                                placeholder="Contraseña de la cuenta"
                                class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-emerald-500 focus:bg-white transition">
                        </div>
                    </div>
                    <!-- Fecha de inicialización automática (hoy) -->
                    <input type="hidden" name="m365_fecha_init" value="<?= date('Y-m-d') ?>">
                    <input type="hidden" name="m365_ciclo" value="Mensual">
                </div>

                <!-- PANEL 4: CREDENCIALES PERSONALES (OPCIONAL) -->
                <div id="onb-panel-4" class="onb-panel hidden space-y-4">
                    <div class="flex items-center gap-2 bg-amber-50/70 border border-amber-200/70 rounded-xl px-3.5 py-2.5 text-xs text-slate-600">
                        <i class="fa-solid fa-key text-amber-500 shrink-0"></i>
                        <span><strong>Opcional:</strong> Registra aquí correo Gmail, PIN de Windows o contraseña del sistema AG si corresponde.</span>
                    </div>

                    <!-- Gmail -->
                    <div>
                        <p class="text-[11px] font-bold text-rose-500 uppercase tracking-wider flex items-center gap-1.5 mb-2">
                            <i class="fa-brands fa-google"></i> Gmail
                        </p>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label for="onb_gmail"
                                    class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Correo
                                    Gmail</label>
                                <input type="email" name="correo_gmail" id="onb_gmail"
                                    placeholder="colaborador@gmail.com"
                                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-amber-500 focus:bg-white transition">
                            </div>
                            <div>
                                <label for="onb_pass_gmail"
                                    class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Contraseña
                                    Gmail</label>
                                <input type="password" name="pass_gmail" id="onb_pass_gmail"
                                    placeholder="Contraseña de Gmail"
                                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-amber-500 focus:bg-white transition">
                            </div>
                        </div>
                    </div>

                    <!-- PC / AG -->
                    <div class="pt-1 border-t border-slate-100">
                        <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wider flex items-center gap-1.5 mb-2">
                            <i class="fa-solid fa-computer"></i> Acceso PC y Sistema AG
                        </p>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label for="onb_pc_pin"
                                    class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">PIN
                                    de PC</label>
                                <input type="password" name="pc_pin" id="onb_pc_pin"
                                    placeholder="PIN numérico de Windows"
                                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-amber-500 focus:bg-white transition">
                            </div>
                            <div>
                                <label for="onb_pass_ag"
                                    class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1.5">Contraseña
                                    AG / Sistema</label>
                                <input type="password" name="pass_ag" id="onb_pass_ag"
                                    placeholder="Contraseña del sistema AG"
                                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-amber-500 focus:bg-white transition">
                            </div>
                        </div>
                    </div>
                </div>

            </div>

            <!-- Footer Fijo (Siempre visible en cualquier pestaña) -->
            <div class="px-6 py-4 bg-slate-50 border-t border-slate-200 flex items-center gap-3 shrink-0">
                <button type="button" onclick="cerrarModal('modal-onboarding')"
                    class="flex-1 py-3 rounded-xl bg-white hover:bg-slate-100 text-slate-700 font-semibold text-sm border border-slate-200 transition">
                    Cancelar
                </button>
                <button type="submit"
                    class="flex-1 py-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-sm tracking-wide shadow-md shadow-emerald-600/20 flex items-center justify-center gap-2 transition">
                    <i class="fa-solid fa-check"></i> Completar Onboarding IT
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    const onbTabIconColors = { 1: 'text-emerald-600', 2: 'text-blue-500', 3: 'text-sky-500', 4: 'text-amber-500' };

    function switchOnboardingTab(step) {
        for (let i = 1; i <= 4; i++) {
            const panel = document.getElementById('onb-panel-' + i);
            const btn   = document.getElementById('onb-tab-' + i);
            if (!panel || !btn) continue;
            const icon = btn.querySelector('i');
            const sub  = btn.querySelector('span:last-child');

            if (i === step) {
                panel.classList.remove('hidden');
                btn.className = 'onb-tab-btn px-3 py-2 rounded-xl text-xs font-bold transition flex flex-col items-center justify-center gap-0.5 border border-emerald-600 bg-emerald-600 text-white shadow-xs';
                if (sub) sub.className = 'text-[10px] font-medium opacity-90';
                if (icon) icon.className = icon.className.replace(/text-[a-z]+-\d+|text-white/g, '').trim() + ' text-white';
            } else {
                panel.classList.add('hidden');
                btn.className = 'onb-tab-btn px-3 py-2 rounded-xl text-xs font-semibold transition flex flex-col items-center justify-center gap-0.5 border border-slate-200 bg-white text-slate-600 hover:bg-slate-100';
                if (sub) sub.className = 'text-[10px] font-normal text-slate-400';
                if (icon) icon.className = icon.className.replace(/text-[a-z]+-\d+|text-white/g, '').trim() + ' ' + (onbTabIconColors[i] || 'text-slate-400');
            }
        }
    }

    function validarOnboardingForm(form) {
        const requiredIds = ['emp_nombre', 'emp_suc', 'emp_cargo', 'emp_depto'];
        for (const id of requiredIds) {
            const el = document.getElementById(id);
            if (el && !el.value.trim()) {
                switchOnboardingTab(1);
                setTimeout(() => {
                    el.focus();
                    if (typeof el.reportValidity === 'function') el.reportValidity();
                }, 30);
                return false;
            }
        }
        // Validar formato de correos opcionales si el usuario escribió alguno
        const optionalEmails = [
            { id: 'onb_m_correo', tab: 3 },
            { id: 'onb_gmail', tab: 4 }
        ];
        for (const item of optionalEmails) {
            const el = document.getElementById(item.id);
            if (el && el.value.trim() && !el.checkValidity()) {
                switchOnboardingTab(item.tab);
                setTimeout(() => {
                    el.focus();
                    el.reportValidity();
                }, 30);
                return false;
            }
        }
        return true;
    }
</script>

<script>
    function abrirModal(id) {
        const modal = document.getElementById(id);
        if (!modal) return;
        const isEditOrDetail = id.includes('edit') || id.includes('det') || id.includes('ficha') || id.includes('baja');
        if (!isEditOrDetail) {
            modal.querySelectorAll('form').forEach(function (f) { f.reset(); });
            modal.querySelectorAll('select').forEach(function (s) {
                if (!s.closest('form')) s.selectedIndex = 0;
            });
            if (id === 'modal-onboarding') {
                switchOnboardingTab(1);
            }
        }
        modal.classList.remove('hidden');
    }

    function cerrarModal(id) {
        const modal = document.getElementById(id);
        if (modal) modal.classList.add('hidden');
    }

    const equiposDisponibles = <?= json_encode($equipos_disponibles, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const m365Disponibles = <?= json_encode($m365_disponibles, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    function abrirEditarEmpleado(emp) {
        document.getElementById('edit_emp_id').value = emp.id || '';
        document.getElementById('edit_emp_nombre').value = emp.nombre || '';
        document.getElementById('edit_emp_cargo').value = emp.cargo || '';
        document.getElementById('edit_emp_departamento').value = emp.departamento || '';
        document.getElementById('edit_emp_sucursal').value = emp.sucursal_id || '';

        // Popular credenciales personales de forma segura (dejar vacío mantiene la contraseña actual en BD)
        document.getElementById('edit_emp_pin').value = '';
        document.getElementById('edit_emp_pin').placeholder = emp.tiene_pin ? '(Sin cambios - protegido)' : 'Ej: 1234 o N/A';
        document.getElementById('edit_emp_pass_ag').value = '';
        document.getElementById('edit_emp_pass_ag').placeholder = emp.tiene_ag_pass ? '(Sin cambios - protegida)' : 'Ej: Vmaster#2026';
        document.getElementById('edit_emp_gmail').value = emp.correo_gmail || '';
        document.getElementById('edit_emp_pass_gmail').value = '';
        document.getElementById('edit_emp_pass_gmail').placeholder = emp.tiene_gmail_pass ? '(Sin cambios - protegida)' : 'Ej: Password123!';

        // Popular equipos actualmente asignados
        const eqContainer = document.getElementById('edit_emp_equipos_actuales_container');
        if (eqContainer) {
            eqContainer.innerHTML = '';
            const eqActivosStr = emp.equipos_activos || '';
            const eqActivos = eqActivosStr ? eqActivosStr.split('|').map(item => {
                const idx = item.indexOf(':');
                if (idx === -1) return { id: '', desc: item };
                return { id: item.substring(0, idx), desc: item.substring(idx + 1) };
            }) : [];

            if (eqActivos.length === 0) {
                eqContainer.innerHTML = '<span class="text-xs text-slate-400 font-medium italic block py-1">Sin equipos vinculados actualmente.</span>';
            } else {
                eqActivos.forEach(eq => {
                    const label = document.createElement('label');
                    label.className = "flex items-center gap-2 text-xs font-semibold text-slate-700 bg-slate-100 border border-slate-200 rounded-xl p-2.5 cursor-pointer hover:bg-slate-200 transition";

                    const chk = document.createElement('input');
                    chk.type = 'checkbox';
                    chk.name = 'desasignar_equipos[]';
                    chk.value = eq.id;
                    chk.className = 'h-4 w-4 text-rose-500 focus:ring-rose-400 rounded border-gray-300';

                    const spanMark = document.createElement('span');
                    spanMark.className = 'text-rose-600 font-bold';
                    spanMark.innerText = '[Marcar para Desasignar]';

                    const spanDesc = document.createElement('span');
                    spanDesc.className = 'text-slate-600 font-mono';
                    spanDesc.innerText = eq.desc;

                    label.appendChild(chk);
                    label.appendChild(spanMark);
                    label.appendChild(spanDesc);
                    eqContainer.appendChild(label);
                });
            }
        }

        // Popular select para asignar nuevo equipo
        const newEqSelect = document.getElementById('edit_emp_nuevo_equipo_id');
        if (newEqSelect) {
            newEqSelect.innerHTML = '<option value="">-- Seleccionar equipo para agregar... --</option>';
            equiposDisponibles.forEach(eq => {
                const opt = document.createElement('option');
                opt.value = eq.id;
                opt.innerText = `[${eq.tipo}] ${eq.marca} ${eq.modelo} (${eq.service_tag_sn})`;
                newEqSelect.appendChild(opt);
            });
        }


        // Popular Cuenta Microsoft 365 (solo asignación/desvinculación)
        const m365ActualContainer = document.getElementById('edit_emp_m365_actual_container');
        const m365CorreoText = document.getElementById('edit_emp_m365_correo_text');
        const m365Badge = document.getElementById('edit_emp_m365_badge');
        const chkDesasigM365 = document.getElementById('edit_emp_desasignar_m365');
        const m365Select = document.getElementById('edit_emp_m365_id');

        if (chkDesasigM365) chkDesasigM365.checked = false;

        if (emp.correo_m365) {
            if (m365ActualContainer) m365ActualContainer.classList.remove('hidden');
            if (m365CorreoText) m365CorreoText.innerText = emp.correo_m365;
            if (m365Badge) {
                m365Badge.className = 'text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700';
                m365Badge.innerText = 'Vinculada';
            }
        } else {
            if (m365ActualContainer) m365ActualContainer.classList.add('hidden');
            if (m365Badge) {
                m365Badge.className = 'text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-slate-200 text-slate-600';
                m365Badge.innerText = 'Sin Cuenta';
            }
        }

        // Popular select de cuentas M365 huérfanas/disponibles
        if (m365Select) {
            m365Select.innerHTML = '<option value="">-- Asignar cuenta M365 disponible --</option>';

            if (typeof m365Disponibles !== 'undefined' && m365Disponibles.length > 0) {
                const optGroup = document.createElement('optgroup');
                optGroup.label = 'Cuentas M365 disponibles (' + m365Disponibles.length + ')';
                m365Disponibles.forEach(m => {
                    const opt = document.createElement('option');
                    opt.value = m.id;
                    opt.innerText = m.correo;
                    optGroup.appendChild(opt);
                });
                m365Select.appendChild(optGroup);
            }
        }

        abrirModal('modal-editar-empleado');
    }
</script>

<!-- Modal Editar Empleado -->
<div id="modal-editar-empleado" class="fixed inset-0 z-[100] hidden">
    <!-- Backdrop -->
    <div class="absolute inset-0 bg-slate-900/40 backdrop-blur-sm transition-opacity"
        onclick="cerrarModal('modal-editar-empleado')"></div>

    <!-- Modal Content -->
    <div
        class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-full max-w-lg bg-white rounded-[2rem] shadow-2xl shadow-slate-900/20 overflow-hidden flex flex-col max-h-[90vh]">
        <!-- Header -->
        <div class="p-6 bg-slate-50 border-b border-slate-100 flex items-center justify-between">
            <h3 class="text-lg font-black text-slate-800 tracking-tight flex items-center gap-2">
                <i class="fa-solid fa-pen text-cyan-400"></i> Editar Información General
            </h3>
            <button onclick="cerrarModal('modal-editar-empleado')"
                class="h-8 w-8 bg-white border border-slate-200 rounded-full flex items-center justify-center text-slate-400 hover:text-rose-400 hover:border-rose-200 hover:bg-rose-50 transition shadow-sm">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>
        </div>

        <form autocomplete="off" action="guardar.php?action=editar" method="POST"
            class="p-6 overflow-y-auto custom-scrollbar space-y-6">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="edit_emp_id">

            <div class="space-y-4">
                <div>
                    <label class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Nombre
                        Completo</label>
                    <input type="text" name="nombre" id="edit_emp_nombre" required
                        class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-cyan-400 focus:ring-1 focus:ring-cyan-400">
                </div>

                <div>
                    <label
                        class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Sucursal</label>
                    <select autocomplete="off" name="sucursal_id" id="edit_emp_sucursal" required
                        class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-cyan-400 focus:ring-1 focus:ring-cyan-400">
                        <?php
                        $cur_emp2 = "";
                        foreach ($sucursales as $suc):
                            if ($suc["empresa_nombre"] !== $cur_emp2):
                                if ($cur_emp2 !== "")
                                    echo "</optgroup>";
                                $cur_emp2 = $suc["empresa_nombre"];
                                ?>
                                <optgroup label="<?= htmlspecialchars($cur_emp2) ?>">
                                <?php endif; ?>
                                <option value="<?= $suc["id"] ?>"><?= htmlspecialchars($suc["nombre"]) ?></option>
                            <?php endforeach; ?>
                            <?php if ($cur_emp2 !== "")
                                echo "</optgroup>"; ?>
                            <option value="NEW_SUC" class="font-bold text-blue-600 bg-blue-50">+ Agregar nueva
                                sucursal...</option>
                    </select>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Cargo /
                            Puesto</label>
                        <input type="text" name="cargo" id="edit_emp_cargo" required
                            class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-cyan-400 focus:ring-1 focus:ring-cyan-400">
                    </div>
                    <div>
                        <label
                            class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Departamento</label>
                        <select autocomplete="off" name="departamento" id="edit_emp_departamento" required
                            class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-cyan-400 focus:ring-1 focus:ring-cyan-400">
                            <option value="Gerencia">Gerencia</option>
                            <option value="Administración">Administración</option>
                            <option value="IT">IT</option>
                            <option value="Ventas">Ventas</option>
                            <option value="Logística">Logística</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- ASIGNACIÓN DE HARDWARE -->
            <div class="border border-slate-200 rounded-2xl p-4 bg-slate-50 space-y-4">
                <h4
                    class="text-xs font-bold text-slate-600 uppercase tracking-wider flex items-center gap-1.5 border-b border-slate-200 pb-2">
                    <i class="fa-solid fa-laptop text-cyan-500"></i> Asignación de Equipo
                </h4>
                <div>
                    <label class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Equipos
                        Actualmente Asignados</label>
                    <div id="edit_emp_equipos_actuales_container" class="space-y-2 mb-3">
                        <!-- Populated dynamically via JS -->
                    </div>
                </div>
                <div>
                    <label for="edit_emp_nuevo_equipo_id"
                        class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Asignar Nuevo
                        Equipo (Opcional)</label>
                    <select autocomplete="off" name="nuevo_equipo_id" id="edit_emp_nuevo_equipo_id"
                        class="w-full bg-white border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-cyan-400">
                        <!-- Populated dynamically via JS -->
                    </select>
                </div>
            </div>

            <!-- ASIGNACIÓN DE CUENTA MICROSOFT 365 (SOLO VINCULACIÓN) -->
            <div class="border border-slate-200 rounded-2xl p-4 bg-slate-50 space-y-3.5">
                <div class="flex items-center justify-between border-b border-slate-200 pb-2">
                    <h4 class="text-xs font-bold text-slate-600 uppercase tracking-wider flex items-center gap-1.5">
                        <i class="fa-solid fa-cloud text-emerald-500"></i> Cuenta Microsoft 365
                    </h4>
                    <span id="edit_emp_m365_badge"
                        class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-slate-200 text-slate-600">Sin
                        Cuenta</span>
                </div>

                <div id="edit_emp_m365_actual_container"
                    class="hidden bg-white p-3 rounded-xl border border-emerald-200 flex items-center justify-between gap-3">
                    <div class="text-xs text-slate-600 truncate">
                        <span class="font-semibold text-slate-500">Cuenta Actual:</span>
                        <span class="font-bold font-mono text-slate-800 ml-1" id="edit_emp_m365_correo_text">--</span>
                    </div>
                    <label
                        class="inline-flex items-center gap-1.5 text-[11px] text-rose-600 font-bold cursor-pointer bg-rose-50 hover:bg-rose-100 transition px-2.5 py-1.5 rounded-lg border border-rose-200 shrink-0 select-none">
                        <input type="checkbox" name="desasignar_m365" id="edit_emp_desasignar_m365" value="1"
                            class="rounded text-rose-600 focus:ring-rose-400 h-3.5 w-3.5">
                        <i class="fa-solid fa-link-slash text-[10px]"></i>
                        <span>Desvincular</span>
                    </label>
                </div>

                <div id="edit_emp_m365_select_container">
                    <select autocomplete="off" name="m365_id" id="edit_emp_m365_id"
                        class="w-full bg-white border border-slate-200 rounded-xl py-2.5 px-3.5 text-sm text-slate-800 focus:outline-none focus:border-cyan-400">
                        <option value="">-- Asignar cuenta M365 disponible --</option>
                    </select>
                </div>

                <p class="text-[11px] text-slate-400 flex items-center gap-1.5 leading-relaxed">
                    <i class="fa-solid fa-circle-info text-slate-400 shrink-0"></i>
                    <span>
                        Para editar el ciclo de pago o tipo de licencia, ve al módulo de
                        <a href="../credenciales/index.php?tab=m365"
                            class="font-semibold text-blue-600 hover:text-blue-700 underline underline-offset-2">
                            Microsoft 365
                        </a>.
                    </span>
                </p>
            </div>

            <!-- CREDENCIALES PERSONALES -->
            <div class="border border-slate-200 rounded-2xl p-4 bg-slate-50 space-y-4">
                <h4
                    class="text-xs font-bold text-slate-600 uppercase tracking-wider flex items-center gap-1.5 border-b border-slate-200 pb-2">
                    <i class="fa-solid fa-key text-amber-500"></i> Credenciales Personales
                </h4>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="edit_emp_pin"
                            class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">PC PIN /
                            Acceso</label>
                        <input type="text" name="pc_pin" id="edit_emp_pin" placeholder="Ej: 1234 o N/A"
                            class="w-full bg-white border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-cyan-400">
                    </div>
                    <div>
                        <label for="edit_emp_pass_ag"
                            class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Contraseña
                            AG / Sistema</label>
                        <input type="text" name="pass_ag" id="edit_emp_pass_ag" placeholder="Ej: Vmaster#2026"
                            class="w-full bg-white border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-cyan-400 font-mono">
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-2">
                    <div>
                        <label for="edit_emp_gmail"
                            class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Correo
                            Gmail</label>
                        <input type="email" name="correo_gmail" id="edit_emp_gmail" placeholder="usuario@gmail.com"
                            class="w-full bg-white border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-cyan-400 font-mono">
                    </div>
                    <div>
                        <label for="edit_emp_pass_gmail"
                            class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Contraseña
                            Gmail</label>
                        <input type="text" name="pass_gmail" id="edit_emp_pass_gmail" placeholder="Ej: PassGmail#2026"
                            class="w-full bg-white border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-cyan-400 font-mono">
                    </div>
                </div>
            </div>

            <!-- Botones -->
            <div class="pt-2 flex gap-4">
                <button type="button" onclick="cerrarModal('modal-editar-empleado')"
                    class="flex-1 py-3.5 rounded-xl bg-white/5 hover:bg-white/10 text-slate-800 font-semibold text-sm border border-slate-200 transition">
                    Cancelar
                </button>
                <button type="submit"
                    class="flex-1 py-3.5 rounded-xl bg-cyan-500 hover:bg-cyan-600 text-white font-bold text-sm tracking-wide shadow-lg shadow-cyan-500/20 transition">
                    Guardar Cambios
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================
     MODAL FICHA 360° INTEGRAL DEL COLABORADOR
     ======================================================== -->
<div id="modal-ficha-360"
    class="fixed inset-0 bg-slate-900/70 backdrop-blur-sm z-[150] flex items-center justify-center hidden p-4">
    <div
        class="bg-white border border-slate-200 rounded-3xl w-full max-w-2xl max-h-[90vh] overflow-hidden shadow-2xl flex flex-col animate-fade-in">

        <!-- Header (Datos Personales) -->
        <div
            class="p-6 border-b border-slate-100 bg-gradient-to-r from-violet-50 to-white flex items-center justify-between gap-3 shrink-0">
            <div class="flex items-center gap-3 min-w-0">
                <div class="h-12 w-12 rounded-2xl bg-violet-100 border border-violet-300 text-violet-700 flex items-center justify-center text-xl font-extrabold shrink-0"
                    id="f360_initials">C</div>
                <div class="min-w-0">
                    <h3 class="font-bold text-slate-800 text-lg flex items-center gap-2 truncate">
                        <span id="f360_nombre" class="truncate">Colaborador</span>
                    </h3>
                    <p class="text-xs text-slate-500 font-medium truncate" id="f360_info">Cargo · Departamento · Sucursal</p>
                </div>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <button type="button"
                    onclick="cerrarModal('modal-ficha-360'); if (window.currentEmp360) abrirEditarEmpleado(window.currentEmp360);"
                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-white hover:bg-violet-50 border border-violet-200 text-violet-700 text-xs font-bold transition shadow-xs"
                    title="Editar datos personales, equipo o credenciales">
                    <i class="fa-solid fa-pen text-[11px]"></i>
                    <span>Editar Datos</span>
                </button>
                <button type="button" onclick="cerrarModal('modal-ficha-360')"
                    class="h-9 w-9 rounded-full hover:bg-slate-200 text-slate-400 hover:text-slate-700 flex items-center justify-center transition text-lg">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
        </div>

        <!-- Body scrollable -->
        <div class="overflow-y-auto flex-1 p-6 space-y-5">

            <!-- BLOQUE 1: HARDWARE Y EQUIPOS ASIGNADOS -->
            <div id="f360_equipos_container" class="space-y-4">
                <!-- Se renderiza dinámicamente -->
            </div>

            <!-- BLOQUE 2: CUENTA MICROSOFT 365 -->
            <div id="f360_bloque_m365" class="border border-emerald-200 rounded-2xl overflow-hidden">
                <div class="bg-emerald-50 px-4 py-2.5 flex items-center justify-between gap-2 border-b border-emerald-200">
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-cloud text-emerald-600 text-sm"></i>
                        <span class="text-xs font-bold text-emerald-700 uppercase tracking-wider">Cuenta Microsoft 365</span>
                        <span
                            class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700 border border-emerald-200"
                            id="f360_m365_estado">Activa</span>
                    </div>
                    <button type="button" id="f360_btn_gestionar_m365"
                        onclick="irAGestionarLicenciaM365()"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white hover:bg-emerald-100/70 border border-emerald-200 text-emerald-700 text-[11px] font-bold transition shadow-2xs"
                        title="Abrir y editar esta licencia en Microsoft 365">
                        <i class="fa-solid fa-sliders text-[10px]"></i>
                        <span>Gestionar Licencia</span>
                    </button>
                </div>
                <div class="p-4 grid grid-cols-1 md:grid-cols-2 gap-3 text-xs bg-white">
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Correo M365</span>
                        <div class="flex items-center gap-2 mt-0.5">
                            <span class="font-mono font-bold text-slate-800 text-xs truncate"
                                id="f360_m365_correo">--</span>
                            <button type="button"
                                onclick="copiarTexto(document.getElementById('f360_m365_correo').innerText, this)"
                                class="text-slate-400 hover:text-emerald-600 p-0.5" title="Copiar correo"><i
                                    class="fa-regular fa-copy text-xs"></i></button>
                        </div>
                    </div>
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Tipo de Licencia</span>
                        <span class="font-bold text-slate-700 block mt-0.5" id="f360_m365_lic">--</span>
                    </div>
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Ciclo / Renovación</span>
                        <span class="font-bold text-slate-700 block mt-0.5" id="f360_m365_ciclo">--</span>
                    </div>
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold mb-1">Contraseña M365</span>
                        <div class="flex items-center gap-2">
                            <input type="password" readonly id="f360_m365_pass"
                                class="bg-slate-50 border border-slate-200 rounded-lg px-2.5 py-1 text-xs font-mono flex-1 text-slate-800">
                            <button type="button" onclick="toggleFieldPass('f360_m365_pass','f360_m365_pass_ico')"
                                class="px-2 py-1 rounded bg-slate-200 text-slate-600 hover:text-slate-800 text-xs"
                                title="Revelar">
                                <i class="fa-solid fa-eye" id="f360_m365_pass_ico"></i>
                            </button>
                            <button type="button"
                                onclick="copiarFieldPassSafe('f360_m365_pass', this)"
                                class="px-2 py-1 rounded bg-slate-200 text-slate-600 hover:text-slate-800 text-xs"
                                title="Copiar contraseña">
                                <i class="fa-regular fa-copy"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- BLOQUE 3: CUENTAS PERSONALES Y ACCESO -->
            <div class="border border-amber-200 rounded-2xl overflow-hidden">
                <div class="bg-amber-50 px-4 py-2.5 flex items-center gap-2 border-b border-amber-200">
                    <i class="fa-solid fa-key text-amber-600 text-sm"></i>
                    <span class="text-xs font-bold text-amber-700 uppercase tracking-wider">Cuentas Personales y
                        Acceso</span>
                </div>
                <div class="p-4 space-y-3 bg-white" id="f360_credenciales_container">
                    <!-- Se renderiza dinámicamente -->
                </div>
            </div>

        </div>

        <!-- Footer -->
        <div class="p-4 border-t border-slate-100 bg-slate-50 flex items-center justify-between shrink-0">
            <span class="text-[11px] text-slate-400">Centro de mando 360° del colaborador</span>
            <button type="button" onclick="cerrarModal('modal-ficha-360')"
                class="px-5 py-2.5 rounded-xl bg-slate-200 hover:bg-slate-300 text-slate-700 text-xs font-bold transition shadow-sm">
                Cerrar
            </button>
        </div>
    </div>
</div>

<script>
    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    window.currentEmp360 = null;

    function copiarTexto(texto, btn) {
        if (!texto) return;
        navigator.clipboard.writeText(texto).then(() => {
            if (btn) {
                const icon = btn.querySelector('i');
                if (icon) {
                    const originalClass = icon.className;
                    icon.className = 'fa-solid fa-check text-emerald-500';
                    setTimeout(() => { icon.className = originalClass; }, 1500);
                }
            }
        });
    }

    async function revealPasswordEmp(tipo, id) {
        if (!tipo || !id) return null;
        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const resp = await fetch('../../api/reveal.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({ tipo: tipo, id: id, csrf_token: csrfToken })
            });
            const data = await resp.json();
            if (data && data.success) {
                return data.password;
            }
            return null;
        } catch (e) {
            console.error('Error revelando contraseña empleado:', e);
            return null;
        }
    }

    async function toggleFieldPass(inputId, iconId) {
        const inp = document.getElementById(inputId);
        const ico = document.getElementById(iconId);
        if (!inp) return;

        if (inp.dataset.tipo && inp.dataset.id && (inp.value === '••••••••' || !inp.value)) {
            const originalIco = ico ? ico.className : '';
            if (ico) ico.className = 'fa-solid fa-spinner fa-spin text-slate-500';
            const plain = await revealPasswordEmp(inp.dataset.tipo, inp.dataset.id);
            if (plain !== null) {
                inp.value = plain;
            } else {
                if (ico) ico.className = originalIco;
                showToast('No se pudo descifrar o no está autorizado.', 'error');
                return;
            }
        }

        if (inp.type === 'password') {
            inp.type = 'text';
            if (ico) ico.className = 'fa-solid fa-eye-slash text-slate-700';
        } else {
            inp.type = 'password';
            if (ico) ico.className = 'fa-solid fa-eye text-slate-500';
        }
    }

    async function copiarFieldPassSafe(inputId, btn) {
        const inp = document.getElementById(inputId);
        if (!inp) return;
        let pass = inp.value;
        if (inp.dataset.tipo && inp.dataset.id && (pass === '••••••••' || !pass)) {
            const originalIcon = btn ? btn.innerHTML : '';
            if (btn) btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-xs"></i>';
            pass = await revealPasswordEmp(inp.dataset.tipo, inp.dataset.id);
            if (btn) btn.innerHTML = originalIcon;
            if (pass !== null) {
                inp.value = pass;
            } else {
                showToast('No se pudo descifrar o no está autorizado.', 'error');
                return;
            }
        }
        navigator.clipboard.writeText(pass).then(() => {
            if (btn) {
                const orig = btn.innerHTML;
                btn.innerHTML = '<i class="fa-solid fa-check text-xs text-emerald-600"></i>';
                setTimeout(() => { btn.innerHTML = orig; }, 1500);
            }
        });
    }

    async function toggleBitlockerEmpSafe(elementId, eqId, btn) {
        const el = document.getElementById(elementId);
        if (!el) return;
        if (el.innerText === '••••••••') {
            const orig = btn ? btn.innerHTML : '';
            if (btn) btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-xs"></i>';
            const plain = await revealPasswordEmp('bitlocker', eqId);
            if (btn) btn.innerHTML = orig;
            if (plain !== null) {
                el.innerText = plain;
                el.classList.add('text-amber-800');
            } else {
                showToast('No se pudo descifrar o no está autorizado.', 'error');
            }
        } else {
            el.innerText = '••••••••';
            el.classList.remove('text-amber-800');
        }
    }

    function irAGestionarLicenciaM365() {
        const emp = window.currentEmp360;
        cerrarModal('modal-ficha-360');
        if (emp && emp.m365_id) {
            window.location.href = '../credenciales/index.php?tab=m365&edit_m365=' + encodeURIComponent(emp.m365_id);
        } else {
            window.location.href = '../credenciales/index.php?tab=m365';
        }
    }

    function irAVerEquipoInventario(serial) {
        cerrarModal('modal-ficha-360');
        const q = (serial || '').trim();
        window.location.href = q
            ? '../equipos/index.php?search=' + encodeURIComponent(q)
            : '../equipos/index.php';
    }

    function verFicha360(emp) {
        window.currentEmp360 = emp;

        document.getElementById('f360_nombre').innerText = emp.nombre || 'Colaborador';
        document.getElementById('f360_info').innerText = [emp.cargo, emp.departamento, emp.empresa_nombre, emp.sucursal_nombre].filter(Boolean).join(' • ');
        document.getElementById('f360_initials').innerText = (emp.nombre || 'E').charAt(0).toUpperCase();

        // 1. Hardware y Equipos Asignados
        const containerEq = document.getElementById('f360_equipos_container');
        containerEq.innerHTML = '';
        const equipos = emp.equipos_lista || [];

        if (equipos.length > 0) {
            equipos.forEach((eq, idx) => {
                let iconClass = 'fa-laptop';
                const t = (eq.tipo || '').toLowerCase();
                const esCelular = t.includes('celular') || t.includes('móvil') || t.includes('movil') || t.includes('teléfono') || t.includes('telefono') || t.includes('tablet');
                const esComputadora = !esCelular && (
                    t.includes('laptop') || t.includes('desktop') || t.includes('computadora') ||
                    t.includes('pc') || t.includes('all-in-one') || t.includes('workstation') ||
                    t.includes('servidor') || t.includes('server')
                );
                if (t.includes('desktop') || t.includes('computadora')) iconClass = 'fa-desktop';
                else if (esCelular) iconClass = 'fa-mobile-screen-button';
                else if (t.includes('servidor') || t.includes('server')) iconClass = 'fa-server';
                else if (t.includes('impresora')) iconClass = 'fa-print';

                const eqPassId = 'f360_eq_pass_' + idx;
                const eqPassIcoId = 'f360_eq_pass_ico_' + idx;

                const eqDiv = document.createElement('div');
                eqDiv.className = 'border border-cyan-200 rounded-2xl overflow-hidden shadow-sm';
                const eqSearchKey = eq.service_tag_sn || (eq.marca + ' ' + eq.modelo).trim();
                eqDiv.innerHTML = `
                    <div class="bg-cyan-50 px-4 py-2.5 flex flex-wrap items-center justify-between gap-2 border-b border-cyan-200">
                        <div class="flex items-center gap-2 min-w-0">
                            <i class="fa-solid ${iconClass} text-cyan-600 text-sm shrink-0"></i>
                            <span class="text-xs font-bold text-cyan-800 uppercase tracking-wider">${escapeHtml(eq.tipo || 'Equipo')}</span>
                            <span class="text-xs font-bold text-slate-800 truncate">• ${escapeHtml(eq.marca || '')} ${escapeHtml(eq.modelo || '')}</span>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <span class="text-[11px] font-mono text-cyan-700 bg-cyan-100 px-2 py-0.5 rounded-full font-bold">
                                S/N: ${escapeHtml(eq.service_tag_sn || 'Sin Serial')}
                            </span>
                            <button type="button"
                                onclick="irAVerEquipoInventario('${escapeHtml(eqSearchKey)}')"
                                class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white hover:bg-cyan-100/70 border border-cyan-200 text-cyan-700 text-[11px] font-bold transition shadow-2xs"
                                title="Ver este equipo filtrado en el Inventario">
                                <i class="fa-solid fa-boxes-stacked text-[10px]"></i>
                                <span>Ver en Inventario</span>
                            </button>
                        </div>
                    </div>
                    <div class="p-4 grid grid-cols-2 md:grid-cols-3 gap-3 text-xs bg-white">
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold">${esCelular ? 'Chip / Procesador' : 'Procesador'}</span>
                            <span class="font-medium text-slate-700 block mt-0.5">${escapeHtml(eq.procesador || 'N/A')}</span>
                        </div>
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold">${esCelular ? 'RAM / Almacenamiento' : 'RAM / Disco'}</span>
                            <span class="font-medium text-slate-700 block mt-0.5">${escapeHtml(eq.ram || 'N/A')} / ${escapeHtml(eq.disco || 'N/A')}</span>
                        </div>
                        ${!esCelular ? `
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold">Dirección IP</span>
                            <span class="font-mono text-slate-700 block mt-0.5">${escapeHtml(eq.ip_direccion || 'Sin IP asignada')}</span>
                        </div>` : ''}
                        ${esComputadora ? `
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold">Acceso a Windows</span>
                            <span class="font-bold text-indigo-600 block mt-0.5"><i class="fa-brands fa-windows text-blue-500"></i> Azure AD / PIN</span>
                        </div>
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold">PIN de Seguridad PC</span>
                            ${emp.tiene_pin && emp.pc_pin_cred_id ? `
                            <div class="flex items-center gap-1.5 mt-0.5">
                                <input type="password" readonly id="f360_eq_pin_${idx}" value="••••••••" data-tipo="personal" data-id="${emp.pc_pin_cred_id}" class="bg-slate-100 border border-slate-200 rounded px-2 py-0.5 text-xs font-mono font-bold text-slate-800 w-24">
                                <button type="button" onclick="toggleFieldPass('f360_eq_pin_${idx}','f360_eq_pin_ico_${idx}')" class="text-slate-400 hover:text-cyan-600 p-0.5" title="Revelar PIN"><i class="fa-solid fa-eye text-xs" id="f360_eq_pin_ico_${idx}"></i></button>
                                <button type="button" onclick="copiarFieldPassSafe('f360_eq_pin_${idx}', this)" class="text-slate-400 hover:text-cyan-600 p-0.5" title="Copiar PIN"><i class="fa-regular fa-copy text-xs"></i></button>
                            </div>` : `<span class="font-mono font-bold text-slate-500 bg-slate-100 px-2 py-0.5 rounded border border-slate-200 inline-block mt-0.5">No registrado</span>`}
                        </div>` : ''}
                        ${eq.usuario_local ? `
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold">Usuario Local Admin</span>
                            <span class="font-mono text-slate-700 block mt-0.5">${escapeHtml(eq.usuario_local)}</span>
                        </div>
                        <div class="col-span-2">
                            <span class="text-[11px] text-slate-400 block font-semibold mb-1">Contraseña Local Admin</span>
                            <div class="flex items-center gap-2">
                                <input type="password" readonly id="${eqPassId}" value="${eq.tiene_password ? '••••••••' : ''}" data-tipo="equipo" data-id="${eq.cred_eq_id || ''}" class="bg-slate-50 border border-slate-200 rounded-lg px-2 py-1 text-xs font-mono flex-1 text-slate-800">
                                <button type="button" onclick="toggleFieldPass('${eqPassId}','${eqPassIcoId}')" class="px-2 py-1 rounded bg-slate-200 text-slate-600 text-xs"><i class="fa-solid fa-eye" id="${eqPassIcoId}"></i></button>
                                <button type="button" onclick="copiarFieldPassSafe('${eqPassId}', this)" class="px-2 py-1 rounded bg-slate-200 text-slate-600 text-xs"><i class="fa-regular fa-copy"></i></button>
                            </div>
                        </div>` : ''}
                        ${eq.tiene_bitlocker ? `
                        <div class="col-span-2 md:col-span-3 pt-2 border-t border-slate-100">
                            <span class="text-[11px] text-slate-400 block font-semibold">Clave BitLocker de Recuperación</span>
                            <div class="flex items-center gap-2 mt-0.5">
                                <span id="f360_bit_${idx}" class="font-mono text-xs font-bold text-amber-700 bg-amber-50 px-2.5 py-1 rounded-lg border border-amber-200 select-all break-all">••••••••</span>
                                <button type="button" onclick="toggleBitlockerEmpSafe('f360_bit_${idx}', '${eq.cred_eq_id || ''}', this)" class="text-slate-400 hover:text-amber-600 p-1" title="Revelar BitLocker"><i class="fa-regular fa-eye text-xs"></i></button>
                            </div>
                        </div>` : ''}
                    </div>
                `;
                containerEq.appendChild(eqDiv);
            });
        } else if (emp.tiene_pin || emp.tiene_ag_pass) {
            const remoteDiv = document.createElement('div');
            remoteDiv.className = 'border border-indigo-200 rounded-2xl overflow-hidden bg-white shadow-sm';
            remoteDiv.innerHTML = `
                <div class="bg-indigo-50 px-4 py-2.5 flex items-center justify-between border-b border-indigo-200">
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-network-wired text-indigo-600 text-sm"></i>
                        <span class="text-xs font-bold text-indigo-800 uppercase tracking-wider">Terminal Remoto / Credencial Local</span>
                    </div>
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-indigo-100 text-indigo-700 border border-indigo-200">
                        ${escapeHtml(emp.sucursal_nombre || 'Remoto')}
                    </span>
                </div>
                <div class="p-4 grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">PIN de Inicio de Sesión PC</span>
                        <div class="flex items-center gap-2 mt-1">
                            ${emp.tiene_pin && emp.pc_pin_cred_id ? `
                                <input type="password" readonly id="f360_rem_pin" value="••••••••" data-tipo="personal" data-id="${emp.pc_pin_cred_id}" class="font-mono font-bold text-slate-800 text-sm bg-slate-100 px-3 py-1 rounded-lg border border-slate-200 w-36">
                                <button type="button" onclick="toggleFieldPass('f360_rem_pin','f360_rem_pin_ico')" class="text-slate-400 hover:text-indigo-600 p-1" title="Revelar PIN"><i class="fa-solid fa-eye text-xs" id="f360_rem_pin_ico"></i></button>
                                <button type="button" onclick="copiarFieldPassSafe('f360_rem_pin', this)" class="text-slate-400 hover:text-indigo-600 p-1" title="Copiar PIN"><i class="fa-regular fa-copy text-xs"></i></button>
                            ` : `<span class="font-mono font-bold text-slate-500 text-sm bg-slate-100 px-3 py-1 rounded-lg border border-slate-200">No registrado</span>`}
                        </div>
                    </div>
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Contraseña AG / Sistema</span>
                        <div class="flex items-center gap-2 mt-1">
                            ${emp.tiene_ag_pass && emp.ag_cred_id ? `
                                <input type="password" readonly id="f360_rem_ag" value="••••••••" data-tipo="personal" data-id="${emp.ag_cred_id}" class="font-mono font-bold text-indigo-700 text-sm bg-indigo-50 px-3 py-1 rounded-lg border border-indigo-200 w-36">
                                <button type="button" onclick="toggleFieldPass('f360_rem_ag','f360_rem_ag_ico')" class="text-slate-400 hover:text-indigo-600 p-1" title="Revelar AG"><i class="fa-solid fa-eye text-xs" id="f360_rem_ag_ico"></i></button>
                                <button type="button" onclick="copiarFieldPassSafe('f360_rem_ag', this)" class="text-slate-400 hover:text-indigo-600 p-1" title="Copiar AG"><i class="fa-regular fa-copy text-xs"></i></button>
                            ` : `<span class="font-mono font-bold text-slate-500 text-sm bg-slate-100 px-3 py-1 rounded-lg border border-slate-200">No registrada</span>`}
                        </div>
                    </div>
                </div>
            `;
            containerEq.appendChild(remoteDiv);
        } else {
            const emptyDiv = document.createElement('div');
            emptyDiv.className = 'border border-cyan-100 rounded-2xl p-4 text-center bg-slate-50/50';
            emptyDiv.innerHTML = `<span class="text-slate-400 italic text-xs">Sin equipo de cómputo asignado en inventario</span>`;
            containerEq.appendChild(emptyDiv);
        }

        // 2. Cuenta Microsoft 365
        const bloqueM365 = document.getElementById('f360_bloque_m365');
        if (emp.correo_m365) {
            bloqueM365.classList.remove('hidden');
            document.getElementById('f360_m365_correo').innerText = emp.correo_m365 || '--';
            document.getElementById('f360_m365_lic').innerText = emp.licencia_m365 || 'Licencia Estándar';
            document.getElementById('f360_m365_ciclo').innerText = (emp.m365_ciclo || 'Mensual') + (emp.m365_proximo_pago ? ' · Próximo pago: ' + emp.m365_proximo_pago : '');
            document.getElementById('f360_m365_estado').innerText = emp.m365_estado || 'Activa';
            const f360Pass = document.getElementById('f360_m365_pass');
            f360Pass.value = emp.tiene_m365_pass ? '••••••••' : '';
            f360Pass.dataset.tipo = 'm365';
            f360Pass.dataset.id = emp.m365_id || '';
            f360Pass.type = 'password';
            document.getElementById('f360_m365_pass_ico').className = 'fa-solid fa-eye text-slate-500';
        } else {
            bloqueM365.classList.add('hidden');
        }

        // 3. Cuentas Personales y Acceso
        const containerCreds = document.getElementById('f360_credenciales_container');
        containerCreds.innerHTML = '';
        let hasCreds = false;

        // Gmail
        if (emp.correo_gmail || emp.tiene_gmail_pass) {
            hasCreds = true;
            containerCreds.innerHTML += `
                <div class="bg-slate-50 border border-slate-200 p-3.5 rounded-xl space-y-2">
                    <div class="flex items-center gap-2 text-xs font-bold text-slate-700 uppercase tracking-wider">
                        <i class="fa-brands fa-google text-red-500"></i> Cuenta Gmail
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold">Correo Gmail</span>
                            <div class="flex items-center gap-1.5 mt-0.5">
                                <span class="font-mono font-bold text-slate-800 text-xs">${escapeHtml(emp.correo_gmail || 'Sin correo')}</span>
                                ${emp.correo_gmail ? `<button type="button" onclick="copiarTexto('${escapeHtml(emp.correo_gmail)}', this)" class="text-slate-400 hover:text-red-500 p-0.5"><i class="fa-regular fa-copy text-xs"></i></button>` : ''}
                            </div>
                        </div>
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold mb-1">Contraseña Gmail</span>
                            <div class="flex items-center gap-2">
                                <input type="password" readonly id="f360_gmail_pass" value="${emp.tiene_gmail_pass ? '••••••••' : ''}" data-tipo="personal" data-id="${emp.gmail_cred_id || ''}" class="bg-white border border-slate-200 rounded-lg px-2.5 py-1 text-xs font-mono flex-1 text-slate-800">
                                <button type="button" onclick="toggleFieldPass('f360_gmail_pass','f360_gmail_pass_ico')" class="px-2 py-1 rounded bg-slate-200 text-slate-600 text-xs"><i class="fa-solid fa-eye" id="f360_gmail_pass_ico"></i></button>
                                <button type="button" onclick="copiarFieldPassSafe('f360_gmail_pass', this)" class="px-2 py-1 rounded bg-slate-200 text-slate-600 text-xs"><i class="fa-regular fa-copy"></i></button>
                            </div>
                        </div>
                    </div>
                </div>
            `;
        }

        // PC PIN
        if (emp.tiene_pin && emp.pc_pin_cred_id) {
            hasCreds = true;
            containerCreds.innerHTML += `
                <div class="bg-slate-50 border border-slate-200 p-3.5 rounded-xl space-y-2">
                    <div class="flex items-center gap-2 text-xs font-bold text-slate-700 uppercase tracking-wider">
                        <i class="fa-solid fa-desktop text-slate-500"></i> PIN de Seguridad PC (Windows)
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold">Usuario / ID</span>
                            <span class="font-mono font-bold text-slate-800 text-xs block mt-0.5">${escapeHtml(emp.nombre || 'N/A')}</span>
                        </div>
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold mb-1">PIN de Acceso</span>
                            <div class="flex items-center gap-2">
                                <input type="password" readonly id="f360_pin_pass" value="••••••••" data-tipo="personal" data-id="${emp.pc_pin_cred_id}" class="bg-white border border-slate-200 rounded-lg px-2.5 py-1 text-xs font-mono flex-1 text-slate-800">
                                <button type="button" onclick="toggleFieldPass('f360_pin_pass','f360_pin_pass_ico')" class="px-2 py-1 rounded bg-slate-200 text-slate-600 text-xs"><i class="fa-solid fa-eye" id="f360_pin_pass_ico"></i></button>
                                <button type="button" onclick="copiarFieldPassSafe('f360_pin_pass', this)" class="px-2 py-1 rounded bg-slate-200 text-slate-600 text-xs"><i class="fa-regular fa-copy"></i></button>
                            </div>
                        </div>
                    </div>
                </div>
            `;
        }

        // Pass AG
        if (emp.tiene_ag_pass && emp.ag_cred_id) {
            hasCreds = true;
            containerCreds.innerHTML += `
                <div class="bg-slate-50 border border-slate-200 p-3.5 rounded-xl space-y-2">
                    <div class="flex items-center gap-2 text-xs font-bold text-slate-700 uppercase tracking-wider">
                        <i class="fa-solid fa-server text-indigo-500"></i> Contraseña AG / Sistema ERP
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold">Sistema</span>
                            <span class="font-bold text-slate-800 text-xs block mt-0.5">Acceso Corporativo AG</span>
                        </div>
                        <div>
                            <span class="text-[11px] text-slate-400 block font-semibold mb-1">Contraseña AG</span>
                            <div class="flex items-center gap-2">
                                <input type="password" readonly id="f360_ag_pass" value="••••••••" data-tipo="personal" data-id="${emp.ag_cred_id}" class="bg-white border border-slate-200 rounded-lg px-2.5 py-1 text-xs font-mono flex-1 text-slate-800">
                                <button type="button" onclick="toggleFieldPass('f360_ag_pass','f360_ag_pass_ico')" class="px-2 py-1 rounded bg-slate-200 text-slate-600 text-xs"><i class="fa-solid fa-eye" id="f360_ag_pass_ico"></i></button>
                                <button type="button" onclick="copiarFieldPassSafe('f360_ag_pass', this)" class="px-2 py-1 rounded bg-slate-200 text-slate-600 text-xs"><i class="fa-regular fa-copy"></i></button>
                            </div>
                        </div>
                    </div>
                </div>
            `;
        }

        if (!hasCreds) {
            containerCreds.innerHTML = `<span class="text-slate-400 italic text-xs">Ninguna credencial personal registrada</span>`;
        }

        abrirModal('modal-ficha-360');
    }

    // Alias para compatibilidad hacia atrás
    function verDetalleEmpleado(emp) {
        verFicha360(emp);
    }
</script>



<!-- Modal Agregar Nueva Sucursal (inline) -->
<div id="modal-nueva-sucursal" class="fixed inset-0 z-[200] hidden">
    <div class="absolute inset-0 bg-slate-900/50 backdrop-blur-sm" onclick="cancelarNuevaSucursal()"></div>
    <div
        class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-full max-w-md bg-white rounded-2xl shadow-2xl overflow-hidden">
        <div
            class="p-5 bg-gradient-to-r from-emerald-50 to-cyan-50 border-b border-slate-200 flex items-center justify-between">
            <h3 class="font-bold text-slate-800 flex items-center gap-2 text-sm">
                <i class="fa-solid fa-building text-emerald-500"></i> Registrar Nueva Sucursal
            </h3>
            <button onclick="cancelarNuevaSucursal()"
                class="h-7 w-7 bg-white border border-slate-200 rounded-full flex items-center justify-center text-slate-400 hover:text-rose-400 transition shadow-sm text-xs">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="p-5 space-y-4">
            <div>
                <label class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Empresa</label>
                <select autocomplete="off" id="ns_empresa_id"
                    class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-emerald-400 focus:ring-1 focus:ring-emerald-400">
                    <option value="" disabled selected>Selecciona empresa...</option>
                    <?php foreach ($empresas as $emp): ?>
                        <option value="<?= $emp['id'] ?>"><?= htmlspecialchars($emp['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Nombre de la
                    Sucursal</label>
                <input type="text" id="ns_nombre" placeholder="Ej: Mastertec Estelí"
                    class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-emerald-400 focus:ring-1 focus:ring-emerald-400">
            </div>
            <div class="flex gap-3 pt-1">
                <button type="button" onclick="cancelarNuevaSucursal()"
                    class="flex-1 py-3 rounded-xl bg-white border border-slate-200 text-slate-700 font-semibold text-sm hover:bg-slate-50 transition">
                    Cancelar
                </button>
                <button type="button" onclick="confirmarNuevaSucursal()"
                    class="flex-1 py-3 rounded-xl bg-emerald-500 hover:bg-emerald-600 text-white font-bold text-sm tracking-wide shadow-lg shadow-emerald-500/20 transition">
                    <i class="fa-solid fa-check mr-1"></i> Confirmar
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Dar de Baja Empleado -->
<div id="modal-baja-empleado"
    class="fixed inset-0 bg-black/60 backdrop-blur-sm z-[9999] flex items-center justify-center hidden p-4">
    <div
        class="bg-white border border-slate-200 rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl animate-fade-in text-center p-8">
        <div
            class="h-16 w-16 bg-rose-100 text-rose-500 rounded-full flex items-center justify-center text-3xl mx-auto mb-4">
            <i class="fa-solid fa-user-minus"></i>
        </div>
        <h3 class="font-bold text-slate-800 text-xl mb-2">Dar de baja empleado</h3>
        <p class="text-slate-500 text-sm mb-6">¿Seguro que deseas dar de baja a este empleado? Esto no eliminará los
            equipos del sistema, pero los liberará de su asignación.</p>
        <div class="flex gap-3 w-full">
            <button type="button" onclick="cerrarModal('modal-baja-empleado')"
                class="flex-1 py-3 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-sm transition">Cancelar</button>
            <form id="form_confirmar_baja_emp" method="POST" action="guardar.php" class="flex-1 m-0">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="baja">
                <input type="hidden" name="id" id="baja_emp_id" value="">
                <button type="submit" id="btn_confirmar_baja_emp"
                    class="w-full py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-bold text-sm transition shadow-lg shadow-rose-500/30 flex items-center justify-center">Sí,
                    dar de baja</button>
            </form>
        </div>
    </div>
</div>

<script>
    function confirmarBajaEmpleado(empId) {
        document.getElementById('baja_emp_id').value = empId || '';
        abrirModal('modal-baja-empleado');
    }
    // Track which select triggered the "new sucursal" modal
    let _sucSelectOrigin = null;
    let _previousSucValue = '';

    // Reset all form fields on page load to prevent browser caching
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('form').forEach(f => f.reset());
        // Also reset standalone selects not inside forms
        const nsEmpresa = document.getElementById('ns_empresa_id');
        if (nsEmpresa) nsEmpresa.selectedIndex = 0;
        const nsNombre = document.getElementById('ns_nombre');
        if (nsNombre) nsNombre.value = '';
    });

    function abrirModalNuevaSucursal(originSelect) {
        _sucSelectOrigin = originSelect;
        _previousSucValue = '';
        // Reset modal fields every time it opens
        document.getElementById('ns_empresa_id').selectedIndex = 0;
        document.getElementById('ns_nombre').value = '';
        document.getElementById('modal-nueva-sucursal').classList.remove('hidden');
    }

    // Listen for "NEW_SUC" selection on both selects
    document.getElementById('emp_suc').addEventListener('change', function () {
        if (this.value === 'NEW_SUC') abrirModalNuevaSucursal(this);
    });
    document.getElementById('edit_emp_sucursal').addEventListener('change', function () {
        if (this.value === 'NEW_SUC') abrirModalNuevaSucursal(this);
    });

    function cancelarNuevaSucursal() {
        document.getElementById('modal-nueva-sucursal').classList.add('hidden');
        if (_sucSelectOrigin) {
            // Reset to first real option
            _sucSelectOrigin.selectedIndex = 0;
        }
        document.getElementById('ns_nombre').value = '';
        _sucSelectOrigin = null;
    }

    function confirmarNuevaSucursal() {
        const nombre = document.getElementById('ns_nombre').value.trim();
        const empresaSelect = document.getElementById('ns_empresa_id');
        const empresaId = empresaSelect.value;

        if (!empresaId) {
            empresaSelect.focus();
            empresaSelect.classList.add('border-rose-400', 'ring-1', 'ring-rose-400');
            setTimeout(() => { empresaSelect.classList.remove('border-rose-400', 'ring-1', 'ring-rose-400'); }, 2000);
            return;
        }

        if (!nombre) {
            document.getElementById('ns_nombre').focus();
            document.getElementById('ns_nombre').classList.add('border-rose-400', 'ring-1', 'ring-rose-400');
            setTimeout(() => { document.getElementById('ns_nombre').classList.remove('border-rose-400', 'ring-1', 'ring-rose-400'); }, 2000);
            return;
        }

        if (_sucSelectOrigin) {
            // Keep NEW_SUC selected — the backend will read the hidden fields
            // Inject hidden fields into the same form
            const form = _sucSelectOrigin.closest('form');

            // Remove any previous hidden fields
            form.querySelectorAll('.nueva-suc-hidden').forEach(el => el.remove());

            const hiddenNombre = document.createElement('input');
            hiddenNombre.type = 'hidden';
            hiddenNombre.name = 'nueva_sucursal_nombre';
            hiddenNombre.value = nombre;
            hiddenNombre.className = 'nueva-suc-hidden';
            form.appendChild(hiddenNombre);

            const hiddenEmpresa = document.createElement('input');
            hiddenEmpresa.type = 'hidden';
            hiddenEmpresa.name = 'nueva_sucursal_empresa';
            hiddenEmpresa.value = empresaId;
            hiddenEmpresa.className = 'nueva-suc-hidden';
            form.appendChild(hiddenEmpresa);

            // Show a visual badge next to the select
            let badge = _sucSelectOrigin.parentElement.querySelector('.nueva-suc-badge');
            if (!badge) {
                badge = document.createElement('div');
                badge.className = 'nueva-suc-badge mt-1.5 text-xs font-semibold text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-lg px-3 py-1.5 flex items-center gap-1.5';
                _sucSelectOrigin.parentElement.appendChild(badge);
            }
            badge.innerHTML = '<i class="fa-solid fa-circle-check text-emerald-500"></i> Nueva: <strong>' + escapeHtml(nombre) + '</strong>';
        }

        document.getElementById('modal-nueva-sucursal').classList.add('hidden');
        document.getElementById('ns_nombre').value = '';
        _sucSelectOrigin = null;
    }

    // ========================================================
    // LÓGICA DE FILTRADO ROBUSTO EN TIEMPO REAL
    // ========================================================
    function aplicarFiltros() {
        const textQuery = (document.getElementById('filterText').value || '').toLowerCase().trim();
        const empresaVal = (document.getElementById('filterEmpresa').value || '').toLowerCase().trim();
        const sucursalSelect = document.getElementById('filterSucursal');
        const sucursalVal = (sucursalSelect ? sucursalSelect.value : '').toLowerCase().trim();
        const selectedOpt = sucursalSelect && sucursalSelect.selectedIndex >= 0 ? sucursalSelect.options[sucursalSelect.selectedIndex] : null;
        const optEmpresa = (selectedOpt && sucursalVal) ? (selectedOpt.getAttribute('data-empresa') || '').toLowerCase().trim() : '';
        const deptoVal = (document.getElementById('filterDepto').value || '').toLowerCase().trim();
        const recursosVal = document.getElementById('filterRecursos').value;

        // Filtrar dinámicamente las opciones del select de sucursales según la empresa seleccionada
        if (sucursalSelect) {
            const optgroups = sucursalSelect.querySelectorAll('optgroup');
            optgroups.forEach(group => {
                const label = (group.getAttribute('label') || '').toLowerCase();
                if (!empresaVal || label.includes(empresaVal)) {
                    group.style.display = '';
                } else {
                    group.style.display = 'none';
                }
            });
        }

        if (window.paginadorEmpleados) {
            window.paginadorEmpleados.setFilter(row => {
                const textAll = (row.getAttribute('data-search') || '').toLowerCase();
                const empresa = (row.getAttribute('data-empresa') || '').toLowerCase();
                const sucursal = (row.getAttribute('data-sucursal') || '').toLowerCase();
                const depto = (row.getAttribute('data-depto') || '').toLowerCase();
                const cantEquipos = parseInt(row.getAttribute('data-equipos') || '0', 10);
                const tieneM365 = row.getAttribute('data-m365') === 'true';

                let matchesText = !textQuery || textAll.includes(textQuery);
                let matchesEmpresa = (!empresaVal || empresa.includes(empresaVal)) && (!optEmpresa || empresa === optEmpresa);
                let matchesSucursal = !sucursalVal || sucursal.includes(sucursalVal);
                let matchesDepto = !deptoVal || depto.includes(deptoVal);

                let matchesRecursos = true;
                if (recursosVal === 'con_equipo') matchesRecursos = cantEquipos > 0;
                if (recursosVal === 'sin_equipo') matchesRecursos = cantEquipos === 0;
                if (recursosVal === 'con_m365') matchesRecursos = tieneM365;
                if (recursosVal === 'sin_m365') matchesRecursos = !tieneM365;

                return matchesText && matchesEmpresa && matchesSucursal && matchesDepto && matchesRecursos;
            });
        }
    }

    function limpiarFiltros() {
        if (document.getElementById('filterText')) document.getElementById('filterText').value = '';
        if (document.getElementById('filterEmpresa')) document.getElementById('filterEmpresa').value = '';
        if (document.getElementById('filterSucursal')) document.getElementById('filterSucursal').value = '';
        if (document.getElementById('filterDepto')) document.getElementById('filterDepto').value = '';
        if (document.getElementById('filterRecursos')) document.getElementById('filterRecursos').value = '';
        toggleClearBtn('filterText', 'btn_clear_empleado');
        aplicarFiltros();
    }

    let paginadorEmpleados = null;
    function initPaginacionEmpleados() {
        if (typeof TablePaginator !== 'undefined') {
            paginadorEmpleados = new TablePaginator({
                table: '#tablaEmpleados',
                container: '#paginacionEmpleados',
                itemLabel: 'colaboradores',
                pageSize: 15,
                counterEl: '#countVisibles'
            });
            window.paginadorEmpleados = paginadorEmpleados;
        }

        // Si vino ?sucursal_id=X o ?buscar=... en la URL, aplicar el filtro automáticamente
        const sucSel = document.getElementById('filterSucursal');
        const txtInp = document.getElementById('filterText');
        if (txtInp && txtInp.value.trim()) {
            toggleClearBtn('filterText', 'btn_clear_empleado');
        }
        if ((sucSel && sucSel.value) || (txtInp && txtInp.value.trim())) {
            aplicarFiltros();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPaginacionEmpleados);
    } else {
        initPaginacionEmpleados();
    }
</script>

<?php
require_once __DIR__ . '/../../includes/footer.php';
?>