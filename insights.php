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

// Fatal shutdown handler: si algo explota (parse error, fatal PHP, timeout),
// lo registramos en el log de insights antes de que el usuario vea el 500.
register_shutdown_function(function () {
    $e = error_get_last();
    if (!$e) return;
    if (!in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
    $dir = __DIR__ . '/logs/insights';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @file_put_contents(
        $dir . '/' . date('Y-m-d') . '.log',
        '[' . date('Y-m-d H:i:s') . "] FATAL {$e['message']} in {$e['file']}:{$e['line']}\n",
        FILE_APPEND | LOCK_EX
    );
});
set_exception_handler(function (\Throwable $e) {
    $dir = __DIR__ . '/logs/insights';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @file_put_contents(
        $dir . '/' . date('Y-m-d') . '.log',
        '[' . date('Y-m-d H:i:s') . "] UNCAUGHT " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n",
        FILE_APPEND | LOCK_EX
    );
    http_response_code(500);
    echo '<pre style="padding:20px;font-family:monospace">Error interno. Detalles registrados en logs/insights/'
       . date('Y-m-d') . ".log</pre>";
});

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
    $loginTitle = 'Insights del Bot';
    $loginSubtitle = 'Dashboard WhatsApp · Hostel Plaza';
    include __DIR__ . '/componentes/login.php';
    exit;
}

/* ============================================================
 * De acá en adelante: sesión válida, renderizar dashboard.
 * ============================================================ */

require_once __DIR__ . '/whatsapp/analytics.php';

