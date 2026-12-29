<?php
/**
 * Dashboard Ejecutivo Multi-Empresa - Gestión IT
 * Clean UI (Tailwind CSS) + Consultas SQL Consolidadas con PDO Prepared Statements
 */

require_once __DIR__ . '/config/conexion.php';

$db_connected = false;
$setup_needed = false;

$filtro_empresa_id  = (isset($_GET['empresa_id']) && $_GET['empresa_id'] !== '') ? max(0, (int) $_GET['empresa_id']) : 0;
$filtro_sucursal_id = (isset($_GET['sucursal_id']) && $_GET['sucursal_id'] !== '') ? max(0, (int) $_GET['sucursal_id']) : 0;

$empresas_lista          = [];
$sucursales_catalogo     = [];
$sucursales_sedes        = [];
$top5_sucursales         = [];
$total_sucursales_global = 0;

$kpis = [
    'total_equipos'       => 0,
    'total_laptops'       => 0,
    'total_desktops'      => 0,
    'total_impresoras'    => 0,
    'total_colaboradores' => 0,
    'total_m365'          => 0,
    'tareas_pendientes'   => 0,
    'total_enlaces_wan'   => 0,
    'enlaces_activos'     => 0,
    'total_wifi'          => 0,
    'total_llaves'        => 0,
    'cred_equipos'        => 0,
    'cred_web'            => 0,
    'cred_personales'     => 0,
    'total_sucursales'    => 0,
];

$buildBranchFilter = static function (string $alias, int $empId, int $sucId, array &$params, bool $hasExistingWhere = false): string {
    $clauses = [];
    if ($empId > 0) {
        $clauses[] = "{$alias}.empresa_id = ?";
        $params[]  = $empId;
    }
    if ($sucId > 0) {
        $clauses[] = "{$alias}.id = ?";
        $params[]  = $sucId;
    }
    if (empty($clauses)) {
        return '';
    }
    return ($hasExistingWhere ? ' AND ' : ' WHERE ') . implode(' AND ', $clauses);
};

$obtenerInicialesPais = static function (string $sucursal, string $ubicacion): array {
    $txt = mb_strtolower($sucursal . ' ' . $ubicacion, 'UTF-8');
    if (str_contains($txt, 'honduras') || str_contains($txt, 'tegucigalpa') || str_contains($txt, 'san pedro')) {
        return ['code' => 'HN', 'pais' => 'Honduras', 'bg' => 'bg-sky-50 text-sky-700 border-sky-200'];
    }
    if (str_contains($txt, 'salvador')) {
        return ['code' => 'SV', 'pais' => 'El Salvador', 'bg' => 'bg-indigo-50 text-indigo-700 border-indigo-200'];
    }
    if (str_contains($txt, 'dominicana')) {
        return ['code' => 'DO', 'pais' => 'Rep. Dominicana', 'bg' => 'bg-rose-50 text-rose-700 border-rose-200'];
    }
    return ['code' => 'NI', 'pais' => 'Nicaragua', 'bg' => 'bg-blue-50 text-blue-700 border-blue-200'];
};

