<?php
/**
 * Header genérico para áreas internas con su propio login (hoy: cafetería e
 * insights) — marca + usuario a la izquierda, nav de escritorio + logout a
 * la derecha, colapsado a un menú ☰ en mobile cuando no entra en una fila.
 * También fuerza un reload si el navegador restaura la página desde el
 * bfcache al volver con "atrás" (evita ver datos viejos tras una acción).
 *
 * Uso — la página que incluye este archivo debe definir antes:
 *   $ihBrand        string  Nombre del área, ej: 'Gato Negro', 'Insights del Bot'
 *   $ihLogoutHref   string  URL de logout, ej: '/cafeteriagatonegro/logout'
 * Opcional:
 *   $ihTitle        string  Sufijo tras "Marca · ", ej: 'Comanda' (vacío = sin sufijo)
 *   $ihUserLabel    string  Texto del badge de usuario, ej: 'lechuga · admin' (vacío = sin badge)
 *   $ihNavLinks     array   Links del nav: [['key'=>..,'href'=>..,'label'=>..,'admin'=>bool], ...]
 *   $ihActiveKey    string  'key' del link actual, para no repetirlo en el nav
 *   $ihIsAdmin      bool    Filtra los links marcados 'admin'=>true (default true)
 *
 * Si $ihNavLinks está vacío, no se muestra nav ni botón ☰ (ej. insights, que
 * no tiene más páginas) — solo marca + usuario + logout.
 */

$ihTitle     = $ihTitle     ?? '';
$ihUserLabel = $ihUserLabel ?? '';
$ihNavLinks  = $ihNavLinks  ?? [];
$ihActiveKey = $ihActiveKey ?? '';
$ihIsAdmin   = $ihIsAdmin   ?? true;

$ihVisibleLinks = array_filter($ihNavLinks, function ($link) use ($ihActiveKey, $ihIsAdmin) {
    if (($link['key'] ?? null) === $ihActiveKey) return false;
    if (!empty($link['admin']) && !$ihIsAdmin) return false;
    return true;
});
$ihHasNav = count($ihVisibleLinks) > 0;
?>
    <script>
        // El botón "atrás" del navegador puede restaurar la página anterior desde
        // su caché (bfcache) en vez de volver a pedirla al server — eso deja ver
        // datos viejos (p. ej. después de registrar algo en otra pestaña/página).
        // Si pasó eso, forzamos un reload.
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) window.location.reload();
        });
    </script>
    <header class="bg-teal text-white px-4 sm:px-6 py-3 sm:py-4 shadow relative z-30">
        <div class="flex items-center justify-between gap-3">
            <h1 class="text-lg sm:text-xl font-bold truncate">
                <?php echo htmlspecialchars($ihBrand); ?><?php echo $ihTitle !== '' ? ' · ' . htmlspecialchars($ihTitle) : ''; ?>
            </h1>
            <div class="flex items-center gap-2 sm:gap-4 shrink-0">
                <?php if ($ihUserLabel !== ''): ?>
                    <span class="hidden sm:inline-block text-xs bg-white/15 px-2 py-1 rounded-full"><?php echo htmlspecialchars($ihUserLabel); ?></span>
                <?php endif; ?>
                <?php if ($ihHasNav): ?>
                    <nav class="hidden md:flex items-center gap-4 text-sm">
                        <?php foreach ($ihVisibleLinks as $link): ?>
                            <a href="<?php echo htmlspecialchars($link['href']); ?>" class="hover:underline"><?php echo htmlspecialchars($link['label']); ?></a>
                        <?php endforeach; ?>
                        <a href="<?php echo htmlspecialchars($ihLogoutHref); ?>" class="hover:underline">Salir</a>
                    </nav>
                    <button id="menu-toggle" type="button" class="md:hidden w-9 h-9 rounded-lg bg-white/15 flex items-center justify-center" aria-label="Abrir menú">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                    </button>
                <?php else: ?>
                    <a href="<?php echo htmlspecialchars($ihLogoutHref); ?>" class="text-sm hover:underline">Salir</a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <?php if ($ihHasNav): ?>
    <!-- Menú mobile (☰): el nav de arriba no entra en una fila en celular, así que se colapsa acá -->
    <div id="menu-scrim" class="hidden md:hidden fixed inset-0 bg-slate-900/50 z-40"></div>
    <nav id="mobile-menu" class="md:hidden fixed top-0 left-0 right-0 bg-teal text-white px-4 pt-4 pb-4 -translate-y-full transition-transform duration-200 z-50 shadow-xl">
        <div class="flex items-center justify-between mb-2">
            <?php if ($ihUserLabel !== ''): ?>
                <span class="text-xs bg-white/15 px-2 py-1 rounded-full"><?php echo htmlspecialchars($ihUserLabel); ?></span>
            <?php else: ?>
                <span></span>
            <?php endif; ?>
            <button id="menu-close" type="button" class="w-8 h-8 rounded-lg bg-white/15 flex items-center justify-center" aria-label="Cerrar menú">✕</button>
        </div>
        <?php foreach ($ihVisibleLinks as $link): ?>
            <a href="<?php echo htmlspecialchars($link['href']); ?>" class="block py-3 border-t border-white/15"><?php echo htmlspecialchars($link['label']); ?></a>
        <?php endforeach; ?>
        <a href="<?php echo htmlspecialchars($ihLogoutHref); ?>" class="block py-3 border-t border-white/15 text-red-100">Salir</a>
    </nav>

    <script>
        (function () {
            const toggle = document.getElementById('menu-toggle');
            const close = document.getElementById('menu-close');
            const menu = document.getElementById('mobile-menu');
            const scrim = document.getElementById('menu-scrim');
            function openMenu() { menu.classList.remove('-translate-y-full'); scrim.classList.remove('hidden'); }
            function closeMenu() { menu.classList.add('-translate-y-full'); scrim.classList.add('hidden'); }
            toggle.addEventListener('click', openMenu);
            close.addEventListener('click', closeMenu);
            scrim.addEventListener('click', closeMenu);
        })();
    </script>
    <?php endif; ?>
