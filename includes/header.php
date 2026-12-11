<?php
/**
 * Cabecera y Barra de Navegación Lateral Rediseñada
 * Carga Tailwind CSS, FontAwesome, Outfit Font y Estilos Personalizados
 */

// Cargar módulo de seguridad y autenticación (sesiones seguras y CSRF)
require_once __DIR__ . '/../config/auth.php';

// Cargar la configuración de conexión y constantes
require_once __DIR__ . '/../config/conexion.php';

$sys_config_file = __DIR__ . '/../config/system_config.php';
$system_name = 'CuentasIT';
if (file_exists($sys_config_file)) {
    $sys_cfg = include $sys_config_file;
    $system_name = $sys_cfg['system_name'] ?? 'CuentasIT';
}

$uri = $_SERVER['PHP_SELF'];
$current_page = basename($uri);
$current_tab = $_GET['tab'] ?? '';

// Definición estructurada del menú organizada por secciones temáticas coherentes
$menu_sections = [
    [
        'header' => 'Principal',
        'items'  => [
            'dashboard' => [
                'titulo' => 'Dashboard General',
                'label'  => 'Dashboard',
                'url'    => BASE_URL . 'index.php',
                'icono'  => 'fa-solid fa-chart-pie',
                'active' => ($current_page === 'index.php' && strpos($uri, '/modules/') === false)
            ],
        ]
    ],
    [
        'header' => 'Equipos & Activos',
        'items'  => [
            'equipos' => [
                'titulo' => 'Inventario de Equipos',
                'label'  => 'Inventario de Equipos',
                'url'    => BASE_URL . 'modules/equipos/index.php',
                'icono'  => 'fa-solid fa-laptop',
                'active' => (strpos($uri, '/equipos/') !== false)
            ],
            'entregas' => [
                'titulo' => 'Recepción y Entregas de Equipos',
                'label'  => 'Recepción y Entregas',
                'url'    => BASE_URL . 'modules/entregas/index.php',
                'icono'  => 'fa-solid fa-file-signature',
                'active' => (strpos($uri, '/entregas/') !== false)
            ],
            'impresoras' => [
                'titulo' => 'Impresoras por Sucursal',
                'label'  => 'Impresoras',
                'url'    => BASE_URL . 'modules/impresoras/index.php',
                'icono'  => 'fa-solid fa-print',
                'active' => (strpos($uri, '/impresoras/') !== false)
            ],
        ]
    ],
    [
        'header' => 'Redes & Conectividad',
        'items'  => [
            'internet' => [
                'titulo' => 'Proveedores de Internet & Enlaces WAN',
                'label'  => 'Proveedores de Internet',
                'url'    => BASE_URL . 'modules/internet/index.php',
                'icono'  => 'fa-solid fa-globe',
                'active' => (strpos($uri, '/internet/') !== false)
            ],
            'infraestructura' => [
                'titulo'   => 'Infraestructura & Redes IP',
                'label'    => 'Infraestructura & Redes',
                'url'      => BASE_URL . 'modules/infraestructura/index.php?tab=equipos_red',
                'icono'    => 'fa-solid fa-network-wired',
                'active'   => (strpos($uri, '/infraestructura/') !== false && in_array($current_tab, ['equipos_red', 'matriz_ip', 'wifi', ''])),
                'subitems' => [
                    'equipos_red' => [
                        'titulo' => 'Dispositivos IP y Servidores',
                        'label'  => 'Switches, APs y Servers',
                        'url'    => BASE_URL . 'modules/infraestructura/index.php?tab=equipos_red',
                        'icono'  => 'fa-solid fa-server',
                        'active' => (strpos($uri, '/infraestructura/') !== false && ($current_tab === 'equipos_red' || empty($current_tab)))
                    ],
                    'matriz_ip' => [
                        'titulo' => 'Matriz de Subredes & IPs',
                        'label'  => 'Subredes & Direcciones IP',
                        'url'    => BASE_URL . 'modules/infraestructura/index.php?tab=matriz_ip',
                        'icono'  => 'fa-solid fa-sitemap',
                        'active' => (strpos($uri, '/infraestructura/') !== false && $current_tab === 'matriz_ip')
                    ],
                    'wifi' => [
                        'titulo' => 'Redes Wi-Fi por Sede',
                        'label'  => 'Redes Wi-Fi Sedes',
                        'url'    => BASE_URL . 'modules/infraestructura/index.php?tab=wifi',
                        'icono'  => 'fa-solid fa-wifi',
                        'active' => (strpos($uri, '/infraestructura/') !== false && $current_tab === 'wifi')
                    ],
                ]
            ],
        ]
    ],
    [
        'header' => 'Personal & Cuentas',
        'items'  => [
            'empleados' => [
                'titulo' => 'Directorio de Colaboradores',
                'label'  => 'Colaboradores',
                'url'    => BASE_URL . 'modules/empleados/index.php',
                'icono'  => 'fa-solid fa-users',
                'active' => (strpos($uri, '/empleados/') !== false)
            ],
            'credenciales' => [
                'titulo' => 'Microsoft 365 & Licencias',
                'label'  => 'Microsoft 365 & Licencias',
                'url'    => BASE_URL . 'modules/credenciales/index.php?tab=m365',
                'icono'  => 'fa-solid fa-cloud',
                'active' => (strpos($uri, '/credenciales/') !== false && $current_tab !== 'tenants')
            ],
            'tenants' => [
                'titulo' => 'Tenants Cloud',
                'label'  => 'Tenants Cloud',
                'url'    => BASE_URL . 'modules/credenciales/index.php?tab=tenants',
                'icono'  => 'fa-solid fa-building-columns',
                'active' => (strpos($uri, '/credenciales/') !== false && $current_tab === 'tenants')
            ],
        ]
    ],
    [
        'header' => 'Departamento de IT',
        'items'  => [
            'boveda' => [
                'titulo' => 'Bóveda Cifrada de Accesos IT',
                'label'  => 'Bóveda de Accesos IT',
                'url'    => BASE_URL . 'modules/infraestructura/index.php?tab=boveda',
                'icono'  => 'fa-solid fa-vault',
                'active' => (strpos($uri, '/infraestructura/') !== false && $current_tab === 'boveda')
            ],
            'equipo_it' => [
                'titulo' => 'Integrantes del Equipo de IT',
                'label'  => 'Equipo de IT',
                'url'    => BASE_URL . 'modules/infraestructura/index.php?tab=equipo_it',
                'icono'  => 'fa-solid fa-user-shield',
                'active' => ((strpos($uri, '/infraestructura/') !== false && $current_tab === 'equipo_it') || strpos($uri, '/usuarios/') !== false)
            ],
            'tareas' => [
                'titulo' => 'Gestión de Tareas IT',
                'label'  => 'Tareas IT',
                'url'    => BASE_URL . 'modules/tareas/index.php',
                'icono'  => 'fa-solid fa-list-check',
                'active' => (strpos($uri, '/tareas/') !== false)
            ],
        ]
    ],
    [
        'header' => 'Organización & Sistema',
        'items'  => [
            'sucursales' => [
                'titulo' => 'Sedes & Sucursales',
                'label'  => 'Sedes & Sucursales',
                'url'    => BASE_URL . 'modules/configuracion/sucursales.php',
                'icono'  => 'fa-solid fa-building',
                'active' => (strpos($uri, '/configuracion/sucursales.php') !== false)
            ],
            'configuracion' => [
                'titulo' => 'Configuración del Sistema',
                'label'  => 'Configuración',
                'url'    => BASE_URL . 'modules/configuracion/index.php',
                'icono'  => 'fa-solid fa-sliders',
                'active' => (strpos($uri, '/configuracion/') !== false && strpos($uri, '/configuracion/sucursales.php') === false)
            ],
        ]
    ],
];

