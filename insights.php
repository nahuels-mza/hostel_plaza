<?php
/**
 * Insights del bot de WhatsApp — dashboard web.
 *
 * Auth: usuario/pass propios, independientes de admin/staff/cafeteria,
 * cargados desde /storagedir/secrets.php (producción) o
 * do_not_upload/secrets.php (localhost), mismo patrón que cafetería.
 *
 * Secrets requeridos:
 *   'insights_user' => 'usuario',
 *   'insights_pass' => 'contraseña',
 *
 * URL pública: https://hostelplaza.com.ar/insights (el .htaccess strippea .php)
 *
 * Lee logs/analytics/history.jsonl (generado por whatsapp/analytics.php) y
 * renderiza el reporte con un selector de fechas. Botón "Sincronizar" dispara
 * analytics.php por shell_exec para traer datos nuevos del cache.
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function hp_insights_secrets(): array
{
    require_once __DIR__ . '/dev_env.php';
    $path = hp_secrets_path(__DIR__);
    return is_file($path) ? (require $path) : [];
}

/* ---- logout ---- */
if (isset($_GET['logout'])) {
    unset($_SESSION['insights_logged_in'], $_SESSION['insights_user']);
    header('Location: /insights');
    exit;
}

/* ---- login POST ---- */
$loginError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    $secrets = hp_insights_secrets();
    $validUser = (string)($secrets['insights_user'] ?? '');
    $validPass = (string)($secrets['insights_pass'] ?? '');
    $u = trim((string)($_POST['username'] ?? ''));
    $p = (string)($_POST['password'] ?? '');

    if ($validUser === '' || $validPass === '') {
        $loginError = 'Secrets no configurados (insights_user / insights_pass en secrets.php).';
    } elseif (hash_equals($validUser, $u) && hash_equals($validPass, $p)) {
        $_SESSION['insights_logged_in'] = true;
        $_SESSION['insights_user']      = $u;
        header('Location: /insights');
        exit;
    } else {
        $loginError = 'Usuario o contraseña incorrectos.';
    }
}

