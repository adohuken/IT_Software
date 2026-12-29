<?php
/**
 * Módulo de Gestión de Cuentas Microsoft 365, Licencias y Tenants Cloud
 */

require_once __DIR__ . '/../../config/conexion.php';

// Determinar pestaña activa (Por defecto: Microsoft 365 & Licencias)
$raw_tab = $_GET['tab'] ?? 'm365';

// Redirecciones limpias heredadas ANTES de enviar encabezados HTML
if ($raw_tab === 'web') {
    header('Location: ' . BASE_URL . 'modules/infraestructura/index.php?tab=boveda');
    exit;
}

if ($raw_tab === 'fichas' || $raw_tab === 'equipos') {
    header('Location: ' . BASE_URL . 'modules/empleados/index.php');
    exit;
}

$tab = ($raw_tab === 'tenants') ? 'tenants' : 'm365';

require_once __DIR__ . '/../../includes/header.php';

$db = Database::getConexion();

// Catálogo base de empresas (compartido por el filtro y el modal de Tenants)
$empresas_list = $db->query("SELECT id, nombre FROM empresas ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);

$empleados             = [];
$cuentas_m365          = [];
$tenants               = [];
$auto_edit_m365_id     = ($tab === 'm365' && isset($_GET['edit_m365'])) ? max(0, (int) $_GET['edit_m365']) : 0;
$auto_edit_m365_record = null;
$dominios_m365         = [];
$licencias_m365        = [];
$m365_stats            = ['total' => 0, 'activas' => 0, 'suspendidas' => 0, 'sin_asignar' => 0];

if ($tab === 'm365') {
    // 1. Catálogo de colaboradores activos para asignación en modales M365
    $empleados = $db->query("
        SELECT id, nombre, cargo
        FROM empleados
        WHERE estado = 'Activo'
        ORDER BY nombre ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 2. Cuentas Microsoft 365 con datos del colaborador y empresa
    $cuentas_m365_raw = $db->query("
        SELECT c.id, c.empleado_id, c.correo, c.licencia_tipo,
               (c.password_cifrado IS NOT NULL AND c.password_cifrado != '') AS tiene_password,
               c.fecha_inicializacion, c.ciclo_facturacion, c.fecha_proximo_pago, c.estado,
               emp.nombre AS empleado_nombre, emp.cargo AS empleado_cargo,
               emp.departamento AS empleado_depto, emp_comp.nombre AS empresa_nombre
        FROM cuentas_m365 c
        LEFT JOIN empleados emp ON c.empleado_id = emp.id
        LEFT JOIN sucursales s ON emp.sucursal_id = s.id
        LEFT JOIN empresas emp_comp ON s.empresa_id = emp_comp.id
        ORDER BY CASE WHEN emp.nombre IS NULL OR emp.nombre = '' THEN 1 ELSE 0 END,
                 emp.nombre ASC, c.correo ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 3. Equipos actualmente asignados por empleado (para mostrar en modal Detalle M365)
    $equipos_por_empleado_id = [];
    $equipos_asignados_db = $db->query("
        SELECT a.empleado_id, eq.tipo, eq.marca, eq.modelo, eq.service_tag_sn
        FROM asignaciones a
        INNER JOIN equipos eq ON a.equipo_id = eq.id
        WHERE a.fecha_devolucion IS NULL
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($equipos_asignados_db as $ead) {
        if (!empty($ead['empleado_id'])) {
            $equipos_por_empleado_id[(int) $ead['empleado_id']][] = [
                'tipo'   => $ead['tipo'] ?? '',
                'marca'  => $ead['marca'] ?? '',
                'modelo' => $ead['modelo'] ?? '',
                'sn'     => $ead['service_tag_sn'] ?? '',
            ];
        }
    }

    foreach ($cuentas_m365_raw as $m365) {
        $m365['tiene_password']    = (bool) ($m365['tiene_password'] ?? false);
        $empId                     = !empty($m365['empleado_id']) ? (int) $m365['empleado_id'] : 0;
        $m365['equipos_asignados'] = $empId > 0 ? ($equipos_por_empleado_id[$empId] ?? []) : [];

        // Acumular catálogos y contadores para la barra de filtros (sin consultas extra)
        $m365_stats['total']++;
        $estRow = (string) ($m365['estado'] ?? '');
        if ($estRow === 'Activa') {
            $m365_stats['activas']++;
        } elseif ($estRow === 'Suspendida') {
            $m365_stats['suspendidas']++;
        }
        if (empty($m365['empleado_nombre'])) {
            $m365_stats['sin_asignar']++;
        }

        $correoStr = strtolower(trim((string) ($m365['correo'] ?? '')));
        if ($correoStr !== '' && strpos($correoStr, '@') !== false) {
            $dom = '@' . substr($correoStr, strrpos($correoStr, '@') + 1);
            $dominios_m365[$dom] = ($dominios_m365[$dom] ?? 0) + 1;
        }
        $licStr = trim((string) ($m365['licencia_tipo'] ?? ''));
        if ($licStr !== '') {
            $licencias_m365[$licStr] = ($licencias_m365[$licStr] ?? 0) + 1;
        }

        if ($auto_edit_m365_id > 0 && (int) $m365['id'] === $auto_edit_m365_id) {
            $auto_edit_m365_record = $m365;
        }
        $cuentas_m365[]            = $m365;
    }
    ksort($dominios_m365);
    ksort($licencias_m365);
} else {
    // Pestaña Tenants Cloud
    $tenants_raw = $db->query("
        SELECT t.id, t.empresa_id, t.nombre_tenant, t.dominio_principal, t.correo,
               (t.password_cifrado IS NOT NULL AND t.password_cifrado != '') AS tiene_password,
               t.tenant_id_cloud, t.url_portal, t.descripcion, t.estado,
               e.nombre AS empresa_nombre
        FROM tenants t
        LEFT JOIN empresas e ON t.empresa_id = e.id
        ORDER BY e.nombre ASC, t.nombre_tenant ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($tenants_raw as $t) {
        $t['tiene_password'] = (bool) ($t['tiene_password'] ?? false);
        $tenants[]           = $t;
    }
}
?>

<div class="space-y-6">
    <!-- Encabezado de Página -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <?php if ($tab === 'tenants'): ?>
                <h2 class="text-xl font-bold text-slate-900 tracking-tight">Tenants Cloud Corporativos</h2>
                <p class="text-slate-500 text-xs">Administración de tenants cloud, dominios principales, portales administrativos y accesos protegidos por empresa.</p>
            <?php else: ?>
                <h2 class="text-xl font-bold text-slate-900 tracking-tight">Microsoft 365 &amp; Licencias Corporativas</h2>
                <p class="text-slate-500 text-xs">Gestión centralizada de cuentas cloud, ciclos de facturación y asignación a colaboradores.</p>
            <?php endif; ?>
        </div>

        <!-- Botón Principal según Pestaña -->
        <div>
            <?php if ($tab === 'm365'): ?>
                <button type="button" onclick="abrirModal('modal-m365')"
                    class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold text-xs shadow-sm flex items-center gap-2 transition duration-150">
                    <i class="fa-solid fa-plus text-xs"></i> Nueva Cuenta M365
                </button>
            <?php else: ?>
                <button type="button" onclick="abrirModalTenant()"
                    class="px-4 py-2 rounded-xl bg-violet-600 hover:bg-violet-700 text-white font-semibold text-xs shadow-sm flex items-center gap-2 transition duration-150">
                    <i class="fa-solid fa-plus text-xs"></i> Nuevo Tenant
                </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Barra de Filtros Dinámicos -->
    <?php if ($tab === 'm365'): ?>
        <div class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-sm space-y-3.5">
            <!-- Encabezado de filtros + accesos rápidos + limpiar -->
            <div class="flex flex-wrap items-center justify-between gap-2 pb-2.5 border-b border-slate-100">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-xs font-bold text-slate-700 flex items-center gap-1.5 mr-1">
                        <i class="fa-solid fa-sliders text-blue-600 text-[11px]"></i> Filtros de Búsqueda
                    </span>
                    <button type="button" onclick="filtroRapidoM365('todas')" data-quick-pill="todas"
                        class="m365-quick-pill px-2.5 py-1 rounded-full text-[11px] font-semibold bg-slate-100 hover:bg-slate-200/80 text-slate-700 border border-slate-200/80 transition">
                        Todas (<?= (int) $m365_stats['total'] ?>)
                    </button>
                    <button type="button" onclick="filtroRapidoM365('activas')" data-quick-pill="activas"
                        class="m365-quick-pill px-2.5 py-1 rounded-full text-[11px] font-semibold bg-emerald-50 hover:bg-emerald-100/80 text-emerald-700 border border-emerald-200/80 transition">
                        Activas (<?= (int) $m365_stats['activas'] ?>)
                    </button>
                    <button type="button" onclick="filtroRapidoM365('suspendidas')" data-quick-pill="suspendidas"
                        class="m365-quick-pill px-2.5 py-1 rounded-full text-[11px] font-semibold bg-amber-50 hover:bg-amber-100/80 text-amber-700 border border-amber-200/80 transition">
                        Suspendidas (<?= (int) $m365_stats['suspendidas'] ?>)
                    </button>
                    <button type="button" onclick="filtroRapidoM365('libres')" data-quick-pill="libres"
                        class="m365-quick-pill px-2.5 py-1 rounded-full text-[11px] font-semibold bg-blue-50 hover:bg-blue-100/80 text-blue-700 border border-blue-200/80 transition">
                        Sin asignar (<?= (int) $m365_stats['sin_asignar'] ?>)
                    </button>
                </div>
                <button type="button" onclick="limpiarFiltrosM365()"
                    class="text-xs text-rose-500 hover:text-rose-700 font-semibold inline-flex items-center gap-1.5 transition">
                    <i class="fa-solid fa-arrow-rotate-left text-[11px]"></i> Limpiar Filtros
                </button>
            </div>

            <!-- Fila 1: Buscador principal -->
            <div class="relative flex items-center">
                <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs pointer-events-none"></i>
                <input type="text" id="filtro-busqueda"
                    oninput="toggleClearBtn('filtro-busqueda', 'btn_clear_credenciales'); aplicarFiltros();"
                    onkeydown="if(event.key === 'Escape'){ limpiarBuscador('filtro-busqueda', 'btn_clear_credenciales', aplicarFiltros); }"
                    placeholder="Buscar por nombre del colaborador, correo M365, dominio (@empresa...) o tipo de licencia..."
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 pl-9 pr-9 text-xs text-slate-800 font-medium focus:outline-none focus:border-blue-500 focus:bg-white placeholder-slate-400 transition">
                <button type="button" id="btn_clear_credenciales"
                    onclick="limpiarBuscador('filtro-busqueda', 'btn_clear_credenciales', aplicarFiltros)"
                    class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 hover:bg-slate-200/60 p-1 rounded-full transition-all duration-200 hidden items-center justify-center cursor-pointer"
                    title="Limpiar búsqueda">
                    <i class="fa-solid fa-circle-xmark text-sm"></i>
                </button>
            </div>

            <!-- Fila 2: Selectores combinables -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2.5">
                <div>
                    <label for="filtro-dominio" class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Dominio</label>
                    <select autocomplete="off" id="filtro-dominio" onchange="aplicarFiltros()"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <option value="">Todos los dominios</option>
                        <?php foreach ($dominios_m365 as $dom => $cnt): ?>
                            <option value="<?= htmlspecialchars($dom, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                                <?= htmlspecialchars($dom, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?> (<?= (int) $cnt ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="filtro-licencia" class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Tipo de Licencia</label>
                    <select autocomplete="off" id="filtro-licencia" onchange="aplicarFiltros()"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <option value="">Todas las licencias</option>
                        <?php foreach ($licencias_m365 as $lic => $cnt): ?>
                            <option value="<?= htmlspecialchars($lic, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                                <?= htmlspecialchars($lic, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?> (<?= (int) $cnt ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="filtro-ciclo" class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Ciclo</label>
                    <select autocomplete="off" id="filtro-ciclo" onchange="aplicarFiltros()"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <option value="">Todos los ciclos</option>
                        <option value="Mensual">Mensual</option>
                        <option value="Anual">Anual</option>
                    </select>
                </div>
                <div>
                    <label for="filtro-asignacion" class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Asignación</label>
                    <select autocomplete="off" id="filtro-asignacion" onchange="aplicarFiltros()"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <option value="">Todas</option>
                        <option value="asignada">Asignadas</option>
                        <option value="libre">Sin asignar (Libres)</option>
                    </select>
                </div>
                <div>
                    <label for="filtro-estado" class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">Estado</label>
                    <select autocomplete="off" id="filtro-estado" onchange="aplicarFiltros()"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition">
                        <option value="">Todos los estados</option>
                        <option value="Activa">Activas</option>
                        <option value="Suspendida">Suspendidas</option>
                        <option value="Eliminada">Eliminadas</option>
                    </select>
                </div>
            </div>

            <!-- Contador dinámico -->
            <div class="flex items-center justify-between text-xs text-slate-500 pt-2 border-t border-slate-100">
                <span>Mostrando <strong id="countM365Visibles" class="text-blue-600 font-bold"><?= count($cuentas_m365) ?></strong> de <strong class="text-slate-800"><?= count($cuentas_m365) ?></strong> licencias</span>
            </div>
        </div>
    <?php else: ?>
        <div class="bg-white p-4 rounded-2xl flex flex-col md:flex-row gap-3 items-center justify-between border border-slate-200/80 shadow-sm">
            <div class="flex-1 w-full relative flex items-center">
                <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs pointer-events-none"></i>
                <input type="text" id="filtro-busqueda"
                    oninput="toggleClearBtn('filtro-busqueda', 'btn_clear_credenciales'); aplicarFiltros();"
                    onkeydown="if(event.key === 'Escape'){ limpiarBuscador('filtro-busqueda', 'btn_clear_credenciales', aplicarFiltros); }"
                    placeholder="Buscar por tenant, dominio, correo admin o empresa..."
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2 pl-9 pr-9 text-xs text-slate-800 font-medium focus:outline-none focus:border-blue-500 focus:bg-white placeholder-slate-400 transition">
                <button type="button" id="btn_clear_credenciales"
                    onclick="limpiarBuscador('filtro-busqueda', 'btn_clear_credenciales', aplicarFiltros)"
                    class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 hover:bg-slate-200/60 p-1 rounded-full transition-all duration-200 hidden items-center justify-center cursor-pointer"
                    title="Limpiar búsqueda">
                    <i class="fa-solid fa-circle-xmark text-sm"></i>
                </button>
            </div>
            <div class="w-full md:w-64 relative">
                <i class="fa-solid fa-building absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs pointer-events-none"></i>
                <select autocomplete="off" id="filtro-empresa" onchange="aplicarFiltros()"
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2 pl-9 pr-7 text-xs font-medium text-slate-800 focus:outline-none focus:border-blue-500 focus:bg-white transition appearance-none">
                    <option value="">-- Filtrar por Empresa --</option>
                    <?php foreach ($empresas_list as $emp_f): ?>
                        <option value="<?= htmlspecialchars($emp_f['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                            <?= htmlspecialchars($emp_f['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <i class="fa-solid fa-chevron-down absolute right-3.5 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none text-[10px]"></i>
            </div>
        </div>
    <?php endif; ?>

    <!-- ========================================================================= -->
    <!-- PESTAÑA 1: TABLA MICROSOFT 365 & LICENCIAS -->
    <!-- ========================================================================= -->
    <?php if ($tab === 'm365'): ?>
        <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left modern-table text-xs">
                    <thead>
                        <tr>
                            <th class="py-3 px-4 font-semibold text-slate-600">Usuario Asignado</th>
                            <th class="py-3 px-4 font-semibold text-slate-600">Licencia</th>
                            <th class="py-3 px-4 text-center font-semibold text-slate-600">Estado</th>
                            <th class="py-3 px-4 text-right font-semibold text-slate-600">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($cuentas_m365)): ?>
                            <tr>
                                <td colspan="4" class="text-center py-10 text-slate-400">
                                    No hay licencias M365 registradas.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php
                            foreach ($cuentas_m365 as $m365):
                                if ($m365['estado'] === 'Activa') {
                                    $estado_badge = 'bg-emerald-50 text-emerald-700 border border-emerald-200/80';
                                } elseif ($m365['estado'] === 'Suspendida') {
                                    $estado_badge = 'bg-amber-50 text-amber-700 border border-amber-200/80';
                                } else {
                                    $estado_badge = 'bg-rose-50 text-rose-700 border border-rose-200/80';
                                }

                                $nombreAsignado = !empty($m365['empleado_nombre']) ? trim((string) $m365['empleado_nombre']) : '';
                                $estaAsignada   = ($nombreAsignado !== '');
                                if ($estaAsignada) {
                                    $partes = preg_split('/\s+/', $nombreAsignado);
                                    $iniciales = mb_strtoupper(mb_substr($partes[0] ?? 'U', 0, 1, 'UTF-8') . mb_substr($partes[1] ?? '', 0, 1, 'UTF-8'), 'UTF-8');
                                    if (mb_strlen($iniciales, 'UTF-8') < 2) {
                                        $iniciales = mb_strtoupper(mb_substr($nombreAsignado, 0, 2, 'UTF-8'), 'UTF-8');
                                    }
                                } else {
                                    $iniciales = '--';
                                }

                                $cicloVal = !empty($m365['ciclo_facturacion']) ? $m365['ciclo_facturacion'] : 'Mensual';
                                $cicloClass = ($cicloVal === 'Anual')
                                    ? 'bg-amber-50 text-amber-700 border border-amber-200/80'
                                    : 'bg-slate-100 text-slate-600 border border-slate-200/80';

                                $correoLower = strtolower(trim((string) ($m365['correo'] ?? '')));
                                $dominioRow  = ($correoLower !== '' && strpos($correoLower, '@') !== false)
                                    ? '@' . substr($correoLower, strrpos($correoLower, '@') + 1)
                                    : '';

                                $searchText = strtolower(str_replace(
                                    ['á', 'é', 'í', 'ó', 'ú', 'ñ', 'Á', 'É', 'Í', 'Ó', 'Ú', 'Ñ'],
                                    ['a', 'e', 'i', 'o', 'u', 'n', 'a', 'e', 'i', 'o', 'u', 'n'],
                                    ($m365['correo'] ?? '') . ' ' . $nombreAsignado . ' ' . ($m365['licencia_tipo'] ?? '') . ' ' . ($m365['empresa_nombre'] ?? '')
                                ));

                                $m365Json = json_encode($m365, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                            ?>
                                <tr class="item-fila hover:bg-blue-50/30 cursor-pointer transition border-b border-slate-100 group"
                                    data-dominio="<?= htmlspecialchars($dominioRow, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                    data-licencia="<?= htmlspecialchars($m365['licencia_tipo'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                    data-ciclo="<?= htmlspecialchars($cicloVal, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                    data-asignacion="<?= $estaAsignada ? 'asignada' : 'libre' ?>"
                                    data-estado="<?= htmlspecialchars($m365['estado'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                    data-search-text="<?= htmlspecialchars($searchText, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                    data-action="call-json"
                                    data-fn="verDetalleM365"
                                    data-payload='<?= $m365Json ?>'>
                                    <!-- 1. Usuario Asignado (Avatar con iniciales + Nombre + Correo M365) -->
                                    <td class="py-3.5 px-4">
                                        <div class="flex items-center gap-3">
                                            <div class="h-9 w-9 rounded-xl <?= $estaAsignada ? 'bg-blue-50 text-blue-700 border border-blue-200/80' : 'bg-slate-100 text-slate-400 border border-slate-200' ?> flex items-center justify-center text-xs font-bold shrink-0">
                                                <?= htmlspecialchars($iniciales, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                            </div>
                                            <div class="min-w-0">
                                                <div class="text-xs font-bold <?= $estaAsignada ? 'text-slate-800 group-hover:text-blue-600' : 'text-slate-400 italic' ?> truncate transition">
                                                    <?= htmlspecialchars($estaAsignada ? $nombreAsignado : 'Sin Asignar (Disponible)', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                                </div>
                                                <div class="text-[11px] font-mono text-blue-600/90 flex items-center gap-1.5 truncate mt-0.5">
                                                    <i class="fa-solid fa-cloud text-[10px] text-blue-400 shrink-0"></i>
                                                    <span class="truncate"><?= htmlspecialchars($m365['correo'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></span>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <!-- 2. Licencia (Tipo + Ciclo en etiquetas suaves) -->
                                    <td class="py-3.5 px-4">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-blue-50 text-blue-700 border border-blue-200/70 text-[11px] font-semibold">
                                                <i class="fa-solid fa-id-badge text-[10px] text-blue-500"></i>
                                                <?= htmlspecialchars(!empty($m365['licencia_tipo']) ? $m365['licencia_tipo'] : 'Estándar', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                            </span>
                                            <span class="inline-flex items-center gap-1 px-2 py-1 rounded-lg <?= $cicloClass ?> text-[10px] font-semibold">
                                                <i class="fa-regular fa-calendar text-[10px] opacity-75"></i>
                                                <?= htmlspecialchars($cicloVal, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                            </span>
                                        </div>
                                    </td>
                                    <!-- 3. Estado -->
                                    <td class="py-3.5 px-4 text-center">
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold <?= $estado_badge ?>">
                                            <span class="h-1.5 w-1.5 rounded-full <?= $m365['estado'] === 'Activa' ? 'bg-emerald-500' : ($m365['estado'] === 'Suspendida' ? 'bg-amber-500' : 'bg-rose-500') ?>"></span>
                                            <?= htmlspecialchars($m365['estado'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                        </span>
                                    </td>
                                    <!-- 4. Acciones -->
                                    <td class="py-3.5 px-4 text-right">
                                        <div class="flex items-center justify-end gap-1.5" onclick="event.stopPropagation();">
                                            <button type="button"
                                                data-action="call-json"
                                                data-stop-propagation="1"
                                                data-fn="verDetalleM365"
                                                data-payload='<?= $m365Json ?>'
                                                class="h-8 w-8 rounded-lg bg-slate-50 hover:bg-blue-50 border border-slate-200/80 hover:border-blue-200 flex items-center justify-center text-slate-500 hover:text-blue-600 transition"
                                                title="Ver Detalle (cargo, empresa, contraseña y equipo)">
                                                <i class="fa-regular fa-eye text-xs"></i>
                                            </button>
                                            <button type="button"
                                                data-action="call-json"
                                                data-stop-propagation="1"
                                                data-fn="abrirEditarM365"
                                                data-payload='<?= $m365Json ?>'
                                                class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 border border-amber-200/80 text-amber-700 text-[11px] font-semibold transition whitespace-nowrap"
                                                title="Editar Licencia">
                                                <i class="fa-solid fa-pen text-[10px]"></i>
                                                <span>Editar Licencia</span>
                                            </button>
                                            <button type="button"
                                                data-action="confirm-delete-url"
                                                data-stop-propagation="1"
                                                data-url="guardar.php?action=delete_m365&id=<?= (int) $m365['id'] ?>"
                                                data-label="esta cuenta de Microsoft 365"
                                                class="h-8 w-8 rounded-lg hover:bg-rose-50 flex items-center justify-center text-slate-400 hover:text-rose-600 transition"
                                                title="Eliminar Licencia">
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
            <div id="paginacionCredenciales"></div>
        </div>

    <!-- ========================================================================= -->
    <!-- PESTAÑA 2: TABLA TENANTS CLOUD -->
    <!-- ========================================================================= -->
    <?php else: ?>
        <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left modern-table text-xs">
                    <thead>
                        <tr>
                            <th class="py-3 px-3 text-center w-12 font-semibold text-slate-600">#</th>
                            <th class="py-3 px-4 font-semibold text-slate-600">Empresa</th>
                            <th class="py-3 px-4 font-semibold text-slate-600">Nombre Tenant / Dominio</th>
                            <th class="py-3 px-4 font-semibold text-slate-600"><i class="fa-solid fa-envelope text-violet-500 mr-1"></i>Correo Admin</th>
                            <th class="py-3 px-4 font-semibold text-slate-600">Contraseña</th>
                            <th class="py-3 px-4 font-semibold text-slate-600">Portal / Tenant ID</th>
                            <th class="py-3 px-4 font-semibold text-slate-600">Descripción</th>
                            <th class="py-3 px-4 text-center font-semibold text-slate-600">Estado</th>
                            <th class="py-3 px-4 text-center font-semibold text-slate-600">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($tenants)): ?>
                            <tr>
                                <td colspan="9" class="text-center py-16 text-slate-400">
                                    <div class="flex flex-col items-center gap-3">
                                        <div class="h-16 w-16 rounded-3xl bg-violet-50 border border-violet-200 flex items-center justify-center">
                                            <i class="fa-solid fa-building-columns text-2xl text-violet-300"></i>
                                        </div>
                                        <div>
                                            <p class="font-bold text-slate-500 text-sm">No hay Tenants registrados todavía</p>
                                            <p class="text-xs text-slate-400 mt-1">Registra los tenants cloud (Microsoft 365, Google Workspace, etc.) de cada empresa.</p>
                                        </div>
                                        <button type="button" onclick="abrirModalTenant()"
                                            class="mt-2 px-4 py-2 rounded-xl bg-violet-600 hover:bg-violet-700 text-white font-semibold text-xs shadow-sm flex items-center gap-2 transition">
                                            <i class="fa-solid fa-plus text-xs"></i> Registrar Primer Tenant
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php
                            $num_tenant = 1;
                            foreach ($tenants as $tenant):
                                if ($tenant['estado'] === 'Activo') {
                                    $t_badge = 'badge-pill-success';
                                } elseif ($tenant['estado'] === 'En Configuración' || $tenant['estado'] === 'Mantenimiento') {
                                    $t_badge = 'badge-pill-warning';
                                } else {
                                    $t_badge = 'badge-pill-danger';
                                }

                                $t_empresa   = $tenant['empresa_nombre'] ?? 'Sin Empresa';
                                $searchTextT = strtolower(
                                    ($tenant['nombre_tenant'] ?? '') . ' ' .
                                    ($tenant['dominio_principal'] ?? '') . ' ' .
                                    ($tenant['correo'] ?? '') . ' ' .
                                    $t_empresa . ' ' .
                                    ($tenant['descripcion'] ?? '') . ' ' .
                                    ($tenant['tenant_id_cloud'] ?? '')
                                );
                                $tenantJson = json_encode($tenant, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                            ?>
                                <tr class="item-fila hover:bg-violet-50/30 cursor-pointer transition border-b border-slate-100 group"
                                    data-empresa="<?= htmlspecialchars($t_empresa, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                    data-search-text="<?= htmlspecialchars($searchTextT, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                    data-action="call-json"
                                    data-fn="abrirEditarTenant"
                                    data-payload='<?= $tenantJson ?>'>
                                    <td class="py-3 px-3 text-center text-xs font-mono font-medium text-slate-400 group-hover:text-violet-600 num-cell">
                                        <?= $num_tenant++ ?>
                                    </td>
                                    <td class="py-3 px-4 text-xs text-slate-600 font-medium">
                                        <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md bg-slate-50 border border-slate-200 text-slate-700 text-[11px]">
                                            <i class="fa-solid fa-building text-[10px] text-slate-400"></i>
                                            <?= htmlspecialchars($t_empresa, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-4">
                                        <div class="flex items-center gap-2">
                                            <div class="h-7 w-7 rounded-lg bg-violet-50 text-violet-600 border border-violet-200 flex items-center justify-center text-xs font-bold shrink-0">
                                                <i class="fa-solid fa-building-columns text-[11px]"></i>
                                            </div>
                                            <div>
                                                <span class="font-bold text-slate-800 text-xs group-hover:text-violet-600 transition">
                                                    <?= htmlspecialchars($tenant['nombre_tenant'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                                </span>
                                                <?php if (!empty($tenant['dominio_principal'])): ?>
                                                    <div class="text-[10px] text-slate-400 font-mono">
                                                        <?= htmlspecialchars($tenant['dominio_principal'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="py-3 px-4 text-xs font-mono text-slate-700">
                                        <span class="inline-flex items-center gap-1.5 text-violet-600 font-semibold">
                                            <i class="fa-solid fa-envelope text-xs text-violet-500"></i>
                                            <?= htmlspecialchars($tenant['correo'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-4" onclick="event.stopPropagation();">
                                        <?php if (!empty($tenant['tiene_password'])): ?>
                                            <div class="flex items-center gap-2">
                                                <span class="password-text text-xs text-slate-400 font-mono"
                                                    data-tipo="tenant" data-id="<?= (int) $tenant['id'] ?>">••••••••</span>
                                                <button type="button" onclick="event.stopPropagation(); togglePasswordInline(this)"
                                                    class="text-slate-400 hover:text-violet-600 text-xs transition p-1"
                                                    title="Revelar Contraseña">
                                                    <i class="fa-regular fa-eye"></i>
                                                </button>
                                                <button type="button" onclick="event.stopPropagation(); copyPasswordInline(this)"
                                                    class="text-slate-400 hover:text-emerald-600 text-xs transition p-1"
                                                    title="Copiar Contraseña">
                                                    <i class="fa-regular fa-copy"></i>
                                                </button>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-xs text-slate-400 font-normal">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-3 px-4 text-xs" onclick="event.stopPropagation();">
                                        <?php $safePortal = safe_url($tenant['url_portal'] ?? ''); ?>
                                        <?php if ($safePortal !== ''): ?>
                                            <a href="<?= htmlspecialchars($safePortal, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"
                                                class="text-blue-600 hover:text-blue-800 hover:underline font-medium inline-flex items-center gap-1">
                                                <i class="fa-solid fa-arrow-up-right-from-square text-[10px]"></i> Portal
                                            </a>
                                        <?php endif; ?>
                                        <?php if (!empty($tenant['tenant_id_cloud'])): ?>
                                            <div class="text-[10px] text-slate-400 font-mono mt-0.5" title="Tenant ID">
                                                <?= htmlspecialchars($tenant['tenant_id_cloud'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-3 px-4 text-xs text-slate-500 max-w-[180px]">
                                        <span class="line-clamp-2"><?= htmlspecialchars($tenant['descripcion'] ?? '-', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></span>
                                    </td>
                                    <td class="py-3 px-4 text-center">
                                        <span class="badge-pill <?= $t_badge ?>">
                                            <?= htmlspecialchars($tenant['estado'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-4 text-center">
                                        <div class="flex items-center justify-center gap-1" onclick="event.stopPropagation();">
                                            <button type="button"
                                                data-action="call-json"
                                                data-stop-propagation="1"
                                                data-fn="abrirEditarTenant"
                                                data-payload='<?= $tenantJson ?>'
                                                class="h-8 w-8 rounded-lg hover:bg-slate-100 flex items-center justify-center text-slate-400 hover:text-slate-700 transition"
                                                title="Editar">
                                                <i class="fa-solid fa-pen text-xs"></i>
                                            </button>
                                            <button type="button"
                                                data-action="confirm-delete-url"
                                                data-stop-propagation="1"
                                                data-url="guardar.php?action=delete_tenant&id=<?= (int) $tenant['id'] ?>"
                                                data-label="este tenant"
                                                class="h-8 w-8 rounded-lg hover:bg-rose-50 flex items-center justify-center text-slate-400 hover:text-rose-600 transition"
                                                title="Eliminar">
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
            <div id="paginacionTenants"></div>
        </div>
    <?php endif; ?>
</div>

<!-- ========================================================================= -->
<!-- MODALES ACTIVOS (SOLO M365, TENANTS Y ELIMINACIÓN SEGURA) -->
<!-- ========================================================================= -->

<?php if ($tab === 'm365'): ?>
<!-- 1. Modal Registrar Cuenta Microsoft 365 -->
<div id="modal-m365"
    class="fixed inset-0 bg-black/60 backdrop-blur-sm z-50 flex items-center justify-center hidden p-4">
    <div class="bg-white border border-slate-200 rounded-3xl w-full max-w-lg overflow-hidden shadow-2xl animate-fade-in">
        <div class="p-6 border-b border-slate-200 flex items-center justify-between">
            <h3 class="font-bold text-slate-800 flex items-center gap-2">
                <i class="fa-solid fa-cloud text-blue-600"></i> Registrar Cuenta de Microsoft 365
            </h3>
            <button type="button" onclick="cerrarModal('modal-m365')" class="text-slate-400 hover:text-slate-800">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <form autocomplete="off" action="guardar.php?action=add_m365" method="POST" class="p-6 space-y-4">
            <?= csrf_field() ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="m_email" class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Correo Corporativo</label>
                    <input type="email" name="correo" id="m_email" required placeholder="usuario@empresa.com.ni"
                        class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-blue-500">
                </div>
                <div>
                    <label for="m_pass" class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Contraseña de Correo</label>
                    <input type="password" name="password" id="m_pass" required placeholder="••••••••"
                        class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-blue-500">
                </div>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="m_lic" class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Tipo de Licencia</label>
                    <select autocomplete="off" name="licencia_tipo" id="m_lic" required
                        class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-blue-500">
                        <option value="Microsoft 365 Business Basic">M365 Business Basic</option>
                        <option value="Microsoft 365 Business Standard" selected>M365 Business Standard</option>
                        <option value="Microsoft 365 Business Premium">M365 Business Premium</option>
                        <option value="Exchange Online Plan 1">Exchange Online Plan 1</option>
                        <option value="Exchange Online Plan 2">Exchange Online Plan 2</option>
                    </select>
                </div>
                <div>
                    <label for="m_emp" class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Empleado Asignado</label>
                    <select autocomplete="off" name="empleado_id" id="m_emp"
                        onchange="checkNuevoEmpleado(this, 'm_nuevo_emp_div')"
                        class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-blue-500">
                        <option value="">-- Sin Asignar --</option>
                        <option value="NEW_EMP" class="font-bold text-blue-600">+ Escribir Nuevo Empleado...</option>
                        <?php foreach ($empleados as $emp): ?>
                            <option value="<?= (int) $emp['id'] ?>">
                                <?= htmlspecialchars($emp['nombre'] . (!empty($emp['cargo']) ? ' (' . $emp['cargo'] . ')' : ''), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div id="m_nuevo_emp_div" class="hidden mt-2">
                        <input type="text" name="nuevo_empleado_nombre" placeholder="Escribe Nombre y Apellido..."
                            class="w-full bg-blue-50/60 border border-blue-300 rounded-xl py-2.5 px-3 text-xs text-slate-800 focus:outline-none focus:border-blue-500 font-medium">
                    </div>
                </div>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="m_date" class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Fecha de Inicialización</label>
                    <input type="date" name="fecha_inicializacion" id="m_date" value="<?= date('Y-m-d') ?>" readonly
                        onclick="return false;" tabindex="-1"
                        class="w-full bg-slate-200/70 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-600 font-semibold cursor-not-allowed pointer-events-none select-none">
                </div>
                <div>
                    <label for="m_cic" class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Ciclo de Facturación</label>
                    <select autocomplete="off" name="ciclo_facturacion" id="m_cic" required
                        class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-blue-500">
                        <option value="Mensual" selected>Mensual</option>
                        <option value="Anual">Anual</option>
                    </select>
                </div>
            </div>
            <div>
                <label for="m_est" class="text-xs font-semibold text-slate-500 uppercase tracking-wider block mb-2">Estado</label>
                <select autocomplete="off" name="estado" id="m_est" required
                    class="w-full bg-slate-100 border border-slate-200 rounded-xl py-3 px-4 text-sm text-slate-800 focus:outline-none focus:border-blue-500">
                    <option value="Activa">Activa</option>
                    <option value="Suspendida">Suspendida</option>
                    <option value="Eliminada">Eliminada</option>
                </select>
            </div>
            <div class="bg-slate-100 border border-blue-500/10 rounded-xl p-3 text-xs text-slate-500 leading-normal">
                <i class="fa-solid fa-calculator text-blue-500 mr-1"></i>
                La <b>Fecha de Próximo Pago/Renovación</b> se calculará automáticamente en base a la fecha de inicialización y el ciclo seleccionado.
            </div>
            <div class="pt-4 flex gap-3">
                <button type="button" onclick="cerrarModal('modal-m365')"
                    class="flex-1 py-3 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-sm transition">Cancelar</button>
                <button type="submit"
                    class="flex-1 py-3 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-sm tracking-wide shadow-md transition">Guardar Cuenta</button>
            </div>
        </form>
    </div>
</div>

<!-- 2. Modal Detalle Cuenta M365 -->
<div id="modal-det-m365"
    class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[100] flex items-center justify-center hidden p-4">
    <div class="bg-white border border-slate-200 rounded-3xl w-full max-w-lg overflow-hidden shadow-2xl animate-fade-in relative">
        <div class="p-6 border-b border-slate-100 bg-slate-50/80 flex items-center justify-between">
            <div class="flex items-center gap-3">
                <div class="h-10 w-10 rounded-xl bg-blue-500/10 border border-blue-500/20 text-blue-600 flex items-center justify-center text-lg">
                    <i class="fa-solid fa-cloud"></i>
                </div>
                <div>
                    <h3 class="font-bold text-slate-800 text-base" id="dm3_correo">Cuenta M365</h3>
                    <p class="text-xs text-slate-500" id="dm3_licencia">--</p>
                </div>
            </div>
            <button type="button" onclick="cerrarModal('modal-det-m365')"
                class="h-8 w-8 rounded-full hover:bg-slate-200 text-slate-400 hover:text-slate-700 flex items-center justify-center transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="p-6 space-y-4 text-sm">
            <div class="bg-slate-50 p-4 rounded-2xl border border-slate-200 space-y-3">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Usuario Asignado</span>
                        <span class="font-bold text-slate-800" id="dm3_emp">--</span>
                    </div>
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Empresa</span>
                        <span class="font-bold text-slate-800" id="dm3_empresa">--</span>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3 pt-2 border-t border-slate-200">
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Cargo / Departamento</span>
                        <span class="font-bold text-slate-800" id="dm3_cargo">--</span>
                    </div>
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Estado Cuenta</span>
                        <span class="font-bold text-emerald-600" id="dm3_est">--</span>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3 pt-2 border-t border-slate-200">
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Ciclo de Facturación</span>
                        <span class="font-bold text-slate-800" id="dm3_ciclo">--</span>
                    </div>
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Contraseña</span>
                        <div class="flex items-center gap-2 mt-0.5">
                            <input type="password" readonly id="dm3_pass"
                                class="bg-white border border-slate-200 rounded-lg px-2 py-1 text-xs font-mono w-full text-slate-800">
                            <button type="button" onclick="toggleFieldPass('dm3_pass', 'dm3_pass_icon')"
                                class="text-slate-500 hover:text-slate-800 text-xs px-2 py-1 rounded bg-slate-200">
                                <i class="fa-solid fa-eye" id="dm3_pass_icon"></i>
                            </button>
                        </div>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3 pt-2 border-t border-slate-200 text-xs">
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Fecha Inicialización</span>
                        <span class="font-medium text-slate-800" id="dm3_f_init">--</span>
                    </div>
                    <div>
                        <span class="text-[11px] text-slate-400 block font-semibold">Próxima Renovación</span>
                        <span class="font-bold text-slate-800" id="dm3_f_pago">--</span>
                    </div>
                </div>
            </div>

            <div id="dm3_sec_equipo" class="bg-indigo-50/50 p-4 rounded-2xl border border-indigo-200/60 space-y-2">
                <h4 class="text-xs font-bold text-indigo-800 uppercase tracking-wider flex items-center gap-1.5" id="dm3_sec_equipo_title">
                    <i class="fa-solid fa-desktop text-indigo-600"></i> Equipo Asignado
                </h4>
                <div id="dm3_equipos_container" class="space-y-3"></div>
            </div>
        </div>
        <div class="p-4 border-t border-slate-100 bg-slate-50 flex items-center justify-between gap-2">
            <a id="dm3_btn_ver_colaborador" href="../empleados/index.php"
                class="hidden inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white hover:bg-blue-50 border border-slate-200 hover:border-blue-200 text-slate-700 hover:text-blue-700 text-xs font-bold transition">
                <i class="fa-regular fa-user text-xs"></i> Ver Colaborador
            </a>
            <div class="flex items-center gap-2 ml-auto">
                <button type="button" id="dm3_btn_editar_licencia"
                    onclick="if (window.currentM365Det) { cerrarModal('modal-det-m365'); abrirEditarM365(window.currentM365Det); }"
                    class="px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold transition shadow-sm flex items-center gap-1.5">
                    <i class="fa-solid fa-pen text-[11px]"></i> Editar Licencia
                </button>
                <button type="button" onclick="cerrarModal('modal-det-m365')"
                    class="px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold transition shadow-md">
                    Cerrar
                </button>
            </div>
        </div>
    </div>
</div>

<!-- 3. Modal Editar Cuenta M365 (Único) -->
<div id="modal-edit-m365"
    class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[100] flex items-center justify-center hidden p-4">
    <div class="bg-white border border-slate-200 rounded-3xl w-full max-w-xl overflow-hidden shadow-2xl animate-fade-in relative max-h-[90vh] flex flex-col">
        <div class="p-6 border-b border-slate-100 bg-gradient-to-r from-amber-50 to-white flex items-center justify-between shrink-0">
            <div class="flex items-center gap-3">
                <div class="h-10 w-10 rounded-xl bg-amber-500/10 border border-amber-500/20 text-amber-600 flex items-center justify-center text-lg font-bold">
                    <i class="fa-solid fa-pen"></i>
                </div>
                <div>
                    <h3 class="font-bold text-slate-800 text-base">Editar Licencia Microsoft 365</h3>
                    <p class="text-xs text-slate-500" id="em3_subtitulo">--</p>
                </div>
            </div>
            <button type="button" onclick="cerrarModal('modal-edit-m365')"
                class="h-8 w-8 rounded-full hover:bg-slate-200 text-slate-400 hover:text-slate-700 flex items-center justify-center transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form autocomplete="off" action="guardar.php?action=edit_m365" method="POST"
            class="p-6 space-y-4 text-sm overflow-y-auto flex-1">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="em3_id">

            <!-- Sección 1: Datos de la Licencia -->
            <div class="bg-slate-50 p-4 rounded-2xl border border-slate-200 space-y-3">
                <h4 class="text-xs font-bold text-slate-600 uppercase tracking-wider flex items-center gap-1.5 border-b border-slate-200/80 pb-2">
                    <i class="fa-solid fa-cloud text-blue-500"></i> Datos de la Licencia
                </h4>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label class="text-xs font-semibold text-slate-600 block mb-1">Correo M365</label>
                        <input type="email" name="correo" id="em3_correo" required
                            class="w-full bg-white border border-slate-200 rounded-xl py-2 px-3 text-xs text-slate-800 focus:outline-none focus:border-amber-500 font-mono">
                    </div>
                    <div>
                        <label class="text-xs font-semibold text-slate-600 block mb-1">Nueva Contraseña M365 (Opcional)</label>
                        <input type="password" name="password" id="em3_pass" placeholder="Dejar en blanco para mantener"
                            class="w-full bg-white border border-slate-200 rounded-xl py-2 px-3 text-xs text-slate-800 focus:outline-none focus:border-amber-500 font-mono">
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3 pt-1">
                    <div>
                        <label class="text-xs font-semibold text-slate-600 block mb-1">Tipo de Licencia</label>
                        <input type="text" name="licencia_tipo" id="em3_licencia" required
                            class="w-full bg-white border border-slate-200 rounded-xl py-2 px-3 text-xs text-slate-800 focus:outline-none focus:border-amber-500">
                    </div>
                    <div>
                        <label class="text-xs font-semibold text-slate-600 block mb-1">Ciclo de Facturación</label>
                        <select autocomplete="off" name="ciclo_facturacion" id="em3_ciclo" required
                            class="w-full bg-white border border-slate-200 rounded-xl py-2 px-3 text-xs text-slate-800 focus:outline-none focus:border-amber-500">
                            <option value="Mensual">Mensual</option>
                            <option value="Anual">Anual</option>
                        </select>
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3 pt-1">
                    <div>
                        <label class="text-xs font-semibold text-slate-600 block mb-1">Fecha de Inicio</label>
                        <input type="date" name="fecha_inicializacion" id="em3_f_init" required
                            class="w-full bg-white border border-slate-200 rounded-xl py-2 px-3 text-xs text-slate-800 focus:outline-none focus:border-amber-500">
                    </div>
                    <div>
                        <label class="text-xs font-semibold text-slate-600 block mb-1">Estado de la Cuenta</label>
                        <select autocomplete="off" name="estado" id="em3_estado" required
                            class="w-full bg-white border border-slate-200 rounded-xl py-2 px-3 text-xs text-slate-800 focus:outline-none focus:border-amber-500">
                            <option value="Activa">Activa</option>
                            <option value="Suspendida">Suspendida</option>
                            <option value="Eliminada">Eliminada</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Sección 2: Colaborador Asignado (solo vinculación de dueño) -->
            <div class="bg-slate-50 p-4 rounded-2xl border border-slate-200 space-y-3">
                <div class="flex items-center justify-between gap-2 border-b border-slate-200/80 pb-2">
                    <h4 class="text-xs font-bold text-slate-600 uppercase tracking-wider flex items-center gap-1.5">
                        <i class="fa-solid fa-user-check text-violet-500"></i> Colaborador Asignado
                    </h4>
                    <button type="button" id="em3_btn_ver_colaborador"
                        onclick="irAVerColaboradorDesdeEditM365()"
                        class="hidden inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white hover:bg-blue-50 border border-blue-200 text-blue-600 hover:text-blue-700 text-[11px] font-bold transition shadow-sm"
                        title="Ir al módulo de Colaboradores para ver o editar sus datos">
                        <i class="fa-regular fa-user text-[10px]"></i>
                        <span>Ver Colaborador</span>
                    </button>
                </div>
                <div>
                    <label for="em3_empleado_id" class="text-xs font-semibold text-slate-600 block mb-1.5">Asignado a</label>
                    <select autocomplete="off" name="empleado_id" id="em3_empleado_id"
                        onchange="actualizarBtnVerColaboradorM365()"
                        class="w-full bg-white border border-slate-200 rounded-xl py-2.5 px-3 text-xs text-slate-800 focus:outline-none focus:border-amber-500">
                        <option value="" data-nombre="">-- Sin Asignar (Cuenta Disponible / Pool) --</option>
                        <?php foreach ($empleados as $emp): ?>
                            <option value="<?= (int) $emp['id'] ?>"
                                data-nombre="<?= htmlspecialchars($emp['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                                <?= htmlspecialchars($emp['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="text-[11px] text-slate-400 mt-1.5 flex items-center gap-1.5">
                        <i class="fa-solid fa-circle-info text-slate-400 shrink-0"></i>
                        <span>Aquí solo cambias el dueño de la licencia. Para editar nombre, cargo o sucursal, usa <strong class="text-slate-600">Ver Colaborador</strong>.</span>
                    </p>
                </div>
            </div>

            <div class="pt-4 border-t border-slate-100 flex justify-end gap-3 shrink-0">
                <button type="button" onclick="cerrarModal('modal-edit-m365')"
                    class="px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-600 text-xs font-bold transition">
                    Cancelar
                </button>
                <button type="submit"
                    class="px-6 py-2.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold transition shadow-md flex items-center gap-2">
                    <i class="fa-solid fa-check"></i> Guardar Cambios
                </button>
            </div>
        </form>
    </div>
</div>
<?php else: ?>
<!-- Modal Crear/Editar Tenant Cloud -->
<div id="modal-tenant"
    class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[100] flex items-center justify-center hidden p-4">
    <div class="bg-white border border-slate-200 rounded-3xl w-full max-w-lg overflow-hidden shadow-2xl animate-fade-in">
        <div class="p-5 border-b border-slate-100 flex items-center justify-between bg-gradient-to-r from-violet-50 to-white">
            <div class="flex items-center gap-3">
                <div class="h-10 w-10 rounded-2xl bg-violet-100 border border-violet-200 text-violet-700 flex items-center justify-center text-lg font-bold">
                    <i class="fa-solid fa-building-columns"></i>
                </div>
                <div>
                    <h3 class="font-bold text-slate-800 text-sm" id="tenant_modal_title">Nuevo Tenant Cloud</h3>
                    <p class="text-xs text-slate-500">Registra el acceso administrativo al tenant.</p>
                </div>
            </div>
            <button type="button" onclick="cerrarModalTenant()"
                class="h-8 w-8 rounded-full hover:bg-slate-200 text-slate-400 hover:text-slate-700 flex items-center justify-center transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form action="guardar.php?action=save_tenant" method="POST" class="p-5 space-y-4">
            <?= csrf_field() ?>
            <input type="hidden" name="tenant_id" id="tenant_id" value="">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Empresa</label>
                <select name="empresa_id" id="tenant_empresa_id"
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-violet-500 focus:bg-white transition">
                    <option value="">-- Sin Empresa --</option>
                    <?php foreach ($empresas_list as $emp): ?>
                        <option value="<?= (int) $emp['id'] ?>">
                            <?= htmlspecialchars($emp['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Nombre Tenant <span class="text-rose-500">*</span></label>
                    <input type="text" name="nombre_tenant" id="tenant_nombre" required
                        placeholder="Ej: Suministros Integrales"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-violet-500 focus:bg-white transition">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Dominio Principal</label>
                    <input type="text" name="dominio_principal" id="tenant_dominio"
                        placeholder="Ej: suministros.onmicrosoft.com"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-violet-500 focus:bg-white transition">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5"><i class="fa-solid fa-envelope text-violet-500 mr-1"></i>Correo Admin <span class="text-rose-500">*</span></label>
                    <input type="email" name="correo" id="tenant_correo" required
                        placeholder="admin@empresa.com"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-violet-500 focus:bg-white transition">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5"><i class="fa-solid fa-lock text-amber-500 mr-1"></i>Contraseña</label>
                    <div class="relative">
                        <input type="password" name="password" id="tenant_password"
                            placeholder="Contraseña del tenant"
                            class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 pr-10 text-xs font-medium text-slate-800 focus:outline-none focus:border-violet-500 focus:bg-white transition">
                        <button type="button" onclick="toggleTenantPass()"
                            class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 transition">
                            <i class="fa-regular fa-eye text-xs" id="tenant_pass_icon"></i>
                        </button>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Tenant ID Cloud</label>
                    <input type="text" name="tenant_id_cloud" id="tenant_id_cloud_input"
                        placeholder="Ej: xxxxxxxx-xxxx-xxxx-xxxx"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs font-mono font-medium text-slate-800 focus:outline-none focus:border-violet-500 focus:bg-white transition">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">URL Portal Admin</label>
                    <input type="url" name="url_portal" id="tenant_url_portal"
                        placeholder="https://admin.microsoft.com"
                        value="https://admin.microsoft.com"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-violet-500 focus:bg-white transition">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Descripción</label>
                <textarea name="descripcion" id="tenant_descripcion" rows="3"
                    placeholder="Notas sobre este tenant, servicios activos, etc."
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-violet-500 focus:bg-white transition resize-none"></textarea>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Estado</label>
                <select name="estado" id="tenant_estado"
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs font-medium text-slate-800 focus:outline-none focus:border-violet-500 focus:bg-white transition">
                    <option value="Activo">Activo</option>
                    <option value="En Configuración">En Configuración</option>
                    <option value="Mantenimiento">Mantenimiento</option>
                    <option value="Inactivo">Inactivo</option>
                </select>
            </div>

            <div class="flex items-center justify-end gap-3 pt-2 border-t border-slate-100">
                <button type="button" onclick="cerrarModalTenant()"
                    class="px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition">
                    Cancelar
                </button>
                <button type="submit"
                    class="px-5 py-2.5 rounded-xl bg-violet-600 hover:bg-violet-700 text-white text-xs font-bold shadow-md transition flex items-center gap-2">
                    <i class="fa-solid fa-floppy-disk"></i> Guardar Tenant
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modal Eliminar Registro (POST + CSRF) -->
<div id="modal-eliminar-cred" class="fixed inset-0 bg-black/60 backdrop-blur-sm z-[9999] flex items-center justify-center hidden p-4">
    <div class="bg-white border border-slate-200 rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl animate-fade-in text-center p-8">
        <div class="h-16 w-16 bg-rose-100 text-rose-500 rounded-full flex items-center justify-center text-3xl mx-auto mb-4">
            <i class="fa-solid fa-triangle-exclamation"></i>
        </div>
        <h3 class="font-bold text-slate-800 text-xl mb-2">Eliminar Registro</h3>
        <p class="text-slate-500 text-sm mb-6" id="txt_eliminar_cred">¿Estás seguro que deseas eliminar este registro? Esta acción es irreversible.</p>
        <div class="flex gap-3 w-full">
            <button type="button" onclick="cerrarModal('modal-eliminar-cred')"
                class="flex-1 py-3 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-sm transition">Cancelar</button>
            <form id="form_confirmar_eliminar_cred" method="POST" action="guardar.php" class="flex-1 m-0">
                <?= csrf_field() ?>
                <input type="hidden" name="action" id="del_cred_action" value="">
                <input type="hidden" name="id" id="del_cred_id" value="">
                <button type="submit" id="btn_confirmar_eliminar_cred"
                    class="w-full py-3 rounded-xl bg-rose-500 hover:bg-rose-600 text-white font-bold text-sm transition shadow-lg shadow-rose-500/30 flex items-center justify-center">Sí, eliminar</button>
            </form>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- JAVASCRIPT LIMPIO (M365, TENANTS, REVEAL API Y FILTROS) -->
<!-- ========================================================================= -->
<script>
    function abrirModal(id) {
        const modal = document.getElementById(id);
        if (!modal) return;
        const isEditOrDetail = id.includes('edit') || id.includes('det') || id.includes('eliminar');
        if (!isEditOrDetail) {
            modal.querySelectorAll('form').forEach(f => f.reset());
            modal.querySelectorAll('select').forEach(s => {
                if (!s.closest('form')) s.selectedIndex = 0;
            });
        }
        modal.classList.remove('hidden');
    }

    function cerrarModal(id) {
        const modal = document.getElementById(id);
        if (modal) modal.classList.add('hidden');
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function normStr(str) {
        return (str || '')
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .trim();
    }

    // Revelación segura bajo demanda vía api/reveal.php
    async function revealPasswordApi(tipo, id) {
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
            console.error('Error revelando contraseña:', e);
            return null;
        }
    }

    async function togglePasswordInline(btn) {
        const span = btn.parentElement.querySelector('.password-text');
        const icon = btn.querySelector('i');
        const tipo = span.getAttribute('data-tipo');
        const id   = span.getAttribute('data-id');

        if (span.innerText === '••••••••') {
            let plainPass = span.getAttribute('data-loaded-pass');
            if (!plainPass) {
                const prevClass = icon.className;
                icon.className = 'fa-solid fa-spinner fa-spin text-slate-400';
                plainPass = await revealPasswordApi(tipo, id);
                if (plainPass === null) {
                    icon.className = prevClass;
                    showToast('No se pudo descifrar o no está autorizado.', 'error');
                    return;
                }
                span.setAttribute('data-loaded-pass', plainPass);
            }
            span.innerText = plainPass;
            span.classList.remove('text-slate-400');
            span.classList.add('text-cyan-600', 'font-bold');
            icon.className = 'fa-regular fa-eye-slash';
        } else {
            span.innerText = '••••••••';
            span.classList.remove('text-cyan-600', 'font-bold');
            span.classList.add('text-slate-400');
            icon.className = 'fa-regular fa-eye';
        }
    }

    async function copyPasswordInline(btn) {
        const span = btn.parentElement.querySelector('.password-text');
        const icon = btn.querySelector('i');
        const tipo = span.getAttribute('data-tipo');
        const id   = span.getAttribute('data-id');

        let plainPass = span.getAttribute('data-loaded-pass');
        if (!plainPass) {
            const originalClass = icon.className;
            icon.className = 'fa-solid fa-spinner fa-spin text-slate-400';
            plainPass = await revealPasswordApi(tipo, id);
            icon.className = originalClass;
            if (plainPass === null) {
                showToast('No se pudo descifrar o no está autorizado.', 'error');
                return;
            }
            span.setAttribute('data-loaded-pass', plainPass);
        }

        navigator.clipboard.writeText(plainPass).then(() => {
            const originalClass = icon.className;
            icon.className = 'fa-solid fa-check text-emerald-500';
            setTimeout(() => { icon.className = originalClass; }, 1200);
        }).catch(err => {
            console.error('Error al copiar:', err);
        });
    }

    async function toggleFieldPass(inputId, iconId) {
        const inp = document.getElementById(inputId);
        const ico = document.getElementById(iconId);
        if (!inp) return;

        if (inp.dataset.tipo && inp.dataset.id && (inp.value === '••••••••' || inp.value === '')) {
            const prevClass = ico ? ico.className : '';
            if (ico) ico.className = 'fa-solid fa-spinner fa-spin text-slate-500';
            const plain = await revealPasswordApi(inp.dataset.tipo, inp.dataset.id);
            if (plain !== null) {
                inp.value = plain;
            } else {
                if (ico) ico.className = prevClass;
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

    function confirmarEliminar(url, texto) {
        let action = '';
        let id = '';
        if (typeof url === 'string' && url.includes('action=')) {
            try {
                const u = new URL(url, window.location.href);
                action = u.searchParams.get('action') || '';
                id     = u.searchParams.get('id') || '';
            } catch (e) {
                const mAct = url.match(/action=([^&]+)/);
                const mId  = url.match(/id=([^&]+)/);
                if (mAct) action = mAct[1];
                if (mId)  id     = mId[1];
            }
        }
        document.getElementById('del_cred_action').value = action;
        document.getElementById('del_cred_id').value     = id;
        document.getElementById('txt_eliminar_cred').innerText = `¿Seguro que deseas eliminar ${texto}? Esta acción es irreversible y los datos se perderán.`;
        abrirModal('modal-eliminar-cred');
    }

    function checkNuevoEmpleado(selectEl, targetDivId) {
        const target = document.getElementById(targetDivId);
        if (!target) return;
        if (selectEl.value === 'NEW_EMP') {
            target.classList.remove('hidden');
            const inp = target.querySelector('input');
            if (inp) inp.focus();
        } else {
            target.classList.add('hidden');
        }
    }

    // ===== FUNCIONES M365 =====
    window.currentM365Det = null;
    function verDetalleM365(m3) {
        window.currentM365Det = m3;
        document.getElementById('dm3_correo').innerText   = m3.correo || 'Cuenta M365';
        document.getElementById('dm3_licencia').innerText = m3.licencia_tipo || '';
        document.getElementById('dm3_emp').innerText      = m3.empleado_nombre || 'Sin Asignar';
        document.getElementById('dm3_empresa').innerText  = m3.empresa_nombre || 'Mastertec';
        document.getElementById('dm3_cargo').innerText    = m3.empleado_cargo || m3.empleado_depto || '-';
        document.getElementById('dm3_est').innerText      = m3.estado || 'Activa';
        document.getElementById('dm3_ciclo').innerText    = m3.ciclo_facturacion || 'Mensual';

        const btnVerColab = document.getElementById('dm3_btn_ver_colaborador');
        if (btnVerColab) {
            if (m3.empleado_id && m3.empleado_nombre) {
                btnVerColab.href = '../empleados/index.php?search=' + encodeURIComponent(m3.empleado_nombre);
                btnVerColab.classList.remove('hidden');
            } else {
                btnVerColab.href = '../empleados/index.php';
                btnVerColab.classList.add('hidden');
            }
        }

        const dm3Pass = document.getElementById('dm3_pass');
        dm3Pass.value        = m3.tiene_password ? '••••••••' : '';
        dm3Pass.dataset.tipo = 'm365';
        dm3Pass.dataset.id   = m3.id || '';
        dm3Pass.type         = 'password';
        document.getElementById('dm3_pass_icon').className = 'fa-solid fa-eye';

        document.getElementById('dm3_f_init').innerText = m3.fecha_inicializacion || '--';
        document.getElementById('dm3_f_pago').innerText = m3.fecha_proximo_pago || '--';

        const container = document.getElementById('dm3_equipos_container');
        const titleEl   = document.getElementById('dm3_sec_equipo_title');
        container.innerHTML = '';

        const equipos = m3.equipos_asignados || [];
        if (equipos.length > 0) {
            titleEl.innerHTML = `<i class="fa-solid fa-desktop text-indigo-600"></i> ${equipos.length > 1 ? 'Equipos Asignados' : 'Equipo Asignado'}`;
            equipos.forEach(eq => {
                const tipo = (eq.tipo || '').toLowerCase();
                let iconClass = 'fa-solid fa-desktop';
                if (tipo.includes('laptop')) iconClass = 'fa-solid fa-laptop';
                else if (tipo.includes('impresora')) iconClass = 'fa-solid fa-print';
                else if (tipo.includes('servidor')) iconClass = 'fa-solid fa-server';

                const desc   = `[${eq.tipo || ''}] ${eq.marca || ''} ${eq.modelo || ''}`.trim();
                const snText = eq.sn ? `S/N: ${eq.sn}` : '';

                const eqDiv = document.createElement('div');
                eqDiv.className = 'flex items-center gap-3 border-b border-indigo-100/40 pb-2 last:border-0 last:pb-0';
                eqDiv.innerHTML = `
                    <div class="h-9 w-9 rounded-xl bg-indigo-100 border border-indigo-200 text-indigo-600 flex items-center justify-center text-sm shrink-0">
                        <i class="${iconClass}"></i>
                    </div>
                    <div>
                        <span class="font-bold text-slate-800 text-sm block">${escapeHtml(desc)}</span>
                        <span class="text-[11px] text-slate-500 font-mono">${escapeHtml(snText)}</span>
                    </div>
                `;
                container.appendChild(eqDiv);
            });
        } else {
            titleEl.innerHTML = `<i class="fa-solid fa-desktop text-indigo-600"></i> Equipo Asignado`;
            container.innerHTML = `
                <div class="flex items-center gap-3">
                    <div class="h-9 w-9 rounded-xl bg-indigo-100 border border-indigo-200 text-indigo-600 flex items-center justify-center text-sm shrink-0">
                        <i class="fa-solid fa-desktop"></i>
                    </div>
                    <div>
                        <span class="font-bold text-slate-800 text-sm block">Sin equipo asignado</span>
                    </div>
                </div>
            `;
        }

        abrirModal('modal-det-m365');
    }

    function actualizarBtnVerColaboradorM365() {
        const sel = document.getElementById('em3_empleado_id');
        const btn = document.getElementById('em3_btn_ver_colaborador');
        if (!sel || !btn) return;
        const opt = sel.selectedIndex >= 0 ? sel.options[sel.selectedIndex] : null;
        const nombre = (opt && sel.value) ? (opt.getAttribute('data-nombre') || opt.textContent || '').trim() : '';
        if (sel.value && nombre) {
            btn.dataset.nombre = nombre;
            btn.classList.remove('hidden');
        } else {
            btn.dataset.nombre = '';
            btn.classList.add('hidden');
        }
    }

    function irAVerColaboradorDesdeEditM365() {
        const btn = document.getElementById('em3_btn_ver_colaborador');
        const nombre = (btn?.dataset?.nombre || '').trim();
        cerrarModal('modal-edit-m365');
        window.location.href = nombre
            ? '../empleados/index.php?search=' + encodeURIComponent(nombre)
            : '../empleados/index.php';
    }

    function abrirEditarM365(m3) {
        document.getElementById('em3_id').value          = m3.id || '';
        document.getElementById('em3_subtitulo').innerText = (m3.empleado_nombre || 'Cuenta Disponible') + ' · ' + (m3.correo || '');
        document.getElementById('em3_correo').value      = m3.correo || '';
        document.getElementById('em3_empleado_id').value = m3.empleado_id || '';
        document.getElementById('em3_pass').value        = '';
        document.getElementById('em3_licencia').value    = m3.licencia_tipo || '';
        document.getElementById('em3_estado').value      = m3.estado || 'Activa';
        document.getElementById('em3_f_init').value      = m3.fecha_inicializacion || '<?= date('Y-m-d') ?>';
        document.getElementById('em3_ciclo').value       = m3.ciclo_facturacion || 'Mensual';
        actualizarBtnVerColaboradorM365();
        abrirModal('modal-edit-m365');
    }

    // ===== FUNCIONES TENANTS =====
    function abrirModalTenant() {
        document.getElementById('tenant_modal_title').textContent = 'Nuevo Tenant Cloud';
        document.getElementById('tenant_id').value                = '';
        document.getElementById('tenant_empresa_id').value        = '';
        document.getElementById('tenant_nombre').value            = '';
        document.getElementById('tenant_dominio').value           = '';
        document.getElementById('tenant_correo').value            = '';
        document.getElementById('tenant_password').value          = '';
        document.getElementById('tenant_password').required       = true;
        document.getElementById('tenant_password').placeholder    = 'Contraseña del tenant';
        document.getElementById('tenant_id_cloud_input').value    = '';
        document.getElementById('tenant_url_portal').value        = 'https://admin.microsoft.com';
        document.getElementById('tenant_descripcion').value       = '';
        document.getElementById('tenant_estado').value            = 'Activo';
        document.getElementById('modal-tenant')?.classList.remove('hidden');
    }

    function abrirEditarTenant(t) {
        document.getElementById('tenant_modal_title').textContent = 'Editar Tenant: ' + (t.nombre_tenant || '');
        document.getElementById('tenant_id').value                = t.id || '';
        document.getElementById('tenant_empresa_id').value        = t.empresa_id || '';
        document.getElementById('tenant_nombre').value            = t.nombre_tenant || '';
        document.getElementById('tenant_dominio').value           = t.dominio_principal || '';
        document.getElementById('tenant_correo').value            = t.correo || '';
        document.getElementById('tenant_password').value          = '';
        document.getElementById('tenant_password').required       = false;
        document.getElementById('tenant_password').placeholder    = 'Dejar vacío para mantener actual';
        document.getElementById('tenant_id_cloud_input').value    = t.tenant_id_cloud || '';
        document.getElementById('tenant_url_portal').value        = t.url_portal || 'https://admin.microsoft.com';
        document.getElementById('tenant_descripcion').value       = t.descripcion || '';
        document.getElementById('tenant_estado').value            = t.estado || 'Activo';
        document.getElementById('modal-tenant')?.classList.remove('hidden');
    }

    function cerrarModalTenant() {
        document.getElementById('modal-tenant')?.classList.add('hidden');
    }

    function toggleTenantPass() {
        const inp  = document.getElementById('tenant_password');
        const icon = document.getElementById('tenant_pass_icon');
        if (!inp || !icon) return;
        if (inp.type === 'password') {
            inp.type = 'text';
            icon.className = 'fa-regular fa-eye-slash text-xs';
        } else {
            inp.type = 'password';
            icon.className = 'fa-regular fa-eye text-xs';
        }
    }

    const modalTenantEl = document.getElementById('modal-tenant');
    if (modalTenantEl) {
        modalTenantEl.addEventListener('click', function (e) {
            if (e.target === this) cerrarModalTenant();
        });
    }

    // ===== FILTROS Y PAGINACIÓN =====
    let paginadorCredenciales = null;

    function limpiarFiltrosM365() {
        ['filtro-busqueda', 'filtro-dominio', 'filtro-licencia', 'filtro-ciclo', 'filtro-asignacion', 'filtro-estado'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.value = '';
        });
        aplicarFiltros();
    }

    function filtroRapidoM365(modo) {
        const estadoEl = document.getElementById('filtro-estado');
        const asigEl   = document.getElementById('filtro-asignacion');
        if (estadoEl) estadoEl.value = '';
        if (asigEl) asigEl.value = '';
        if (modo === 'activas' && estadoEl) estadoEl.value = 'Activa';
        else if (modo === 'suspendidas' && estadoEl) estadoEl.value = 'Suspendida';
        else if (modo === 'libres' && asigEl) asigEl.value = 'libre';
        aplicarFiltros();
    }

    function aplicarFiltros() {
        const queryInput    = document.getElementById('filtro-busqueda');
        const dominioSelect = document.getElementById('filtro-dominio');
        const licSelect     = document.getElementById('filtro-licencia');
        const cicloSelect   = document.getElementById('filtro-ciclo');
        const asigSelect    = document.getElementById('filtro-asignacion');
        const estadoSelect  = document.getElementById('filtro-estado');
        const empresaSelect = document.getElementById('filtro-empresa');
        if (!queryInput) return;

        if (typeof toggleClearBtn === 'function') {
            toggleClearBtn('filtro-busqueda', 'btn_clear_credenciales');
        }

        const query   = normStr(queryInput.value);
        const dominio = dominioSelect ? normStr(dominioSelect.value) : '';
        const lic     = licSelect ? normStr(licSelect.value) : '';
        const ciclo   = cicloSelect ? normStr(cicloSelect.value) : '';
        const asig    = asigSelect ? normStr(asigSelect.value) : '';
        const estado  = estadoSelect ? normStr(estadoSelect.value) : '';
        const empresa = empresaSelect ? normStr(empresaSelect.value) : '';

        sessionStorage.setItem('filtro_query_<?= $tab ?>', queryInput.value);
        if (dominioSelect) sessionStorage.setItem('filtro_dominio_m365', dominioSelect.value);
        if (licSelect) sessionStorage.setItem('filtro_licencia_m365', licSelect.value);
        if (cicloSelect) sessionStorage.setItem('filtro_ciclo_m365', cicloSelect.value);
        if (asigSelect) sessionStorage.setItem('filtro_asig_m365', asigSelect.value);
        if (estadoSelect) sessionStorage.setItem('filtro_estado_m365', estadoSelect.value);
        if (empresaSelect) sessionStorage.setItem('filtro_empresa_tenants', empresaSelect.value);

        if (window.paginadorCredenciales) {
            window.paginadorCredenciales.setFilter(row => {
                const searchText = normStr(row.getAttribute('data-search-text') || '');
                const matchesSearch = (query === '') || searchText.includes(query);

                if (estadoSelect) {
                    const rowDominio = normStr(row.getAttribute('data-dominio') || '');
                    const rowLic     = normStr(row.getAttribute('data-licencia') || '');
                    const rowCiclo   = normStr(row.getAttribute('data-ciclo') || '');
                    const rowAsig    = normStr(row.getAttribute('data-asignacion') || '');
                    const rowEstado  = normStr(row.getAttribute('data-estado') || '');

                    return matchesSearch
                        && (dominio === '' || rowDominio === dominio)
                        && (lic === '' || rowLic === lic)
                        && (ciclo === '' || rowCiclo === ciclo)
                        && (asig === '' || rowAsig === asig)
                        && (estado === '' || rowEstado === estado);
                }
                if (empresaSelect) {
                    const rowEmpresa = normStr(row.getAttribute('data-empresa') || '');
                    const matchesEmpresa = (empresa === '') || (rowEmpresa === empresa) || rowEmpresa.includes(empresa);
                    return matchesSearch && matchesEmpresa;
                }
                return matchesSearch;
            });
        }
    }

    function initCredencialesPage() {
        const pagContainer = document.getElementById('paginacionCredenciales') || document.getElementById('paginacionTenants');
        if (typeof TablePaginator !== 'undefined' && document.querySelector('table.modern-table') && pagContainer) {
            paginadorCredenciales = new TablePaginator({
                table: 'table.modern-table',
                container: '#' + pagContainer.id,
                itemLabel: pagContainer.id === 'paginacionTenants' ? 'tenants' : 'licencias',
                pageSize: 15,
                counterEl: pagContainer.id === 'paginacionCredenciales' ? '#countM365Visibles' : null
            });
            window.paginadorCredenciales = paginadorCredenciales;
        }

        const restore = (id, key) => {
            const el = document.getElementById(id);
            const val = sessionStorage.getItem(key);
            if (el && val !== null) el.value = val;
        };
        restore('filtro-busqueda', 'filtro_query_<?= $tab ?>');
        restore('filtro-dominio', 'filtro_dominio_m365');
        restore('filtro-licencia', 'filtro_licencia_m365');
        restore('filtro-ciclo', 'filtro_ciclo_m365');
        restore('filtro-asignacion', 'filtro_asig_m365');
        restore('filtro-estado', 'filtro_estado_m365');
        restore('filtro-empresa', 'filtro_empresa_tenants');

        aplicarFiltros();

        // Deep-link desde Ficha 360° ("Gestionar Licencia"): abrir automáticamente el modal de edición
        const autoEditM365 = <?= $auto_edit_m365_record ? json_encode($auto_edit_m365_record, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) : 'null' ?>;
        if (autoEditM365) {
            abrirEditarM365(autoEditM365);
            if (window.history && window.history.replaceState) {
                const cleanUrl = new URL(window.location.href);
                cleanUrl.searchParams.delete('edit_m365');
                window.history.replaceState({}, '', cleanUrl.toString());
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initCredencialesPage);
    } else {
        initCredencialesPage();
    }
</script>

<?php
require_once __DIR__ . '/../../includes/footer.php';
?>
