<?php
/**
 * Módulo de Infraestructura & Redes IP
 * Administra switches, APs, servidores, direccionamiento IP (subredes) y redes Wi-Fi por sede.
 * Nota: Bóveda de Accesos IT y Equipo de IT están centralizados en modules/usuarios/index.php.
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/conexion.php';

require_login();

$tab = trim((string) ($_GET['tab'] ?? 'equipos_red'));

// Redirección a la única fuente de verdad para Bóveda IT y Equipo de IT
if ($tab === 'boveda') {
    $qs = !empty($_GET['user_it']) ? '&user_it=' . urlencode((string) $_GET['user_it']) : '';
    header('Location: ' . BASE_URL . 'modules/usuarios/index.php?tab=boveda' . $qs);
    exit;
}
if ($tab === 'equipo_it') {
    header('Location: ' . BASE_URL . 'modules/usuarios/index.php?tab=equipo');
    exit;
}
if (!in_array($tab, ['equipos_red', 'matriz_ip', 'wifi'], true)) {
    $tab = 'equipos_red';
}

$db = Database::getConexion();

// 1. Conteos ligeros para KPIs y badges de pestañas (1 sola consulta)
$total_dispositivos = 0;
$switches_aps       = 0;
$servidores         = 0;
$total_subredes_cnt = 0;
$total_wifi_cnt     = 0;
try {
    $kpi_row = $db->query("
        SELECT
            (SELECT COUNT(*) FROM infraestructura_red) AS total_dev,
            (SELECT COUNT(*) FROM infraestructura_red WHERE tipo IN ('Switch Managed', 'Switch Unmanaged', 'Access Point (AP)')) AS switches_aps,
            (SELECT COUNT(*) FROM infraestructura_red WHERE tipo IN ('Servidor Físico', 'Servidor Virtual (VM)')) AS servidores,
            (SELECT COUNT(*) FROM subredes) AS total_subredes,
            (SELECT COUNT(*) FROM redes_wifi) AS total_wifi
    ")->fetch(PDO::FETCH_ASSOC);
    if ($kpi_row) {
        $total_dispositivos = (int) ($kpi_row['total_dev'] ?? 0);
        $switches_aps       = (int) ($kpi_row['switches_aps'] ?? 0);
        $servidores         = (int) ($kpi_row['servidores'] ?? 0);
        $total_subredes_cnt = (int) ($kpi_row['total_subredes'] ?? 0);
        $total_wifi_cnt     = (int) ($kpi_row['total_wifi'] ?? 0);
    }
} catch (Throwable $e) {
    error_log('Error KPIs infraestructura: ' . $e->getMessage());
}

// 2. Sucursales y Empresas (necesario en selects de los 3 tabs)
try {
    $sucursales = $db->query("
        SELECT s.id, s.nombre, e.nombre AS empresa_nombre
        FROM sucursales s
        LEFT JOIN empresas e ON s.empresa_id = e.id
        ORDER BY e.nombre, s.nombre
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $sucursales = [];
}

// Inicialización de variables por pestaña (solo se consulta la pestaña activa)
$dispositivos              = [];
$subredes_procesadas       = [];
$total_subredes_activas    = 0;
$total_ips_usables_global  = 0;
$total_ips_ocupadas_global = 0;
$redes_wifi                = [];
$total_wifi_sedes          = 0;
$wifi_activas              = 0;
$wifi_corporativas         = 0;
$wifi_invitados            = 0;

// 3. Consultas condicionales por pestaña activa
if ($tab === 'equipos_red') {
    try {
        $stmt_dev = $db->query("
            SELECT ir.*, s.nombre AS sucursal_nombre, s.ubicacion AS sucursal_ubicacion, e.nombre AS empresa_nombre
            FROM infraestructura_red ir
            LEFT JOIN sucursales s ON ir.sucursal_id = s.id
            LEFT JOIN empresas e ON s.empresa_id = e.id
            ORDER BY ir.id DESC
        ");
        foreach ($stmt_dev->fetchAll(PDO::FETCH_ASSOC) as $dev) {
            $dev['tiene_password'] = !empty($dev['password_cifrado']);
            unset($dev['password_cifrado']);
            $dispositivos[] = $dev;
        }
    } catch (Throwable $e) {
        error_log('Error tab equipos_red: ' . $e->getMessage());
        $dispositivos = [];
    }
} elseif ($tab === 'matriz_ip') {
    // Funciones de cálculo CIDR y emparejamiento IPv4 (solo necesarias en matriz_ip)
    if (!function_exists('calc_cidr_info')) {
        function calc_cidr_info($cidr) {
            $cidr = trim((string) $cidr);
            if (strpos($cidr, '/') === false) {
                $cidr .= '/24';
            }
            $parts = explode('/', $cidr);
            $net   = trim($parts[0]);
            $bits  = isset($parts[1]) ? (int) $parts[1] : 24;
            if ($bits < 1 || $bits > 32) $bits = 24;

            $total_hosts  = (int) pow(2, (32 - $bits));
            $usable_hosts = ($bits >= 31) ? $total_hosts : max(1, $total_hosts - 2);
            $mask_long    = (int) (-1 << (32 - $bits));
            $mask_str     = long2ip($mask_long);

            $ip_l = ip2long($net);
            if ($ip_l === false) {
                $ip_l = ip2long('192.168.1.0');
            }
            $net_long   = $ip_l & $mask_long;
            $net_str    = long2ip($net_long);
            $bcast_long = $net_long | (~$mask_long & 0xFFFFFFFF);
            $bcast_str  = long2ip($bcast_long);

            $first_usable = ($bits >= 31) ? $net_str : long2ip($net_long + 1);
            $last_usable  = ($bits >= 31) ? $bcast_str : long2ip($bcast_long - 1);

            return [
                'cidr'         => $cidr,
                'network'      => $net_str,
                'netmask'      => $mask_str,
                'broadcast'    => $bcast_str,
                'first_ip'     => $first_usable,
                'last_ip'      => $last_usable,
                'total_usable' => $usable_hosts,
                'mask_long'    => $mask_long,
                'net_long'     => $net_long,
            ];
        }
    }

    if (!function_exists('is_ip_in_cidr')) {
        function is_ip_in_cidr($ip, $cidr_info) {
            if (empty($ip) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return false;
            $ip_long = ip2long($ip);
            if ($ip_long === false) return false;
            return ($ip_long & $cidr_info['mask_long']) == $cidr_info['net_long'];
        }
    }

    try {
        $subredes_db = $db->query("
            SELECT sub.*, s.nombre AS sucursal_nombre, s.ubicacion AS sucursal_ubicacion, e.nombre AS empresa_nombre
            FROM subredes sub
            LEFT JOIN sucursales s ON sub.sucursal_id = s.id
            LEFT JOIN empresas e ON s.empresa_id = e.id
            ORDER BY e.nombre ASC, s.nombre ASC, sub.id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $subredes_db = [];
    }

    try {
        $dispositivos_ip = $db->query("
            SELECT id, nombre_dispositivo, tipo, ip_direccion, marca, modelo, serie_mac, estado
            FROM infraestructura_red
            WHERE ip_direccion IS NOT NULL AND ip_direccion != ''
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $dispositivos_ip = [];
    }

    try {
        $equipos_con_ip = $db->query("
            SELECT eq.id, eq.sucursal_id,
                   CONCAT(COALESCE(eq.tipo, 'Equipo'), ' ', COALESCE(eq.marca, ''), ' ', COALESCE(eq.modelo, '')) AS nombre_dispositivo,
                   eq.tipo, eq.marca, eq.modelo, eq.service_tag_sn AS serie_mac,
                   eq.ip_direccion, eq.estado
            FROM equipos eq
            WHERE eq.ip_direccion IS NOT NULL AND eq.ip_direccion != ''
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $equipos_con_ip = [];
    }

    foreach ($subredes_db as $sub) {
        $cidr_info = calc_cidr_info($sub['segmento_cidr']);
        $matched   = [];

        foreach ($dispositivos_ip as $d) {
            if (is_ip_in_cidr($d['ip_direccion'], $cidr_info)) {
                $matched[] = [
                    'id'        => $d['id'],
                    'nombre'    => $d['nombre_dispositivo'],
                    'tipo'      => $d['tipo'],
                    'ip'        => $d['ip_direccion'],
                    'marca'     => $d['marca'] ?? '',
                    'modelo'    => $d['modelo'] ?? '',
                    'serie_mac' => $d['serie_mac'] ?? '',
                    'estado'    => $d['estado'] ?? 'Operativo',
                    'fuente'    => 'infra',
                ];
            }
        }
        foreach ($equipos_con_ip as $eq) {
            if (is_ip_in_cidr($eq['ip_direccion'], $cidr_info)) {
                $matched[] = [
                    'id'        => $eq['id'],
                    'nombre'    => $eq['nombre_dispositivo'],
                    'tipo'      => $eq['tipo'],
                    'ip'        => $eq['ip_direccion'],
                    'marca'     => $eq['marca'] ?? '',
                    'modelo'    => $eq['modelo'] ?? '',
                    'serie_mac' => $eq['serie_mac'] ?? '',
                    'estado'    => $eq['estado'] ?? 'Asignado',
                    'fuente'    => 'equipo',
                ];
            }
        }

        usort($matched, function ($a, $b) {
            return ip2long($a['ip']) <=> ip2long($b['ip']);
        });

        $usadas  = count($matched);
        $usables = $cidr_info['total_usable'];
        $libres  = max(0, $usables - $usadas);
        $pct     = $usables > 0 ? min(100, round(($usadas / $usables) * 100, 1)) : 0;

        $sub['cidr_info']       = $cidr_info;
        $sub['matched_devices'] = $matched;
        $sub['usadas']          = $usadas;
        $sub['total_usables']   = $usables;
        $sub['libres']          = $libres;
        $sub['pct_ocupacion']   = $pct;

        if (($sub['estado'] ?? 'Activa') === 'Activa') {
            $total_subredes_activas++;
            $total_ips_usables_global  += $usables;
            $total_ips_ocupadas_global += $usadas;
        }

        $subredes_procesadas[] = $sub;
    }
} elseif ($tab === 'wifi') {
    try {
        $stmt_wifi = $db->query("
            SELECT rw.*, s.nombre AS sucursal_nombre, s.ubicacion AS sucursal_ubicacion, e.nombre AS empresa_nombre
            FROM redes_wifi rw
            LEFT JOIN sucursales s ON rw.sucursal_id = s.id
            LEFT JOIN empresas e ON s.empresa_id = e.id
            ORDER BY e.nombre ASC, s.nombre ASC, rw.ssid ASC
        ");
        $wifi_sedes_cubiertas = [];
        foreach ($stmt_wifi->fetchAll(PDO::FETCH_ASSOC) as $rw) {
            $rw['tiene_password'] = !empty($rw['password_cifrado']);
            unset($rw['password_cifrado']);
            $redes_wifi[] = $rw;
            if (!empty($rw['sucursal_id'])) {
                $wifi_sedes_cubiertas[$rw['sucursal_id']] = true;
            }
            if (($rw['estado'] ?? 'Activa') === 'Activa') {
                $wifi_activas++;
            }
            if (strpos((string) ($rw['tipo_red'] ?? ''), 'Corporativa') !== false) {
                $wifi_corporativas++;
            } elseif (strpos((string) ($rw['tipo_red'] ?? ''), 'Invitados') !== false) {
                $wifi_invitados++;
            }
        }
        $total_wifi_sedes = count($wifi_sedes_cubiertas);
    } catch (Throwable $e) {
        error_log('Error tab wifi: ' . $e->getMessage());
        $redes_wifi = [];
    }
}

$current_page = 'infraestructura';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="space-y-6 animate-fade-in-up">
    <!-- Encabezado Principal del Módulo con KPI Cards Glassmorphism -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-white/80 backdrop-blur-xl p-6 rounded-3xl border border-slate-200/80 shadow-sm">
        <div>
            <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-blue-50 border border-blue-200 text-blue-700 text-xs font-bold mb-2">
                <i class="fa-solid fa-network-wired"></i> Módulo de Redes e Infraestructura
            </div>
            <h2 class="text-2xl font-black text-slate-800 tracking-wide">
                Gestión de Infraestructura & Redes IP
            </h2>
            <p class="text-xs text-slate-500 mt-1">Control centralizado de switches, APs, servidores, direccionamiento IP y redes Wi-Fi corporativas.</p>
        </div>
        
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($tab === 'equipos_red'): ?>
                <button onclick="abrirModalDispositivo()" class="px-4 py-2.5 rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-700 hover:to-indigo-700 text-white font-bold text-xs shadow-lg shadow-blue-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-plus-circle"></i> + Registrar Dispositivo IP / Red
                </button>
            <?php elseif ($tab === 'matriz_ip'): ?>
                <button onclick="abrirModalSubred()" class="px-4 py-2.5 rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-700 hover:to-teal-700 text-white font-bold text-xs shadow-lg shadow-emerald-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-plus-circle"></i> + Nueva Subred IP
                </button>
            <?php elseif ($tab === 'wifi'): ?>
                <button onclick="abrirModalWifi()" class="px-4 py-2.5 rounded-xl bg-gradient-to-r from-indigo-600 to-blue-600 hover:from-indigo-700 hover:to-blue-700 text-white font-bold text-xs shadow-lg shadow-indigo-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-plus-circle"></i> + Nueva Red Wi-Fi
                </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- KPI Cards Resumen Executive -->
    <div class="grid grid-cols-2 md:grid-cols-5 gap-3.5">
        <div class="bg-white/90 backdrop-blur-xl p-4 rounded-2xl border border-slate-200/80 shadow-sm hover:shadow-md hover:-translate-y-0.5 transition-all duration-200 flex flex-col justify-between">
            <div class="flex items-center justify-between mb-2">
                <span class="w-10 h-10 rounded-xl bg-blue-500/10 text-blue-600 flex items-center justify-center text-lg shadow-sm">
                    <i class="fa-solid fa-network-wired"></i>
                </span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">En Red</span>
            </div>
            <div>
                <p class="text-2xl font-black text-slate-800 tracking-tight"><?= $total_dispositivos ?></p>
                <p class="text-xs text-slate-500 font-semibold mt-0.5">Equipos IP & Red</p>
            </div>
        </div>

        <div class="bg-white/90 backdrop-blur-xl p-4 rounded-2xl border border-slate-200/80 shadow-sm hover:shadow-md hover:-translate-y-0.5 transition-all duration-200 flex flex-col justify-between">
            <div class="flex items-center justify-between mb-2">
                <span class="w-10 h-10 rounded-xl bg-indigo-500/10 text-indigo-600 flex items-center justify-center text-lg shadow-sm">
                    <i class="fa-solid fa-ethernet"></i>
                </span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200">Hardware</span>
            </div>
            <div>
                <p class="text-2xl font-black text-slate-800 tracking-tight"><?= $switches_aps ?></p>
                <p class="text-xs text-slate-500 font-semibold mt-0.5">Switches & APs</p>
            </div>
        </div>

        <div class="bg-white/90 backdrop-blur-xl p-4 rounded-2xl border border-slate-200/80 shadow-sm hover:shadow-md hover:-translate-y-0.5 transition-all duration-200 flex flex-col justify-between">
            <div class="flex items-center justify-between mb-2">
                <span class="w-10 h-10 rounded-xl bg-purple-500/10 text-purple-600 flex items-center justify-center text-lg shadow-sm">
                    <i class="fa-solid fa-server"></i>
                </span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-purple-50 text-purple-700 border border-purple-200">Data Center</span>
            </div>
            <div>
                <p class="text-2xl font-black text-slate-800 tracking-tight"><?= $servidores ?></p>
                <p class="text-xs text-slate-500 font-semibold mt-0.5">Servidores Físico / VM</p>
            </div>
        </div>

        <div class="bg-white/90 backdrop-blur-xl p-4 rounded-2xl border border-slate-200/80 shadow-sm hover:shadow-md hover:-translate-y-0.5 transition-all duration-200 flex flex-col justify-between">
            <div class="flex items-center justify-between mb-2">
                <span class="w-10 h-10 rounded-xl bg-emerald-500/10 text-emerald-600 flex items-center justify-center text-lg shadow-sm">
                    <i class="fa-solid fa-sitemap"></i>
                </span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">IPAM</span>
            </div>
            <div>
                <p class="text-2xl font-black text-slate-800 tracking-tight"><?= $total_subredes_cnt ?></p>
                <p class="text-xs text-slate-500 font-semibold mt-0.5">Subredes IP</p>
            </div>
        </div>

        <div class="bg-white/90 backdrop-blur-xl p-4 rounded-2xl border border-slate-200/80 shadow-sm hover:shadow-md hover:-translate-y-0.5 transition-all duration-200 flex flex-col justify-between col-span-2 md:col-span-1">
            <div class="flex items-center justify-between mb-2">
                <span class="w-10 h-10 rounded-xl bg-cyan-500/10 text-cyan-600 flex items-center justify-center text-lg shadow-sm">
                    <i class="fa-solid fa-wifi"></i>
                </span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-cyan-50 text-cyan-700 border border-cyan-200">WLAN</span>
            </div>
            <div>
                <p class="text-2xl font-black text-slate-800 tracking-tight"><?= $total_wifi_cnt ?></p>
                <p class="text-xs text-slate-500 font-semibold mt-0.5">Redes Wi-Fi</p>
            </div>
        </div>
    </div>

    <!-- Pestañas de Navegación del Módulo Estilo Executive Tabs -->
    <div class="flex border-b border-slate-200 gap-2 text-xs font-bold overflow-x-auto pb-1">
        <a href="?tab=equipos_red" class="px-4 py-2.5 rounded-xl transition flex items-center gap-2 shrink-0 <?= $tab === 'equipos_red' ? 'bg-blue-600 text-white shadow-md shadow-blue-500/20' : 'bg-white/60 text-slate-600 hover:bg-white hover:text-slate-800 border border-slate-200/80' ?>">
            <i class="fa-solid fa-server"></i>
            <span>Dispositivos IP & Red</span>
            <span class="px-1.5 py-0.5 rounded-full text-[10px] font-black <?= $tab === 'equipos_red' ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-600' ?>"><?= $total_dispositivos ?></span>
        </a>
        <a href="?tab=matriz_ip" class="px-4 py-2.5 rounded-xl transition flex items-center gap-2 shrink-0 <?= $tab === 'matriz_ip' ? 'bg-emerald-600 text-white shadow-md shadow-emerald-500/20' : 'bg-white/60 text-slate-600 hover:bg-white hover:text-slate-800 border border-slate-200/80' ?>">
            <i class="fa-solid fa-sitemap"></i>
            <span>Matriz de Subredes & IPs</span>
            <span class="px-1.5 py-0.5 rounded-full text-[10px] font-black <?= $tab === 'matriz_ip' ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-600' ?>"><?= $total_subredes_cnt ?></span>
        </a>
        <a href="?tab=wifi" class="px-4 py-2.5 rounded-xl transition flex items-center gap-2 shrink-0 <?= $tab === 'wifi' ? 'bg-indigo-600 text-white shadow-md shadow-indigo-500/20' : 'bg-white/60 text-slate-600 hover:bg-white hover:text-slate-800 border border-slate-200/80' ?>">
            <i class="fa-solid fa-wifi"></i>
            <span>Redes Wi-Fi por Sede</span>
            <span class="px-1.5 py-0.5 rounded-full text-[10px] font-black <?= $tab === 'wifi' ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-600' ?>"><?= $total_wifi_cnt ?></span>
        </a>
        <a href="../internet/index.php" class="px-4 py-2.5 rounded-xl transition flex items-center gap-2 shrink-0 bg-white/60 text-slate-600 hover:bg-white hover:text-slate-800 border border-slate-200/80">
            <i class="fa-solid fa-globe text-cyan-600"></i>
            <span>Proveedores de Internet</span>
            <span class="px-1.5 py-0.5 rounded-full text-[10px] font-black bg-cyan-100 text-cyan-700 font-mono">WAN</span>
        </a>
    </div>

    <!-- TAB 1: DISPOSITIVOS IP & RED -->
    <?php if ($tab === 'equipos_red'): ?>
        <div class="bg-white/80 backdrop-blur-xl rounded-3xl border border-slate-200/80 shadow-sm overflow-hidden p-6 space-y-4">
            <!-- Barra de Búsqueda y Filtros de Red -->
            <div class="flex flex-col md:flex-row gap-3 justify-between items-center">
                <div class="relative w-full md:w-80 flex items-center">
                    <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs pointer-events-none"></i>
                    <input type="text" id="busquedaInfra" 
                           oninput="toggleClearBtn('busquedaInfra', 'btn_clear_infra'); filtrarInfra();" 
                           onkeydown="if(event.key === 'Escape'){ limpiarBuscador('busquedaInfra', 'btn_clear_infra', filtrarInfra); }" 
                           placeholder="Buscar equipo, IP, marca, MAC, sucursal..." 
                           class="w-full pl-9 pr-9 py-2.5 rounded-xl border border-slate-200 text-xs focus:ring-2 focus:ring-blue-500 outline-none">
                    <button type="button" id="btn_clear_infra" 
                            onclick="limpiarBuscador('busquedaInfra', 'btn_clear_infra', filtrarInfra)" 
                            class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 hover:bg-slate-200/60 p-1 rounded-full transition-all duration-200 hidden items-center justify-center cursor-pointer" 
                            title="Limpiar búsqueda">
                        <i class="fa-solid fa-circle-xmark text-sm"></i>
                    </button>
                </div>
                <div class="flex items-center gap-2 w-full md:w-auto">
                    <select id="filtroTipoInfra" onchange="filtrarInfra()" class="px-3 py-2.5 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none">
                        <option value="">-- Todos los Tipos --</option>
                        <option value="Switch Managed">Switch Managed</option>
                        <option value="Switch Unmanaged">Switch Unmanaged</option>
                        <option value="Access Point (AP)">Access Point (AP)</option>
                        <option value="Servidor Físico">Servidor Físico</option>
                        <option value="Servidor Virtual (VM)">Servidor Virtual (VM)</option>
                        <option value="Firewall / Router">Firewall / Router</option>
                        <option value="UPS / PDU">UPS / PDU</option>
                        <option value="Cámara / NVR IP">Cámara / NVR IP</option>
                        <option value="Otro Dispositivo IP">Otro Dispositivo IP</option>
                    </select>

                    <select id="filtroSucursalInfra" onchange="filtrarInfra()" class="px-3 py-2.5 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none">
                        <option value="">-- Todas las Sucursales --</option>
                        <?php foreach ($sucursales as $suc): ?>
                            <option value="<?= (int) $suc['id'] ?>"><?= htmlspecialchars($suc['empresa_nombre'] . ' - ' . $suc['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Tabla de Dispositivos IP -->
            <div class="overflow-x-auto rounded-2xl border border-slate-200/80">
                <table class="w-full text-left text-xs text-slate-600" id="tablaInfra">
                    <thead class="bg-slate-50 text-slate-700 uppercase font-black tracking-wider text-[11px] border-b border-slate-200">
                        <tr>
                            <th class="py-3 px-4">Dispositivo / Tipo</th>
                            <th class="py-3 px-4">Dirección IP & VLAN</th>
                            <th class="py-3 px-4">Sucursal / Ubicación</th>
                            <th class="py-3 px-4">Marca / Modelo / Serie</th>
                            <th class="py-3 px-4">Accesos Admin</th>
                            <th class="py-3 px-4 text-center">Estado</th>
                            <th class="py-3 px-4 text-center">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 font-medium">
                        <?php if (empty($dispositivos)): ?>
                            <tr>
                                <td colspan="7" class="py-8 text-center text-slate-400">No hay equipos de red ni dispositivos IP registrados.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($dispositivos as $d): 
                                $badgeTipo = 'bg-slate-100 text-slate-700 border-slate-200';
                                if (strpos($d['tipo'], 'Switch') !== false) $badgeTipo = 'bg-blue-50 text-blue-700 border-blue-200';
                                elseif (strpos($d['tipo'], 'Access Point') !== false) $badgeTipo = 'bg-indigo-50 text-indigo-700 border-indigo-200';
                                elseif (strpos($d['tipo'], 'Servidor') !== false) $badgeTipo = 'bg-purple-50 text-purple-700 border-purple-200';
                                elseif (strpos($d['tipo'], 'Firewall') !== false) $badgeTipo = 'bg-rose-50 text-rose-700 border-rose-200';

                                $badgeEstado = 'bg-emerald-50 text-emerald-700 border-emerald-200';
                                if ($d['estado'] === 'Mantenimiento') $badgeEstado = 'bg-amber-50 text-amber-700 border-amber-200';
                                elseif ($d['estado'] === 'Falla') $badgeEstado = 'bg-rose-50 text-rose-700 border-rose-200';
                                elseif ($d['estado'] === 'Inactivo') $badgeEstado = 'bg-slate-100 text-slate-500 border-slate-200';

                                // Bandera de país por sede/ubicación
                                $banderaInfra = '🇳🇮';
                                $txtUbic = mb_strtolower(($d['sucursal_nombre'] ?? '') . ' ' . ($d['sucursal_ubicacion'] ?? ''), 'UTF-8');
                                if (strpos($txtUbic, 'honduras') !== false) {
                                    $banderaInfra = '🇭🇳';
                                } elseif (strpos($txtUbic, 'salvador') !== false) {
                                    $banderaInfra = '🇸🇻';
                                } elseif (strpos($txtUbic, 'dominicana') !== false) {
                                    $banderaInfra = '🇩🇴';
                                }
                            ?>
                                <tr class="hover:bg-slate-50/80 transition fila-infra" 
                                    data-tipo="<?= htmlspecialchars($d['tipo']) ?>" 
                                    data-sucursal-id="<?= (int) ($d['sucursal_id'] ?? 0) ?>"
                                    data-sucursal="<?= htmlspecialchars($d['sucursal_nombre'] ?? '') ?>"
                                    data-empresa="<?= htmlspecialchars($d['empresa_nombre'] ?? '') ?>">
                                    <!-- Dispositivo -->
                                    <td class="py-3.5 px-4 font-bold text-slate-800">
                                        <div class="flex items-center gap-2">
                                            <i class="fa-solid fa-network-wired text-blue-500"></i>
                                            <div>
                                                <p class="font-bold text-slate-900"><?= htmlspecialchars($d['nombre_dispositivo']) ?></p>
                                                <span class="inline-block mt-0.5 px-2 py-0.5 rounded-md border text-[10px] font-bold <?= $badgeTipo ?>">
                                                    <?= htmlspecialchars($d['tipo']) ?>
                                                </span>
                                            </div>
                                        </div>
                                    </td>

                                    <!-- IP & VLAN -->
                                    <td class="py-3.5 px-4">
                                        <div class="flex items-center gap-1.5">
                                            <span class="font-mono font-bold text-blue-700 bg-blue-50 px-2 py-0.5 rounded-lg border border-blue-200 inline-flex items-center gap-1">
                                                <i class="fa-solid fa-server text-[10px]"></i> <?= htmlspecialchars($d['ip_direccion']) ?>
                                            </span>
                                            <button type="button" data-action="copy-text" data-text="<?= htmlspecialchars($d['ip_direccion'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>" title="Copiar IP" class="text-slate-400 hover:text-blue-600 transition">
                                                <i class="fa-regular fa-copy"></i>
                                            </button>
                                        </div>
                                        <?php if (!empty($d['mascara_vlan'])): ?>
                                            <p class="text-[11px] text-slate-500 mt-1 font-mono"><i class="fa-solid fa-tags text-[9px]"></i> <?= htmlspecialchars($d['mascara_vlan']) ?></p>
                                        <?php endif; ?>
                                    </td>

                                    <!-- Sucursal & Ubicación -->
                                    <td class="py-3.5 px-4">
                                        <div class="flex items-center gap-2">
                                            <span class="text-base leading-none" title="País"><?= $banderaInfra ?></span>
                                            <div>
                                                <p class="font-bold text-slate-800 text-xs">
                                                    <?= htmlspecialchars($d['sucursal_nombre'] ?? 'Sin Sucursal') ?>
                                                </p>
                                                <div class="flex items-center gap-1.5 mt-0.5">
                                                    <span class="inline-flex items-center gap-1 text-[10px] font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200">
                                                        <i class="fa-solid fa-building text-[9px] text-slate-400"></i>
                                                        <?= htmlspecialchars($d['empresa_nombre'] ?? 'Sin Empresa') ?>
                                                    </span>
                                                    <?php if (!empty($d['ubicacion_rack'])): ?>
                                                        <span class="text-[10px] text-slate-500 font-medium">
                                                            • <?= htmlspecialchars($d['ubicacion_rack']) ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                    </td>

                                    <!-- Marca/Modelo/MAC -->
                                    <td class="py-3.5 px-4">
                                        <p class="font-bold text-slate-800"><?= htmlspecialchars(($d['marca'] ?? '') . ' ' . ($d['modelo'] ?? '')) ?></p>
                                        <?php if (!empty($d['serie_mac'])): ?>
                                            <p class="text-[11px] font-mono text-slate-500">S/N: <?= htmlspecialchars($d['serie_mac']) ?></p>
                                        <?php endif; ?>
                                    </td>

                                    <!-- Credenciales Admin -->
                                    <td class="py-3.5 px-4">
                                        <?php if (!empty($d['usuario_admin']) || !empty($d['tiene_password']) || !empty($d['password_cifrado'])): ?>
                                            <div class="text-[11px] space-y-0.5">
                                                <p><span class="text-slate-400">User:</span> <strong class="text-slate-700"><?= htmlspecialchars($d['usuario_admin']) ?></strong></p>
                                                <?php if (!empty($d['tiene_password']) || !empty($d['password_cifrado'])): ?>
                                                    <div class="flex items-center gap-1">
                                                        <span class="text-slate-400">Pass:</span>
                                                        <span id="pass_dev_<?= $d['id'] ?>" class="font-mono text-slate-800 font-bold hidden" data-tipo="infraestructura" data-id="<?= (int)$d['id'] ?>">••••••••</span>
                                                        <span id="pass_mask_<?= $d['id'] ?>" class="font-mono text-slate-400">••••••••</span>
                                                        <button type="button" data-action="toggle-pass-infra" data-plain-id="pass_dev_<?= (int)$d['id'] ?>" data-mask-id="pass_mask_<?= (int)$d['id'] ?>" data-tipo="infraestructura" data-id="<?= (int)$d['id'] ?>" class="text-slate-400 hover:text-blue-600 text-[10px] ml-1">
                                                            <i class="fa-solid fa-eye"></i>
                                                        </button>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-slate-400 text-[11px] italic">Sin credenciales</span>
                                        <?php endif; ?>
                                    </td>

                                    <!-- Estado -->
                                    <td class="py-3.5 px-4 text-center">
                                        <span class="px-2.5 py-1 rounded-full border text-[11px] font-bold <?= $badgeEstado ?>">
                                            ● <?= htmlspecialchars($d['estado']) ?>
                                        </span>
                                    </td>

                                    <!-- Acciones -->
                                    <td class="py-3.5 px-4 text-center">
                                        <div class="flex items-center justify-center gap-2">
                                            <?php $safeUrlGestion = safe_url($d['url_gestion'] ?? ''); ?>
                                            <?php if ($safeUrlGestion !== ''): ?>
                                                <a href="<?= htmlspecialchars($safeUrlGestion, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" title="Abrir Web UI" class="p-1.5 rounded-lg bg-blue-50 text-blue-600 hover:bg-blue-600 hover:text-white transition">
                                                    <i class="fa-solid fa-arrow-up-right-from-square"></i>
                                                </a>
                                            <?php endif; ?>
                                            <button type="button" data-action="call-json" data-fn="editarDispositivo" data-payload='<?= json_encode($d, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>' title="Editar Dispositivo" class="p-1.5 rounded-lg bg-slate-100 text-slate-600 hover:bg-slate-200 transition">
                                                <i class="fa-solid fa-pen"></i>
                                            </button>
                                            <form method="POST" action="guardar.php"
                                                  class="form-confirmar inline"
                                                  data-titulo="¿Estás seguro?"
                                                  data-mensaje="¿Seguro que deseas eliminar este equipo de infraestructura? Esta acción no se puede deshacer."
                                                  data-confirm-text="Sí, eliminar"
                                                  data-confirm-color="#ef4444"
                                                  data-icon="warning">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete_dispositivo">
                                                <input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
                                                <button type="submit" title="Eliminar" class="p-1.5 rounded-lg bg-rose-50 text-rose-600 hover:bg-rose-600 hover:text-white transition">
                                                    <i class="fa-solid fa-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <!-- Paginación de Dispositivos IP & Red -->
            <div id="paginacionInfra"></div>
        </div>
    <?php endif; ?>

    <!-- TAB 4: MATRIZ DE SUBREDES & IPS (DINÁMICA, GESTIONABLE Y EDITABLE) -->
    <?php if ($tab === 'matriz_ip'): ?>
        <div class="space-y-6">
            <!-- Barra Superior de Control y Métricas de Direccionamiento IP -->
            <div class="bg-white/80 backdrop-blur-xl rounded-3xl border border-slate-200/80 shadow-sm p-6 space-y-5">
                <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 border-b border-slate-100 pb-4">
                    <div>
                        <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs font-bold mb-2">
                            <i class="fa-solid fa-sitemap"></i> Gestión Dinámica de Redes IP (IPAM)
                        </div>
                        <h3 class="text-xl font-black text-slate-800 tracking-tight flex items-center gap-2">
                            Matriz & Mapa de Direccionamiento IP por Sucursal
                        </h3>
                        <p class="text-xs text-slate-500 mt-1">Monitorea subredes corporativas, puertas de enlace (Gateways), VLANs y ocupación de IPs host en tiempo real.</p>
                    </div>
                    
                    <div class="flex items-center gap-2">
                        <button onclick="abrirModalSubred()" class="px-4 py-2.5 rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-700 hover:to-teal-700 text-white font-bold text-xs shadow-md shadow-emerald-500/20 transition flex items-center gap-2">
                            <i class="fa-solid fa-plus-circle"></i> + Nueva Subred IP
                        </button>
                    </div>
                </div>

                <!-- Métricas Globales de Capacidad IP -->
                <div class="grid grid-cols-2 md:grid-cols-4 gap-3.5">
                    <div class="bg-slate-50/80 rounded-2xl p-4 border border-slate-200/80 shadow-sm">
                        <div class="flex items-center justify-between text-slate-400 mb-1">
                            <span class="text-[11px] font-bold uppercase tracking-wider">Subredes Totales</span>
                            <i class="fa-solid fa-network-wired text-emerald-600"></i>
                        </div>
                        <p class="text-2xl font-black text-slate-800"><?= count($subredes_procesadas) ?></p>
                        <p class="text-[11px] font-semibold text-emerald-600 mt-0.5"><?= $total_subredes_activas ?> Subredes Activas</p>
                    </div>

                    <div class="bg-slate-50/80 rounded-2xl p-4 border border-slate-200/80 shadow-sm">
                        <div class="flex items-center justify-between text-slate-400 mb-1">
                            <span class="text-[11px] font-bold uppercase tracking-wider">Pool Total Hosts</span>
                            <i class="fa-solid fa-server text-blue-600"></i>
                        </div>
                        <p class="text-2xl font-black text-slate-800"><?= number_format($total_ips_usables_global) ?></p>
                        <p class="text-[11px] font-semibold text-slate-500 mt-0.5">IPs Asignables</p>
                    </div>

                    <div class="bg-slate-50/80 rounded-2xl p-4 border border-slate-200/80 shadow-sm">
                        <div class="flex items-center justify-between text-slate-400 mb-1">
                            <span class="text-[11px] font-bold uppercase tracking-wider">IPs en Uso</span>
                            <i class="fa-solid fa-link text-indigo-600"></i>
                        </div>
                        <p class="text-2xl font-black text-indigo-600"><?= $total_ips_ocupadas_global ?></p>
                        <p class="text-[11px] font-semibold text-slate-500 mt-0.5">Equipos Mapeados</p>
                    </div>

                    <div class="bg-slate-50/80 rounded-2xl p-4 border border-slate-200/80 shadow-sm">
                        <div class="flex items-center justify-between text-slate-400 mb-1">
                            <span class="text-[11px] font-bold uppercase tracking-wider">IPs Disponibles</span>
                            <i class="fa-solid fa-circle-check text-teal-600"></i>
                        </div>
                        <p class="text-2xl font-black text-teal-600"><?= number_format(max(0, $total_ips_usables_global - $total_ips_ocupadas_global)) ?></p>
                        <p class="text-[11px] font-semibold text-slate-500 mt-0.5">Hosts Libres</p>
                    </div>
                </div>

                <!-- Barra de Búsqueda y Filtros de Empresa -->
                <div class="flex flex-col md:flex-row gap-3 justify-between items-center pt-1">
                    <div class="relative w-full md:w-80 flex items-center">
                        <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs pointer-events-none"></i>
                        <input type="text" id="busquedaSubredes" oninput="filtrarSubredes()" placeholder="Buscar sucursal, segmento, IP, VLAN..." class="w-full pl-9 pr-4 py-2.5 rounded-xl border border-slate-200 text-xs focus:ring-2 focus:ring-emerald-500 outline-none">
                    </div>

                    <div class="flex items-center gap-1.5 overflow-x-auto w-full md:w-auto pb-1" id="filtrosEmpresaSubred">
                        <button type="button" onclick="filtrarEmpresaSubred('all', this)" class="filtro-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-900 text-white shadow-sm">Todas</button>
                        <button type="button" onclick="filtrarEmpresaSubred('MASTERTEC', this)" class="filtro-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-100 hover:bg-slate-200 text-slate-700">Mastertec</button>
                        <button type="button" onclick="filtrarEmpresaSubred('SUMINISTROS', this)" class="filtro-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-100 hover:bg-slate-200 text-slate-700">Suministros Integrales</button>
                        <button type="button" onclick="filtrarEmpresaSubred('CENTRO', this)" class="filtro-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-100 hover:bg-slate-200 text-slate-700">Centro de Pintura</button>
                    </div>
                </div>
            </div>

            <!-- Grilla Dinámica de Tarjetas de Subredes -->
            <?php if (empty($subredes_procesadas)): ?>
                <div class="bg-white/80 backdrop-blur-xl rounded-3xl border border-slate-200/80 p-12 text-center shadow-sm">
                    <div class="w-16 h-16 rounded-3xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-2xl mx-auto mb-4 border border-emerald-100">
                        <i class="fa-solid fa-sitemap"></i>
                    </div>
                    <h4 class="text-base font-black text-slate-800">No hay subredes registradas aún</h4>
                    <p class="text-xs text-slate-500 max-w-md mx-auto mt-1 mb-5">Comienza creando los segmentos y puertas de enlace para cada una de las sucursales de tu organización.</p>
                    <button onclick="abrirModalSubred()" class="px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-md transition inline-flex items-center gap-2">
                        <i class="fa-solid fa-plus-circle"></i> + Registrar Primera Subred
                    </button>
                </div>
            <?php else: ?>
                <div id="gridSubredes" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                    <?php foreach ($subredes_procesadas as $sub): 
                        $empresa_badge_color = 'bg-blue-50 text-blue-700 border-blue-200';
                        if (stripos($sub['empresa_nombre'] ?? '', 'suministros') !== false) {
                            $empresa_badge_color = 'bg-amber-50 text-amber-700 border-amber-200';
                        } elseif (stripos($sub['empresa_nombre'] ?? '', 'pintura') !== false) {
                            $empresa_badge_color = 'bg-purple-50 text-purple-700 border-purple-200';
                        }
                        
                        $estado_color = 'bg-emerald-50 text-emerald-700 border-emerald-200';
                        if ($sub['estado'] === 'En Planificación') $estado_color = 'bg-amber-50 text-amber-700 border-amber-200';
                        if ($sub['estado'] === 'Inactiva') $estado_color = 'bg-slate-100 text-slate-600 border-slate-300';
                        
                        $pct = $sub['pct_ocupacion'];
                        $bar_color = 'bg-emerald-500';
                        if ($pct >= 70 && $pct < 90) $bar_color = 'bg-amber-500';
                        if ($pct >= 90) $bar_color = 'bg-rose-500';
                    ?>
                        <div class="card-subred bg-white/90 backdrop-blur-xl rounded-3xl p-5 border border-slate-200/90 shadow-sm hover:shadow-md transition-all duration-200 flex flex-col justify-between space-y-4"
                             data-empresa="<?= htmlspecialchars($sub['empresa_nombre'] ?? '') ?>"
                             data-sucursal="<?= htmlspecialchars($sub['sucursal_nombre'] ?? '') ?>"
                             data-search="<?= htmlspecialchars(strtolower(($sub['sucursal_nombre'] ?? '') . ' ' . ($sub['empresa_nombre'] ?? '') . ' ' . $sub['nombre_red'] . ' ' . $sub['segmento_cidr'] . ' ' . $sub['gateway'] . ' ' . ($sub['vlan'] ?? ''))) ?>">
                            
                            <!-- Cabecera de la Tarjeta -->
                            <div>
                                <div class="flex items-center justify-between gap-2 mb-2">
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <span class="px-2 py-0.5 rounded-md text-[10px] font-bold border <?= $empresa_badge_color ?>">
                                            <?= htmlspecialchars($sub['empresa_nombre'] ?? 'MASTERTEC') ?>
                                        </span>
                                        <span class="px-2 py-0.5 rounded-md text-[10px] font-semibold bg-slate-100 text-slate-700 border border-slate-200">
                                            <?= htmlspecialchars($sub['tipo_red']) ?>
                                        </span>
                                    </div>
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold border <?= $estado_color ?>">
                                        <?= htmlspecialchars($sub['estado']) ?>
                                    </span>
                                </div>

                                <div class="flex items-start justify-between gap-2 mt-1">
                                    <div>
                                        <h4 class="font-black text-slate-800 text-base leading-tight">
                                            <?= htmlspecialchars($sub['sucursal_nombre']) ?>
                                        </h4>
                                        <p class="text-xs text-slate-500 font-medium mt-0.5">
                                            <?= htmlspecialchars($sub['nombre_red']) ?>
                                        </p>
                                    </div>

                                    <!-- Segmento CIDR con botón copiar -->
                                    <div class="flex items-center gap-1 bg-slate-100/90 hover:bg-slate-200/80 border border-slate-200 px-2 py-1 rounded-xl transition shrink-0" title="Copiar Segmento CIDR">
                                        <code class="text-xs font-mono font-bold text-slate-800"><?= htmlspecialchars($sub['segmento_cidr']) ?></code>
                                        <button type="button" data-action="copy-text" data-text="<?= htmlspecialchars($sub['segmento_cidr'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>" class="text-slate-400 hover:text-emerald-600 transition p-0.5">
                                            <i class="fa-regular fa-copy text-xs"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Bloque de Parámetros de Red -->
                            <div class="bg-slate-50/80 rounded-2xl p-3.5 border border-slate-200/70 space-y-1.5 text-xs font-mono text-slate-600">
                                <div class="flex items-center justify-between">
                                    <span class="text-slate-400 font-sans font-medium">Gateway:</span>
                                    <div class="flex items-center gap-1">
                                        <strong class="text-slate-800 font-bold"><?= htmlspecialchars($sub['gateway']) ?></strong>
                                        <button type="button" data-action="copy-text" data-text="<?= htmlspecialchars($sub['gateway'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>" class="text-slate-400 hover:text-blue-600 transition p-0.5" title="Copiar Gateway">
                                            <i class="fa-regular fa-copy text-[11px]"></i>
                                        </button>
                                    </div>
                                </div>
                                
                                <div class="flex items-center justify-between">
                                    <span class="text-slate-400 font-sans font-medium">Rango Hosts:</span>
                                    <span class="text-slate-700 text-[11px]"><?= $sub['cidr_info']['first_ip'] ?> - <?= $sub['cidr_info']['last_ip'] ?></span>
                                </div>

                                <div class="flex items-center justify-between">
                                    <span class="text-slate-400 font-sans font-medium">VLANs:</span>
                                    <span class="text-slate-800 font-semibold truncate max-w-[180px]" title="<?= htmlspecialchars($sub['vlan'] ?? '') ?>"><?= htmlspecialchars($sub['vlan'] ?: 'VLAN 1') ?></span>
                                </div>

                                <?php if (!empty($sub['rango_dhcp'])): ?>
                                    <div class="flex items-center justify-between">
                                        <span class="text-slate-400 font-sans font-medium">DHCP:</span>
                                        <span class="text-slate-700 text-[11px]"><?= htmlspecialchars($sub['rango_dhcp']) ?></span>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($sub['dns_servers'])): ?>
                                    <div class="flex items-center justify-between">
                                        <span class="text-slate-400 font-sans font-medium">DNS:</span>
                                        <span class="text-slate-700 text-[11px]"><?= htmlspecialchars($sub['dns_servers']) ?></span>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <!-- Barra de Ocupación Real de IPs -->
                            <div>
                                <div class="flex justify-between text-[11px] font-bold text-slate-600 mb-1.5">
                                    <span class="flex items-center gap-1.5">
                                        <i class="fa-solid fa-server text-xs text-slate-400"></i>
                                        Ocupación Real
                                    </span>
                                    <span class="text-slate-800">
                                        <strong><?= $sub['usadas'] ?></strong> de <?= $sub['total_usables'] ?> IPs <span class="text-slate-400 font-normal">(<?= $sub['libres'] ?> libres)</span>
                                    </span>
                                </div>
                                <div class="w-full h-2.5 bg-slate-200/90 rounded-full overflow-hidden p-0.5">
                                    <div class="h-full <?= $bar_color ?> rounded-full transition-all duration-500" style="width: <?= max(3, $pct) ?>%"></div>
                                </div>
                                <div class="flex justify-between items-center text-[10px] text-slate-400 font-semibold mt-1">
                                    <span>Pool /<?= explode('/', $sub['segmento_cidr'])[1] ?? '24' ?></span>
                                    <span class="text-emerald-700 font-bold"><?= $pct ?>% ocupado</span>
                                </div>
                            </div>

                            <?php if (!empty($sub['notas'])): ?>
                                <p class="text-[11px] text-slate-500 bg-amber-50/60 border border-amber-200/60 p-2 rounded-xl italic line-clamp-2" title="<?= htmlspecialchars($sub['notas']) ?>">
                                    <i class="fa-solid fa-circle-info text-amber-500 mr-1"></i><?= htmlspecialchars($sub['notas']) ?>
                                </p>
                            <?php endif; ?>

                            <!-- Acciones de la Tarjeta -->
                            <div class="pt-3 border-t border-slate-100 flex items-center justify-between gap-2">
                                <button type="button" 
                                        data-action="call-json"
                                        data-fn="verDetalleSubred"
                                        data-payload='<?= json_encode($sub, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>'
                                        class="flex-1 py-2 px-3 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs transition flex items-center justify-center gap-1.5 shadow-sm">
                                    <i class="fa-solid fa-list-check text-xs"></i>
                                    <span>Ver IPs & Equipos (<?= $sub['usadas'] ?>)</span>
                                </button>

                                <button type="button" 
                                        data-action="call-json"
                                        data-fn="editarSubred"
                                        data-payload='<?= json_encode($sub, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>' 
                                        class="p-2 rounded-xl bg-slate-100 hover:bg-blue-50 text-slate-600 hover:text-blue-600 border border-slate-200 transition" 
                                        title="Editar Subred">
                                    <i class="fa-solid fa-pen-to-square text-xs"></i>
                                </button>

                                <form method="POST" action="guardar.php"
                                      class="form-confirmar inline"
                                      data-titulo="¿Estás seguro?"
                                      data-mensaje="¿Estás seguro de eliminar la subred &quot;<?= htmlspecialchars($sub['nombre_red'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>&quot; de la matriz de direccionamiento IP? Esta acción no se puede deshacer."
                                      data-confirm-text="Sí, eliminar"
                                      data-confirm-color="#ef4444"
                                      data-icon="warning">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_subred">
                                    <input type="hidden" name="id" value="<?= (int) $sub['id'] ?>">
                                    <button type="submit"
                                            class="p-2 rounded-xl bg-slate-100 hover:bg-rose-50 text-slate-600 hover:text-rose-600 border border-slate-200 transition inline-flex items-center justify-center"
                                            title="Eliminar Subred">
                                        <i class="fa-solid fa-trash text-xs"></i>
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- TAB 5: REDES WI-FI POR SEDE -->
    <?php if ($tab === 'wifi'): ?>
        <div class="bg-white/80 backdrop-blur-xl rounded-3xl border border-slate-200/80 shadow-sm overflow-hidden p-6 space-y-5">
            <!-- Barra de Búsqueda y Filtros de Wi-Fi -->
            <div class="flex flex-col md:flex-row gap-3 justify-between items-center">
                <div class="relative w-full md:w-80 flex items-center">
                    <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs pointer-events-none"></i>
                    <input type="text" id="busquedaWifi" 
                           oninput="toggleClearBtn('busquedaWifi', 'btn_clear_wifi'); filtrarWifi();" 
                           onkeydown="if(event.key === 'Escape'){ limpiarBuscador('busquedaWifi', 'btn_clear_wifi', filtrarWifi); }" 
                           placeholder="Buscar SSID, contraseña, sede, VLAN..." 
                           class="w-full pl-9 pr-9 py-2.5 rounded-xl border border-slate-200 text-xs focus:ring-2 focus:ring-indigo-500 outline-none">
                    <button type="button" id="btn_clear_wifi" 
                            onclick="limpiarBuscador('busquedaWifi', 'btn_clear_wifi', filtrarWifi)" 
                            class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 hover:bg-slate-200/60 p-1 rounded-full transition-all duration-200 hidden items-center justify-center cursor-pointer" 
                            title="Limpiar búsqueda">
                        <i class="fa-solid fa-circle-xmark text-sm"></i>
                    </button>
                </div>

                <div class="flex flex-wrap items-center gap-2 w-full md:w-auto">
                    <!-- Filtro por Sede -->
                    <select id="filtroSedeWifi" onchange="filtrarWifi()" class="px-3 py-2.5 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-indigo-500">
                        <option value="">-- Todas las Sedes --</option>
                        <?php foreach ($sucursales as $s): ?>
                            <option value="<?= (int) $s['id'] ?>"><?= htmlspecialchars($s['empresa_nombre'] . ' - ' . $s['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <!-- Filtro por Tipo de Red -->
                    <select id="filtroTipoWifi" onchange="filtrarWifi()" class="px-3 py-2.5 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-indigo-500">
                        <option value="">-- Todos los Tipos --</option>
                        <option value="Corporativa / Empleados">Corporativa / Empleados</option>
                        <option value="Invitados / Clientes">Invitados / Clientes</option>
                        <option value="Operativa / Almacén">Operativa / Almacén</option>
                        <option value="Administración / Gerencia">Administración / Gerencia</option>
                        <option value="Otra">Otra</option>
                    </select>
                </div>
            </div>

            <!-- Filtros rápidos de Empresa (Chips) -->
            <div id="filtrosEmpresaWifi" class="flex flex-wrap items-center gap-2 pt-1 border-t border-slate-100">
                <span class="text-[11px] font-bold text-slate-500 mr-1"><i class="fa-solid fa-filter text-slate-400 mr-1"></i> Empresa:</span>
                <button type="button" onclick="filtrarEmpresaWifi('all', this)" class="filtro-wifi-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-900 text-white shadow-sm">
                    Todas las Empresas
                </button>
                <button type="button" onclick="filtrarEmpresaWifi('SUMINISTROS INTEGRALES', this)" class="filtro-wifi-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-100 hover:bg-slate-200 text-slate-700">
                    Suministros Integrales
                </button>
                <button type="button" onclick="filtrarEmpresaWifi('MASTERTEC', this)" class="filtro-wifi-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-100 hover:bg-slate-200 text-slate-700">
                    Mastertec
                </button>
                <button type="button" onclick="filtrarEmpresaWifi('CENTRO DE PINTURA', this)" class="filtro-wifi-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-100 hover:bg-slate-200 text-slate-700">
                    Centro de Pintura
                </button>
            </div>

            <!-- Mini KPIs de Wi-Fi -->
            <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                <div class="p-3.5 rounded-2xl bg-indigo-50/70 border border-indigo-100 flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-indigo-600 text-white flex items-center justify-center font-bold text-sm shadow-sm">
                        <i class="fa-solid fa-wifi"></i>
                    </div>
                    <div>
                        <p class="text-xs text-indigo-700 font-bold">Total Redes Wi-Fi</p>
                        <p class="text-lg font-black text-indigo-900"><?= count($redes_wifi) ?> <span class="text-[11px] font-normal text-indigo-600">configuradas</span></p>
                    </div>
                </div>

                <div class="p-3.5 rounded-2xl bg-blue-50/70 border border-blue-100 flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-blue-600 text-white flex items-center justify-center font-bold text-sm shadow-sm">
                        <i class="fa-solid fa-briefcase"></i>
                    </div>
                    <div>
                        <p class="text-xs text-blue-700 font-bold">Corporativas / Personal</p>
                        <p class="text-lg font-black text-blue-900"><?= $wifi_corporativas ?> <span class="text-[11px] font-normal text-blue-600">redes</span></p>
                    </div>
                </div>

                <div class="p-3.5 rounded-2xl bg-emerald-50/70 border border-emerald-100 flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-emerald-600 text-white flex items-center justify-center font-bold text-sm shadow-sm">
                        <i class="fa-solid fa-users"></i>
                    </div>
                    <div>
                        <p class="text-xs text-emerald-700 font-bold">Invitados / Clientes</p>
                        <p class="text-lg font-black text-emerald-900"><?= $wifi_invitados ?> <span class="text-[11px] font-normal text-emerald-600">redes</span></p>
                    </div>
                </div>

                <div class="p-3.5 rounded-2xl bg-purple-50/70 border border-purple-100 flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-purple-600 text-white flex items-center justify-center font-bold text-sm shadow-sm">
                        <i class="fa-solid fa-location-dot"></i>
                    </div>
                    <div>
                        <p class="text-xs text-purple-700 font-bold">Sedes Cubiertas</p>
                        <p class="text-lg font-black text-purple-900"><?= $total_wifi_sedes ?> <span class="text-[11px] font-normal text-purple-600">de <?= count($sucursales) ?> sedes</span></p>
                    </div>
                </div>
            </div>

            <!-- Tabla de Redes Wi-Fi Estilo Excel Corporativo Moderno -->
            <?php if (empty($redes_wifi)): ?>
                <div class="p-12 text-center bg-slate-50 rounded-2xl border border-dashed border-slate-200">
                    <div class="w-16 h-16 mx-auto rounded-2xl bg-indigo-50 text-indigo-500 flex items-center justify-center text-3xl mb-3 shadow-inner">
                        <i class="fa-solid fa-wifi"></i>
                    </div>
                    <h3 class="text-base font-black text-slate-800">No hay redes Wi-Fi registradas todavía</h3>
                    <p class="text-xs text-slate-500 max-w-md mx-auto mt-1 mb-4">
                        Registra las redes inalámbricas (SSID y Contraseñas) de cada una de tus sedes (Managua, León, Sébaco, Honduras, El Salvador, Dominicana, etc.) para tenerlas organizadas y seguras.
                    </p>
                    <button onclick="abrirModalWifi()" class="px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs shadow-md shadow-indigo-500/20 transition inline-flex items-center gap-2">
                        <i class="fa-solid fa-plus-circle"></i> + Registrar Primera Red Wi-Fi
                    </button>
                </div>
            <?php else: ?>
                <div class="overflow-x-auto rounded-2xl border border-slate-200/80 shadow-sm">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="bg-gradient-to-r from-slate-900 to-slate-800 text-white uppercase text-[10px] tracking-wider font-bold">
                                <th class="p-3.5"><i class="fa-solid fa-building mr-1.5 opacity-70"></i> Sede & Ubicación</th>
                                <th class="p-3.5"><i class="fa-solid fa-wifi mr-1.5 opacity-70"></i> SSID (Red Wi-Fi)</th>
                                <th class="p-3.5"><i class="fa-solid fa-key mr-1.5 opacity-70"></i> Contraseña (PASS)</th>
                                <th class="p-3.5"><i class="fa-solid fa-layer-group mr-1.5 opacity-70"></i> Tipo & Frecuencia</th>
                                <th class="p-3.5"><i class="fa-solid fa-shield-halved mr-1.5 opacity-70"></i> Seguridad / VLAN</th>
                                <th class="p-3.5"><i class="fa-solid fa-circle-dot mr-1.5 opacity-70"></i> Estado</th>
                                <th class="p-3.5 text-right"><i class="fa-solid fa-gear mr-1.5 opacity-70"></i> Acciones</th>
                            </tr>
                        </thead>
                        <tbody id="tablaWifiCuerpo" class="divide-y divide-slate-100 bg-white">
                            <?php foreach ($redes_wifi as $rw): 
                                $empresa_clean = strtoupper($rw['empresa_nombre'] ?? '');
                                $bandera = '🇳🇮';
                                if (stripos($rw['sucursal_nombre'], 'Honduras') !== false || stripos($rw['sucursal_ubicacion'] ?? '', 'Honduras') !== false) {
                                    $bandera = '🇭🇳';
                                } elseif (stripos($rw['sucursal_nombre'], 'Salvador') !== false || stripos($rw['sucursal_ubicacion'] ?? '', 'Salvador') !== false) {
                                    $bandera = '🇸🇻';
                                } elseif (stripos($rw['sucursal_nombre'], 'Dominicana') !== false || stripos($rw['sucursal_ubicacion'] ?? '', 'Dominicana') !== false) {
                                    $bandera = '🇩🇴';
                                }

                                $color_tipo = 'bg-blue-50 text-blue-700 border-blue-200';
                                if (strpos($rw['tipo_red'], 'Invitados') !== false) {
                                    $color_tipo = 'bg-emerald-50 text-emerald-700 border-emerald-200';
                                } elseif (strpos($rw['tipo_red'], 'Operativa') !== false) {
                                    $color_tipo = 'bg-amber-50 text-amber-700 border-amber-200';
                                } elseif (strpos($rw['tipo_red'], 'Administración') !== false) {
                                    $color_tipo = 'bg-purple-50 text-purple-700 border-purple-200';
                                }

                                $color_estado = 'bg-emerald-50 text-emerald-700 border-emerald-200';
                                if ($rw['estado'] === 'Inactiva') {
                                    $color_estado = 'bg-slate-100 text-slate-600 border-slate-200';
                                } elseif ($rw['estado'] === 'Oculta') {
                                    $color_estado = 'bg-amber-50 text-amber-700 border-amber-200';
                                } elseif ($rw['estado'] === 'Mantenimiento') {
                                    $color_estado = 'bg-rose-50 text-rose-700 border-rose-200';
                                }

                                $search_data = strtolower(
                                    ($rw['ssid'] ?? '') . ' ' . 
                                    ($rw['pass_plain'] ?? '') . ' ' . 
                                    ($rw['sucursal_nombre'] ?? '') . ' ' . 
                                    ($rw['empresa_nombre'] ?? '') . ' ' . 
                                    ($rw['tipo_red'] ?? '') . ' ' . 
                                    ($rw['vlan_id'] ?? '') . ' ' . 
                                    ($rw['ap_asociado'] ?? '')
                                );
                            ?>
                            <tr class="fila-wifi hover:bg-slate-50/80 transition"
                                data-search="<?= htmlspecialchars($search_data) ?>"
                                data-sucursal-id="<?= (int) ($rw['sucursal_id'] ?? 0) ?>"
                                data-empresa="<?= htmlspecialchars($rw['empresa_nombre'] ?? '') ?>"
                                data-sede="<?= htmlspecialchars($rw['sucursal_nombre'] ?? '') ?>"
                                data-tipo="<?= htmlspecialchars($rw['tipo_red'] ?? '') ?>">
                                
                                <!-- Sede & Empresa -->
                                <td class="p-3.5">
                                    <div class="flex items-center gap-2">
                                        <span class="text-lg leading-none" title="País"><?= $bandera ?></span>
                                        <div>
                                            <span class="font-black text-slate-800 block text-xs"><?= htmlspecialchars($rw['sucursal_nombre'] ?? 'Sin Sede') ?></span>
                                            <span class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 border border-slate-200 inline-block mt-0.5">
                                                <?= htmlspecialchars($rw['empresa_nombre'] ?? 'N/A') ?>
                                            </span>
                                        </div>
                                    </div>
                                </td>

                                <!-- SSID -->
                                <td class="p-3.5">
                                    <div class="flex items-center gap-2">
                                        <div class="w-7 h-7 rounded-lg bg-indigo-50 border border-indigo-200 text-indigo-600 flex items-center justify-center text-xs shrink-0">
                                            <i class="fa-solid fa-wifi"></i>
                                        </div>
                                        <div>
                                            <span class="font-black text-slate-800 text-xs tracking-tight block"><?= htmlspecialchars($rw['ssid']) ?></span>
                                            <?php if (!empty($rw['ap_asociado'])): ?>
                                                <span class="text-[10px] text-slate-400 font-medium block"><i class="fa-solid fa-tower-broadcast text-[9px] mr-1"></i><?= htmlspecialchars($rw['ap_asociado']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>

                                <!-- Password (PASS) con Ojo y Copiar -->
                                <td class="p-3.5 font-mono">
                                    <div class="inline-flex items-center gap-1.5 bg-slate-100/90 border border-slate-200 px-2.5 py-1 rounded-xl shadow-sm">
                                        <span id="pass_masked_<?= $rw['id'] ?>" class="text-slate-600 font-bold select-all tracking-wider text-xs">••••••••••••</span>
                                        <span id="pass_plain_<?= $rw['id'] ?>" class="text-indigo-900 font-bold select-all tracking-normal text-xs hidden" data-tipo="wifi" data-id="<?= (int)$rw['id'] ?>">••••••••••••</span>
                                        
                                        <div class="flex items-center gap-1 border-l border-slate-200 pl-1.5 ml-1">
                                            <!-- Ver / Ocultar Contraseña -->
                                            <button type="button" 
                                                    data-action="toggle-wifi-pass"
                                                    data-id="<?= (int)$rw['id'] ?>"
                                                    id="btn_eye_<?= (int)$rw['id'] ?>"
                                                    class="text-slate-400 hover:text-slate-700 p-1 rounded-md transition" 
                                                    title="Mostrar / Ocultar Contraseña">
                                                <i class="fa-regular fa-eye text-xs"></i>
                                            </button>
                                            
                                            <!-- Copiar Contraseña -->
                                            <button type="button" 
                                                    data-action="copy-wifi-pass"
                                                    data-id="<?= (int)$rw['id'] ?>" 
                                                    class="text-slate-400 hover:text-indigo-600 p-1 rounded-md transition" 
                                                    title="Copiar Contraseña">
                                                <i class="fa-regular fa-copy text-xs"></i>
                                            </button>
                                        </div>
                                    </div>
                                </td>

                                <!-- Tipo & Frecuencia -->
                                <td class="p-3.5">
                                    <div class="space-y-1">
                                        <span class="px-2 py-0.5 rounded-md text-[10px] font-bold border <?= $color_tipo ?> inline-block">
                                            <?= htmlspecialchars($rw['tipo_red']) ?>
                                        </span>
                                        <span class="text-[10px] text-slate-500 font-semibold flex items-center gap-1">
                                            <i class="fa-solid fa-wave-square text-[9px] text-slate-400"></i> <?= htmlspecialchars($rw['frecuencia']) ?>
                                        </span>
                                    </div>
                                </td>

                                <!-- Seguridad / VLAN -->
                                <td class="p-3.5">
                                    <div class="space-y-1">
                                        <span class="px-2 py-0.5 rounded-md text-[10px] font-mono font-bold bg-slate-100 text-slate-700 border border-slate-200 inline-block">
                                            <?= htmlspecialchars($rw['seguridad']) ?>
                                        </span>
                                        <?php if (!empty($rw['vlan_id'])): ?>
                                            <span class="text-[10px] text-indigo-700 font-bold block">
                                                <i class="fa-solid fa-network-wired text-[9px] mr-1"></i><?= htmlspecialchars($rw['vlan_id']) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>

                                <!-- Estado -->
                                <td class="p-3.5">
                                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border <?= $color_estado ?> inline-flex items-center gap-1.5">
                                        <span class="w-1.5 h-1.5 rounded-full <?= $rw['estado'] === 'Activa' ? 'bg-emerald-500' : 'bg-slate-400' ?>"></span>
                                        <?= htmlspecialchars($rw['estado']) ?>
                                    </span>
                                </td>

                                <!-- Acciones -->
                                <td class="p-3.5 text-right">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <!-- Generar QR para Conectar -->
                                        <button type="button" 
                                                data-action="show-qr-wifi"
                                                data-id="<?= (int) $rw['id'] ?>"
                                                data-ssid="<?= htmlspecialchars($rw['ssid'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                                data-tipo="<?= htmlspecialchars($rw['tipo_red'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                                data-seguridad="<?= htmlspecialchars($rw['seguridad'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                                data-sede="<?= htmlspecialchars($rw['sucursal_nombre'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                                                class="p-2 rounded-xl bg-slate-100 hover:bg-indigo-50 text-slate-600 hover:text-indigo-600 border border-slate-200 transition" 
                                                title="Código QR para Conectar Celular">
                                            <i class="fa-solid fa-qrcode text-xs"></i>
                                        </button>

                                        <!-- Editar -->
                                        <button type="button" 
                                                data-action="call-json"
                                                data-fn="abrirModalWifi"
                                                data-payload='<?= json_encode($rw, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>' 
                                                class="p-2 rounded-xl bg-slate-100 hover:bg-blue-50 text-slate-600 hover:text-blue-600 border border-slate-200 transition" 
                                                title="Editar Red Wi-Fi">
                                            <i class="fa-solid fa-pen-to-square text-xs"></i>
                                        </button>

                                        <!-- Eliminar (POST + CSRF + SweetAlert2) -->
                                        <form method="POST" action="guardar.php"
                                              class="form-confirmar inline"
                                              data-titulo="¿Estás seguro?"
                                              data-mensaje="¿Estás seguro de que deseas eliminar la red Wi-Fi &quot;<?= htmlspecialchars($rw['ssid'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>&quot;? Esta acción no se puede deshacer."
                                              data-confirm-text="Sí, eliminar"
                                              data-confirm-color="#ef4444"
                                              data-icon="warning">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_wifi">
                                            <input type="hidden" name="id" value="<?= (int) $rw['id'] ?>">
                                            <button type="submit"
                                                    class="p-2 rounded-xl bg-slate-100 hover:bg-rose-50 text-slate-600 hover:text-rose-600 border border-slate-200 transition inline-flex items-center justify-center"
                                                    title="Eliminar Red Wi-Fi">
                                                <i class="fa-solid fa-trash text-xs"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<!-- MODAL 1: REGISTRAR / EDITAR DISPOSITIVO DE RED -->
<div id="modalDispositivo" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-50 flex items-center justify-center hidden p-4">
    <div class="bg-white rounded-3xl max-w-2xl w-full p-6 shadow-2xl space-y-4 max-h-[90vh] overflow-y-auto">
        <div class="flex justify-between items-center border-b border-slate-100 pb-3">
            <h3 id="modalDispositivoTitulo" class="text-lg font-black text-slate-800 flex items-center gap-2">
                <i class="fa-solid fa-server text-blue-600"></i> Registrar Equipo de Red / IP
            </h3>
            <button onclick="cerrarModalDispositivo()" class="text-slate-400 hover:text-slate-700 text-lg"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form action="guardar.php?action=save_dispositivo" method="POST" class="space-y-4">
            <?= csrf_field() ?>
            <input type="hidden" name="dev_id" id="dev_id">
            
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Nombre del Dispositivo *</label>
                    <input type="text" name="nombre_dispositivo" id="dev_nombre" required placeholder="Ej. Switch-Core-Managua" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Tipo de Equipo *</label>
                    <select name="tipo" id="dev_tipo" required class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none">
                        <option value="Switch Managed">Switch Managed</option>
                        <option value="Switch Unmanaged">Switch Unmanaged</option>
                        <option value="Access Point (AP)">Access Point (AP)</option>
                        <option value="Servidor Físico">Servidor Físico</option>
                        <option value="Servidor Virtual (VM)">Servidor Virtual (VM)</option>
                        <option value="Firewall / Router">Firewall / Router</option>
                        <option value="UPS / PDU">UPS / PDU</option>
                        <option value="Cámara / NVR IP">Cámara / NVR IP</option>
                        <option value="Impresora de Red">Impresora de Red</option>
                        <option value="Otro Dispositivo IP">Otro Dispositivo IP</option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Sucursal *</label>
                    <select name="sucursal_id" id="dev_sucursal" required class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none">
                        <?php foreach ($sucursales as $suc): ?>
                            <option value="<?= $suc['id'] ?>"><?= htmlspecialchars($suc['empresa_nombre'] . ' - ' . $suc['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Dirección IP *</label>
                    <input type="text" name="ip_direccion" id="dev_ip" required placeholder="Ej. 192.168.10.2" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-mono focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Marca</label>
                    <input type="text" name="marca" id="dev_marca" placeholder="Ej. Cisco, Ubiquiti, Dell" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Modelo</label>
                    <input type="text" name="modelo" id="dev_modelo" placeholder="Ej. Catalyst 2960X" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Serie / Direccion MAC</label>
                    <input type="text" name="serie_mac" id="dev_mac" placeholder="Ej. FCW2145L09A o 74:83:C2:11:44:99" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-mono focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">VLAN / Máscara de Red</label>
                    <input type="text" name="mascara_vlan" id="dev_vlan" placeholder="Ej. VLAN 10 (Datos)" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Usuario Admin</label>
                    <input type="text" name="usuario_admin" id="dev_user" placeholder="Ej. admin" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Contraseña Admin (Cifrada AES-256)</label>
                    <input type="password" name="password_admin" id="dev_pass" placeholder="Dejar en blanco para no cambiar" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-mono focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">URL de Gestión (Web UI)</label>
                    <input type="text" name="url_gestion" id="dev_url" placeholder="Ej. https://192.168.10.2" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-mono focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Ubicación en Rack / Armario</label>
                    <input type="text" name="ubicacion_rack" id="dev_rack" placeholder="Ej. Rack Principal - U2" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs focus:ring-2 focus:ring-blue-500 outline-none">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Notas / Especificaciones adicionales</label>
                <textarea name="notas" id="dev_notas" rows="2" placeholder="Notas sobre la configuración..." class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs focus:ring-2 focus:ring-blue-500 outline-none"></textarea>
            </div>

            <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onclick="cerrarModalDispositivo()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-bold text-xs hover:bg-slate-50">Cancelar</button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs shadow-lg shadow-blue-500/20">Guardar Dispositivo</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 4: REGISTRAR / EDITAR SUBRED IP -->
<div id="modalSubred" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-50 flex items-center justify-center hidden p-4">
    <div class="bg-white rounded-3xl max-w-2xl w-full p-6 shadow-2xl space-y-4 max-h-[90vh] overflow-y-auto">
        <div class="flex justify-between items-center border-b border-slate-100 pb-3">
            <h3 id="modalSubredTitulo" class="text-lg font-black text-slate-800 flex items-center gap-2">
                <i class="fa-solid fa-sitemap text-emerald-600"></i> Registrar Subred IP / Rango
            </h3>
            <button onclick="cerrarModalSubred()" class="text-slate-400 hover:text-slate-700 text-lg"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form action="guardar.php?action=save_subred" method="POST" class="space-y-4">
            <?= csrf_field() ?>
            <input type="hidden" name="subred_id" id="subred_id">

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Sucursal / Sede *</label>
                    <select name="sucursal_id" id="subred_sucursal" required class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-emerald-500">
                        <?php foreach ($sucursales as $suc): ?>
                            <option value="<?= $suc['id'] ?>"><?= htmlspecialchars(($suc['empresa_nombre'] ?? 'MASTERTEC') . ' - ' . $suc['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Nombre de la Red *</label>
                    <input type="text" name="nombre_red" id="subred_nombre" required placeholder="Ej. Red Corporativa Datos Central" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs outline-none focus:ring-2 focus:ring-emerald-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Segmento CIDR *</label>
                    <input type="text" name="segmento_cidr" id="subred_cidr" required placeholder="Ej. 192.168.10.0/24" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-mono outline-none focus:ring-2 focus:ring-emerald-500">
                    <p class="text-[10px] text-slate-400 mt-0.5">Formato: 192.168.10.0/24 (permite 254 hosts usables)</p>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Puerta de Enlace (Gateway) *</label>
                    <input type="text" name="gateway" id="subred_gateway" required placeholder="Ej. 192.168.10.1" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-mono outline-none focus:ring-2 focus:ring-emerald-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Tipo de Red</label>
                    <select name="tipo_red" id="subred_tipo" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-emerald-500">
                        <option value="Datos / LAN">Datos / LAN</option>
                        <option value="WiFi / WLAN">WiFi / WLAN</option>
                        <option value="Servidores / DMZ">Servidores / DMZ</option>
                        <option value="Gestión / Infra">Gestión / Infra</option>
                        <option value="Voz / VoIP">Voz / VoIP</option>
                        <option value="Cámaras / CCTV">Cámaras / CCTV</option>
                        <option value="Otra">Otra</option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">VLAN(s) Asociadas</label>
                    <input type="text" name="vlan" id="subred_vlan" placeholder="Ej. VLAN 10 (Datos), VLAN 20 (WiFi)" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs outline-none focus:ring-2 focus:ring-emerald-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Rango DHCP Dinámico</label>
                    <input type="text" name="rango_dhcp" id="subred_dhcp" placeholder="Ej. 192.168.10.50 - 192.168.10.180" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-mono outline-none focus:ring-2 focus:ring-emerald-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Servidores DNS</label>
                    <input type="text" name="dns_servers" id="subred_dns" placeholder="Ej. 1.1.1.1, 8.8.8.8" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-mono outline-none focus:ring-2 focus:ring-emerald-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Estado de la Red</label>
                    <select name="estado" id="subred_estado" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-emerald-500">
                        <option value="Activa">Activa</option>
                        <option value="En Planificación">En Planificación</option>
                        <option value="Inactiva">Inactiva</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Notas / Observaciones del Router o ISP</label>
                <textarea name="notas" id="subred_notas" rows="2" placeholder="Ej. Router MikroTik RB4011, enlace Claro 100Mbps simétrico..." class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs outline-none focus:ring-2 focus:ring-emerald-500"></textarea>
            </div>

            <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onclick="cerrarModalSubred()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-bold text-xs hover:bg-slate-50">Cancelar</button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-lg shadow-emerald-500/20">Guardar Subred</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 5: DETALLE DE SUBRED & DISPOSITIVOS ASIGNADOS -->
<div id="modalDetalleSubred" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-50 flex items-center justify-center hidden p-4">
    <div class="bg-white rounded-3xl max-w-4xl w-full p-6 shadow-2xl space-y-5 max-h-[90vh] overflow-y-auto">
        <div class="flex justify-between items-start border-b border-slate-100 pb-3">
            <div>
                <div class="flex items-center gap-2 mb-1">
                    <span id="detalleSubredEmpresa" class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">MASTERTEC</span>
                    <span id="detalleSubredCidr" class="px-2 py-0.5 rounded-md text-xs font-mono font-bold bg-slate-100 text-slate-800 border border-slate-200">192.168.10.0/24</span>
                    <span id="detalleSubredEstado" class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">Activa</span>
                </div>
                <h3 id="detalleSubredTitulo" class="text-xl font-black text-slate-800">Managua Central</h3>
                <p id="detalleSubredNombre" class="text-xs text-slate-500">Red Corporativa & Datos Central</p>
            </div>
            <button onclick="cerrarModalDetalleSubred()" class="text-slate-400 hover:text-slate-700 text-lg p-1"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <!-- 4 KPI Cards del direccionamiento -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
            <div class="bg-slate-50 p-3 rounded-2xl border border-slate-200/80">
                <span class="text-slate-400 font-semibold block text-[10px]">Gateway</span>
                <span id="detalleKpiGateway" class="font-mono font-bold text-slate-800 text-sm">192.168.10.1</span>
            </div>
            <div class="bg-slate-50 p-3 rounded-2xl border border-slate-200/80">
                <span class="text-slate-400 font-semibold block text-[10px]">Máscara</span>
                <span id="detalleKpiMascara" class="font-mono font-bold text-slate-800 text-sm">255.255.255.0</span>
            </div>
            <div class="bg-slate-50 p-3 rounded-2xl border border-slate-200/80">
                <span class="text-slate-400 font-semibold block text-[10px]">Broadcast</span>
                <span id="detalleKpiBroadcast" class="font-mono font-bold text-slate-800 text-sm">192.168.10.255</span>
            </div>
            <div class="bg-slate-50 p-3 rounded-2xl border border-slate-200/80">
                <span class="text-slate-400 font-semibold block text-[10px]">Rango de Hosts</span>
                <span id="detalleKpiRango" class="font-mono font-bold text-slate-800 text-xs">.1 a .254</span>
            </div>
        </div>

        <!-- Barra de Ocupación detallada -->
        <div class="bg-slate-50/80 p-4 rounded-2xl border border-slate-200/80 space-y-2">
            <div class="flex justify-between items-center text-xs font-bold">
                <span class="text-slate-700 flex items-center gap-1.5">
                    <i class="fa-solid fa-chart-pie text-emerald-600"></i>
                    Capacidad y Disponibilidad de Direcciones IP
                </span>
                <span id="detalleResumenOcupacion" class="text-slate-800">4 de 254 IPs (250 libres)</span>
            </div>
            <div class="w-full h-3 bg-slate-200 rounded-full overflow-hidden p-0.5">
                <div id="detalleBarraOcupacion" class="h-full bg-emerald-500 rounded-full transition-all duration-300" style="width: 5%"></div>
            </div>
        </div>

        <!-- Tabla de Dispositivos e IPs Asignadas -->
        <div>
            <div class="flex items-center justify-between mb-2">
                <h4 class="text-xs font-black text-slate-700 uppercase tracking-wider flex items-center gap-1.5">
                    <i class="fa-solid fa-server text-blue-600"></i> Dispositivos y Equipos con IP en este Segmento
                </h4>
                <span id="detalleConteoDispositivos" class="text-xs font-bold text-slate-500">4 equipos</span>
            </div>

            <div class="border border-slate-200 rounded-2xl overflow-hidden max-h-72 overflow-y-auto">
                <table class="w-full text-left text-xs border-collapse">
                    <thead class="bg-slate-50 text-slate-500 font-bold border-b border-slate-200 sticky top-0">
                        <tr>
                            <th class="p-3">Dirección IP</th>
                            <th class="p-3">Dispositivo / Equipo</th>
                            <th class="p-3">Tipo</th>
                            <th class="p-3">Marca / Modelo</th>
                            <th class="p-3">MAC / Serie</th>
                            <th class="p-3">Estado</th>
                        </tr>
                    </thead>
                    <tbody id="detalleTablaDispositivos" class="divide-y divide-slate-100">
                        <!-- Generado dinámicamente con JavaScript -->
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Footer del Modal -->
        <div class="flex flex-col sm:flex-row justify-between items-center gap-3 pt-3 border-t border-slate-100">
            <div class="flex items-center gap-2 w-full sm:w-auto">
                <button type="button" id="btnRegistrarEnSubred" onclick="registrarDispositivoEnSubredActual()" class="w-full sm:w-auto px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs shadow-md transition flex items-center justify-center gap-1.5">
                    <i class="fa-solid fa-plus-circle"></i> + Registrar Dispositivo en esta Sede
                </button>
            </div>

            <div class="flex items-center gap-2 w-full sm:w-auto justify-end">
                <button type="button" onclick="cerrarModalDetalleSubred()" class="px-5 py-2 rounded-xl border border-slate-200 text-slate-700 font-bold text-xs hover:bg-slate-50">Cerrar</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL 6: REGISTRAR / EDITAR RED WI-FI -->
<div id="modalWifi" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-50 flex items-center justify-center hidden p-4">
    <div class="bg-white rounded-3xl max-w-xl w-full p-6 shadow-2xl space-y-4 max-h-[90vh] overflow-y-auto">
        <div class="flex justify-between items-center border-b border-slate-100 pb-3">
            <h3 id="modalWifiTitulo" class="text-lg font-black text-slate-800 flex items-center gap-2">
                <i class="fa-solid fa-wifi text-indigo-600"></i> Registrar Red Wi-Fi
            </h3>
            <button onclick="cerrarModalWifi()" class="text-slate-400 hover:text-slate-700 text-lg p-1"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form action="guardar.php?action=save_wifi" method="POST" class="space-y-4">
            <?= csrf_field() ?>
            <input type="hidden" name="wifi_id" id="wifi_id">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-slate-700 mb-1">Sede / Sucursal *</label>
                    <select name="sucursal_id" id="wifi_sucursal" required class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-indigo-500">
                        <option value="">-- Seleccionar Sede --</option>
                        <?php foreach ($sucursales as $s): ?>
                            <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['empresa_nombre'] . ' - ' . $s['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-slate-700 mb-1">Nombre de la Red (SSID) *</label>
                    <div class="relative">
                        <i class="fa-solid fa-wifi absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                        <input type="text" name="ssid" id="wifi_ssid" required placeholder="Ej. MASTERTEC_CORP_5G o SI_INVITADOS" class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 text-xs font-bold text-slate-800 outline-none focus:ring-2 focus:ring-indigo-500">
                    </div>
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-slate-700 mb-1">Contraseña (PASS) *</label>
                    <div class="relative">
                        <i class="fa-solid fa-key absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                        <input type="text" name="password_wifi" id="wifi_pass" required placeholder="Contraseña de la red Wi-Fi" class="w-full pl-9 pr-20 py-2 rounded-xl border border-slate-200 text-xs font-mono font-bold text-slate-800 outline-none focus:ring-2 focus:ring-indigo-500">
                        <button type="button" onclick="generarPasswordWifi()" class="absolute right-2 top-1/2 -translate-y-1/2 text-indigo-600 hover:text-indigo-800 text-[10px] font-bold bg-indigo-50 hover:bg-indigo-100 px-2 py-1 rounded-lg transition" title="Generar contraseña segura aleatoria">
                            <i class="fa-solid fa-dice mr-1"></i>Generar
                        </button>
                    </div>
                    <p id="wifi_pass_hint" class="text-[10px] text-slate-400 mt-1 hidden">Al editar, déjalo en blanco si deseas conservar la contraseña cifrada actual.</p>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Tipo de Red</label>
                    <select name="tipo_red" id="wifi_tipo" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-indigo-500">
                        <option value="Corporativa / Empleados">Corporativa / Empleados</option>
                        <option value="Invitados / Clientes">Invitados / Clientes</option>
                        <option value="Operativa / Almacén">Operativa / Almacén</option>
                        <option value="Administración / Gerencia">Administración / Gerencia</option>
                        <option value="Otra">Otra</option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Frecuencia / Banda</label>
                    <select name="frecuencia" id="wifi_frecuencia" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-indigo-500">
                        <option value="Dual Band (2.4 / 5 GHz)">Dual Band (2.4 / 5 GHz)</option>
                        <option value="5 GHz">5 GHz (Alta Velocidad)</option>
                        <option value="2.4 GHz">2.4 GHz (Mayor Alcance)</option>
                        <option value="Wi-Fi 6">Wi-Fi 6 (802.11ax)</option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Seguridad / Cifrado</label>
                    <input type="text" name="seguridad" id="wifi_seguridad" value="WPA2-PSK" placeholder="Ej. WPA2-PSK, WPA3-Personal" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-mono outline-none focus:ring-2 focus:ring-indigo-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">VLAN Asociada (Opcional)</label>
                    <input type="text" name="vlan_id" id="wifi_vlan" placeholder="Ej. VLAN 20 (Invitados)" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs outline-none focus:ring-2 focus:ring-indigo-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">AP / Router Asociado (Opcional)</label>
                    <input type="text" name="ap_asociado" id="wifi_ap" placeholder="Ej. Ubiquiti AP-AC-LR Oficina" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs outline-none focus:ring-2 focus:ring-indigo-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Estado</label>
                    <select name="estado" id="wifi_estado" class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-indigo-500">
                        <option value="Activa">Activa</option>
                        <option value="Inactiva">Inactiva</option>
                        <option value="Oculta">Oculta (Sin Broadcast SSID)</option>
                        <option value="Mantenimiento">En Mantenimiento</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Notas / Observaciones</label>
                <textarea name="notas" id="wifi_notas" rows="2" placeholder="Observaciones adicionales, política de cambio de contraseña, alcance..." class="w-full px-3 py-2 rounded-xl border border-slate-200 text-xs outline-none focus:ring-2 focus:ring-indigo-500"></textarea>
            </div>

            <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onclick="cerrarModalWifi()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 font-bold text-xs hover:bg-slate-50">Cancelar</button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs shadow-lg shadow-indigo-500/20">Guardar Red Wi-Fi</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 7: TARJETA QR DE CONEXIÓN WI-FI -->
<div id="modalQrWifi" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-50 flex items-center justify-center hidden p-4">
    <div class="bg-white rounded-3xl max-w-sm w-full p-6 shadow-2xl text-center space-y-4">
        <div class="flex justify-between items-center border-b border-slate-100 pb-2">
            <span class="text-xs font-bold text-indigo-600 uppercase tracking-wider flex items-center gap-1.5">
                <i class="fa-solid fa-qrcode"></i> Conexión Rápida
            </span>
            <button onclick="cerrarModalQrWifi()" class="text-slate-400 hover:text-slate-700 text-base p-1"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <div class="bg-indigo-50/50 p-4 rounded-2xl border border-indigo-100">
            <span id="qrSede" class="px-2 py-0.5 rounded text-[10px] font-bold bg-white text-indigo-700 border border-indigo-200 inline-block mb-1">Managua</span>
            <h4 id="qrSsid" class="text-base font-black text-slate-800 tracking-tight">MASTERTEC_CORP</h4>
            <p id="qrTipo" class="text-[11px] text-slate-500 mt-0.5 font-medium">Red Corporativa</p>
        </div>

        <!-- Código QR Generado Localmente (sin envío a servidores externos) -->
        <div class="bg-white p-3 rounded-2xl border border-slate-200 inline-block shadow-sm">
            <div id="qrCanvasWifi" class="w-48 h-48 mx-auto flex items-center justify-center"></div>
        </div>

        <!-- Clave en Texto para copiar -->
        <div class="bg-slate-50 p-3 rounded-xl border border-slate-200 text-left">
            <label class="block text-[10px] font-bold text-slate-400 uppercase">Contraseña:</label>
            <div class="flex items-center justify-between mt-0.5">
                <span id="qrPassTexto" class="font-mono font-black text-slate-800 text-xs select-all break-all">••••••••</span>
                <button type="button" id="btnCopiarQrPass" class="text-indigo-600 hover:text-indigo-800 p-1 text-xs" title="Copiar contraseña">
                    <i class="fa-regular fa-copy"></i>
                </button>
            </div>
        </div>

        <p class="text-[10px] text-slate-400">
            Apunta la cámara de tu smartphone hacia el código QR para conectarte de forma automática sin escribir la clave.
        </p>

        <div class="flex justify-center gap-2 pt-2 border-t border-slate-100">
            <button type="button" onclick="cerrarModalQrWifi()" class="w-full py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs shadow-md transition">
                Cerrar
            </button>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>assets/js/vendor/qrcode.min.js"></script>
<script>
function togglePass(idText, idMask) {
    const elText = document.getElementById(idText);
    const elMask = document.getElementById(idMask);
    if (elText && elMask) {
        if (elText.classList.contains('hidden')) {
            elText.classList.remove('hidden');
            elMask.classList.add('hidden');
        } else {
            elText.classList.add('hidden');
            elMask.classList.remove('hidden');
        }
    }
}

let paginadorInfra = null;

function filtrarInfra() {
    const input = document.getElementById('busquedaInfra');
    if (input) toggleClearBtn('busquedaInfra', 'btn_clear_infra');
    const q = input ? input.value.toLowerCase().trim() : '';
    const tipo = document.getElementById('filtroTipoInfra').value;
    const sucursal = document.getElementById('filtroSucursalInfra').value;

    if (paginadorInfra) {
        paginadorInfra.setFilter(f => {
            const text = f.innerText.toLowerCase();
            const fTipo = f.getAttribute('data-tipo');
            const fSucId = f.getAttribute('data-sucursal-id');

            const matchQ = !q || text.includes(q);
            const matchTipo = !tipo || fTipo === tipo;
            const matchSuc = !sucursal || fSucId === sucursal;

            return matchQ && matchTipo && matchSuc;
        });
    }
}

// Función moderna de copiado con tooltip y retroalimentación visual inmediata
function copiarAlPortapapeles(texto, btnElement) {
    if (!texto) return;
    navigator.clipboard.writeText(texto).then(() => {
        if (typeof showToast === 'function') {
            showToast('¡Copiado al portapapeles!', 'success');
        }
        if (btnElement) {
            const originalHtml = btnElement.innerHTML;
            btnElement.innerHTML = '<i class="fa-solid fa-check text-emerald-500"></i>';
            setTimeout(() => {
                btnElement.innerHTML = originalHtml;
            }, 1500);
        }
    }).catch(() => {
        if (typeof showToast === 'function') {
            showToast('No se pudo copiar', 'error');
        }
    });
}

function mostrarToast(mensaje, tipo = 'success') {
    if (typeof showToast === 'function') {
        showToast(mensaje, tipo);
    }
}

function initPaginacionInfra() {
    if (typeof TablePaginator !== 'undefined') {
        if (document.getElementById('tablaInfra') && document.getElementById('paginacionInfra')) {
            paginadorInfra = new TablePaginator({
                table: '#tablaInfra',
                container: '#paginacionInfra',
                itemLabel: 'dispositivos',
                pageSize: 15
            });
            window.paginadorInfra = paginadorInfra;
        }
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initPaginacionInfra);
} else {
    initPaginacionInfra();
}

function abrirModalDispositivo() {
    document.getElementById('modalDispositivoTitulo').innerText = 'Registrar Equipo de Red / IP';
    document.getElementById('dev_id').value = '';
    document.getElementById('dev_nombre').value = '';
    document.getElementById('dev_ip').value = '';
    document.getElementById('dev_marca').value = '';
    document.getElementById('dev_modelo').value = '';
    document.getElementById('dev_mac').value = '';
    document.getElementById('dev_vlan').value = '';
    document.getElementById('dev_user').value = '';
    document.getElementById('dev_pass').value = '';
    document.getElementById('dev_url').value = '';
    document.getElementById('dev_rack').value = '';
    document.getElementById('dev_notas').value = '';
    document.getElementById('modalDispositivo').classList.remove('hidden');
}

function cerrarModalDispositivo() {
    document.getElementById('modalDispositivo').classList.add('hidden');
}

function editarDispositivo(d) {
    document.getElementById('modalDispositivoTitulo').innerText = 'Editar Dispositivo de Red';
    document.getElementById('dev_id').value = d.id;
    document.getElementById('dev_nombre').value = d.nombre_dispositivo || '';
    document.getElementById('dev_tipo').value = d.tipo || 'Switch Managed';
    document.getElementById('dev_sucursal').value = d.sucursal_id || '';
    document.getElementById('dev_ip').value = d.ip_direccion || '';
    document.getElementById('dev_marca').value = d.marca || '';
    document.getElementById('dev_modelo').value = d.modelo || '';
    document.getElementById('dev_mac').value = d.serie_mac || '';
    document.getElementById('dev_vlan').value = d.mascara_vlan || '';
    document.getElementById('dev_user').value = d.usuario_admin || '';
    document.getElementById('dev_pass').value = '';
    document.getElementById('dev_url').value = d.url_gestion || '';
    document.getElementById('dev_rack').value = d.ubicacion_rack || '';
    document.getElementById('dev_notas').value = d.notas || '';
    document.getElementById('modalDispositivo').classList.remove('hidden');
}

// ==========================================
// FUNCIONES DE GESTIÓN DE SUBREDES & IPS (IPAM)
// ==========================================
let subredSeleccionadaActual = null;

function abrirModalSubred() {
    document.getElementById('modalSubredTitulo').innerHTML = '<i class="fa-solid fa-sitemap text-emerald-600"></i> Registrar Subred IP / Rango';
    document.getElementById('subred_id').value = '';
    document.getElementById('subred_nombre').value = '';
    document.getElementById('subred_cidr').value = '';
    document.getElementById('subred_gateway').value = '';
    document.getElementById('subred_tipo').value = 'Datos / LAN';
    document.getElementById('subred_vlan').value = '';
    document.getElementById('subred_dhcp').value = '';
    document.getElementById('subred_dns').value = '1.1.1.1, 8.8.8.8';
    document.getElementById('subred_estado').value = 'Activa';
    document.getElementById('subred_notas').value = '';
    document.getElementById('modalSubred').classList.remove('hidden');
}

function cerrarModalSubred() {
    document.getElementById('modalSubred').classList.add('hidden');
}

function editarSubred(sub) {
    document.getElementById('modalSubredTitulo').innerHTML = '<i class="fa-solid fa-pen-to-square text-emerald-600"></i> Editar Subred & Direccionamiento IP';
    document.getElementById('subred_id').value = sub.id;
    document.getElementById('subred_sucursal').value = sub.sucursal_id || '';
    document.getElementById('subred_nombre').value = sub.nombre_red || '';
    document.getElementById('subred_cidr').value = sub.segmento_cidr || '';
    document.getElementById('subred_gateway').value = sub.gateway || '';
    document.getElementById('subred_tipo').value = sub.tipo_red || 'Datos / LAN';
    document.getElementById('subred_vlan').value = sub.vlan || '';
    document.getElementById('subred_dhcp').value = sub.rango_dhcp || '';
    document.getElementById('subred_dns').value = sub.dns_servers || '1.1.1.1, 8.8.8.8';
    document.getElementById('subred_estado').value = sub.estado || 'Activa';
    document.getElementById('subred_notas').value = sub.notas || '';
    document.getElementById('modalSubred').classList.remove('hidden');
}

function verDetalleSubred(sub) {
    subredSeleccionadaActual = sub;
    
    document.getElementById('detalleSubredEmpresa').innerText = sub.empresa_nombre || 'MASTERTEC';
    document.getElementById('detalleSubredCidr').innerText = sub.segmento_cidr || '';
    document.getElementById('detalleSubredEstado').innerText = sub.estado || 'Activa';
    document.getElementById('detalleSubredTitulo').innerText = sub.sucursal_nombre || '';
    document.getElementById('detalleSubredNombre').innerText = sub.nombre_red || '';
    
    const c = sub.cidr_info || {};
    document.getElementById('detalleKpiGateway').innerText = sub.gateway || '';
    document.getElementById('detalleKpiMascara').innerText = c.netmask || '255.255.255.0';
    document.getElementById('detalleKpiBroadcast').innerText = c.broadcast || '';
    document.getElementById('detalleKpiRango').innerText = `${c.first_ip || ''} - ${c.last_ip || ''}`;
    
    document.getElementById('detalleResumenOcupacion').innerText = `${sub.usadas} de ${sub.total_usables} IPs (${sub.libres} libres)`;
    const barra = document.getElementById('detalleBarraOcupacion');
    if (barra) {
        barra.style.width = `${Math.max(4, sub.pct_ocupacion)}%`;
        barra.className = 'h-full rounded-full transition-all duration-300 ' + 
            (sub.pct_ocupacion >= 90 ? 'bg-rose-500' : (sub.pct_ocupacion >= 70 ? 'bg-amber-500' : 'bg-emerald-500'));
    }
    
    const devices = sub.matched_devices || [];
    document.getElementById('detalleConteoDispositivos').innerText = `${devices.length} equipo(s) mapeado(s)`;
    
    const tbody = document.getElementById('detalleTablaDispositivos');
    if (tbody) {
        if (devices.length === 0) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="6" class="p-8 text-center text-slate-400">
                        <i class="fa-solid fa-network-wired text-2xl text-slate-300 mb-2 block"></i>
                        No hay dispositivos con IP registrada en este segmento actualmente.
                        <p class="text-[11px] text-slate-400 mt-1">Registra switches, APs o servidores en esta sucursal para verlos mapeados aquí.</p>
                    </td>
                </tr>
            `;
        } else {
            const esc = (v) => (typeof window.escapeHtml === 'function') ? window.escapeHtml(v) : String(v ?? '');
            tbody.innerHTML = devices.map(d => `
                <tr class="hover:bg-slate-50 transition">
                    <td class="p-3 font-mono font-bold text-slate-800">
                        <span class="inline-flex items-center gap-1.5 bg-slate-100 px-2 py-0.5 rounded-lg border border-slate-200">
                            ${esc(d.ip)}
                            <button type="button" data-action="copy-text" data-text="${esc(d.ip)}" class="text-slate-400 hover:text-blue-600 transition" title="Copiar IP">
                                <i class="fa-regular fa-copy text-[10px]"></i>
                            </button>
                        </span>
                    </td>
                    <td class="p-3 font-bold text-slate-700">${esc(d.nombre)}</td>
                    <td class="p-3 text-slate-600">
                        <span class="px-2 py-0.5 rounded text-[10px] font-semibold ${d.fuente === 'infra' ? 'bg-blue-50 text-blue-700 border border-blue-200' : 'bg-indigo-50 text-indigo-700 border border-indigo-200'}">
                            ${esc(d.tipo)}
                        </span>
                    </td>
                    <td class="p-3 text-slate-600">${esc(d.marca || '')} ${esc(d.modelo || '')}</td>
                    <td class="p-3 font-mono text-[11px] text-slate-500">${esc(d.serie_mac || 'N/A')}</td>
                    <td class="p-3">
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold ${d.estado === 'Operativo' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-slate-100 text-slate-600'}">
                            ${esc(d.estado || 'Activo')}
                        </span>
                    </td>
                </tr>
            `).join('');
        }
    }
    
    document.getElementById('modalDetalleSubred').classList.remove('hidden');
}

function cerrarModalDetalleSubred() {
    document.getElementById('modalDetalleSubred').classList.add('hidden');
}

function registrarDispositivoEnSubredActual() {
    if (!subredSeleccionadaActual) return;
    const sucursalId = subredSeleccionadaActual.sucursal_id;
    cerrarModalDetalleSubred();
    abrirModalDispositivo();
    const selSuc = document.getElementById('dev_sucursal');
    if (selSuc && sucursalId) {
        selSuc.value = sucursalId;
    }
}

let filtroEmpresaSubredActivo = 'all';

function filtrarEmpresaSubred(empresa, btn) {
    filtroEmpresaSubredActivo = empresa;
    
    document.querySelectorAll('#filtrosEmpresaSubred .filtro-empresa-btn').forEach(b => {
        b.className = 'filtro-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-100 hover:bg-slate-200 text-slate-700';
    });
    if (btn) {
        btn.className = 'filtro-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-900 text-white shadow-sm';
    }
    
    filtrarSubredes();
}

function filtrarSubredes() {
    const q = (document.getElementById('busquedaSubredes') ? document.getElementById('busquedaSubredes').value.toLowerCase().trim() : '');
    const cards = document.querySelectorAll('.card-subred');
    
    cards.forEach(card => {
        const text = card.getAttribute('data-search') || '';
        const empresa = card.getAttribute('data-empresa') || '';
        
        const matchQ = !q || text.includes(q);
        let matchEmpresa = true;
        if (filtroEmpresaSubredActivo !== 'all') {
            matchEmpresa = empresa.toUpperCase().includes(filtroEmpresaSubredActivo.toUpperCase());
        }
        
        if (matchQ && matchEmpresa) {
            card.style.display = 'flex';
        } else {
            card.style.display = 'none';
        }
    });
}

// ==========================================
// GESTIÓN DE REDES WI-FI
// ==========================================
function abrirModalWifi(data = null) {
    const modal = document.getElementById('modalWifi');
    const form = modal.querySelector('form');
    const titulo = document.getElementById('modalWifiTitulo');
    const passHint = document.getElementById('wifi_pass_hint');
    const passInput = document.getElementById('wifi_pass');

    if (data) {
        titulo.innerHTML = '<i class="fa-solid fa-pen-to-square text-indigo-600"></i> Editar Red Wi-Fi';
        document.getElementById('wifi_id').value = data.id || '';
        document.getElementById('wifi_sucursal').value = data.sucursal_id || '';
        document.getElementById('wifi_ssid').value = data.ssid || '';
        document.getElementById('wifi_pass').value = '';
        passInput.removeAttribute('required');
        passHint.classList.remove('hidden');
        document.getElementById('wifi_tipo').value = data.tipo_red || 'Corporativa / Empleados';
        document.getElementById('wifi_frecuencia').value = data.frecuencia || 'Dual Band (2.4 / 5 GHz)';
        document.getElementById('wifi_seguridad').value = data.seguridad || 'WPA2-PSK';
        document.getElementById('wifi_vlan').value = data.vlan_id || '';
        document.getElementById('wifi_ap').value = data.ap_asociado || '';
        document.getElementById('wifi_estado').value = data.estado || 'Activa';
        document.getElementById('wifi_notas').value = data.notas || '';
    } else {
        titulo.innerHTML = '<i class="fa-solid fa-wifi text-indigo-600"></i> Registrar Red Wi-Fi';
        form.reset();
        document.getElementById('wifi_id').value = '';
        passInput.setAttribute('required', 'required');
        passHint.classList.add('hidden');
        document.getElementById('wifi_seguridad').value = 'WPA2-PSK';
        document.getElementById('wifi_frecuencia').value = 'Dual Band (2.4 / 5 GHz)';
        document.getElementById('wifi_tipo').value = 'Corporativa / Empleados';
        document.getElementById('wifi_estado').value = 'Activa';
    }
    modal.classList.remove('hidden');
}

function cerrarModalWifi() {
    document.getElementById('modalWifi').classList.add('hidden');
}

async function revealPasswordInfra(tipo, id) {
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

async function togglePassInfra(plainId, maskId, tipo, id, btn) {
    const plain = document.getElementById(plainId);
    const mask = document.getElementById(maskId);
    if (!plain || !mask) return;

    if (plain.classList.contains('hidden')) {
        let textVal = plain.dataset.loadedPass;
        if (!textVal) {
            const icon = btn.querySelector('i');
            const prevClass = icon ? icon.className : '';
            if (icon) icon.className = 'fa-solid fa-spinner fa-spin text-cyan-600';
            textVal = await revealPasswordInfra(tipo, id);
            if (icon) icon.className = prevClass;
            if (textVal === null) {
                showToast('No se pudo descifrar o no está autorizado.', 'error');
                return;
            }
            plain.dataset.loadedPass = textVal;
        }
        plain.innerText = textVal;
        plain.classList.remove('hidden');
        mask.classList.add('hidden');
        if (btn.querySelector('i')) btn.querySelector('i').className = 'fa-solid fa-eye-slash text-cyan-600';
    } else {
        plain.classList.add('hidden');
        mask.classList.remove('hidden');
        if (btn.querySelector('i')) btn.querySelector('i').className = 'fa-solid fa-eye';
    }
}

async function copiarPassInfra(tipo, id, btn) {
    const icon = btn.querySelector('i');
    const originalClass = icon ? icon.className : '';
    if (icon) icon.className = 'fa-solid fa-spinner fa-spin text-slate-400';
    const plain = await revealPasswordInfra(tipo, id);
    if (icon) icon.className = originalClass;
    if (plain === null) {
        showToast('No se pudo descifrar o no está autorizado.', 'error');
        return;
    }
    navigator.clipboard.writeText(plain).then(() => {
        if (icon) {
            icon.className = 'fa-solid fa-check text-emerald-600';
            setTimeout(() => { icon.className = originalClass; }, 1500);
        }
    });
}

async function toggleWifiPassSafe(id, btn) {
    const masked = document.getElementById('pass_masked_' + id);
    const plain = document.getElementById('pass_plain_' + id);
    if (!masked || !plain || !btn) return;

    if (plain.classList.contains('hidden')) {
        let textVal = plain.dataset.loadedPass;
        if (!textVal) {
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-xs text-indigo-600"></i>';
            textVal = await revealPasswordInfra('wifi', id);
            if (textVal === null) {
                btn.innerHTML = '<i class="fa-regular fa-eye text-xs"></i>';
                showToast('No se pudo descifrar o no está autorizado.', 'error');
                return;
            }
            plain.dataset.loadedPass = textVal;
        }
        plain.innerText = textVal;
        plain.classList.remove('hidden');
        masked.classList.add('hidden');
        btn.innerHTML = '<i class="fa-regular fa-eye-slash text-xs text-indigo-600"></i>';
    } else {
        plain.classList.add('hidden');
        masked.classList.remove('hidden');
        btn.innerHTML = '<i class="fa-regular fa-eye text-xs"></i>';
    }
}

async function copiarWifiPassSafe(id, btn) {
    const originalHtml = btn.innerHTML;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-xs text-slate-400"></i>';
    const plain = await revealPasswordInfra('wifi', id);
    btn.innerHTML = originalHtml;
    if (plain === null) {
        showToast('No se pudo descifrar o no está autorizado.', 'error');
        return;
    }
    navigator.clipboard.writeText(plain).then(() => {
        btn.innerHTML = '<i class="fa-solid fa-check text-xs text-emerald-600"></i>';
        setTimeout(() => { btn.innerHTML = originalHtml; }, 1500);
    });
}

function generarPasswordWifi() {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$%&*';
    let res = '';
    for (let i = 0; i < 12; i++) {
        res += chars.charAt(Math.floor(Math.random() * chars.length));
    }
    document.getElementById('wifi_pass').value = res;
}

async function mostrarQrWifiSafe(id, ssid, tipo, seguridad, sede) {
    let pass = '';
    const plainEl = document.getElementById('pass_plain_' + id);
    if (plainEl && plainEl.dataset.loaded === 'true') {
        pass = plainEl.innerText;
    } else if (id) {
        const revealed = await revealPasswordInfra('wifi', id);
        if (revealed !== null) {
            pass = revealed;
            if (plainEl) {
                plainEl.innerText = revealed;
                plainEl.dataset.loaded = 'true';
            }
        } else {
            mostrarToast('No se pudo obtener la contraseña de esta red Wi-Fi.', 'error');
            return;
        }
    }
    mostrarQrWifi(ssid, pass, tipo, seguridad, sede);
}

function escapeWifiQrField(str) {
    return String(str || '').replace(/([\\;,:"])/g, '\\$1');
}

function mostrarQrWifi(ssid, pass, tipo, seguridad, sede) {
    document.getElementById('qrSsid').innerText = ssid;
    document.getElementById('qrTipo').innerText = tipo;
    document.getElementById('qrSede').innerText = sede;
    document.getElementById('qrPassTexto').innerText = pass;

    // Determinar tipo de cifrado estándar Wi-Fi QR (WPA | WEP | nopass)
    const segUpper = String(seguridad || 'WPA').toUpperCase();
    let qrAuth = 'WPA';
    if (segUpper.includes('ABIERTA') || segUpper.includes('OPEN') || segUpper.includes('SIN')) {
        qrAuth = 'nopass';
    } else if (segUpper.includes('WEP')) {
        qrAuth = 'WEP';
    }

    // Formato estándar WIFI:T:WPA;S:<ssid>;P:<pass>;; generado 100% localmente en el navegador
    const qrData = qrAuth === 'nopass'
        ? `WIFI:T:nopass;S:${escapeWifiQrField(ssid)};;`
        : `WIFI:T:${qrAuth};S:${escapeWifiQrField(ssid)};P:${escapeWifiQrField(pass)};;`;

    const qrContainer = document.getElementById('qrCanvasWifi');
    if (qrContainer) {
        qrContainer.innerHTML = '';
        if (typeof QRCode !== 'undefined') {
            new QRCode(qrContainer, {
                text: qrData,
                width: 192,
                height: 192,
                colorDark: '#0f172a',
                colorLight: '#ffffff',
                correctLevel: QRCode.CorrectLevel.M
            });
        }
    }

    const btnCopiar = document.getElementById('btnCopiarQrPass');
    if (btnCopiar) {
        btnCopiar.onclick = function() {
            copiarAlPortapapeles(pass, this);
        };
    }

    document.getElementById('modalQrWifi').classList.remove('hidden');
}

function cerrarModalQrWifi() {
    document.getElementById('modalQrWifi').classList.add('hidden');
    const qrContainer = document.getElementById('qrCanvasWifi');
    if (qrContainer) qrContainer.innerHTML = '';
    const passEl = document.getElementById('qrPassTexto');
    if (passEl) passEl.innerText = '••••••••';
}

let filtroWifiEmpresaActivo = 'all';

function filtrarEmpresaWifi(empresa, btn) {
    filtroWifiEmpresaActivo = empresa;
    document.querySelectorAll('#filtrosEmpresaWifi .filtro-wifi-empresa-btn').forEach(b => {
        b.className = 'filtro-wifi-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-100 hover:bg-slate-200 text-slate-700';
    });
    if (btn) {
        btn.className = 'filtro-wifi-empresa-btn px-3 py-1.5 rounded-xl text-xs font-bold transition bg-slate-900 text-white shadow-sm';
    }
    filtrarWifi();
}

function filtrarWifi() {
    const q = (document.getElementById('busquedaWifi') ? document.getElementById('busquedaWifi').value.toLowerCase().trim() : '');
    const sede = (document.getElementById('filtroSedeWifi') ? document.getElementById('filtroSedeWifi').value.toLowerCase().trim() : '');
    const tipo = (document.getElementById('filtroTipoWifi') ? document.getElementById('filtroTipoWifi').value.toLowerCase().trim() : '');

    const filas = document.querySelectorAll('.fila-wifi');
    filas.forEach(fila => {
        const search = fila.getAttribute('data-search') || '';
        const fEmpresa = (fila.getAttribute('data-empresa') || '').toUpperCase();
        const fSucId = fila.getAttribute('data-sucursal-id') || '';
        const fTipo = (fila.getAttribute('data-tipo') || '').toLowerCase();

        const matchQ = !q || search.includes(q);
        const matchSede = !sede || fSucId === sede;
        const matchTipo = !tipo || fTipo === tipo;
        let matchEmpresa = true;
        if (filtroWifiEmpresaActivo !== 'all') {
            matchEmpresa = fEmpresa.includes(filtroWifiEmpresaActivo.toUpperCase());
        }

        if (matchQ && matchSede && matchTipo && matchEmpresa) {
            fila.style.display = '';
        } else {
            fila.style.display = 'none';
        }
    });
}

</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
