<?php
/**
 * Módulo de Usuarios y Bóveda Compartida del Equipo de IT
 * Dashboard del equipo de sistemas, administración de operadores IT y almacén de accesos web cifrados.
 */

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/conexion.php';

require_login();

$db = Database::getConexion();
$tab = (($_GET['tab'] ?? 'equipo') === 'boveda') ? 'boveda' : 'equipo';
$filtro_user_it = trim((string) ($_GET['user_it'] ?? 'all'));

// 1. Cargar Usuarios de IT con conteo de credenciales asignadas (sin password_hash)
try {
    $stmt = $db->query("
        SELECT it.id, it.nombre, it.email, it.rol, it.estado,
               (SELECT COUNT(*) FROM credenciales_web WHERE usuario_it_id = it.id) AS total_credenciales
        FROM equipo_it it
        ORDER BY it.id ASC
    ");
    $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Error en modules/usuarios/index.php (equipo_it): ' . $e->getMessage());
    $usuarios = [];
}

// 2. Cargar Credenciales Web SOLO si la pestaña activa es Bóveda (en Equipo solo COUNT)
$cred_web = [];
$total_boveda = 0;
$total_compartidas = 0;

if ($tab === 'boveda') {
    try {
        $stmtWeb = $db->query("
            SELECT cw.id, cw.plataforma, cw.url_acceso, cw.usuario, cw.usuario_it_id,
                   cw.password_cifrado, cw.notas,
                   it.nombre AS it_nombre, it.rol AS it_rol
            FROM credenciales_web cw
            LEFT JOIN equipo_it it ON cw.usuario_it_id = it.id
            ORDER BY cw.plataforma ASC
        ");
        $cred_web_raw = $stmtWeb->fetchAll(PDO::FETCH_ASSOC);

        foreach ($cred_web_raw as $cw) {
            $cw['tiene_password'] = !empty($cw['password_cifrado']);
            unset($cw['password_cifrado']);
            if (empty($cw['usuario_it_id'])) {
                $total_compartidas++;
            }
            $cred_web[] = $cw;
        }
        $total_boveda = count($cred_web);
    } catch (Throwable $e) {
        error_log('Error en modules/usuarios/index.php (credenciales_web): ' . $e->getMessage());
        $cred_web = [];
    }
} else {
    try {
        $total_boveda = (int) $db->query("SELECT COUNT(*) FROM credenciales_web")->fetchColumn();
    } catch (Throwable $e) {
        error_log('Error en modules/usuarios/index.php (count credenciales_web): ' . $e->getMessage());
        $total_boveda = 0;
    }
}

$current_page = 'usuarios';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="space-y-6 animate-fade-in-up">
    <!-- Encabezado Principal del Módulo -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 bg-white/80 backdrop-blur-xl p-6 rounded-3xl border border-slate-200/80 shadow-sm">
        <div>
            <h2 class="text-2xl font-black text-slate-800 tracking-wide flex items-center gap-3">
                <i class="fa-solid fa-users-gear text-blue-600"></i>
                Dashboard del Equipo de IT & Bóveda de Accesos
            </h2>
            <p class="text-xs text-slate-500 mt-1">Gestión unificada de operadores del sistema, asignación de roles y boveda compartida de portales administrativos.</p>
        </div>
        
        <div class="flex items-center gap-2">
            <button onclick="document.getElementById('modalNuevoUsuario').classList.remove('hidden')" class="px-4 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs shadow-lg shadow-blue-500/20 transition flex items-center gap-2">
                <i class="fa-solid fa-user-plus"></i> + Nuevo Integrante IT
            </button>
            <button onclick="abrirModalNuevaWeb()" class="px-4 py-2.5 rounded-xl bg-cyan-600 hover:bg-cyan-700 text-white font-bold text-xs shadow-lg shadow-cyan-500/20 transition flex items-center gap-2">
                <i class="fa-solid fa-globe"></i> + Nueva Credencial Web
            </button>
        </div>
    </div>

    <!-- Pestañas de Navegación del Módulo -->
    <div class="flex border-b border-slate-200 gap-6 text-sm font-bold">
        <a href="?tab=equipo" class="pb-3 flex items-center gap-2 border-b-2 transition <?= $tab === 'equipo' ? 'border-blue-600 text-blue-600' : 'border-transparent text-slate-400 hover:text-slate-600' ?>">
            <i class="fa-solid fa-user-shield"></i> Operadores de IT (<?= count($usuarios) ?>)
        </a>
        <a href="?tab=boveda" class="pb-3 flex items-center gap-2 border-b-2 transition <?= $tab === 'boveda' ? 'border-cyan-600 text-cyan-600' : 'border-transparent text-slate-400 hover:text-slate-600' ?>">
            <i class="fa-solid fa-vault"></i> Bóveda de Portales Web & Claves (<?= $total_boveda ?>)
        </a>
    </div>

    <?php if ($tab === 'equipo'): ?>
        <!-- VISTA DE TARJETAS DE INTEGRANTES DEL EQUIPO DE IT -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
            <?php foreach ($usuarios as $user): 
                $isMainAdmin = ($user['id'] == 1 || strtolower(trim($user['nombre'])) === 'administrador it' || $user['email'] === 'admin@mastertec.com.ni');
                $isSelf = ($user['id'] == $_SESSION['user_id']);
                
                $palabras = explode(' ', $user['nombre']);
                $iniciales = isset($palabras[0]) ? strtoupper(substr($palabras[0], 0, 1)) : 'U';
                if (isset($palabras[1])) $iniciales .= strtoupper(substr($palabras[1], 0, 1));

                $roleBadge = 'bg-slate-100 text-slate-700 border-slate-200';
                if ($user['rol'] === 'Administrador') $roleBadge = 'bg-blue-50 text-blue-600 border-blue-200';
                elseif ($user['rol'] === 'Desarrollo') $roleBadge = 'bg-purple-50 text-purple-600 border-purple-200';
                elseif ($user['rol'] === 'Soporte') $roleBadge = 'bg-emerald-50 text-emerald-600 border-emerald-200';
            ?>
                <div class="bg-white/90 backdrop-blur-xl rounded-3xl p-6 border border-slate-200/80 shadow-sm hover:shadow-md hover:border-blue-300 transition-all duration-300 flex flex-col justify-between relative group overflow-hidden">
                    <div class="absolute -right-8 -top-8 w-24 h-24 rounded-full bg-blue-500/5 blur-xl group-hover:scale-150 transition-transform"></div>
                    
                    <div>
                        <div class="flex items-start justify-between gap-3 mb-4">
                            <div class="flex items-center gap-3">
                                <div class="h-12 w-12 rounded-2xl bg-gradient-to-tr from-blue-600 to-cyan-500 text-white flex items-center justify-center font-black text-sm shadow-md shadow-blue-500/20 shrink-0">
                                    <?= $iniciales ?>
                                </div>
                                <div>
                                    <h3 class="font-bold text-base text-slate-800 leading-snug flex items-center gap-2">
                                        <?= htmlspecialchars($user['nombre']) ?>
                                    </h3>
                                    <p class="text-xs text-slate-400 font-mono mt-0.5"><?= htmlspecialchars($user['email']) ?></p>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center gap-2 mb-4">
                            <span class="px-2.5 py-1 rounded-xl text-[10px] font-bold uppercase tracking-wider border <?= $roleBadge ?>">
                                <i class="fa-solid fa-user-shield text-[9px] mr-1"></i> <?= htmlspecialchars($user['rol']) ?>
                            </span>
                            <?php if ($isSelf): ?>
                                <span class="px-2.5 py-1 rounded-xl text-[10px] font-bold bg-blue-50 text-blue-600 border border-blue-200">
                                    Sesión Activa
                                </span>
                            <?php endif; ?>
                            <?php if ($user['estado'] === 'Activo'): ?>
                                <span class="px-2.5 py-1 rounded-xl text-[10px] font-bold bg-emerald-50 text-emerald-600 border border-emerald-200 flex items-center gap-1">
                                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500 animate-pulse"></span> Activo
                                </span>
                            <?php else: ?>
                                <span class="px-2.5 py-1 rounded-xl text-[10px] font-bold bg-rose-50 text-rose-600 border border-rose-200">
                                    Inactivo
                                </span>
                            <?php endif; ?>
                        </div>

                        <!-- Resumen de Credenciales Web Asignadas -->
                        <div class="mb-4 p-3 rounded-2xl bg-slate-50 border border-slate-100 flex items-center justify-between">
                            <div class="flex items-center gap-2.5">
                                <div class="w-8 h-8 rounded-xl bg-cyan-500/10 text-cyan-600 flex items-center justify-center text-xs font-bold">
                                    <i class="fa-solid fa-key"></i>
                                </div>
                                <div>
                                    <p class="text-xs font-bold text-slate-800">Credenciales Web</p>
                                    <p class="text-[10px] text-slate-400">Portales & servicios asignados</p>
                                </div>
                            </div>
                            <span class="px-2.5 py-1 rounded-xl text-xs font-black <?= (int)$user['total_credenciales'] > 0 ? 'bg-cyan-50 text-cyan-700 border border-cyan-200' : 'bg-slate-100 text-slate-500' ?>">
                                <?= (int) $user['total_credenciales'] ?> asignada<?= (int)$user['total_credenciales'] === 1 ? '' : 's' ?>
                            </span>
                        </div>
                    </div>

                    <div class="pt-4 border-t border-slate-100 flex items-center justify-between text-xs">
                        <span class="text-slate-400 font-mono text-[11px]">ID #<?= str_pad((string)$user['id'], 3, '0', STR_PAD_LEFT) ?></span>
                        
                        <div class="flex items-center gap-1">
                            <a href="?tab=boveda&user_it=<?= (int) $user['id'] ?>" class="px-2.5 py-1.5 rounded-xl bg-cyan-50 hover:bg-cyan-100 text-cyan-700 font-bold transition flex items-center gap-1 text-xs" title="Ver credenciales de este integrante">
                                <i class="fa-solid fa-vault"></i> Bóveda
                            </a>
                            <button type="button" data-action="abrir-modal-nueva-web" data-id="<?= (int) $user['id'] ?>" class="p-1.5 rounded-xl bg-cyan-50 hover:bg-cyan-600 hover:text-white text-cyan-700 transition" title="Asignar nueva credencial a <?= htmlspecialchars($user['nombre'], ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                                <i class="fa-solid fa-plus"></i>
                            </button>
                            <?php if (!$isMainAdmin): ?>
                                <?php unset($user['password_hash']); ?>
                                <button type="button" data-action="call-json" data-fn="abrirModalEditar" data-payload='<?= json_encode($user, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>'
                                        class="px-2.5 py-1.5 rounded-xl text-blue-600 hover:bg-blue-50 border border-slate-200 text-xs font-bold transition flex items-center gap-1" title="Editar Integrante">
                                    <i class="fa-solid fa-pen-to-square"></i>
                                </button>
                                <?php if (!$isSelf): ?>
                                    <form autocomplete="off" action="estado.php" method="POST"
                                          class="form-confirmar inline"
                                          data-titulo="¿Cambiar estado?"
                                          data-mensaje="¿Desea cambiar el estado operativo de este usuario?"
                                          data-confirm-text="Sí, cambiar">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                                        <input type="hidden" name="nuevo_estado" value="<?= $user['estado'] === 'Activo' ? 'Inactivo' : 'Activo' ?>">
                                        <button type="submit" class="p-1.5 rounded-xl border border-slate-200 text-slate-500 hover:text-amber-600 hover:bg-amber-50 transition" title="Cambiar Estado">
                                            <i class="fa-solid fa-ban"></i>
                                        </button>
                                    </form>
                                    <form autocomplete="off" action="guardar.php" method="POST"
                                          class="form-confirmar inline"
                                          data-titulo="¿Estás seguro?"
                                          data-mensaje="¿Desea eliminar a este integrante del equipo IT? Esta acción no se puede deshacer."
                                          data-confirm-text="Sí, eliminar"
                                          data-confirm-color="#ef4444"
                                          data-icon="warning">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_user">
                                        <input type="hidden" name="id" value="<?= (int) $user['id'] ?>">
                                        <button type="submit" class="p-1.5 rounded-xl border border-slate-200 text-rose-500 hover:text-white hover:bg-rose-600 transition" title="Eliminar Integrante">
                                            <i class="fa-solid fa-trash"></i>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 bg-slate-100 px-2 py-1 rounded-lg border border-slate-200">
                                    <i class="fa-solid fa-lock text-[9px]"></i> Protegido
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

    <?php else: ?>
        <!-- VISTA DE BÓVEDA DE CREDENCIALES DE PORTALES WEB Y SERVICIOS IT -->
        <div class="bg-white/90 backdrop-blur-xl rounded-3xl border border-slate-200/80 shadow-sm overflow-hidden">
            <!-- Selector de Perfiles Corporativos de IT -->
            <div class="p-5 bg-gradient-to-br from-slate-900 via-slate-800 to-indigo-950 text-white space-y-4 relative overflow-hidden">
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-3 relative z-10">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-2xl bg-gradient-to-tr from-cyan-500 to-blue-600 flex items-center justify-center text-white text-base shadow-lg shadow-cyan-500/30 shrink-0">
                            <i class="fa-solid fa-id-badge"></i>
                        </div>
                        <div>
                            <h3 class="text-sm font-black tracking-wide text-white uppercase">Perfiles de Integrantes IT & Bóveda</h3>
                            <p class="text-xs text-slate-300 mt-0.5">Filtra accesos por responsable IT o consulta credenciales compartidas del equipo.</p>
                        </div>
                    </div>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5 relative z-10">
                    <button type="button" onclick="seleccionarPerfilBoveda('all')" data-perfil-btn="all"
                            class="perfil-card text-left p-3 rounded-xl border transition-all duration-200 cursor-pointer flex flex-col justify-between gap-2 bg-white/10 border-white/20 hover:bg-white/15 text-white">
                        <div class="flex items-center justify-between">
                            <span class="w-7 h-7 rounded-lg bg-white/10 flex items-center justify-center text-xs text-cyan-300"><i class="fa-solid fa-layer-group"></i></span>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-black bg-white/20 text-white"><?= $total_boveda ?></span>
                        </div>
                        <div>
                            <p class="text-xs font-bold text-white truncate">Todas</p>
                            <p class="text-[10px] text-slate-300 truncate">Total Bóveda</p>
                        </div>
                    </button>
                    <?php foreach ($usuarios as $it_u):
                        $pal = explode(' ', $it_u['nombre']);
                        $ini = strtoupper(substr($pal[0] ?? 'U', 0, 1) . substr($pal[1] ?? '', 0, 1));
                        $primerNombre = $pal[0] . (isset($pal[1]) ? ' ' . substr($pal[1], 0, 1) . '.' : '');
                    ?>
                        <button type="button" data-action="select-perfil-boveda" data-perfil="<?= (int) $it_u['id'] ?>" data-perfil-btn="<?= (int) $it_u['id'] ?>"
                                class="perfil-card text-left p-3 rounded-xl border transition-all duration-200 cursor-pointer flex flex-col justify-between gap-2 bg-slate-800/80 border-slate-700/80 hover:bg-slate-700/80 text-white">
                            <div class="flex items-center justify-between">
                                <span class="w-7 h-7 rounded-lg bg-gradient-to-tr from-blue-600 to-cyan-500 flex items-center justify-center text-[10px] font-black text-white"><?= htmlspecialchars($ini) ?></span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-black <?= (int)$it_u['total_credenciales'] > 0 ? 'bg-cyan-500/20 text-cyan-300 border border-cyan-500/30' : 'bg-slate-700 text-slate-400' ?>"><?= (int) $it_u['total_credenciales'] ?></span>
                            </div>
                            <div>
                                <p class="text-xs font-bold text-white truncate" title="<?= htmlspecialchars($it_u['nombre']) ?>"><?= htmlspecialchars($primerNombre) ?></p>
                                <p class="text-[10px] text-slate-300 truncate"><?= htmlspecialchars($it_u['rol']) ?></p>
                            </div>
                        </button>
                    <?php endforeach; ?>
                    <button type="button" onclick="seleccionarPerfilBoveda('shared')" data-perfil-btn="shared"
                            class="perfil-card text-left p-3 rounded-xl border transition-all duration-200 cursor-pointer flex flex-col justify-between gap-2 bg-slate-800/80 border-slate-700/80 hover:bg-slate-700/80 text-white">
                        <div class="flex items-center justify-between">
                            <span class="w-7 h-7 rounded-lg bg-gradient-to-tr from-amber-500 to-orange-500 flex items-center justify-center text-xs text-white"><i class="fa-solid fa-users"></i></span>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-black <?= $total_compartidas > 0 ? 'bg-amber-500/20 text-amber-300 border border-amber-500/30' : 'bg-slate-700 text-slate-400' ?>"><?= $total_compartidas ?></span>
                        </div>
                        <div>
                            <p class="text-xs font-bold text-white truncate">Compartidas</p>
                            <p class="text-[10px] text-amber-300/80 truncate">Todo el Equipo</p>
                        </div>
                    </button>
                </div>
            </div>

            <div class="p-5 border-b border-slate-100 flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div>
                    <h3 class="font-bold text-slate-800 text-base flex items-center gap-2">
                        <i class="fa-solid fa-vault text-cyan-600"></i> Bóveda Compartida de Credenciales de IT
                    </h3>
                    <p class="text-xs text-slate-400 mt-0.5">Acceso centralizado a portales web, routers, proveedores y paneles administrativos cifrados con Sodium.</p>
                </div>

                <div class="relative w-full md:w-72 flex items-center">
                    <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs pointer-events-none"></i>
                    <input type="text" id="buscar_web" 
                           oninput="toggleClearBtn('buscar_web', 'btn_clear_web'); filtrarTablaWeb();" 
                           onkeydown="if(event.key === 'Escape'){ limpiarBuscador('buscar_web', 'btn_clear_web', filtrarTablaWeb); }" 
                           placeholder="Buscar portal, usuario..." 
                           class="w-full pl-9 pr-9 bg-slate-100 border border-slate-200 rounded-xl py-2 text-xs text-slate-800 focus:outline-none focus:border-cyan-400">
                    <button type="button" id="btn_clear_web" 
                            onclick="limpiarBuscador('buscar_web', 'btn_clear_web', filtrarTablaWeb)" 
                            class="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 hover:bg-slate-200/60 p-1 rounded-full transition-all duration-200 hidden items-center justify-center cursor-pointer" 
                            title="Limpiar búsqueda">
                        <i class="fa-solid fa-circle-xmark text-sm"></i>
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs modern-table" id="tabla_web">
                    <thead class="bg-slate-50 border-b border-slate-200 text-slate-500 font-bold uppercase tracking-wider">
                        <tr>
                            <th class="py-3.5 px-4 w-12 text-center">#</th>
                            <th class="py-3.5 px-4">Plataforma / Portal</th>
                            <th class="py-3.5 px-4">Responsable IT</th>
                            <th class="py-3.5 px-4">Enlace de Acceso</th>
                            <th class="py-3.5 px-4">Usuario Admin</th>
                            <th class="py-3.5 px-4">Contraseña</th>
                            <th class="py-3.5 px-4">Notas</th>
                            <th class="py-3.5 px-4 text-center">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 text-slate-700">
                        <?php if (empty($cred_web)): ?>
                            <tr>
                                <td colspan="8" class="text-center py-10 text-slate-400">
                                    No hay credenciales web o portales registrados en la bóveda de IT.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php $cwNum = 1; foreach ($cred_web as $cw): ?>
                                <tr class="hover:bg-cyan-50/40 transition" data-user-it="<?= !empty($cw['usuario_it_id']) ? (int)$cw['usuario_it_id'] : 'shared' ?>">
                                    <td class="py-3.5 px-4 text-center font-mono font-bold text-slate-400"><?= $cwNum++ ?></td>
                                    
                                    <td class="py-3.5 px-4 font-bold text-slate-800">
                                        <div class="flex items-center gap-2">
                                            <i class="fa-solid fa-globe text-cyan-600 text-xs"></i>
                                            <?= htmlspecialchars($cw['plataforma']) ?>
                                        </div>
                                    </td>

                                    <td class="py-3.5 px-4">
                                        <?php if (!empty($cw['it_nombre'])): ?>
                                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                                                <?= htmlspecialchars($cw['it_nombre']) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">
                                                Compartida
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td class="py-3.5 px-4 font-mono text-slate-600">
                                        <?php $safeUrlAcceso = safe_url($cw['url_acceso'] ?? ''); ?>
                                        <?php if ($safeUrlAcceso !== ''): ?>
                                            <a href="<?= htmlspecialchars($safeUrlAcceso, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="text-cyan-600 hover:underline flex items-center gap-1">
                                                <?= htmlspecialchars(mb_strimwidth($safeUrlAcceso, 0, 30, '...'), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                                <i class="fa-solid fa-arrow-up-right-from-square text-[9px]"></i>
                                            </a>
                                        <?php else: ?>
                                            <span class="text-slate-400 italic">No definida</span>
                                        <?php endif; ?>
                                    </td>

                                    <td class="py-3.5 px-4 font-bold text-slate-800 select-all">
                                        <?= htmlspecialchars($cw['usuario']) ?>
                                    </td>

                                    <td class="py-3.5 px-4">
                                        <div class="flex items-center gap-2">
                                            <input type="password" readonly value="<?= $cw['tiene_password'] ? '••••••••' : '' ?>" id="web_pass_<?= $cw['id'] ?>" data-tipo="web" data-id="<?= (int)$cw['id'] ?>" class="bg-slate-100 border border-slate-200 rounded-lg py-1 px-2.5 text-xs font-mono text-slate-800 w-32 focus:outline-none">
                                            <button type="button" data-action="toggle-pass-web" data-target="web_pass_<?= (int)$cw['id'] ?>" class="p-1 text-slate-400 hover:text-slate-600" title="Mostrar/Ocultar">
                                                <i class="fa-solid fa-eye text-xs"></i>
                                            </button>
                                            <button type="button" data-action="copy-pass-web" data-target="web_pass_<?= (int)$cw['id'] ?>" class="p-1 text-slate-400 hover:text-cyan-600" title="Copiar Contraseña">
                                                <i class="fa-solid fa-copy text-xs"></i>
                                            </button>
                                        </div>
                                    </td>

                                    <td class="py-3.5 px-4 text-slate-500 max-w-[150px] truncate" title="<?= htmlspecialchars($cw['notas'] ?? '') ?>">
                                        <?= htmlspecialchars($cw['notas'] ?: '-') ?>
                                    </td>

                                    <td class="py-3.5 px-4 text-center">
                                        <div class="flex items-center justify-center gap-1">
                                            <button type="button" data-action="call-json" data-fn="abrirModalEditarWeb" data-payload='<?= json_encode($cw, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>' class="p-1.5 rounded-lg text-cyan-600 hover:bg-cyan-50 transition" title="Editar">
                                                <i class="fa-solid fa-pen-to-square"></i>
                                            </button>
                                            <form method="POST" action="guardar.php"
                                                  class="form-confirmar inline"
                                                  data-titulo="¿Estás seguro?"
                                                  data-mensaje="¿Desea eliminar esta credencial de la bóveda de IT? Esta acción no se puede deshacer."
                                                  data-confirm-text="Sí, eliminar"
                                                  data-confirm-color="#ef4444"
                                                  data-icon="warning">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete_web">
                                                <input type="hidden" name="id" value="<?= (int) $cw['id'] ?>">
                                                <button type="submit" class="p-1.5 rounded-lg text-rose-500 hover:bg-rose-50 transition" title="Eliminar">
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
            <!-- Paginación de Bóveda Web IT -->
            <div id="paginacionWeb"></div>
        </div>
    <?php endif; ?>
</div>

<!-- Modal Nuevo Integrante IT -->
<div id="modalNuevoUsuario" class="fixed inset-0 z-[100] hidden">
    <div class="absolute inset-0 bg-slate-900/60 backdrop-blur-sm" onclick="document.getElementById('modalNuevoUsuario').classList.add('hidden')"></div>
    <div class="absolute inset-0 flex items-center justify-center p-4">
        <div class="bg-white border border-slate-200 rounded-3xl p-6 w-full max-w-md shadow-2xl relative animate-fade-in-up">
            <div class="flex items-center justify-between mb-4 border-b border-slate-100 pb-3">
                <h3 class="text-base font-bold text-slate-800 flex items-center gap-2">
                    <i class="fa-solid fa-user-plus text-blue-600"></i> Registrar Integrante del Equipo de IT
                </h3>
                <button onclick="document.getElementById('modalNuevoUsuario').classList.add('hidden')" class="text-slate-400 hover:text-slate-600">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            
            <form autocomplete="off" action="guardar.php" method="POST" class="space-y-4">
                <?= csrf_field() ?>
                <div>
                    <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Nombre Completo</label>
                    <input type="text" name="nombre" required placeholder="Ej. Bryan Rivas"
                           class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-xs text-slate-800 focus:outline-none focus:border-blue-500">
                </div>
                
                <div>
                    <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Correo Electrónico Corporativo</label>
                    <input type="email" name="email" required placeholder="correo@mastertec.com.ni"
                           class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-xs text-slate-800 focus:outline-none focus:border-blue-500">
                </div>

                <div>
                    <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Contraseña de Acceso</label>
                    <input type="password" name="password" required minlength="12" placeholder="Mínimo 12 caracteres"
                           class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-xs text-slate-800 focus:outline-none focus:border-blue-500">
                </div>
                
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Rol Operativo IT</label>
                        <select autocomplete="off" name="rol" required class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs text-slate-800 focus:outline-none focus:border-blue-500">
                            <option value="Administrador">Administrador</option>
                            <option value="Soporte">Soporte IT</option>
                            <option value="Desarrollo">Desarrollo</option>
                        </select>
                    </div>
                    <div>
                        <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Estado Inicial</label>
                        <select autocomplete="off" name="estado" required class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs text-slate-800 focus:outline-none focus:border-blue-500">
                            <option value="Activo">Activo</option>
                            <option value="Inactivo">Inactivo</option>
                        </select>
                    </div>
                </div>
                
                <div class="mt-6 flex gap-3 justify-end pt-4 border-t border-slate-100">
                    <button type="button" onclick="document.getElementById('modalNuevoUsuario').classList.add('hidden')" class="px-4 py-2 rounded-xl text-slate-600 hover:bg-slate-100 font-semibold text-xs transition">
                        Cancelar
                    </button>
                    <button type="submit" class="px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs shadow-lg shadow-blue-500/20 transition">
                        Registrar Integrante
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Editar Integrante IT -->
<div id="modalEditarUsuario" class="fixed inset-0 z-[100] hidden">
    <div class="absolute inset-0 bg-slate-900/60 backdrop-blur-sm" onclick="document.getElementById('modalEditarUsuario').classList.add('hidden')"></div>
    <div class="absolute inset-0 flex items-center justify-center p-4">
        <div class="bg-white border border-slate-200 rounded-3xl p-6 w-full max-w-md shadow-2xl relative animate-fade-in-up">
            <div class="flex items-center justify-between mb-4 border-b border-slate-100 pb-3">
                <h3 class="text-base font-bold text-slate-800 flex items-center gap-2">
                    <i class="fa-solid fa-pen-to-square text-blue-600"></i> Editar Integrante IT
                </h3>
                <button onclick="document.getElementById('modalEditarUsuario').classList.add('hidden')" class="text-slate-400 hover:text-slate-600">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            
            <form autocomplete="off" action="guardar.php" method="POST" class="space-y-4">
                <?= csrf_field() ?>
                <input type="hidden" name="user_id" id="edit_user_id">

                <div>
                    <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Nombre Completo</label>
                    <input type="text" name="nombre" id="edit_nombre" required class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-xs text-slate-800 focus:outline-none">
                </div>
                
                <div>
                    <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Correo Electrónico</label>
                    <input type="email" name="email" id="edit_email" required class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-xs text-slate-800 focus:outline-none">
                </div>

                <div>
                    <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Nueva Contraseña</label>
                    <input type="password" name="password" id="edit_password" minlength="12" placeholder="Opcional (mín. 12 caracteres): dejar en blanco para no cambiar" class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-xs text-slate-800 focus:outline-none">
                </div>
                
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Rol</label>
                        <select autocomplete="off" name="rol" id="edit_rol" required class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs text-slate-800 focus:outline-none">
                            <option value="Administrador">Administrador</option>
                            <option value="Soporte">Soporte IT</option>
                            <option value="Desarrollo">Desarrollo</option>
                        </select>
                    </div>
                    <div>
                        <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Estado</label>
                        <select autocomplete="off" name="estado" id="edit_estado" required class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs text-slate-800 focus:outline-none">
                            <option value="Activo">Activo</option>
                            <option value="Inactivo">Inactivo</option>
                        </select>
                    </div>
                </div>
                
                <div class="mt-6 flex gap-3 justify-end pt-4 border-t border-slate-100">
                    <button type="button" onclick="document.getElementById('modalEditarUsuario').classList.add('hidden')" class="px-4 py-2 rounded-xl text-slate-600 hover:bg-slate-100 font-semibold text-xs transition">
                        Cancelar
                    </button>
                    <button type="submit" class="px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs shadow-lg shadow-blue-500/20 transition">
                        Guardar Cambios
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Nueva Credencial Web / IT -->
<div id="modalNuevaCredWeb" class="fixed inset-0 z-[100] hidden">
    <div class="absolute inset-0 bg-slate-900/60 backdrop-blur-sm" onclick="document.getElementById('modalNuevaCredWeb').classList.add('hidden')"></div>
    <div class="absolute inset-0 flex items-center justify-center p-4">
        <div class="bg-white border border-slate-200 rounded-3xl p-6 w-full max-w-lg shadow-2xl relative animate-fade-in-up">
            <div class="flex items-center justify-between mb-4 border-b border-slate-100 pb-3">
                <h3 class="text-base font-bold text-slate-800 flex items-center gap-2">
                    <i class="fa-solid fa-globe text-cyan-600"></i> Registrar Credencial en Bóveda IT
                </h3>
                <button onclick="document.getElementById('modalNuevaCredWeb').classList.add('hidden')" class="text-slate-400 hover:text-slate-600">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            
            <form autocomplete="off" action="guardar.php?action=save_web" method="POST" class="space-y-4">
                <?= csrf_field() ?>
                <input type="hidden" name="web_id" id="web_edit_id">

                <div>
                    <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Responsable / Perfil IT</label>
                    <select name="usuario_it_id" id="web_edit_user_it" class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3 text-xs text-slate-800 focus:outline-none focus:border-cyan-500">
                        <option value="">Compartida (Todo el equipo de IT)</option>
                        <?php foreach ($usuarios as $it_u): ?>
                            <option value="<?= (int) $it_u['id'] ?>"><?= htmlspecialchars($it_u['nombre']) ?> (<?= htmlspecialchars($it_u['rol']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Plataforma / Portal Administrado</label>
                    <input type="text" name="plataforma" id="web_edit_plataforma" required placeholder="Ej. Portal cPanel Hostgator / Mikrotik Router"
                           class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-xs text-slate-800 focus:outline-none focus:border-cyan-500">
                </div>

                <div>
                    <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Enlace de Acceso (URL)</label>
                    <input type="url" name="url_acceso" id="web_edit_url" placeholder="https://admin.portal.com"
                           class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-xs text-slate-800 focus:outline-none focus:border-cyan-500">
                </div>
                
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Usuario Admin</label>
                        <input type="text" name="usuario" id="web_edit_usuario" required placeholder="admin_it"
                               class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-xs text-slate-800 focus:outline-none focus:border-cyan-500">
                    </div>
                    <div>
                        <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Contraseña (AES-256)</label>
                        <input type="password" name="password" id="web_edit_password" placeholder="Clave cifrada"
                               class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2.5 px-3.5 text-xs text-slate-800 focus:outline-none focus:border-cyan-500">
                    </div>
                </div>

                <div>
                    <label class="text-xs font-semibold text-slate-600 uppercase tracking-wider block mb-1">Notas / Instrucciones de Uso</label>
                    <textarea name="notas" id="web_edit_notas" rows="2" placeholder="Acceso principal para administración de servidores..."
                              class="w-full bg-slate-50 border border-slate-200 rounded-xl py-2 px-3 text-xs text-slate-800 focus:outline-none focus:border-cyan-500"></textarea>
                </div>
                
                <div class="mt-6 flex gap-3 justify-end pt-4 border-t border-slate-100">
                    <button type="button" onclick="document.getElementById('modalNuevaCredWeb').classList.add('hidden')" class="px-4 py-2 rounded-xl text-slate-600 hover:bg-slate-100 font-semibold text-xs transition">
                        Cancelar
                    </button>
                    <button type="submit" class="px-5 py-2 rounded-xl bg-cyan-600 hover:bg-cyan-700 text-white font-bold text-xs shadow-lg shadow-cyan-500/20 transition">
                        Guardar en Bóveda IT
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    function abrirModalEditar(user) {
        document.getElementById('edit_user_id').value = user.id;
        document.getElementById('edit_nombre').value = user.nombre;
        document.getElementById('edit_email').value = user.email;
        document.getElementById('edit_rol').value = user.rol;
        document.getElementById('edit_estado').value = user.estado;
        document.getElementById('modalEditarUsuario').classList.remove('hidden');
    }

    let perfilBovedaActivo = <?= json_encode($filtro_user_it, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    function abrirModalNuevaWeb(userItId = null) {
        document.getElementById('web_edit_id').value = '';
        document.getElementById('web_edit_plataforma').value = '';
        document.getElementById('web_edit_url').value = '';
        document.getElementById('web_edit_usuario').value = '';
        document.getElementById('web_edit_password').value = '';
        document.getElementById('web_edit_notas').value = '';
        const sel = document.getElementById('web_edit_user_it');
        if (sel) {
            if (userItId !== null && userItId !== undefined) {
                sel.value = String(userItId);
            } else if (perfilBovedaActivo !== 'all' && perfilBovedaActivo !== 'shared') {
                sel.value = String(perfilBovedaActivo);
            } else {
                sel.value = '';
            }
        }
        document.getElementById('modalNuevaCredWeb').classList.remove('hidden');
    }

    function abrirModalEditarWeb(cw) {
        document.getElementById('web_edit_id').value = cw.id;
        document.getElementById('web_edit_plataforma').value = cw.plataforma;
        document.getElementById('web_edit_url').value = cw.url_acceso || '';
        document.getElementById('web_edit_usuario').value = cw.usuario;
        document.getElementById('web_edit_password').value = '';
        document.getElementById('web_edit_notas').value = cw.notas || '';
        const sel = document.getElementById('web_edit_user_it');
        if (sel) sel.value = cw.usuario_it_id || '';
        document.getElementById('modalNuevaCredWeb').classList.remove('hidden');
    }

    function seleccionarPerfilBoveda(userId) {
        perfilBovedaActivo = String(userId);
        document.querySelectorAll('.perfil-card').forEach(btn => {
            const btnId = btn.getAttribute('data-perfil-btn');
            if (btnId === perfilBovedaActivo) {
                btn.className = 'perfil-card text-left p-3 rounded-xl border transition-all duration-200 cursor-pointer flex flex-col justify-between gap-2 bg-gradient-to-b from-cyan-500/25 to-blue-600/25 border-cyan-400 ring-2 ring-cyan-400/50 shadow-lg text-white';
            } else {
                btn.className = 'perfil-card text-left p-3 rounded-xl border transition-all duration-200 cursor-pointer flex flex-col justify-between gap-2 bg-slate-800/80 border-slate-700/80 hover:bg-slate-700/80 text-white';
            }
        });
        filtrarTablaWeb();
    }

    async function revealPasswordWeb(id) {
        if (!id) return null;
        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const resp = await fetch('../../api/reveal.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({ tipo: 'web', id: id, csrf_token: csrfToken })
            });
            const data = await resp.json();
            if (data && data.success) {
                return data.password;
            }
            return null;
        } catch (e) {
            console.error('Error revelando contraseña web:', e);
            return null;
        }
    }

    async function togglePassVisibility(id, btn) {
        const inp = document.getElementById(id);
        if (!inp) return;

        if (inp.type === 'password') {
            if (inp.dataset.id && (inp.value === '••••••••' || !inp.value)) {
                btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-xs"></i>';
                const plain = await revealPasswordWeb(inp.dataset.id);
                if (plain !== null) {
                    inp.value = plain;
                } else {
                    btn.innerHTML = '<i class="fa-solid fa-eye text-xs"></i>';
                    showToast('No se pudo descifrar o no está autorizado.', 'error');
                    return;
                }
            }
            inp.type = 'text';
            btn.innerHTML = '<i class="fa-solid fa-eye-slash text-xs"></i>';
        } else {
            inp.type = 'password';
            btn.innerHTML = '<i class="fa-solid fa-eye text-xs"></i>';
        }
    }

    async function copiarPassWebSafe(id, btn) {
        const inp = document.getElementById(id);
        if (!inp) return;
        let pass = inp.value;
        if (inp.dataset.id && (pass === '••••••••' || !pass)) {
            const originalHtml = btn.innerHTML;
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-xs"></i>';
            pass = await revealPasswordWeb(inp.dataset.id);
            btn.innerHTML = originalHtml;
            if (pass !== null) {
                inp.value = pass;
            } else {
                showToast('No se pudo descifrar o no está autorizado.', 'error');
                return;
            }
        }
        navigator.clipboard.writeText(pass).then(() => {
            const originalHtml = btn.innerHTML;
            btn.innerHTML = '<i class="fa-solid fa-check text-xs text-emerald-600"></i>';
            setTimeout(() => { btn.innerHTML = originalHtml; }, 1500);
        });
    }

    function copiarAlPortapapeles(txt) {
        navigator.clipboard.writeText(txt).then(() => {
            showToast('¡Contraseña copiada al portapapeles!', 'success');
        });
    }

    let paginadorWeb = null;

    function filtrarTablaWeb() {
        const input = document.getElementById('buscar_web');
        if (input) toggleClearBtn('buscar_web', 'btn_clear_web');
        const filter = input ? input.value.toLowerCase().trim() : '';

        if (paginadorWeb) {
            paginadorWeb.setFilter(tr => {
                const matchText = !filter || tr.innerText.toLowerCase().includes(filter);
                const rowUser = tr.getAttribute('data-user-it') || 'shared';
                let matchUser = true;
                if (perfilBovedaActivo === 'shared') {
                    matchUser = (rowUser === 'shared');
                } else if (perfilBovedaActivo !== 'all') {
                    matchUser = (String(rowUser) === String(perfilBovedaActivo));
                }
                return matchText && matchUser;
            });
        }
    }

    function initPaginacionWeb() {
        if (typeof TablePaginator !== 'undefined' && document.getElementById('tabla_web') && document.getElementById('paginacionWeb')) {
            paginadorWeb = new TablePaginator({
                table: '#tabla_web',
                container: '#paginacionWeb',
                itemLabel: 'accesos web',
                pageSize: 15
            });
            window.paginadorWeb = paginadorWeb;
            if (perfilBovedaActivo && perfilBovedaActivo !== 'all') {
                seleccionarPerfilBoveda(perfilBovedaActivo);
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPaginacionWeb);
    } else {
        initPaginacionWeb();
    }
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