try {
    $db = Database::getConexion();
    $db_connected = true;

    $checkTable = $db->query("SHOW TABLES LIKE 'equipos'");
    if ($checkTable->rowCount() === 0) {
        $setup_needed = true;
    } else {
        // 1. Catálogo de Empresas y Sucursales (para selectores en cascada)
        $catRows = $db->query("
            SELECT s.id AS sucursal_id,
                   s.nombre AS sucursal_nombre,
                   s.ubicacion,
                   e.id AS empresa_id,
                   e.nombre AS empresa_nombre
            FROM sucursales s
            INNER JOIN empresas e ON s.empresa_id = e.id
            ORDER BY e.nombre ASC, s.nombre ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $empresas_vistas = [];
        foreach ($catRows as $cr) {
            $eid = (int) $cr['empresa_id'];
            if (!isset($empresas_vistas[$eid])) {
                $empresas_vistas[$eid] = true;
                $empresas_lista[] = [
                    'id'     => $eid,
                    'nombre' => $cr['empresa_nombre'],
                ];
            }
            $sucursales_catalogo[] = [
                'id'         => (int) $cr['sucursal_id'],
                'nombre'     => $cr['sucursal_nombre'],
                'ubicacion'  => $cr['ubicacion'] ?? '',
                'empresa_id' => $eid,
                'empresa'    => $cr['empresa_nombre'],
            ];
        }
        $total_sucursales_global = count($sucursales_catalogo);

        // 2. KPIs Consolidados en una sola consulta SQL con filtros dinámicos
        $kpiParams = [];

        $fEq      = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, false);
        $fLap     = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, true);
        $fDesk    = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, true);
        $fImp     = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, false);
        $fEmp     = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, true);
        $fM365    = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, true);
        $fWan     = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, false);
        $fWanAct  = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, true);
        $fWifi    = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, false);
        $fCredEq  = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, false);
        $fCredPer = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, false);
        $fSuc     = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $kpiParams, false);

        $sqlKpis = "
            SELECT
                (SELECT COUNT(*) FROM equipos eq INNER JOIN sucursales s ON eq.sucursal_id = s.id{$fEq}) AS total_equipos,
                (SELECT COUNT(*) FROM equipos eq INNER JOIN sucursales s ON eq.sucursal_id = s.id WHERE eq.tipo = 'Laptop'{$fLap}) AS total_laptops,
                (SELECT COUNT(*) FROM equipos eq INNER JOIN sucursales s ON eq.sucursal_id = s.id WHERE eq.tipo = 'Desktop'{$fDesk}) AS total_desktops,
                (SELECT COUNT(*) FROM impresoras imp INNER JOIN sucursales s ON imp.sucursal_id = s.id{$fImp}) AS total_impresoras,
                (SELECT COUNT(*) FROM empleados emp INNER JOIN sucursales s ON emp.sucursal_id = s.id WHERE (emp.cargo IS NULL OR emp.cargo NOT IN ('Sucursal', 'Empresa')){$fEmp}) AS total_colaboradores,
                (SELECT COUNT(*) FROM cuentas_m365 c LEFT JOIN empleados emp ON c.empleado_id = emp.id LEFT JOIN sucursales s ON emp.sucursal_id = s.id WHERE c.estado = 'Activa'{$fM365}) AS total_m365,
                (SELECT COUNT(*) FROM proveedores_internet pi INNER JOIN sucursales s ON pi.sucursal_id = s.id{$fWan}) AS total_enlaces_wan,
                (SELECT COUNT(*) FROM proveedores_internet pi INNER JOIN sucursales s ON pi.sucursal_id = s.id WHERE pi.estado = 'Activo'{$fWanAct}) AS enlaces_activos,
                (SELECT COUNT(*) FROM redes_wifi rw INNER JOIN sucursales s ON rw.sucursal_id = s.id{$fWifi}) AS total_wifi,
                (SELECT COUNT(*) FROM credenciales_equipos ce INNER JOIN equipos eq ON ce.equipo_id = eq.id INNER JOIN sucursales s ON eq.sucursal_id = s.id{$fCredEq}) AS cred_equipos,
                (SELECT COUNT(*) FROM credenciales_web) AS cred_web,
                (SELECT COUNT(*) FROM credenciales_personales cp INNER JOIN empleados emp ON cp.empleado_id = emp.id INNER JOIN sucursales s ON emp.sucursal_id = s.id{$fCredPer}) AS cred_personales,
                (SELECT COUNT(*) FROM tareas_it WHERE estado IN ('Pendiente', 'En Progreso')) AS tareas_pendientes,
                (SELECT COUNT(*) FROM sucursales s{$fSuc}) AS total_sucursales
        ";

        $stmtKpis = $db->prepare($sqlKpis);
        $stmtKpis->execute($kpiParams);
        $kpiRow = $stmtKpis->fetch(PDO::FETCH_ASSOC) ?: [];

        $kpis['total_equipos']       = (int) ($kpiRow['total_equipos'] ?? 0);
        $kpis['total_laptops']       = (int) ($kpiRow['total_laptops'] ?? 0);
        $kpis['total_desktops']      = (int) ($kpiRow['total_desktops'] ?? 0);
        $kpis['total_impresoras']    = (int) ($kpiRow['total_impresoras'] ?? 0);
        $kpis['total_colaboradores'] = (int) ($kpiRow['total_colaboradores'] ?? 0);
        $kpis['total_m365']          = (int) ($kpiRow['total_m365'] ?? 0);
        $kpis['total_enlaces_wan']   = (int) ($kpiRow['total_enlaces_wan'] ?? 0);
        $kpis['enlaces_activos']     = (int) ($kpiRow['enlaces_activos'] ?? 0);
        $kpis['total_wifi']          = (int) ($kpiRow['total_wifi'] ?? 0);
        $kpis['cred_equipos']        = (int) ($kpiRow['cred_equipos'] ?? 0);
        $kpis['cred_web']            = (int) ($kpiRow['cred_web'] ?? 0);
        $kpis['cred_personales']     = (int) ($kpiRow['cred_personales'] ?? 0);
        $kpis['tareas_pendientes']   = (int) ($kpiRow['tareas_pendientes'] ?? 0);
        $kpis['total_sucursales']    = (int) ($kpiRow['total_sucursales'] ?? 0);
        $kpis['total_llaves']        = $kpis['cred_equipos'] + $kpis['cred_web'] + $kpis['cred_personales'] + $kpis['total_m365'];

        // 3. Directorio Operativo de Sedes (LEFT JOIN + GROUP BY en SQL)
        $sedesParams = [];
        $sedesWhere  = $buildBranchFilter('s', $filtro_empresa_id, $filtro_sucursal_id, $sedesParams, false);

        $sqlSedes = "
            SELECT
                s.id AS sucursal_id,
                s.nombre AS sucursal_nombre,
                s.ubicacion,
                e.id AS empresa_id,
                e.nombre AS empresa_nombre,
                COALESCE(e.estado, 'Activo') AS estado,
                COALESCE(MAX(eq_agg.total_equipos), 0) AS total_equipos,
                COALESCE(MAX(eq_agg.laptops), 0) AS laptops,
                COALESCE(MAX(eq_agg.desktops), 0) AS desktops,
                COALESCE(MAX(imp_agg.impresoras), 0) AS impresoras,
                COALESCE(MAX(emp_agg.colaboradores), 0) AS colaboradores,
                COALESCE(MAX(m365_agg.m365_cuentas), 0) AS m365_cuentas,
                COALESCE(MAX(wan_agg.total_enlaces), 0) AS total_enlaces,
                MAX(wan_agg.isp_nombre) AS isp_nombre,
                MAX(wan_agg.isp_velocidad) AS isp_velocidad,
                (
                    COALESCE(MAX(ce_agg.cred_equipos), 0)
                    + COALESCE(MAX(cp_agg.cred_personales), 0)
                    + COALESCE(MAX(wifi_agg.total_wifi), 0)
                ) AS total_llaves
            FROM sucursales s
            LEFT JOIN empresas e ON s.empresa_id = e.id
            LEFT JOIN (
                SELECT sucursal_id,
                       COUNT(id) AS total_equipos,
                       SUM(CASE WHEN tipo = 'Laptop' THEN 1 ELSE 0 END) AS laptops,
                       SUM(CASE WHEN tipo = 'Desktop' THEN 1 ELSE 0 END) AS desktops
                FROM equipos
                GROUP BY sucursal_id
            ) eq_agg ON eq_agg.sucursal_id = s.id
            LEFT JOIN (
                SELECT sucursal_id, COUNT(id) AS impresoras
                FROM impresoras
                GROUP BY sucursal_id
            ) imp_agg ON imp_agg.sucursal_id = s.id
            LEFT JOIN (
                SELECT sucursal_id, COUNT(id) AS colaboradores
                FROM empleados
                WHERE cargo IS NULL OR cargo NOT IN ('Sucursal', 'Empresa')
                GROUP BY sucursal_id
            ) emp_agg ON emp_agg.sucursal_id = s.id
            LEFT JOIN (
                SELECT emp.sucursal_id, COUNT(c.id) AS m365_cuentas
                FROM cuentas_m365 c
                INNER JOIN empleados emp ON c.empleado_id = emp.id
                WHERE c.estado = 'Activa'
                GROUP BY emp.sucursal_id
            ) m365_agg ON m365_agg.sucursal_id = s.id
            LEFT JOIN (
                SELECT sucursal_id,
                       COUNT(id) AS total_enlaces,
                       MAX(proveedor) AS isp_nombre,
                       MAX(velocidad_bajada) AS isp_velocidad
                FROM proveedores_internet
                GROUP BY sucursal_id
            ) wan_agg ON wan_agg.sucursal_id = s.id
            LEFT JOIN (
                SELECT eq.sucursal_id, COUNT(ce.id) AS cred_equipos
                FROM credenciales_equipos ce
                INNER JOIN equipos eq ON ce.equipo_id = eq.id
                GROUP BY eq.sucursal_id
            ) ce_agg ON ce_agg.sucursal_id = s.id
            LEFT JOIN (
                SELECT emp.sucursal_id, COUNT(cp.id) AS cred_personales
                FROM credenciales_personales cp
                INNER JOIN empleados emp ON cp.empleado_id = emp.id
                GROUP BY emp.sucursal_id
            ) cp_agg ON cp_agg.sucursal_id = s.id
            LEFT JOIN (
                SELECT sucursal_id, COUNT(id) AS total_wifi
                FROM redes_wifi
                GROUP BY sucursal_id
            ) wifi_agg ON wifi_agg.sucursal_id = s.id
            {$sedesWhere}
            GROUP BY s.id, s.nombre, s.ubicacion, e.id, e.nombre, e.estado
            ORDER BY total_equipos DESC, e.nombre ASC, s.nombre ASC
        ";

        $stmtSedes = $db->prepare($sqlSedes);
        $stmtSedes->execute($sedesParams);
        $rawSedes = $stmtSedes->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rawSedes as $row) {
            $avatar = $obtenerInicialesPais((string) ($row['sucursal_nombre'] ?? ''), (string) ($row['ubicacion'] ?? ''));

            $sucursales_sedes[] = [
                'id'            => (int) $row['sucursal_id'],
                'sucursal'      => (string) ($row['sucursal_nombre'] ?? 'Sin Sucursal'),
                'ubicacion'     => (string) ($row['ubicacion'] ?? ''),
                'empresa_id'    => (int) ($row['empresa_id'] ?? 0),
                'empresa'       => (string) ($row['empresa_nombre'] ?? 'Sin Empresa'),
                'estado'        => (string) ($row['estado'] ?? 'Activo'),
                'avatar_code'   => $avatar['code'],
                'avatar_pais'   => $avatar['pais'],
                'avatar_bg'     => $avatar['bg'],
                'total_equipos' => (int) $row['total_equipos'],
                'laptops'       => (int) $row['laptops'],
                'desktops'      => (int) $row['desktops'],
                'impresoras'    => (int) $row['impresoras'],
                'colaboradores' => (int) $row['colaboradores'],
                'm365_cuentas'  => (int) $row['m365_cuentas'],
                'total_enlaces' => (int) $row['total_enlaces'],
                'isp_nombre'    => (string) ($row['isp_nombre'] ?? ''),
                'isp_velocidad' => (string) ($row['isp_velocidad'] ?? ''),
                'total_llaves'  => (int) $row['total_llaves'],
            ];
        }

        $top5_sucursales = array_slice($sucursales_sedes, 0, 5);
    }
} catch (Throwable $e) {
    error_log("Error en Dashboard index.php: " . $e->getMessage());
    $db_connected = false;
}

