/**
 * Lógica Global de UI - Gestión IT
 * Menú Lateral Colapsable (Desktop) + Drawer con Backdrop (Móvil) + Persistencia localStorage
 */

(function () {
    // Evitar doble inicialización si el controlador inline de header.php ya se cargó
    if (window.__itSidebarInit) return;
    window.__itSidebarInit = true;

    const STORAGE_KEY = 'it_sidebar_collapsed';
    const DESKTOP_BP = 768;

    function isDesktop() {
        return window.innerWidth >= DESKTOP_BP;
    }

    function getElements() {
        return {
            sidebar: document.getElementById('main-sidebar'),
            wrapper: document.getElementById('main-content-wrapper'),
            overlay: document.getElementById('sidebar-overlay'),
            toggleBtn: document.getElementById('toggleMenuBtn'),
        };
    }

    function updateToggleAccessibility(isOpen) {
        const { toggleBtn } = getElements();
        if (!toggleBtn) return;
        toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        toggleBtn.setAttribute('title', isOpen ? 'Ocultar menú lateral' : 'Mostrar menú lateral');
    }

    function applyDesktopState(collapsed) {
        const { sidebar, wrapper, overlay } = getElements();
        if (!sidebar) return;

        document.documentElement.classList.toggle('sidebar-collapsed', collapsed);
        if (overlay) overlay.classList.add('hidden');

        if (collapsed) {
            sidebar.classList.add('-translate-x-full');
            sidebar.classList.remove('md:translate-x-0', 'translate-x-0');
            if (wrapper) {
                wrapper.classList.remove('md:pl-64');
                wrapper.classList.add('md:pl-0');
            }
        } else {
            sidebar.classList.remove('-translate-x-full');
            sidebar.classList.add('md:translate-x-0', 'translate-x-0');
            if (wrapper) {
                wrapper.classList.remove('md:pl-0');
                wrapper.classList.add('md:pl-64');
            }
        }

        updateToggleAccessibility(!collapsed);
    }

    function openMobileSidebar() {
        const { sidebar, overlay } = getElements();
        if (!sidebar) return;
        sidebar.classList.remove('-translate-x-full');
        sidebar.classList.add('translate-x-0');
        if (overlay) overlay.classList.remove('hidden');
        updateToggleAccessibility(true);
    }

    function closeMobileSidebar() {
        const { sidebar, overlay } = getElements();
        if (!sidebar) return;
        sidebar.classList.add('-translate-x-full');
        sidebar.classList.remove('translate-x-0', 'md:translate-x-0');
        if (overlay) overlay.classList.add('hidden');
        updateToggleAccessibility(false);
    }

    function toggleSidebar() {
        const { sidebar } = getElements();
        if (!sidebar) return;

        if (isDesktop()) {
            const isCurrentlyCollapsed =
                document.documentElement.classList.contains('sidebar-collapsed') ||
                sidebar.classList.contains('-translate-x-full');
            const nextCollapsed = !isCurrentlyCollapsed;

            applyDesktopState(nextCollapsed);

            try {
                localStorage.setItem(STORAGE_KEY, nextCollapsed ? '1' : '0');
            } catch (e) {}
        } else {
            const isHidden = sidebar.classList.contains('-translate-x-full');
            if (isHidden) {
                openMobileSidebar();
            } else {
                closeMobileSidebar();
            }
        }
    }

    let lastDesktopMode = isDesktop();

    function syncSidebarState(forceMobileReset) {
        const { sidebar, wrapper } = getElements();
        if (!sidebar) return;

        if (isDesktop()) {
            let collapsed = false;
            try {
                collapsed = localStorage.getItem(STORAGE_KEY) === '1';
            } catch (e) {}
            applyDesktopState(collapsed);
        } else {
            document.documentElement.classList.remove('sidebar-collapsed');
            if (wrapper) {
                wrapper.classList.remove('md:pl-64');
                wrapper.classList.add('md:pl-0');
            }
            if (forceMobileReset || lastDesktopMode) {
                closeMobileSidebar();
            }
        }

        lastDesktopMode = isDesktop();
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !isDesktop()) {
            closeMobileSidebar();
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            syncSidebarState(true);
        });
    } else {
        syncSidebarState(true);
    }

    window.addEventListener('resize', function () {
        syncSidebarState(false);
    });

    window.toggleSidebar = toggleSidebar;
    window.closeMobileSidebar = closeMobileSidebar;
})();