/* ---- gate: si no está logeado, renderizar login y cortar ---- */
if (empty($_SESSION['insights_logged_in'])) {
    ?>
    <!doctype html>
    <html lang="es">
    <head>
      <meta charset="utf-8">
      <title>Insights · Login</title>
      <meta name="viewport" content="width=device-width,initial-scale=1">
      <style>
        body{font:14px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;background:#f5f6f8;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
        .box{background:#fff;padding:28px 32px;border-radius:12px;box-shadow:0 2px 16px rgba(0,0,0,.08);width:300px}
        h1{font-size:18px;margin:0 0 6px;color:#222}
        .sub{color:#777;font-size:12px;margin-bottom:20px}
        label{display:block;font-size:11px;font-weight:600;color:#666;text-transform:uppercase;margin-bottom:4px}
        input{width:100%;padding:8px 10px;border:1px solid #ccc;border-radius:5px;margin-bottom:12px;font-size:14px;box-sizing:border-box}
        button{width:100%;padding:10px;border:0;background:#2962ff;color:#fff;border-radius:5px;font-size:14px;cursor:pointer;font-weight:600}
        button:hover{background:#174bcc}
        .err{background:#ffebee;color:#c62828;padding:8px 10px;border-radius:5px;margin-bottom:12px;font-size:12px}
      </style>
    </head>
    <body>
      <form class="box" method="post">
        <h1>Insights del Bot</h1>
        <div class="sub">Dashboard WhatsApp · Hostel Plaza</div>
        <?php if ($loginError): ?><div class="err"><?= htmlspecialchars($loginError) ?></div><?php endif; ?>
        <input type="hidden" name="action" value="login">
        <label>Usuario</label>
        <input type="text" name="username" required autofocus>
        <label>Contraseña</label>
        <input type="password" name="password" required>
        <button type="submit">Ingresar</button>
      </form>
    </body>
    </html>
    <?php
    exit;
}

/* ============================================================
 * De acá en adelante: sesión válida, renderizar dashboard.
 * ============================================================ */

require_once __DIR__ . '/whatsapp/analytics.php';

/* ---- sync acción (POST): llamar al script para procesar días nuevos ---- */
$syncMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sync') {
    $days = max(1, min(60, (int)($_POST['sync_days'] ?? 7)));
    $to   = date('Y-m-d', strtotime('-1 day'));
    $from = date('Y-m-d', strtotime("-{$days} days", strtotime($to)));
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
$cachePath   = __DIR__ . '/logs/analytics/history.jsonl';
$cacheExists = is_file($cachePath);
$cache       = $cacheExists ? hpa_cache_load() : [];
$cacheSize   = count($cache);
$oldestDate  = $cacheSize ? substr(min(array_column($cache, 'first_ts')), 0, 10) : date('Y-m-d');
$newestDate  = $cacheSize ? substr(max(array_column($cache, 'first_ts')), 0, 10) : date('Y-m-d');

$q        = hpa_cache_query($fromDate, $toDate);
$convs    = $q['convs'];
$semantic = $q['semantic'];
$agg      = hpa_aggregate($convs, $semantic);

/* ---- HTML del rango (reutilizamos la función) ---- */
$reportHtml   = hpa_render_html($fromDate, $toDate, $convs, $semantic, $agg);
$reportStyles = '';
if (preg_match('#<style>(.*?)</style>#s', $reportHtml, $m)) $reportStyles = $m[1];
if (preg_match('#<body[^>]*>(.*)</body>#s', $reportHtml, $m)) $reportHtml = $m[1];
$reportHtml = preg_replace('#<h1>.*?</h1>\s*<p>.*?</p>\s*#s', '', $reportHtml, 1);

$username = (string)($_SESSION['insights_user'] ?? '');
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Insights · Bot WhatsApp · Hostel Plaza</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
<?= $reportStyles ?>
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
.flash{background:#e8f5e9;border-left:3px solid #4caf50;padding:10px 14px;margin:10px 0;border-radius:4px;white-space:pre-wrap;font:12px/1.4 monospace;max-height:280px;overflow:auto}
.empty{background:#fff8e1;border-left:3px solid #ffb300;padding:14px 18px;border-radius:4px;margin:14px 0}
.topbar{display:flex;justify-content:space-between;align-items:center;margin:8px 0 0}
.topbar a{color:#555;font-size:13px;text-decoration:none}
.topbar a:hover{color:#2962ff}
</style>
</head>
<body>

<div class="topbar">
  <div></div>
  <div>👤 <?= htmlspecialchars($username) ?> &nbsp;·&nbsp; <a href="/insights?logout=1">Cerrar sesión</a></div>
</div>

<div class="chrome">
  <h1>Insights del Bot de WhatsApp</h1>
  <div class="meta">
    Cache: <?= $cacheExists ? "{$cacheSize} conversaciones en history.jsonl ({$oldestDate} → {$newestDate})" : "<b>vacío</b> — tocá «Sincronizar» para armar el cache" ?>
  </div>
</div>

<?php if ($syncMessage): ?>
<pre class="flash"><?= htmlspecialchars($syncMessage) ?></pre>
<?php endif; ?>

<div class="toolbar">
  <form method="get">
    <div><label>Desde</label><input type="date" name="from" value="<?= htmlspecialchars($fromDate) ?>" required></div>
    <div><label>Hasta</label><input type="date" name="to"   value="<?= htmlspecialchars($toDate) ?>" required></div>
    <div><button type="submit">Filtrar</button></div>
  </form>

  <form method="post" class="sync" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Sincronizando…';">
    <input type="hidden" name="action" value="sync">
    <div><label>Sincronizar últimos</label><input type="number" name="sync_days" value="7" min="1" max="60" style="width:70px"> días</div>
    <div><button type="submit">Sincronizar ahora</button></div>
  </form>

  <?php if ($cacheSize): ?>
  <form method="get">
    <input type="hidden" name="from" value="<?= htmlspecialchars($oldestDate) ?>">
    <input type="hidden" name="to"   value="<?= htmlspecialchars($newestDate) ?>">
    <div><button type="submit" style="background:#555">Ver todo el histórico (<?= $oldestDate ?> → <?= $newestDate ?>)</button></div>
  </form>
  <?php endif; ?>
</div>

<?php if (empty($convs)): ?>
<div class="empty">
  <b>No hay conversaciones en el rango seleccionado.</b><br>
  <small>Puede ser porque el rango no tiene datos, o porque el cache todavía no procesó
  esos días. Usá el botón «Sincronizar» para procesar los últimos días de logs.</small>
</div>
<?php endif; ?>

<?= $reportHtml ?>

</body>
</html>