// Determinar título de la página actual desde el ítem o sub-ítem activo
$topbar_title = 'Dashboard';
foreach ($menu_sections as $sec) {
    foreach ($sec['items'] as $item) {
        if (!empty($item['subitems'])) {
            foreach ($item['subitems'] as $subitem) {
                if ($subitem['active']) {
                    $topbar_title = $subitem['titulo'];
                    break 3;
                }
            }
        }
        if ($item['active']) {
            $topbar_title = $item['titulo'];
            break 2;
        }
    }
}

// Proteger la ruta si no hay sesión iniciada (exceptuando login.php y setup_db.php)
if (!isset($_SESSION['user_id']) && $current_page !== 'login.php' && $current_page !== 'setup_db.php') {
    header('Location: ' . BASE_URL . 'login.php');
    exit;
}

$iniciales = 'IT';
if (isset($_SESSION['user_nombre'])) {
    $palabras = explode(' ', trim($_SESSION['user_nombre']));
    $iniciales = '';
    $iniciales .= isset($palabras[0]) ? strtoupper(substr($palabras[0], 0, 1)) : '';
    $iniciales .= isset($palabras[1]) ? strtoupper(substr($palabras[1], 0, 1)) : '';
    if (empty($iniciales)) $iniciales = 'IT';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= csrf_token() ?>">
    <title><?= htmlspecialchars($topbar_title) ?> - <?= htmlspecialchars($system_name) ?></title>
    
    <!-- Favicon de Alta Gama -->
    <link rel="icon" type="image/svg+xml" href="<?= BASE_URL ?>assets/images/favicon.svg">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= BASE_URL ?>assets/images/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="<?= BASE_URL ?>assets/images/favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= BASE_URL ?>assets/images/apple-touch-icon.png">
    <link rel="shortcut icon" href="<?= BASE_URL ?>favicon.ico">
    <link rel="manifest" href="<?= BASE_URL ?>assets/images/site.webmanifest">
    <meta name="theme-color" content="#0f172a">
    
    <!-- Tailwind CSS CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        darkBase: '#f8fafc',
                        darkCard: '#ffffff',
                        darkNav: '#0f172a',
                        brand: {
                            50: '#eff6ff',
                            100: '#dbeafe',
                            500: '#3b82f6',
                            600: '#2563eb',
                            700: '#1d4ed8',
                        }
                    }
                }
            }
        }
    </script>
    
    <!-- FontAwesome para Iconos -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- Estilos Personalizados -->
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/styles.css?v=<?= @filemtime(__DIR__ . '/../assets/css/styles.css') ?: '2' ?>">

    <!-- Aplicar estado guardado del sidebar antes del primer pintado (Mini-Rail de iconos en escritorio) -->
    <style>
        #main-sidebar {
            transition: width 260ms cubic-bezier(0.4, 0, 0.2, 1), transform 300ms cubic-bezier(0.4, 0, 0.2, 1);
            will-change: width, transform;
        }
        #main-content-wrapper {
            transition: padding-left 260ms cubic-bezier(0.4, 0, 0.2, 1);
        }
        @media (min-width: 768px) {
            html.sidebar-collapsed #main-sidebar {
                width: 4.5rem !important;
                transform: translateX(0) !important;
            }
            html.sidebar-collapsed #main-content-wrapper {
                padding-left: 4.5rem !important;
            }
            html.sidebar-collapsed #main-sidebar .sidebar-brand-header {
                padding-left: 0 !important;
                padding-right: 0 !important;
                justify-content: center !important;
            }
            html.sidebar-collapsed #main-sidebar .sidebar-label,
            html.sidebar-collapsed #main-sidebar .sidebar-chevron,
            html.sidebar-collapsed #main-sidebar .sidebar-collapse-btn {
                display: none !important;
            }
            html.sidebar-collapsed #main-sidebar .sidebar-section-header {
                font-size: 0 !important;
                line-height: 0 !important;
                padding: 0 !important;
                margin: 0.45rem 0.5rem !important;
                border-top: 1px solid rgba(51, 65, 85, 0.7) !important;
            }
            html.sidebar-collapsed #main-sidebar .sidebar-section:first-child .sidebar-section-header {
                display: none !important;
            }
            html.sidebar-collapsed #main-sidebar .sidebar-item,
            html.sidebar-collapsed #main-sidebar .sidebar-subitem {
                justify-content: center !important;
                padding-left: 0 !important;
                padding-right: 0 !important;
                gap: 0 !important;
            }
            html.sidebar-collapsed #main-sidebar .sidebar-item-inner {
                justify-content: center !important;
                gap: 0 !important;
            }
            html.sidebar-collapsed #main-sidebar .sidebar-submenu {
                padding-left: 0 !important;
                padding-right: 0 !important;
            }
            html.sidebar-collapsed #main-sidebar .sidebar-subitem {
                border-left-width: 0 !important;
            }
        }
    </style>
    <script>
        (function () {
            try {
                if (window.innerWidth >= 768 && localStorage.getItem('it_sidebar_collapsed') === '1') {
                    document.documentElement.classList.add('sidebar-collapsed');
                }
            } catch (e) {}

            var STORAGE_KEY = 'it_sidebar_collapsed';
            var DESKTOP_BP = 768;
            var RAIL_WIDTH = '4.5rem';
            var FULL_WIDTH = '16rem';
            var lastDesktopMode = window.innerWidth >= DESKTOP_BP;

            function isDesktop() {
                return window.innerWidth >= DESKTOP_BP;
            }

            function getEls() {
                return {
                    sidebar: document.getElementById('main-sidebar'),
                    wrapper: document.getElementById('main-content-wrapper'),
                    overlay: document.getElementById('sidebar-overlay'),
                    toggleBtn: document.getElementById('toggleMenuBtn')
                };
            }

            function updateA11y(isExpanded) {
                var btn = document.getElementById('toggleMenuBtn');
                if (!btn) return;
                btn.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
                btn.setAttribute('title', isExpanded ? 'Contraer menú a iconos' : 'Expandir menú lateral');
            }

            function applyDesktopState(collapsed) {
                var els = getEls();
                if (!els.sidebar) return;

                document.documentElement.classList.toggle('sidebar-collapsed', collapsed);
                if (els.overlay) els.overlay.classList.add('hidden');

                els.sidebar.style.transform = 'translateX(0)';
                els.sidebar.classList.remove('-translate-x-full');
                els.sidebar.classList.add('md:translate-x-0', 'translate-x-0');

                if (collapsed) {
                    els.sidebar.style.width = RAIL_WIDTH;
                    if (els.wrapper) {
                        els.wrapper.style.paddingLeft = RAIL_WIDTH;
                    }
                } else {
                    els.sidebar.style.width = FULL_WIDTH;
                    if (els.wrapper) {
                        els.wrapper.style.paddingLeft = FULL_WIDTH;
                    }
                }
                updateA11y(!collapsed);
            }

            function openMobileSidebar() {
                var els = getEls();
                if (!els.sidebar) return;
                els.sidebar.style.width = FULL_WIDTH;
                els.sidebar.style.transform = 'translateX(0)';
                els.sidebar.classList.remove('-translate-x-full');
                els.sidebar.classList.add('translate-x-0');
                if (els.overlay) els.overlay.classList.remove('hidden');
                updateA11y(true);
            }

            function closeMobileSidebar() {
                var els = getEls();
                if (!els.sidebar) return;
                els.sidebar.style.width = FULL_WIDTH;
                els.sidebar.style.transform = 'translateX(-100%)';
                els.sidebar.classList.add('-translate-x-full');
                els.sidebar.classList.remove('translate-x-0', 'md:translate-x-0');
                if (els.overlay) els.overlay.classList.add('hidden');
                updateA11y(false);
            }

            function toggleSidebar() {
                var els = getEls();
                if (!els.sidebar) return;

                if (isDesktop()) {
                    var collapsed = document.documentElement.classList.contains('sidebar-collapsed');
                    var nextCollapsed = !collapsed;
                    applyDesktopState(nextCollapsed);
                    try { localStorage.setItem(STORAGE_KEY, nextCollapsed ? '1' : '0'); } catch (e) {}
                } else {
                    var isHidden = els.sidebar.classList.contains('-translate-x-full') ||
                                   els.sidebar.style.transform === 'translateX(-100%)';
                    if (isHidden) {
                        openMobileSidebar();
                    } else {
                        closeMobileSidebar();
                    }
                }
            }

            function syncSidebarState(forceMobileReset) {
                var els = getEls();
                if (!els.sidebar) return;

                if (isDesktop()) {
                    var collapsed = false;
                    try { collapsed = localStorage.getItem(STORAGE_KEY) === '1'; } catch (e) {}
                    applyDesktopState(collapsed);
                } else {
                    document.documentElement.classList.remove('sidebar-collapsed');
                    els.sidebar.style.width = FULL_WIDTH;
                    if (els.wrapper) {
                        els.wrapper.style.paddingLeft = '0px';
                    }
                    if (forceMobileReset || lastDesktopMode) {
                        closeMobileSidebar();
                    }
                }
                lastDesktopMode = isDesktop();
            }

            window.toggleSidebar = toggleSidebar;
            window.closeMobileSidebar = closeMobileSidebar;
            window.__itSidebarInit = true;

            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !isDesktop()) {
                    closeMobileSidebar();
                }
            });

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function () { syncSidebarState(true); });
            } else {
                syncSidebarState(true);
            }

            window.addEventListener('resize', function () { syncSidebarState(false); });
        })();
    </script>
    
    <!-- TomSelect para Dropdowns Buscables -->
    <link href="https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/css/tom-select.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/js/tom-select.complete.min.js"></script>
    <style>
        .ts-control { border-radius: 0.75rem !important; padding: 0.65rem 1rem !important; border-color: #e2e8f0 !important; background-color: #ffffff !important; font-size: 0.875rem !important; color: #0f172a !important; box-shadow: 0 1px 2px 0 rgb(0 0 0 / 0.05) !important; }
        .ts-control.focus { border-color: #2563eb !important; ring: 2px !important; ring-color: rgba(37,99,235,0.2) !important; background-color: #fff !important; }
        .ts-dropdown { border-radius: 0.75rem !important; border-color: #e2e8f0 !important; margin-top: 4px; box-shadow: 0 10px 15px -3px rgb(0 0 0 / 0.08); font-size: 0.875rem !important; overflow: hidden; z-index: 10000 !important;}
        .ts-dropdown .option { padding: 0.5rem 1rem !important; }
        .ts-dropdown .option.active { background-color: #eff6ff !important; color: #2563eb !important; }
    </style>
</head>
<body class="bg-[#f8fafc] text-slate-800 h-screen overflow-hidden flex antialiased">

    <div class="h-screen flex w-full relative overflow-hidden">

        <!-- BACKDROP MÓVIL (DRAWER) -->
        <div id="sidebar-overlay" onclick="closeMobileSidebar()" aria-hidden="true"
             class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-30 hidden md:hidden transition-opacity duration-300"></div>

        <!-- BARRA LATERAL COLAPSABLE (SIDEBAR SLATE-900 / MINI ICON RAIL EN ESCRITORIO) -->
        <aside id="main-sidebar"
               class="fixed top-0 bottom-0 left-0 z-40 h-full w-64 bg-[#0f172a] text-slate-300 flex flex-col justify-between overflow-hidden -translate-x-full md:translate-x-0 shadow-xl border-r border-[#1e293b] shrink-0">
            <div class="w-full">
                <!-- LOGO Y TÍTULO DEL SISTEMA -->
                <div class="sidebar-brand-header h-20 px-6 flex items-center justify-between border-b border-[#1e293b]">
                    <a href="<?= BASE_URL ?>index.php" title="<?= htmlspecialchars($system_name) ?>" class="flex items-center gap-3 group min-w-0">
                        <div class="h-10 w-10 rounded-xl bg-blue-600 flex items-center justify-center text-white text-lg shadow-sm shadow-blue-500/30 shrink-0 group-hover:bg-blue-500 transition-colors">
                            <i class="fa-solid fa-server"></i>
                        </div>
                        <div class="sidebar-label overflow-hidden">
                            <h1 class="font-bold text-sm text-white tracking-tight leading-none truncate"><?= htmlspecialchars($system_name) ?></h1>
                            <p class="text-[10px] text-blue-400 font-semibold tracking-wider mt-1 uppercase">Gestión Interna IT</p>
                        </div>
                    </a>
                    <button type="button" onclick="toggleSidebar()" aria-label="Contraer menú a iconos" title="Contraer menú a iconos"
                            class="sidebar-collapse-btn text-slate-400 hover:text-white hover:bg-slate-800 p-1.5 rounded-lg transition focus:outline-none">
                        <i class="fa-solid fa-angles-left text-sm hidden md:inline"></i>
                        <i class="fa-solid fa-xmark text-lg md:hidden"></i>
                    </button>
                </div>

                <!-- MENU LATERAL DE NAVEGACIÓN -->
                <nav class="p-3 space-y-3 overflow-y-auto overflow-x-hidden max-h-[calc(100vh-85px)] custom-scrollbar">
                    <?php foreach ($menu_sections as $sec): ?>
                        <div class="sidebar-section space-y-1">
                            <?php if (!empty($sec['header'])): ?>
                                <p class="sidebar-section-header px-3 pt-3 pb-1 text-[10px] font-bold text-slate-400 uppercase tracking-wider border-t border-slate-800/60 first:border-0 first:pt-0">
                                    <?= htmlspecialchars($sec['header']) ?>
                                </p>
                            <?php endif; ?>
                            
                            <?php foreach ($sec['items'] as $key => $item): 
                                $is_active = $item['active'];
                                $has_subitems = !empty($item['subitems']);
                            ?>
                                <?php if ($has_subitems): ?>
                                    <div class="space-y-1">
                                        <button type="button" onclick="toggleSubmenu('submenu-<?= $key ?>')"
                                                title="<?= htmlspecialchars($item['label']) ?>"
                                                class="sidebar-item w-full flex items-center justify-between px-3.5 py-2.5 rounded-xl font-medium text-xs transition duration-150 <?= $is_active ? 'bg-slate-800/90 text-white font-semibold' : 'text-slate-400 hover:bg-slate-800/50 hover:text-slate-200' ?>">
                                            <div class="sidebar-item-inner flex items-center gap-3 min-w-0">
                                                <i class="<?= $item['icono'] ?> text-sm w-4 text-center shrink-0 <?= $is_active ? 'text-blue-400' : 'text-slate-400' ?>"></i>
                                                <span class="sidebar-label truncate"><?= htmlspecialchars($item['label']) ?></span>
                                            </div>
                                            <i class="sidebar-chevron fa-solid fa-chevron-down text-[10px] text-slate-400 transition-transform duration-200 <?= $is_active ? 'rotate-180 text-blue-400' : '' ?>" id="arrow-submenu-<?= $key ?>"></i>
                                        </button>
                                        <div id="submenu-<?= $key ?>" class="sidebar-submenu pl-4 pr-1 space-y-1 py-1 <?= $is_active ? '' : 'hidden' ?>">
                                            <?php foreach ($item['subitems'] as $sub): 
                                                $sub_active = $sub['active'];
                                            ?>
                                                <a href="<?= $sub['url'] ?>"
                                                   title="<?= htmlspecialchars($sub['label']) ?>"
                                                   class="sidebar-subitem flex items-center gap-2.5 px-3 py-2 rounded-lg text-xs transition duration-150 <?= $sub_active ? 'bg-blue-600/15 text-blue-400 font-semibold border-l-2 border-blue-500' : 'text-slate-400 hover:bg-slate-800/40 hover:text-slate-200' ?>">
                                                    <i class="<?= $sub['icono'] ?> text-xs w-4 text-center shrink-0 <?= $sub_active ? 'text-blue-400' : 'text-slate-500' ?>"></i>
                                                    <span class="sidebar-label truncate"><?= htmlspecialchars($sub['label']) ?></span>
                                                </a>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <a href="<?= $item['url'] ?>"
                                       title="<?= htmlspecialchars($item['label']) ?>"
                                       class="sidebar-item flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-xs transition duration-150 <?= $is_active ? 'bg-blue-600 text-white font-semibold shadow-xs' : 'text-slate-400 hover:bg-slate-800/50 hover:text-slate-200 font-medium' ?>">
                                        <i class="<?= $item['icono'] ?> text-sm w-4 text-center shrink-0 <?= $is_active ? 'text-white' : 'text-slate-400' ?>"></i>
                                        <span class="sidebar-label truncate"><?= htmlspecialchars($item['label']) ?></span>
                                    </a>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </nav>
            </div>
        </aside>

        <!-- CONTENEDOR PRINCIPAL (TOPBAR + CONTENIDO AL 100% DE ANCHO) -->
        <div id="main-content-wrapper" class="w-full flex-1 flex flex-col min-w-0 h-screen md:pl-64 transition-[padding] duration-300 ease-in-out">
            <!-- TOPBAR SUPERIOR (CRISP WHITE) -->
            <header class="h-16 sm:h-20 px-4 sm:px-8 flex items-center justify-between sticky top-0 z-20 bg-white border-b border-slate-200/80 shadow-xs shrink-0">
                <div class="flex items-center gap-3">
                    <!-- Botón Toggle Menú Lateral (Siempre visible: Drawer en móvil / Colapsable en escritorio) -->
                    <button type="button" id="toggleMenuBtn" onclick="toggleSidebar()"
                            class="h-10 w-10 rounded-lg text-slate-600 hover:bg-slate-100 hover:text-slate-900 p-2 inline-flex items-center justify-center transition-colors focus:outline-none focus:ring-2 focus:ring-blue-500/30"
                            title="Ocultar / Mostrar menú" aria-label="Alternar menú lateral" aria-expanded="true">
                        <i id="toggleMenuIcon" class="fa-solid fa-bars text-base"></i>
                    </button>

                    <!-- Título de la Sección Actual -->
                    <div>
                        <h2 class="text-base sm:text-lg font-bold text-slate-900 tracking-tight flex items-center gap-2">
                            <?= htmlspecialchars($topbar_title) ?>
                        </h2>
                    </div>
                </div>

                <!-- Acciones Derecha (Perfil de Usuario y Salir) -->
                <div class="flex items-center gap-3 sm:gap-4">
                    <?php if (isset($_SESSION['user_nombre'])): ?>
                        <div class="flex items-center gap-2.5 bg-slate-50 border border-slate-200/80 py-1.5 px-3 rounded-xl shadow-xs">
                            <div class="h-8 w-8 rounded-lg bg-blue-600 flex items-center justify-center font-bold text-white text-xs shrink-0 shadow-xs">
                                <?= $iniciales ?>
                            </div>
                            <div class="hidden sm:flex flex-col text-left">
                                <span class="text-xs font-semibold text-slate-800 leading-tight"><?= htmlspecialchars($_SESSION['user_nombre']) ?></span>
                                <span class="text-[10px] text-blue-600 font-medium leading-tight"><?= htmlspecialchars($_SESSION['user_rol'] ?? 'Administrador') ?></span>
                            </div>
                        </div>
                    <?php endif; ?>

                    <a href="<?= BASE_URL ?>logout.php" class="h-9 px-3.5 rounded-xl bg-slate-50 hover:bg-rose-50 border border-slate-200/80 hover:border-rose-200 text-slate-600 hover:text-rose-600 flex items-center gap-2 transition duration-150 text-xs font-semibold shadow-xs" title="Cerrar Sesión">
                        <i class="fa-solid fa-arrow-right-from-bracket text-xs"></i>
                        <span class="hidden sm:inline">Salir</span>
                    </a>
                </div>
            </header>

            <!-- ÁREA DE CONTENIDO DE LA PÁGINA -->
            <main class="flex-1 overflow-y-auto p-4 sm:p-6 bg-[#f8fafc]">
                <?php if (!empty($_SESSION['flash_success'])): ?>
                    <div class="mb-5 p-4 rounded-xl bg-emerald-50 border border-emerald-200/80 text-emerald-800 flex items-center justify-between gap-3 text-sm shadow-xs animate-fade-in-up">
                        <div class="flex items-center gap-3">
                            <div class="h-8 w-8 rounded-lg bg-emerald-100 text-emerald-700 flex items-center justify-center shrink-0">
                                <i class="fa-solid fa-circle-check text-sm"></i>
                            </div>
                            <span class="font-medium text-emerald-900"><?= $_SESSION['flash_success'] ?></span>
                        </div>
                        <button onclick="this.parentElement.remove()" class="h-7 w-7 rounded-lg hover:bg-emerald-100 text-emerald-500 hover:text-emerald-800 flex items-center justify-center transition">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                    <?php unset($_SESSION['flash_success']); ?>
                <?php endif; ?>

                <?php if (!empty($_SESSION['flash_error'])): ?>
                    <div class="mb-5 p-4 rounded-xl bg-rose-50 border border-rose-200/80 text-rose-800 flex items-center justify-between gap-3 text-sm shadow-xs animate-fade-in-up">
                        <div class="flex items-center gap-3">
                            <div class="h-8 w-8 rounded-lg bg-rose-100 text-rose-700 flex items-center justify-center shrink-0">
                                <i class="fa-solid fa-triangle-exclamation text-sm"></i>
                            </div>
                            <span class="font-medium text-rose-900"><?= $_SESSION['flash_error'] ?></span>
                        </div>
                        <button onclick="this.parentElement.remove()" class="h-7 w-7 rounded-lg hover:bg-rose-100 text-rose-500 hover:text-rose-800 flex items-center justify-center transition">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                    <?php unset($_SESSION['flash_error']); ?>
                <?php endif; ?>