/**
 * Helper global para escapar texto antes de insertarlo en HTML (prevención DOM XSS)
 */
if (typeof window.escapeHtml !== 'function') {
    window.escapeHtml = function (str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    };
}

/**
 * Delegador Global de Eventos [data-action] (Zero inline onclick con PHP -> CSP-ready)
 */
(function () {
    if (window.__itActionDelegatorInit) return;
    window.__itActionDelegatorInit = true;

    document.addEventListener('click', function (e) {
        const el = e.target.closest('[data-action]');
        if (!el) return;

        // Si el disparador es una fila <tr>, ignorar clics sobre controles interactivos hijos
        if (el.tagName === 'TR' && e.target.closest('a, button, form, input, select, textarea, label')) {
            return;
        }

        if (el.dataset.stopPropagation === '1') {
            e.stopPropagation();
        }

        const action = el.dataset.action;

        switch (action) {
            case 'toggle-submenu':
                if (typeof window.toggleSubmenu === 'function') {
                    window.toggleSubmenu(el.dataset.target || '');
                }
                break;

            case 'navigate':
                if (el.dataset.url) {
                    window.location.href = el.dataset.url;
                }
                break;

            case 'call-json': {
                const fnName = el.dataset.fn;
                if (!fnName || typeof window[fnName] !== 'function') break;
                try {
                    const payload = JSON.parse(el.dataset.payload || '{}');
                    window[fnName](payload);
                } catch (err) {
                    console.error('Error parseando data-payload para ' + fnName + ':', err);
                }
                break;
            }

            case 'copy-text': {
                const text = el.dataset.text || '';
                if (!text) break;
                if (typeof window.copiarTextoAlPortapapeles === 'function') {
                    window.copiarTextoAlPortapapeles(text, el);
                } else if (typeof window.copiarAlPortapapeles === 'function') {
                    window.copiarAlPortapapeles(text, el);
                } else if (typeof window.copiarTexto === 'function') {
                    window.copiarTexto(text, el);
                } else if (navigator.clipboard) {
                    navigator.clipboard.writeText(text).then(function () {
                        if (typeof window.showToast === 'function') {
                            window.showToast('Copiado al portapapeles', 'success');
                        }
                    });
                }
                break;
            }

            case 'filter-empresa-suc':
                if (typeof window.filtrarPorEmpresa === 'function') {
                    window.filtrarPorEmpresa(el.dataset.empresa || '', el);
                }
                break;

            case 'filter-empresa-isp':
                if (typeof window.filtrarPorEmpresaISP === 'function') {
                    window.filtrarPorEmpresaISP(el.dataset.empresa || '', el);
                }
                break;

            case 'confirm-delete-url':
                if (typeof window.confirmarEliminar === 'function') {
                    window.confirmarEliminar(el.dataset.url || '', el.dataset.label || 'este registro');
                }
                break;

            case 'confirm-baja-empleado':
                if (typeof window.confirmarBajaEmpleado === 'function') {
                    window.confirmarBajaEmpleado(Number(el.dataset.id));
                }
                break;

            case 'abrir-asignar':
                if (typeof window.abrirAsignar === 'function') {
                    window.abrirAsignar(el.dataset.id || '', el.dataset.label || '');
                }
                break;

            case 'abrir-cambiar-estado':
                if (typeof window.abrirCambiarEstado === 'function') {
                    window.abrirCambiarEstado(el.dataset.id || '', el.dataset.label || '', el.dataset.estado || '');
                }
                break;

            case 'abrir-devolver':
                if (typeof window.abrirDevolver === 'function') {
                    window.abrirDevolver(el.dataset.id || '', el.dataset.label || '', el.dataset.asignacionId || '');
                }
                break;

            case 'confirmar-baja-equipo':
                if (typeof window.confirmarBaja === 'function') {
                    window.confirmarBaja(el.dataset.id || '');
                }
                break;

            case 'toggle-pass-imp':
                if (typeof window.togglePassImpSafe === 'function') {
                    window.togglePassImpSafe(Number(el.dataset.id), el);
                }
                break;

            case 'copy-pass-imp':
                if (typeof window.copiarPassImpSafe === 'function') {
                    window.copiarPassImpSafe(Number(el.dataset.id), el);
                }
                break;

            case 'toggle-pass-infra':
                if (typeof window.togglePassInfra === 'function') {
                    window.togglePassInfra(
                        el.dataset.plainId || '',
                        el.dataset.maskId || '',
                        el.dataset.tipo || 'infraestructura',
                        Number(el.dataset.id),
                        el
                    );
                }
                break;

            case 'toggle-wifi-pass':
                if (typeof window.toggleWifiPassSafe === 'function') {
                    window.toggleWifiPassSafe(Number(el.dataset.id), el);
                }
                break;

            case 'copy-wifi-pass':
                if (typeof window.copiarWifiPassSafe === 'function') {
                    window.copiarWifiPassSafe(Number(el.dataset.id), el);
                }
                break;

            case 'show-qr-wifi':
                if (typeof window.mostrarQrWifiSafe === 'function') {
                    window.mostrarQrWifiSafe(
                        Number(el.dataset.id),
                        el.dataset.ssid || '',
                        el.dataset.tipo || '',
                        el.dataset.seguridad || '',
                        el.dataset.sede || ''
                    );
                } else if (typeof window.mostrarQrWifi === 'function') {
                    window.mostrarQrWifi(
                        el.dataset.ssid || '',
                        '',
                        el.dataset.tipo || '',
                        el.dataset.seguridad || '',
                        el.dataset.sede || ''
                    );
                }
                break;

            case 'ping-tarjeta':
                if (typeof window.lanzarPingDesdeTarjeta === 'function') {
                    window.lanzarPingDesdeTarjeta(
                        el.dataset.target || '',
                        el.dataset.label || '',
                        el.dataset.ip || '',
                        el.dataset.gw || '',
                        el.dataset.dns1 || '',
                        el.dataset.dns2 || ''
                    );
                }
                break;

            case 'confirm-delete-enlace':
                if (typeof window.confirmarEliminarEnlace === 'function') {
                    window.confirmarEliminarEnlace(Number(el.dataset.id), el.dataset.label || '');
                }
                break;

            case 'cambiar-estado-tarea':
                if (typeof window.cambiarEstadoTarea === 'function') {
                    window.cambiarEstadoTarea(Number(el.dataset.id), el.dataset.estado || '');
                }
                break;

            case 'confirm-delete-tarea':
                if (typeof window.confirmarEliminarTarea === 'function') {
                    window.confirmarEliminarTarea(Number(el.dataset.id), el.dataset.titulo || '');
                }
                break;

            case 'abrir-modal-nueva-web':
                if (typeof window.abrirModalNuevaWeb === 'function') {
                    window.abrirModalNuevaWeb(Number(el.dataset.id));
                }
                break;

            case 'select-perfil-boveda':
                if (typeof window.seleccionarPerfilBoveda === 'function') {
                    window.seleccionarPerfilBoveda(el.dataset.perfil || 'all');
                }
                break;

            case 'toggle-pass-web':
                if (typeof window.togglePassVisibility === 'function') {
                    window.togglePassVisibility(el.dataset.target || '', el);
                }
                break;

            case 'copy-pass-web':
                if (typeof window.copiarPassWebSafe === 'function') {
                    window.copiarPassWebSafe(el.dataset.target || '', el);
                }
                break;
        }
    });
})();
