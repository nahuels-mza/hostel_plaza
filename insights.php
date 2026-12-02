<?php
/**
 * Insights del bot de WhatsApp — dashboard web.
 *
 * Requiere sesión admin (misma auth que admin.php — set en login.php).
 * Lee logs/analytics/history.jsonl (cache generado por whatsapp/analytics.php)
 * y renderiza el mismo HTML que el script, pero con un selector de fechas.
 *
 * URL pública (producción): https://hostelplaza.com.ar/insights
 * (el .htaccess ya strippea .php; sino: /insights.php)
 *
 * Opcional: botón "Sincronizar últimos N días" que dispara analytics.php por
 * shell_exec para traer datos nuevos del cache.
 */

session_start();
if (empty($_SESSION['admin_logged_in'])) {
    header('Location: login.php');
    exit;
}

// Silenciar deprecation warnings de curl_close en PHP 8.5+
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

// Carga el script de analytics como librería (no se ejecuta el main en web)
require_once __DIR__ . '/whatsapp/analytics.php';

/* ---- sync acción (POST): llamar al script para procesar días nuevos ---- */
$syncMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sync') {
    $days   = max(1, min(60, (int)($_POST['sync_days'] ?? 7)));
    $to     = date('Y-m-d', strtotime('-1 day'));
    $from   = date('Y-m-d', strtotime("-{$days} days", strtotime($to)));
    // Ejecutar en foreground (bloqueante). Si el usuario pide muchos días la
    // página va a tardar — está bien porque ve el resultado al refrescar.
    $cmd = sprintf(
        'php %s %s %s --no-mail 2>&1',
        escapeshellarg(__DIR__ . '/whatsapp/analytics.php'),
        escapeshellarg($from),
        escapeshellarg($to)
    );
    $out = shell_exec($cmd);
    $syncMessage = "Sync {$from} → {$to} ejecutado.\n" . trim((string)$out);
}

/* ---- rango seleccionado (GET): default último mes ---- */
$fromDate = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$toDate   = $_GET['to']   ?? date('Y-m-d', strtotime('-1 day'));

/* ---- cargar cache y filtrar ---- */
$cachePath = __DIR__ . '/logs/analytics/history.jsonl';
$cacheExists = is_file($cachePath);
$cache       = $cacheExists ? hpa_cache_load() : [];
$cacheSize   = count($cache);
$oldestDate  = $cacheSize
    ? substr(min(array_column($cache, 'first_ts')), 0, 10)
    : date('Y-m-d');
$newestDate  = $cacheSize
    ? substr(max(array_column($cache, 'first_ts')), 0, 10)
    : date('Y-m-d');

$q = hpa_cache_query($fromDate, $toDate);
$convs    = $q['convs'];
$semantic = $q['semantic'];
$agg      = hpa_aggregate($convs, $semantic);

/* ---- HTML del rango (reutilizamos la función de analytics.php) ---- */
$reportHtml = hpa_render_html($fromDate, $toDate, $convs, $semantic, $agg);

// Extraigo estilos (en el <head>) y body por separado para incrustar en esta
// página con su propio chrome.
$reportStyles = '';
if (preg_match('#<style>(.*?)</style>#s', $reportHtml, $m)) {
    $reportStyles = $m[1];
}
if (preg_match('#<body[^>]*>(.*)</body>#s', $reportHtml, $m)) {
    $reportHtml = $m[1];
}
// Limpio el <h1>+<p> inicial del body (ya tenemos chrome arriba)
$reportHtml = preg_replace('#<h1>.*?</h1>\s*<p>.*?</p>\s*#s', '', $reportHtml, 1);
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Insights · Bot WhatsApp · Hostel Plaza</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
<?= $reportStyles ?>

/* chrome de la página */
body{max-width:1100px}
.chrome{background:#fff;border:1px solid #e3e5e8;border-radius:10px;padding:14px 18px;margin:10px 0 18px}
.chrome h1{margin:0;font-size:20px}
.chrome .meta{color:#666;font-size:12px;margin-top:2px}
.toolbar{display:flex;flex-wrap:wrap;gap:16px;align-items:end;margin:10px 0 18px}
.toolbar form{display:flex;gap:10px;align-items:end}
.toolbar label{display:block;font-size:12px;color:#555;margin-bottom:3px}
.toolbar input[type=date],.toolbar input[type=number]{padding:5px 8px;border:1px solid #ccc;border-radius:5px;font-size:14px}
.toolbar button{padding:6px 14px;border:0;background:#2962ff;color:#fff;border-radius:5px;font-size:13px;cursor:pointer}
.toolbar button:hover{background:#174bcc}
.toolbar .sync button{background:#4caf50}
.toolbar .sync button:hover{background:#3b8d40}
.toolbar .sync{border-left:1px solid #ddd;padding-left:16px}
.flash{background:#e8f5e9;border-left:3px solid #4caf50;padding:10px 14px;margin:10px 0;border-radius:4px;white-space:pre-wrap;font:12px/1.4 monospace}
.empty{background:#fff8e1;border-left:3px solid #ffb300;padding:14px 18px;border-radius:4px;margin:14px 0}
.topbar{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px}
.topbar a{color:#555;font-size:13px;text-decoration:none}
.topbar a:hover{color:#2962ff}
</style>
</head>
<body>

<div class="topbar">
  <div></div>
  <div>
    <a href="admin.php">← Volver al admin</a> &nbsp;|&nbsp;
    <a href="logout.php">Cerrar sesión</a>
  </div>
</div>

<div class="chrome">
  <h1>Insights del Bot de WhatsApp</h1>
  <div class="meta">
    Cache: <?= $cacheExists ? "{$cacheSize} conversaciones en history.jsonl" : "<b>vacío</b> — tocá «Sincronizar» para armar el cache" ?>
  </div>
</div>

<?php if ($syncMessage): ?>
<pre class="flash"><?= htmlspecialchars($syncMessage) ?></pre>
<?php endif; ?>

<div class="toolbar">
  <form method="get">
    <div>
      <label>Desde</label>
      <input type="date" name="from" value="<?= htmlspecialchars($fromDate) ?>" required>
    </div>
    <div>
      <label>Hasta</label>
      <input type="date" name="to"   value="<?= htmlspecialchars($toDate) ?>" required>
    </div>
    <div><button type="submit">Filtrar</button></div>
  </form>

  <form method="post" class="sync" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Sincronizando…';">
    <input type="hidden" name="action" value="sync">
    <div>
      <label>Sincronizar últimos</label>
      <input type="number" name="sync_days" value="7" min="1" max="60" style="width:70px"> días
    </div>
    <div><button type="submit">Sincronizar ahora</button></div>
  </form>

  <form method="get">
    <input type="hidden" name="from" value="<?= htmlspecialchars($oldestDate) ?>">
    <input type="hidden" name="to"   value="<?= htmlspecialchars($newestDate) ?>">
    <div><button type="submit" style="background:#555">Ver todo el histórico (<?= $oldestDate ?> → <?= $newestDate ?>)</button></div>
  </form>
</div>

<?php if (empty($convs)): ?>
<div class="empty">
  <b>No hay conversaciones en el rango seleccionado.</b><br>
  <small>Esto puede ser porque (a) el rango no tiene datos, o (b) el cache
  todavía no procesó esos días. Usá el botón «Sincronizar» para procesar los
  últimos días de logs.</small>
</div>
<?php endif; ?>

<?= $reportHtml ?>

</body>
</html>