/* ---------- logger a archivo (logs/insights/YYYY-MM-DD.log) ---------- */
function hp_insights_log(string $msg): void
{
    $dir  = __DIR__ . '/logs/insights';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $file = $dir . '/' . date('Y-m-d') . '.log';
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/* ---- sync acción (POST): llamar a la pipeline in-process ---- */
$syncMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sync') {
    $user  = (string)($_SESSION['insights_user'] ?? 'unknown');
    $days  = max(1, min(60, (int)($_POST['sync_days'] ?? 7)));
    $to    = date('Y-m-d', strtotime('-1 day'));
    $from  = date('Y-m-d', strtotime("-{$days} days", strtotime($to)));
    $start = microtime(true);
    $buffer = [];
    $logger = function (string $m) use (&$buffer) {
        $buffer[] = $m;
        hp_insights_log("  " . $m);
    };

    hp_insights_log("SYNC START user={$user} range={$from}→{$to} ({$days} días)");

    // Permitimos que un sync largo no muera por time_limit del php-fpm.
    @set_time_limit(180);
    @ini_set('memory_limit', '256M');

    try {
        $cfg = require __DIR__ . '/whatsapp/config.php';
        if (empty($cfg['claude']['api_key'])) {
            throw new RuntimeException('Claude API key vacía — revisá secrets.php (claude_api_key)');
        }
        $res = hpa_sync_range($cfg, $from, $to, $logger);
        $dur = round(microtime(true) - $start, 1);
        $syncMessage = "✅ Sync OK en {$dur}s"
                     . "\n  Rango: {$from} → {$to}"
                     . "\n  Eventos parseados: {$res['events']}"
                     . "\n  Conversaciones únicas: {$res['conversations']}"
                     . "\n  Reusadas del cache: {$res['from_cache']}"
                     . "\n  Analizadas por Claude: {$res['analyzed']}"
                     . "\n  Agregadas/actualizadas en history.jsonl: {$res['added_to_cache']}"
                     . (!empty($buffer) ? "\n\nDetalle:\n  " . implode("\n  ", $buffer) : '');
        hp_insights_log("SYNC OK duration={$dur}s added={$res['added_to_cache']} analyzed={$res['analyzed']}");
    } catch (\Throwable $e) {
        $dur = round(microtime(true) - $start, 1);
        $syncMessage = "❌ ERROR en sync ({$dur}s):\n"
                     . $e->getMessage()
                     . (!empty($buffer) ? "\n\nLogs previos al error:\n  " . implode("\n  ", $buffer) : '');
        hp_insights_log("SYNC FAIL duration={$dur}s msg=" . $e->getMessage());
        hp_insights_log("TRACE: " . $e->getTraceAsString());
    }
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
<link rel="icon" href="/iconwhite.ico" sizes="any">
<script src="https://cdn.tailwindcss.com"></script>
<script>
    tailwind.config = { theme: { extend: { colors: { teal: { DEFAULT: '#1c5457', hover: '#144042' } } } } }
</script>
<style>
/* Estilos propios del reporte (tablas de países/intención/calidad, KPIs, etc.) —
   generados por whatsapp/analytics.php, que también los usa para el mail
   semanal (por eso son CSS simple e inline, no Tailwind). Se dejan tal cual
   dentro de su propia tarjeta más abajo. */
<?= $reportStyles ?>
</style>
</head>
<body class="bg-slate-100 text-slate-900 font-sans">
    <?php
    $ihBrand      = 'Insights del Bot';
    $ihUserLabel  = $username;
    $ihLogoutHref = '/insights?logout=1';
    include __DIR__ . '/componentes/internal_header.php';
    ?>

    <main class="max-w-5xl mx-auto p-4 space-y-4">

        <div class="bg-white rounded-xl shadow p-4">
            <h2 class="text-lg font-bold">Insights del Bot de WhatsApp</h2>
            <p class="text-sm text-slate-500 mt-1">
                Cache: <?php echo $cacheExists
                    ? "{$cacheSize} conversaciones en history.jsonl ({$oldestDate} → {$newestDate})"
                    : '<b>vacío</b> — tocá «Sincronizar» para armar el cache'; ?>
            </p>
        </div>

        <?php if ($syncMessage): ?>
        <pre class="bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-xl p-4 text-xs whitespace-pre-wrap max-h-72 overflow-auto"><?php echo htmlspecialchars($syncMessage); ?></pre>
        <?php endif; ?>

        <div class="bg-white rounded-xl shadow p-4 flex flex-wrap items-end gap-6">
            <form method="get" class="flex flex-wrap items-end gap-3 text-sm">
                <div>
                    <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Desde</label>
                    <input type="date" name="from" value="<?php echo htmlspecialchars($fromDate); ?>" required class="border rounded-lg px-3 py-2">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Hasta</label>
                    <input type="date" name="to" value="<?php echo htmlspecialchars($toDate); ?>" required class="border rounded-lg px-3 py-2">
                </div>
                <button type="submit" class="bg-teal text-white font-bold rounded-lg px-4 py-2 hover:bg-teal-hover transition">Filtrar</button>
            </form>

            <form method="post" class="flex flex-wrap items-end gap-3 text-sm border-l border-slate-200 pl-6"
                  onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Sincronizando…';">
                <input type="hidden" name="action" value="sync">
                <div>
                    <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Sincronizar últimos</label>
                    <div class="flex items-center gap-2">
                        <input type="number" name="sync_days" value="7" min="1" max="60" class="w-20 border rounded-lg px-3 py-2">
                        <span class="text-slate-500">días</span>
                    </div>
                </div>
                <button type="submit" class="bg-emerald-600 text-white font-bold rounded-lg px-4 py-2 hover:bg-emerald-700 transition">Sincronizar ahora</button>
            </form>

            <?php if ($cacheSize): ?>
            <form method="get" class="text-sm">
                <input type="hidden" name="from" value="<?php echo htmlspecialchars($oldestDate); ?>">
                <input type="hidden" name="to" value="<?php echo htmlspecialchars($newestDate); ?>">
                <button type="submit" class="bg-slate-600 text-white font-bold rounded-lg px-4 py-2 hover:bg-slate-700 transition">
                    Ver todo el histórico (<?php echo $oldestDate; ?> → <?php echo $newestDate; ?>)
                </button>
            </form>
            <?php endif; ?>
        </div>

        <?php if (empty($convs)): ?>
        <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl p-4 text-sm">
            <b>No hay conversaciones en el rango seleccionado.</b><br>
            <span class="text-amber-700">Puede ser porque el rango no tiene datos, o porque el cache todavía no procesó
            esos días. Usá el botón «Sincronizar» para procesar los últimos días de logs.</span>
        </div>
        <?php endif; ?>

        <div class="bg-white rounded-xl shadow p-4 md:p-6 overflow-x-auto">
            <?php echo $reportHtml; ?>
        </div>

    </main>
</body>
</html>
