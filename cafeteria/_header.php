<?php
/**
 * Header de Gato Negro (cafetería) — wrapper de componentes/internal_header.php
 * con el nav propio de la cafetería (Comanda/Stock/Insumos/Costos/Reportes/Ventas).
 *
 * La página que incluye este archivo debe definir antes:
 *   $cafeteriaUsername, $cafeteriaRole  (ya vienen de helpers.php)
 *   $cafeteriaTitle   string  Texto después de "Gato Negro · " en el <h1>/<title>
 *   $cafeteriaActive  string  Clave de la página actual, para no repetirla en el nav:
 *                             'comanda' | 'stock' | 'insumos' | 'costos' | 'reportes' | 'ventas'
 * Opcional:
 *   $isAdmin  bool  Si no está definida, se calcula acá.
 */

if (!isset($isAdmin)) {
    $isAdmin = hp_cafeteria_is_admin();
}

$ihBrand      = 'Gato Negro';
$ihTitle      = $cafeteriaTitle;
$ihUserLabel  = $cafeteriaUsername . ' · ' . $cafeteriaRole;
$ihLogoutHref = '/cafeteriagatonegro/logout';
$ihIsAdmin    = $isAdmin;
$ihActiveKey  = $cafeteriaActive;
$ihNavLinks   = [
    ['key' => 'comanda',  'href' => '/cafeteriagatonegro',          'label' => 'Comanda'],
    ['key' => 'stock',    'href' => '/cafeteriagatonegro/stock',    'label' => 'Stock de Productos'],
    ['key' => 'insumos',  'href' => '/cafeteriagatonegro/insumos',  'label' => 'Insumos'],
    ['key' => 'costos',   'href' => '/cafeteriagatonegro/costos',   'label' => 'Costos',   'admin' => true],
    ['key' => 'reportes', 'href' => '/cafeteriagatonegro/reportes', 'label' => 'Reportes', 'admin' => true],
    ['key' => 'ventas',   'href' => '/cafeteriagatonegro/ventas',   'label' => 'Ventas',   'admin' => true],
];

include __DIR__ . '/../componentes/internal_header.php';