require_once __DIR__ . '/includes/header.php';
?>

<?php if (!$db_connected || $setup_needed): ?>
<div class="max-w-2xl mx-auto my-12">
    <div class="bg-white rounded-2xl p-8 border border-amber-200 shadow-sm">
        <div class="flex items-start gap-4">
            <div class="h-12 w-12 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center text-xl shrink-0">
                <i class="fa-solid fa-triangle-exclamation"></i>
            </div>
            <div>
                <h2 class="text-lg font-bold text-slate-900">Servicio de Base de Datos no Disponible</h2>
                <p class="text-slate-500 text-sm leading-relaxed mt-1">
                    No fue posible conectar con el servidor de base de datos o el esquema aún no ha sido inicializado.
                    Verifica el estado del servicio MySQL o contacta al equipo de IT.
                </p>
            </div>
        </div>
    </div>
</div>
<?php else: ?>

<div class="space-y-6 pb-10">

    <!-- 1. Encabezado y Barra de Filtros Integrada -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-slate-800 tracking-tight">Dashboard General</h1>
            <p class="text-sm text-slate-500 mt-0.5">
                Monitoreo ejecutivo de equipos, colaboradores, conectividad y accesos por sede.
            </p>
        </div>

        <form id="formFiltrosDashboard" method="GET" action="index.php" class="flex flex-wrap items-center gap-2.5">
            <div class="relative">
                <i class="fa-solid fa-building text-slate-400 text-xs absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none"></i>
                <select name="empresa_id" id="filtroEmpresa" aria-label="Filtrar por empresa"
                    class="h-10 pl-8 pr-8 bg-white border border-slate-200 rounded-lg shadow-sm text-sm font-medium text-slate-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500 cursor-pointer appearance-none">
                    <option value="">Todas las Empresas</option>
                    <?php foreach ($empresas_lista as $emp): ?>
                        <option value="<?= (int) $emp['id'] ?>" <?= $filtro_empresa_id === (int) $emp['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($emp['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <i class="fa-solid fa-chevron-down text-slate-400 text-[10px] absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none"></i>
            </div>

            <div class="relative">
                <i class="fa-solid fa-location-dot text-slate-400 text-xs absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none"></i>
                <select name="sucursal_id" id="filtroSucursal" aria-label="Filtrar por sucursal"
                    class="h-10 pl-8 pr-8 bg-white border border-slate-200 rounded-lg shadow-sm text-sm font-medium text-slate-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500 cursor-pointer appearance-none min-w-[190px]">
                    <option value="">Todas las Sucursales</option>
                    <?php foreach ($sucursales_catalogo as $suc): ?>
                        <?php if ($filtro_empresa_id === 0 || (int) $suc['empresa_id'] === $filtro_empresa_id): ?>
                            <option value="<?= (int) $suc['id'] ?>" <?= $filtro_sucursal_id === (int) $suc['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($suc['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <i class="fa-solid fa-chevron-down text-slate-400 text-[10px] absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none"></i>
            </div>

            <a href="index.php"
                class="h-10 px-3.5 inline-flex items-center gap-1.5 bg-white border border-slate-200 rounded-lg shadow-sm text-sm font-medium <?= ($filtro_empresa_id > 0 || $filtro_sucursal_id > 0) ? 'text-slate-700 hover:bg-slate-50 hover:text-blue-600' : 'text-slate-400 hover:text-slate-600 hover:bg-slate-50' ?> transition">
                <i class="fa-solid fa-rotate-left text-xs"></i>
                <span>Limpiar Filtros</span>
            </a>
        </form>
    </div>

    <!-- 2. Tarjetas KPI (4 Tarjetas Clean UI) -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-5">

        <!-- KPI 1: Equipos -->
        <a href="<?= BASE_URL ?>modules/equipos/index.php<?= $filtro_sucursal_id > 0 ? '?sucursal_id=' . $filtro_sucursal_id : '' ?>"
            class="group bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm hover:shadow-md hover:border-blue-200 transition flex flex-col justify-between gap-4">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Equipos</p>
                    <p class="text-4xl font-bold text-slate-800 tabular-nums mt-1.5"><?= number_format($kpis['total_equipos']) ?></p>
                </div>
                <div class="h-11 w-11 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center text-lg shrink-0 group-hover:scale-105 transition">
                    <i class="fa-solid fa-laptop"></i>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['total_laptops'] ?> Laptops
                </span>
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['total_desktops'] ?> Desktops
                </span>
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['total_impresoras'] ?> Impresoras
                </span>
            </div>
        </a>

        <!-- KPI 2: Colaboradores -->
        <a href="<?= BASE_URL ?>modules/empleados/index.php<?= $filtro_sucursal_id > 0 ? '?sucursal_id=' . $filtro_sucursal_id : '' ?>"
            class="group bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm hover:shadow-md hover:border-purple-200 transition flex flex-col justify-between gap-4">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Colaboradores</p>
                    <p class="text-4xl font-bold text-slate-800 tabular-nums mt-1.5"><?= number_format($kpis['total_colaboradores']) ?></p>
                </div>
                <div class="h-11 w-11 rounded-xl bg-purple-50 text-purple-600 flex items-center justify-center text-lg shrink-0 group-hover:scale-105 transition">
                    <i class="fa-solid fa-users"></i>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['total_m365'] ?> M365
                </span>
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['tareas_pendientes'] ?> Tareas IT
                </span>
            </div>
        </a>

        <!-- KPI 3: Conectividad WAN -->
        <a href="<?= BASE_URL ?>modules/internet/index.php"
            class="group bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm hover:shadow-md hover:border-emerald-200 transition flex flex-col justify-between gap-4">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Conectividad WAN</p>
                    <p class="text-4xl font-bold text-slate-800 tabular-nums mt-1.5"><?= number_format($kpis['total_enlaces_wan']) ?></p>
                </div>
                <div class="h-11 w-11 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-lg shrink-0 group-hover:scale-105 transition">
                    <i class="fa-solid fa-globe"></i>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['enlaces_activos'] ?> Activos
                </span>
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['total_wifi'] ?> Wi-Fi
                </span>
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['total_sucursales'] ?> Sedes
                </span>
            </div>
        </a>

        <!-- KPI 4: Bóveda de Llaves -->
        <a href="<?= BASE_URL ?>modules/usuarios/index.php?tab=boveda"
            class="group bg-white rounded-2xl p-5 border border-slate-200/80 shadow-sm hover:shadow-md hover:border-amber-200 transition flex flex-col justify-between gap-4">
            <div class="flex items-start justify-between">
                <div>
                    <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Bóveda de Llaves</p>
                    <p class="text-4xl font-bold text-slate-800 tabular-nums mt-1.5"><?= number_format($kpis['total_llaves']) ?></p>
                </div>
                <div class="h-11 w-11 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center text-lg shrink-0 group-hover:scale-105 transition">
                    <i class="fa-solid fa-key"></i>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['cred_personales'] ?> Personales
                </span>
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['cred_web'] ?> Web
                </span>
                <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1 rounded-full tabular-nums">
                    <?= $kpis['cred_equipos'] ?> Equipos
                </span>
            </div>
        </a>

    </div>

    <!-- 3. Gráfico Top 5 Sucursales con Más Equipos -->
    <div class="bg-white rounded-2xl p-6 border border-slate-200/80 shadow-sm">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-5">
            <div>
                <h2 class="text-base font-bold text-slate-800">Top 5 Sucursales con Más Equipos</h2>
                <p class="text-xs text-slate-500 mt-0.5">Distribución de inventario activo por sede</p>
            </div>
            <a href="<?= BASE_URL ?>modules/equipos/index.php" class="text-xs font-semibold text-blue-600 hover:text-blue-700 inline-flex items-center gap-1 transition">
                <span>Ver inventario completo</span>
                <i class="fa-solid fa-arrow-right text-[10px]"></i>
            </a>
        </div>

        <?php if (empty($top5_sucursales)): ?>
            <p class="text-sm text-slate-400 py-6 text-center">No hay sucursales registradas para los filtros seleccionados.</p>
        <?php else: ?>
            <?php $liderEquipos = max(1, (int) ($top5_sucursales[0]['total_equipos'] ?? 1)); ?>
            <div class="space-y-4">
                <?php foreach ($top5_sucursales as $sedeTop):
                    $pct = $sedeTop['total_equipos'] > 0
                        ? max(4, (int) round(($sedeTop['total_equipos'] / $liderEquipos) * 100))
                        : 0;
                ?>
                <div>
                    <div class="flex items-center justify-between gap-4 mb-1.5">
                        <div class="flex items-center gap-2 min-w-0">
                            <span class="text-sm font-semibold text-slate-800 truncate">
                                <?= htmlspecialchars($sedeTop['sucursal'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </span>
                            <span class="hidden sm:inline-block bg-slate-100 text-slate-600 text-[11px] font-medium px-2 py-0.5 rounded-full truncate">
                                <?= htmlspecialchars($sedeTop['empresa'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </span>
                        </div>
                        <span class="text-sm font-bold text-slate-800 tabular-nums shrink-0">
                            <?= $sedeTop['total_equipos'] ?> <span class="text-xs font-normal text-slate-400">equipos</span>
                        </span>
                    </div>
                    <div class="w-full h-2.5 bg-slate-100 rounded-full overflow-hidden">
                        <div class="h-full bg-gradient-to-r from-blue-500 to-blue-400 rounded-full transition-all duration-500" style="width: <?= $pct ?>%"></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- 4. Tabla Directorio Operativo de Sedes -->
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
            <div>
                <h2 class="text-base font-bold text-slate-800">Directorio Operativo de Sedes</h2>
                <p class="text-xs text-slate-500 mt-0.5">Resumen consolidado de recursos por sucursal</p>
            </div>
            <a href="<?= BASE_URL ?>modules/configuracion/sucursales.php"
                class="text-xs font-semibold text-slate-500 hover:text-blue-600 inline-flex items-center gap-1.5 transition">
                <i class="fa-solid fa-gear text-[11px]"></i>
                <span class="hidden sm:inline">Administrar sedes</span>
            </a>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[780px] text-left border-collapse">
                <thead class="bg-slate-50 border-b border-slate-200/80">
                    <tr class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">
                        <th class="py-3.5 px-6">Empresa / Sucursal</th>
                        <th class="py-3.5 px-4">Estado</th>
                        <th class="py-3.5 px-4">Equipos</th>
                        <th class="py-3.5 px-4">Personal &amp; M365</th>
                        <th class="py-3.5 px-4">Conectividad</th>
                        <th class="py-3.5 px-4 text-center">Bóveda</th>
                        <th class="py-3.5 px-6 text-right">Acciones</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-sm bg-white">
                    <?php if (empty($sucursales_sedes)): ?>
                        <tr>
                            <td colspan="7" class="py-12 px-6 text-center text-slate-400 text-sm">
                                No se encontraron sucursales para el filtro seleccionado.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php
                        $hayAlgunEnlace = false;
                        foreach ($sucursales_sedes as $sCheck) {
                            if ($sCheck['total_enlaces'] > 0) {
                                $hayAlgunEnlace = true;
                                break;
                            }
                        }
                        foreach ($sucursales_sedes as $sede):
                            $esActivo = ($sede['estado'] === 'Activo');
                            $badgeEstado = $esActivo
                                ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                                : 'bg-slate-100 text-slate-600 border-slate-200';
                            $urlInventarioSede = BASE_URL . 'modules/equipos/index.php?sucursal_id=' . (int) $sede['id'];
                        ?>
                        <tr class="bg-white hover:bg-slate-50 transition-colors cursor-pointer"
                            data-action="navigate"
                            data-url="<?= htmlspecialchars($urlInventarioSede, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                            <!-- 1. Empresa / Sucursal -->
                            <td class="py-4 px-6">
                                <div class="flex items-center gap-3">
                                    <div title="<?= htmlspecialchars($sede['avatar_pais'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                        class="w-8 h-8 rounded-lg bg-slate-100 text-slate-600 font-bold text-xs flex items-center justify-center tracking-tight shrink-0">
                                        <?= htmlspecialchars($sede['avatar_code'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                    </div>
                                    <div class="min-w-0">
                                        <p class="text-sm font-bold text-slate-800 leading-tight truncate">
                                            <?= htmlspecialchars($sede['sucursal'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                        </p>
                                        <p class="text-xs text-slate-500 mt-0.5 truncate">
                                            <?= htmlspecialchars($sede['empresa'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                        </p>
                                    </div>
                                </div>
                            </td>

                            <!-- 2. Estado -->
                            <td class="py-4 px-4 whitespace-nowrap">
                                <span class="inline-flex items-center gap-1.5 border px-2.5 py-0.5 rounded-full text-xs font-medium <?= $badgeEstado ?>">
                                    <span class="h-1.5 w-1.5 rounded-full <?= $esActivo ? 'bg-emerald-500' : 'bg-slate-400' ?>"></span>
                                    <?= htmlspecialchars($sede['estado'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                </span>
                            </td>

                            <!-- 3. Equipos -->
                            <td class="py-4 px-4 whitespace-nowrap">
                                <p class="text-lg font-bold text-slate-800 leading-tight tabular-nums">
                                    <?= $sede['total_equipos'] ?>
                                </p>
                                <div class="flex items-center gap-2.5 text-xs text-slate-400 mt-0.5 tabular-nums">
                                    <span class="inline-flex items-center gap-1" title="Laptops">
                                        <i class="fa-solid fa-laptop"></i> <?= $sede['laptops'] ?>
                                    </span>
                                    <span class="inline-flex items-center gap-1" title="Desktops">
                                        <i class="fa-solid fa-desktop"></i> <?= $sede['desktops'] ?>
                                    </span>
                                    <span class="inline-flex items-center gap-1" title="Impresoras">
                                        <i class="fa-solid fa-print"></i> <?= $sede['impresoras'] ?>
                                    </span>
                                </div>
                            </td>

                            <!-- 4. Personal & M365 -->
                            <td class="py-4 px-4 whitespace-nowrap">
                                <p class="text-lg font-bold text-slate-800 leading-tight tabular-nums">
                                    <?= $sede['colaboradores'] ?>
                                </p>
                                <p class="text-xs text-slate-500 mt-0.5 tabular-nums">
                                    <?= $sede['m365_cuentas'] ?> cuentas M365
                                </p>
                            </td>

                            <!-- 5. Conectividad -->
                            <td class="py-4 px-4 whitespace-nowrap">
                                <?php if ($sede['total_enlaces'] > 0): ?>
                                    <div class="inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-600">
                                        <i class="fa-solid fa-globe"></i>
                                        <span class="truncate max-w-[160px]"><?= htmlspecialchars($sede['isp_nombre'] ?: 'En línea', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></span>
                                    </div>
                                    <?php if ($sede['isp_velocidad'] !== '' || $sede['total_enlaces'] > 1): ?>
                                        <p class="text-[11px] text-slate-400 mt-0.5 tabular-nums">
                                            <?= $sede['total_enlaces'] ?> <?= $sede['total_enlaces'] === 1 ? 'enlace' : 'enlaces' ?>
                                            <?= $sede['isp_velocidad'] !== '' ? ' · ' . htmlspecialchars($sede['isp_velocidad'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '' ?>
                                        </p>
                                    <?php endif; ?>
                                <?php elseif ($hayAlgunEnlace): ?>
                                    <span class="inline-flex items-center gap-1.5 text-xs text-slate-400">
                                        <i class="fa-solid fa-globe text-slate-300"></i>
                                        <span>Sin conexión</span>
                                    </span>
                                <?php else: ?>
                                    <span class="text-xs text-slate-300 font-medium" title="Sin enlaces registrados">-</span>
                                <?php endif; ?>
                            </td>

                            <!-- 6. Bóveda -->
                            <td class="py-4 px-4 text-center whitespace-nowrap">
                                <span class="inline-flex items-center gap-1.5 bg-amber-50 text-amber-600 px-2.5 py-1 rounded-lg text-xs font-semibold tabular-nums">
                                    <i class="fa-solid fa-key text-[10px] opacity-75"></i>
                                    <?= $sede['total_llaves'] ?>
                                </span>
                            </td>

                            <!-- 7. Acciones -->
                            <td class="py-4 px-6 text-right whitespace-nowrap" onclick="event.stopPropagation();">
                                <div class="inline-flex items-center justify-end gap-2">
                                    <a href="<?= htmlspecialchars($urlInventarioSede, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                        title="Ver inventario de <?= htmlspecialchars($sede['sucursal'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                        aria-label="Ver inventario"
                                        class="inline-flex items-center justify-center p-2 rounded-lg text-slate-400 hover:bg-slate-100 hover:text-blue-600 transition-colors">
                                        <i class="fa-regular fa-eye text-sm"></i>
                                    </a>
                                    <a href="<?= BASE_URL ?>modules/configuracion/sucursales.php"
                                        title="Configurar sede"
                                        aria-label="Configurar sede"
                                        class="inline-flex items-center justify-center p-2 rounded-lg text-slate-400 hover:bg-slate-100 hover:text-blue-600 transition-colors">
                                        <i class="fa-solid fa-gear text-sm"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Footer de Paginación -->
        <div class="px-6 py-3.5 bg-slate-50/70 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <p class="text-xs text-slate-500 tabular-nums">
                Mostrando <span class="font-semibold text-slate-700"><?= count($sucursales_sedes) ?></span> de
                <span class="font-semibold text-slate-700"><?= $total_sucursales_global ?></span> sucursales
            </p>
            <div class="inline-flex items-center gap-2">
                <button type="button" disabled
                    class="px-3 py-1.5 bg-white border border-slate-200 rounded-lg text-xs font-medium text-slate-400 shadow-2xs cursor-not-allowed inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-chevron-left text-[10px]"></i>
                    <span>Anterior</span>
                </button>
                <button type="button" disabled
                    class="px-3 py-1.5 bg-white border border-slate-200 rounded-lg text-xs font-medium text-slate-400 shadow-2xs cursor-not-allowed inline-flex items-center gap-1.5">
                    <span>Siguiente</span>
                    <i class="fa-solid fa-chevron-right text-[10px]"></i>
                </button>
            </div>
        </div>
    </div>

</div>

<script>
(function () {
    const SUCURSALES_CATALOGO = <?= json_encode($sucursales_catalogo, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const formFiltros = document.getElementById('formFiltrosDashboard');
    const selEmpresa  = document.getElementById('filtroEmpresa');
    const selSucursal = document.getElementById('filtroSucursal');

    if (!formFiltros || !selEmpresa || !selSucursal) return;

    function poblarSucursalesEnCascada(empresaId) {
        const empNum = parseInt(empresaId, 10) || 0;
        const filtradas = empNum > 0
            ? SUCURSALES_CATALOGO.filter(s => s.empresa_id === empNum)
            : SUCURSALES_CATALOGO;

        selSucursal.innerHTML = '';
        const optAll = document.createElement('option');
        optAll.value = '';
        optAll.textContent = 'Todas las Sucursales';
        selSucursal.appendChild(optAll);

        filtradas.forEach(s => {
            const opt = document.createElement('option');
            opt.value = String(s.id);
            opt.textContent = s.nombre;
            selSucursal.appendChild(opt);
        });
    }

    selEmpresa.addEventListener('change', function () {
        poblarSucursalesEnCascada(this.value);
        selSucursal.value = '';
        formFiltros.submit();
    });

    selSucursal.addEventListener('change', function () {
        formFiltros.submit();
    });
})();
</script>

<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
