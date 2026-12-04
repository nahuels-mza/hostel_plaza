<?php
/**
 * Report semanal de analytics del bot de WhatsApp.
 *
 * Qué hace:
 *   1. Parsea los logs de /logs/whatsapp/YYYY-MM-DD.log del rango pedido.
 *   2. Calcula métricas deterministas (país por prefijo, msgs, HP-XXXX creados,
 *      intenciones por botones, tokens, costo).
 *   3. Llama a Claude 1 sola vez con el bloque de conversaciones agrupadas
 *      para análisis semántico (intent, outcome, calidad, red flags, topics).
 *   4. Renderiza HTML con tablas de la sección "Granularidad" de Requeriments.md.
 *   5. Guarda el HTML en /logs/analytics/YYYY-MM-DD.html y lo manda por email
 *      a administracion@hostelplaza.com.ar.
 *
 * Uso:
 *   php whatsapp/analytics.php                      # últimos 7 días (hasta ayer)
 *   php whatsapp/analytics.php FROM TO              # rango custom, YYYY-MM-DD
 *   php whatsapp/analytics.php FROM TO --no-mail    # solo HTML, no manda email
 *   php whatsapp/analytics.php --history            # render HTML con TODO lo cacheado
 *   php whatsapp/analytics.php FROM TO --cache-only # filtra cache, no llama a Claude
 *
 * Cache persistente: logs/analytics/history.jsonl
 *   Una línea JSON por conversación con métricas + análisis semántico. El cron
 *   solo analiza las conversaciones NUEVAS (que no estén ya en el cache,
 *   keyed por phone+first_ts). Para re-renderizar un rango histórico se filtra
 *   desde ahí sin volver a llamar a Claude.
 *
 * Cron sugerido (cada lunes a las 9 Arg):
 *   0 9 * * MON php /path/to/whatsapp/analytics.php >> /path/to/logs/analytics/cron.log 2>&1
 */

// Silenciar deprecations (curl_close noop en PHP 8.5) para que el log del cron
// quede limpio. Warnings reales siguen apareciendo.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require_once __DIR__ . '/claude_client.php';

$cfg = require __DIR__ . '/config.php';

/* ---------- utils ---------- */

function hpa_log(string $msg): void { echo "[" . date('H:i:s') . "] {$msg}\n"; }

function hpa_country_from_phone(string $phone): array
{
    // Normaliza (sin +, sin espacios, sin guiones)
    $p = preg_replace('/[^0-9]/', '', $phone);
    // Prefijos comunes. Mantener lista ordenada por longitud de prefijo (más largos primero).
    $map = [
        '598'  => ['UY', 'Uruguay'],
        '595'  => ['PY', 'Paraguay'],
        '593'  => ['EC', 'Ecuador'],
        '591'  => ['BO', 'Bolivia'],
        '569'  => ['CL', 'Chile'],
        '58'   => ['VE', 'Venezuela'],
        '57'   => ['CO', 'Colombia'],
        '56'   => ['CL', 'Chile'],
        '55'   => ['BR', 'Brasil'],
        '54'   => ['AR', 'Argentina'],
        '52'   => ['MX', 'México'],
        '51'   => ['PE', 'Perú'],
        '506'  => ['CR', 'Costa Rica'],
        '507'  => ['PA', 'Panamá'],
        '502'  => ['GT', 'Guatemala'],
        '49'   => ['DE', 'Alemania'],
        '44'   => ['GB', 'Reino Unido'],
        '39'   => ['IT', 'Italia'],
        '34'   => ['ES', 'España'],
        '33'   => ['FR', 'Francia'],
        '31'   => ['NL', 'Países Bajos'],
        '1'    => ['US', 'Estados Unidos / Canadá'],
    ];
    // Probar prefijos de 3, 2 y 1 dígitos
    foreach ([3, 2, 1] as $len) {
        $prefix = substr($p, 0, $len);
        if (isset($map[$prefix])) return $map[$prefix];
    }
    return ['??', 'Desconocido'];
}

/* ---------- parseo de logs ---------- */

/**
 * Devuelve array de eventos: [{ts, type, phone?, text?, raw}, ...]
 */
function hpa_parse_log_file(string $path): array
{
    if (!is_file($path)) return [];
    $events = [];
    $fh = fopen($path, 'r');
    while (($line = fgets($fh)) !== false) {
        if (!preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]\s(.*)$/s', $line, $m)) continue;
        $ts  = $m[1];
        $msg = rtrim($m[2]);

        $ev = ['ts' => $ts, 'raw' => $msg, 'type' => 'other'];

        if (preg_match('/^IN\s+<(\d+)>(?:\s+\[type=(\w+)\])?\s*:?\s*(.*)$/s', $msg, $mm)) {
            $ev['type']     = 'in';
            $ev['phone']    = $mm[1];
            $ev['subtype']  = $mm[2] ?? 'text';
            $ev['text']     = $mm[3] ?? '';
        } elseif (preg_match('/^OUT\s+<(\d+)>:\s*(.*)$/s', $msg, $mm)) {
            $ev['type']  = 'out';
            $ev['phone'] = $mm[1];
            $ev['text']  = $mm[2];
        } elseif (preg_match('/^tool_use\s+(\w+)\s+input=(.+?)\s+\|\s+out=?(.*)$/s', $msg, $mm)) {
            $ev['type']  = 'tool';
            $ev['tool']  = $mm[1];
            $ev['input'] = $mm[2];
            $ev['out']   = $mm[3];
        } elseif (preg_match('/^claude turn=(\d+) stop=(\S+) blocks=\[([^\]]*)\] in_tok=(\d+) out_tok=(\d+)(?: cache_create=(\d+) cache_read=(\d+))?/', $msg, $mm)) {
            $ev['type']       = 'claude';
            $ev['turn']       = (int)$mm[1];
            $ev['stop']       = $mm[2];
            $ev['blocks']     = $mm[3];
            $ev['in_tok']     = (int)$mm[4];
            $ev['out_tok']    = (int)$mm[5];
            $ev['cache_create'] = (int)($mm[6] ?? 0);
            $ev['cache_read']   = (int)($mm[7] ?? 0);
        } elseif (preg_match('/^Claude error:/', $msg)) {
            $ev['type'] = 'error';
        } elseif (preg_match('/^Auto-reset de (\d+)/', $msg, $mm)) {
            $ev['type']  = 'reset';
            $ev['phone'] = $mm[1];
        } elseif (preg_match('/^assistance_offer\s+(OK|FAIL)\s+a\s+\+?(\d+)/', $msg, $mm)) {
            $ev['type']  = 'assistance_offer';
            $ev['phone'] = $mm[2];
            $ev['ok']    = $mm[1] === 'OK';
        }

        $events[] = $ev;
    }
    fclose($fh);
    return $events;
}

/**
 * Agrupa eventos por número de teléfono y devuelve conversations[].
 */
function hpa_group_by_phone(array $events): array
{
    $byPhone = [];
    foreach ($events as $e) {
        if (empty($e['phone'])) continue;
        $p = $e['phone'];
        if (!isset($byPhone[$p])) {
            $byPhone[$p] = [
                'phone'          => $p,
                'country'        => hpa_country_from_phone($p),
                'first_ts'       => $e['ts'],
                'last_ts'        => $e['ts'],
                'events'         => [],
                'msgs_in'        => 0,
                'msgs_out'       => 0,
                'resets'         => 0,
                'tools'          => [],
                'in_tok'         => 0,
                'out_tok'        => 0,
                'cache_create'   => 0,
                'cache_read'     => 0,
                'errors'         => 0,
                'assist_offers'  => 0,
                'btn_clicks'     => [],
                'hp_codes'       => [],
                'bd_reservations'=> 0,
            ];
        }
        $byPhone[$p]['events'][] = $e;
        $byPhone[$p]['last_ts']  = $e['ts'];

        switch ($e['type']) {
            case 'in':
                $byPhone[$p]['msgs_in']++;
                // Detectar clicks de botones
                if (!empty($e['text']) && preg_match('/\[BTN:(\w+)\]/', $e['text'], $bm)) {
                    $byPhone[$p]['btn_clicks'][] = $bm[1];
                }
                break;
            case 'out':
                $byPhone[$p]['msgs_out']++;
                // Detectar códigos HP-XXXX que el bot confirma
                if (preg_match_all('/\b(HP-\d{2,4}-?[A-Z0-9]{3,8})\b/', $e['text'] ?? '', $hm)) {
                    foreach ($hm[1] as $code) $byPhone[$p]['hp_codes'][$code] = true;
                }
                break;
            case 'tool':
                $byPhone[$p]['tools'][$e['tool']] = ($byPhone[$p]['tools'][$e['tool']] ?? 0) + 1;
                if ($e['tool'] === 'create_bananadesk_reservation') {
                    if (str_contains($e['out'], '"ok":true')) $byPhone[$p]['bd_reservations']++;
                }
                break;
            case 'claude':
                $byPhone[$p]['in_tok']       += $e['in_tok'];
                $byPhone[$p]['out_tok']      += $e['out_tok'];
                $byPhone[$p]['cache_create'] += $e['cache_create'];
                $byPhone[$p]['cache_read']   += $e['cache_read'];
                break;
            case 'error':
                $byPhone[$p]['errors']++;
                break;
            case 'reset':
                $byPhone[$p]['resets']++;
                break;
            case 'assistance_offer':
                $byPhone[$p]['assist_offers']++;
                break;
        }
    }
    // Finalizar
    foreach ($byPhone as &$c) {
        $c['hp_codes']       = array_keys($c['hp_codes']);
        $c['btn_clicks']     = array_values($c['btn_clicks']);
        $c['duration_min']   = round((strtotime($c['last_ts']) - strtotime($c['first_ts'])) / 60);
        $c['repeated_out']   = hpa_count_repeated_outs($c['events']);
    }
    return array_values($byPhone);
}

/**
 * Cuenta pares de mensajes OUT consecutivos del bot con similaridad alta
 * (bot haciendo la misma pregunta dos veces seguidas).
 */
function hpa_count_repeated_outs(array $events): int
{
    $outs = array_values(array_filter($events, fn($e) => $e['type'] === 'out'));
    $rep = 0;
    for ($i = 1; $i < count($outs); $i++) {
        $a = mb_strtolower(trim($outs[$i-1]['text'] ?? ''));
        $b = mb_strtolower(trim($outs[$i]['text']   ?? ''));
        if ($a === '' || $b === '') continue;
        similar_text($a, $b, $pct);
        if ($pct > 75) $rep++;
    }
    return $rep;
}

/**
 * Construye el transcript legible de una conversación para mandar a Claude.
 */
function hpa_transcript(array $conv, int $maxChars = 3500): string
{
    $lines = [];
    foreach ($conv['events'] as $e) {
        if ($e['type'] === 'in')  $lines[] = "HUESPED: " . mb_substr(trim($e['text'] ?? ''), 0, 300);
        if ($e['type'] === 'out') $lines[] = "BOT: "     . mb_substr(trim($e['text'] ?? ''), 0, 300);
        if ($e['type'] === 'tool') $lines[] = "[tool: {$e['tool']}]";
    }
    $out = implode("\n", $lines);
    if (mb_strlen($out) > $maxChars) {
        $out = mb_substr($out, 0, $maxChars) . "\n[…truncado]";
    }
    return $out;
}

/* ---------- Claude semantic analysis ---------- */

/**
 * Si vienen muchas conversaciones, partimos en batches para no exceder max_tokens
 * ni el timeout. Devuelve un resultado consolidado. Si falla un batch, los que
 * sí funcionaron igual se incluyen.
 */
function hpa_semantic_analysis(array $cfg, array $conversations, int $batchSize = 25): array
{
    if (empty($conversations)) return ['items' => [], 'summary' => null];

    if (count($conversations) > $batchSize) {
        hpa_log("Batching: " . count($conversations) . " convs en grupos de {$batchSize}");
        $allItems = [];
        $allInsights = [];
        $allRecos = [];
        $totalIn = 0; $totalOut = 0;
        foreach (array_chunk($conversations, $batchSize) as $i => $chunk) {
            hpa_log("  batch " . ($i+1) . "/" . (int)ceil(count($conversations)/$batchSize) . " (" . count($chunk) . " convs)");
            $r = hpa_semantic_one_batch($cfg, $chunk);
            foreach ($r['items'] ?? [] as $k => $v) $allItems[$k] = $v;
            if (!empty($r['summary']['key_insights']))   array_push($allInsights, ...$r['summary']['key_insights']);
            if (!empty($r['summary']['recommendations']))array_push($allRecos,    ...$r['summary']['recommendations']);
            $totalIn  += (int)($r['usage']['input_tokens']  ?? 0);
            $totalOut += (int)($r['usage']['output_tokens'] ?? 0);
        }
        hpa_log("Totales Claude: in_tok={$totalIn} out_tok={$totalOut}");
        return [
            'items'   => $allItems,
            'summary' => ['key_insights' => $allInsights, 'recommendations' => $allRecos],
            'usage'   => ['input_tokens' => $totalIn, 'output_tokens' => $totalOut],
        ];
    }
    return hpa_semantic_one_batch($cfg, $conversations);
}

function hpa_semantic_one_batch(array $cfg, array $conversations): array
{
    if (empty($conversations)) return ['items' => [], 'summary' => null];

    $items = [];
    foreach ($conversations as $c) {
        $items[] = [
            'phone'     => $c['phone'],
            'country'   => $c['country'][1],
            'messages'  => $c['msgs_in'] + $c['msgs_out'],
            'transcript'=> hpa_transcript($c),
        ];
    }

    $system = <<<SYS
Sos analista de calidad de atención al cliente de un hostel (Hostel Plaza, Mendoza AR).
Analizás conversaciones entre huéspedes y un bot de WhatsApp. Para cada una
clasificás intención, resultado y calidad. Al final, un resumen con insights.

Devolvé solo JSON con esta forma exacta:
{
  "conversations": [
    {
      "phone": "...",
      "intent": "reservation" | "info" | "existing_booking" | "complaint" | "work" | "group" | "other",
      "entry_point": "fork_shown" | "bypass_reserve" | "bypass_info" | "bypass_lookup" | "nontext_fallback" | "unknown",
      "outcome": "reserved_via_bot" | "reserved_via_web" | "info_satisfied" | "info_then_reserved" | "info_then_abandoned" | "physical_issue_escalated" | "abandoned" | "escalated_to_human" | "unclear",
      "quality": "excellent" | "good" | "acceptable" | "poor",
      "confused": true | false,
      "detour_count": 0 | 1 | 2 | ...,
      "topics": ["clima", "precios", ...],
      "red_flags": ["queja", "bot confundido", ...],
      "notes": "una línea máx"
    }
  ],
  "summary": {
    "key_insights": ["punto 1", "punto 2", ...],
    "recommendations": ["mejora sugerida 1", ...]
  }
}

Guía para los nuevos campos:

- `entry_point`: cómo arrancó la conversación.
  · "fork_shown" = el bot mostró los 3 botones (🛏/ℹ️/📋) porque el huésped mandó
    saludo puro. Mirá en el transcript si aparece el texto "¿En qué te puedo
    ayudar?" + "FORK_RESERVE/INFO/LOOKUP" en los siguientes mensajes.
  · "bypass_reserve/info/lookup" = el primer mensaje del huésped tenía intención
    clara y el bot fue directo al flujo correspondiente sin mostrar el fork.
  · "nontext_fallback" = el huésped mandó sticker/imagen/audio; el bot respondió
    con el mensaje de fallback + fork.
  · "unknown" si no podés determinar.

- `detour_count`: cuántas veces el huésped interrumpió un flujo (ej. estaba
  reservando y preguntó "¿cómo es la cocina?"). 0 si no hubo detours.

- `outcome` extendido:
  · "info_then_reserved" = el huésped entró por info y terminó reservando (success
    del cross-sell).
  · "info_then_abandoned" = entró por info y no reservó.
  · "physical_issue_escalated" = problema físico (no puede entrar, perdió llave,
    llega tarde) → bot derivó al admin.

Idioma: todo en español. Sé estricto con la calidad: "excellent" solo si el bot
resolvió sin repetirse y sin fricción. "poor" si confundió al huésped o lo hizo
esperar. Topics y red_flags en minúsculas, cortos (1-3 palabras).

Compatibilidad con cache viejo: si una conversación era parte del diseño anterior
(sin fork, con link como default), igual completá los campos nuevos con lo que
puedas inferir. Si no, usá "unknown" para entry_point y 0 para detour_count.

CRÍTICO:
- Devolvé el "phone" EXACTAMENTE como lo pasé (solo los dígitos, sin "+", sin
  espacios, sin guiones). Si no respetás esto, se pierde el matcheo.
- Incluí UNA entrada por cada conversación del input. Si no podés clasificar
  alguna (muy corta o muda), igual devolvela con intent="other" y notes="sin
  material suficiente".
- Respondé SOLO con el JSON, sin texto antes o después, sin ```markdown fences```.
SYS;

    $userPayload = "Analizá estas conversaciones:\n\n" . json_encode($items, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

    hpa_log("Enviando " . count($items) . " conversaciones a Claude…");

    // Subimos max_tokens: 32 convs × ~200 tokens de JSON + summary = ~7-8k.
    // El default del bot es 1024 → truncaba la respuesta.
    $cfgAnalytics = $cfg;
    $cfgAnalytics['claude']['max_tokens'] = 16000;

    $messages = [['role' => 'user', 'content' => $userPayload]];
    $res = claude_call($cfgAnalytics, $messages, [], $system);
    if (!$res['ok']) {
        hpa_log("Claude FAIL: " . json_encode($res));
        return ['items' => [], 'summary' => null, 'error' => $res];
    }

    // Diagnóstico: stop_reason + tokens
    $stop  = $res['data']['stop_reason']  ?? '?';
    $usage = $res['data']['usage'] ?? [];
    hpa_log("Claude stop={$stop} in_tok=" . ($usage['input_tokens'] ?? '?') . " out_tok=" . ($usage['output_tokens'] ?? '?'));
    if ($stop === 'max_tokens') {
        hpa_log("⚠️ Respuesta truncada por max_tokens — subir el límite.");
    }

    // Extraer texto
    $text = '';
    foreach ($res['data']['content'] ?? [] as $b) {
        if (($b['type'] ?? '') === 'text') $text .= $b['text'];
    }
    hpa_log("Claude respondió " . strlen($text) . " chars. Primeros 200: " . substr($text, 0, 200));

    // Guardamos la raw para debug si falla el parse
    $debugFile = __DIR__ . '/cache/analytics_last_response.txt';
    @file_put_contents($debugFile, $text);

    // Parsing: primero intentamos JSON crudo (Claude ya sabe que no debe meter
    // fences). Si falla, buscamos el primer bloque entre llaves balanceadas.
    $parsed = json_decode(trim($text), true);
    if (!is_array($parsed)) {
        // Strip markdown fences si vinieron igual
        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($text));
        $parsed = json_decode(trim($clean), true);
    }
    if (!is_array($parsed)) {
        // Último recurso: buscar el bloque JSON más grande
        if (preg_match('/\{[\s\S]*\}/', $text, $jm)) {
            $parsed = json_decode($jm[0], true);
        }
    }
    if (!is_array($parsed)) {
        hpa_log("Claude: JSON inválido. Raw guardado en {$debugFile}");
        return ['items' => [], 'summary' => null, 'raw' => $text];
    }

    // Indexar por phone — normalizamos a solo dígitos para que no falle
    // porque Claude devuelva "+549..." vs "549..." vs "+54 9 ...".
    $byPhone = [];
    foreach ($parsed['conversations'] ?? [] as $row) {
        $raw = (string)($row['phone'] ?? '');
        if ($raw === '') continue;
        $key = preg_replace('/[^0-9]/', '', $raw);
        if ($key !== '') $byPhone[$key] = $row;
    }

    // Reportar cobertura (cuántas conversaciones del input quedaron con análisis)
    $expected = count($conversations);
    $matched  = 0;
    foreach ($conversations as $c) {
        if (isset($byPhone[$c['phone']])) $matched++;
    }
    hpa_log("Semantic coverage: {$matched}/{$expected} conversaciones con análisis de Claude");

    return [
        'items'    => $byPhone,
        'summary'  => $parsed['summary'] ?? null,
        'usage'    => $res['data']['usage'] ?? [],
    ];
}

/* ---------- agregados ---------- */

function hpa_aggregate(array $convs, array $semantic): array
{
    $byCountry = [];
    $byIntent  = [];
    $byOutcome = [];
    $byQuality = [];
    $totals = [
        'convs' => count($convs), 'msgs_in' => 0, 'msgs_out' => 0,
        'in_tok' => 0, 'out_tok' => 0, 'cache_create' => 0, 'cache_read' => 0,
        'bd_reservations' => 0, 'hp_codes_total' => 0, 'errors' => 0,
        'assist_offers' => 0, 'assist_yes' => 0, 'assist_no' => 0,
        'confirm_yes' => 0, 'confirm_no' => 0, 'repeated_outs' => 0,
    ];
    foreach ($convs as $c) {
        $countryName = $c['country'][1];
        $byCountry[$countryName] = ($byCountry[$countryName] ?? 0) + 1;
        $totals['msgs_in']  += $c['msgs_in'];
        $totals['msgs_out'] += $c['msgs_out'];
        $totals['in_tok']   += $c['in_tok'];
        $totals['out_tok']  += $c['out_tok'];
        $totals['cache_create'] += $c['cache_create'];
        $totals['cache_read']   += $c['cache_read'];
        $totals['bd_reservations'] += $c['bd_reservations'];
        $totals['hp_codes_total']  += count($c['hp_codes']);
        $totals['errors']       += $c['errors'];
        $totals['assist_offers']+= $c['assist_offers'];
        $totals['repeated_outs']+= $c['repeated_out'];
        foreach ($c['btn_clicks'] as $b) {
            if ($b === 'ASSIST_YES')  $totals['assist_yes']++;
            if ($b === 'ASSIST_NO')   $totals['assist_no']++;
            if ($b === 'CONFIRM_YES') $totals['confirm_yes']++;
            if ($b === 'CONFIRM_NO')  $totals['confirm_no']++;
        }
        $sem = $semantic['items'][$c['phone']] ?? null;
        if ($sem) {
            $byIntent[$sem['intent']   ?? 'other']   = ($byIntent[$sem['intent']   ?? 'other']   ?? 0) + 1;
            $byOutcome[$sem['outcome'] ?? 'unclear'] = ($byOutcome[$sem['outcome'] ?? 'unclear'] ?? 0) + 1;
            $byQuality[$sem['quality'] ?? 'unknown'] = ($byQuality[$sem['quality'] ?? 'unknown'] ?? 0) + 1;
        }
    }
    // Costo estimado (Sonnet 5: $3 / $0.30 / $3.75 / $15 por MTok)
    $cost = ($totals['in_tok'] * 3.00
          + $totals['cache_read'] * 0.30
          + $totals['cache_create'] * 3.75
          + $totals['out_tok'] * 15.00) / 1_000_000;
    $totals['cost_usd'] = round($cost, 3);

    arsort($byCountry); arsort($byIntent); arsort($byOutcome); arsort($byQuality);
    return compact('byCountry','byIntent','byOutcome','byQuality','totals');
}

/* ---------- HTML render ---------- */

function hpa_render_html(string $from, string $to, array $convs, array $semantic, array $agg): string
{
    $title = "Report semanal del bot · " . htmlspecialchars($from) . " → " . htmlspecialchars($to);
    $t = $agg['totals'];
    ob_start();
    ?>
<!doctype html><html lang="es"><head><meta charset="utf-8">
<title><?= $title ?></title>
<style>
body{font:14px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;max-width:960px;margin:24px auto;padding:0 16px;color:#222}
h1{font-size:22px;margin:0 0 4px}
h2{font-size:17px;margin:28px 0 8px;border-bottom:1px solid #ddd;padding-bottom:4px}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin:14px 0}
.kpi{background:#f6f7f9;border-radius:8px;padding:10px 12px}
.kpi b{display:block;font-size:20px}
.kpi span{font-size:12px;color:#666}
table{border-collapse:collapse;width:100%;font-size:13px;margin:8px 0 18px}
th,td{padding:6px 10px;border-bottom:1px solid #eee;text-align:left;vertical-align:top}
th{background:#f0f2f5;font-weight:600}
.tag{display:inline-block;background:#e3e7ec;padding:1px 6px;border-radius:4px;font-size:12px;margin:0 3px 3px 0}
.q-excellent{color:#1b8a1b;font-weight:600}
.q-good{color:#2a7a00}
.q-acceptable{color:#a06b00}
.q-poor{color:#a21a1a;font-weight:600}
small{color:#777}
.callout{background:#fffbe6;border-left:3px solid #e2b800;padding:10px 14px;margin:10px 0;border-radius:4px}
.callout.good{background:#edf7ed;border-color:#4fa84f}
</style></head><body>
<h1><?= $title ?></h1>
<p><small>Generado <?= date('Y-m-d H:i') ?> ARG. Modelo: <?= htmlspecialchars(hp_cfg_safe_model()) ?>.</small></p>

<div class="kpis">
  <div class="kpi"><b><?= $t['convs'] ?></b><span>Conversaciones</span></div>
  <div class="kpi"><b><?= $t['msgs_in'] ?></b><span>Msgs del huésped</span></div>
  <div class="kpi"><b><?= $t['msgs_out'] ?></b><span>Msgs del bot</span></div>
  <div class="kpi"><b><?= $t['bd_reservations'] ?></b><span>Reservas confirmadas</span></div>
  <div class="kpi"><b><?= $t['assist_yes'] ?> / <?= $t['assist_offers'] ?></b><span>Reserva asistida iniciada</span></div>
  <div class="kpi"><b>$<?= number_format($t['cost_usd'],3) ?></b><span>Costo USD</span></div>
  <div class="kpi"><b><?= number_format($t['cache_read']) ?></b><span>Tokens cache_read</span></div>
  <div class="kpi"><b><?= $t['errors'] ?></b><span>Errores API</span></div>
</div>

<?php if (!empty($semantic['summary']['key_insights'])): ?>
<h2>Insights (Claude)</h2>
<ul>
<?php foreach ($semantic['summary']['key_insights'] as $i): ?>
  <li><?= htmlspecialchars($i) ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>

<?php if (!empty($semantic['summary']['recommendations'])): ?>
<h2>Recomendaciones</h2>
<ul>
<?php foreach ($semantic['summary']['recommendations'] as $i): ?>
  <li><?= htmlspecialchars($i) ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>

<h2>Por país</h2>
<table><tr><th>País</th><th>Conversaciones</th></tr>
<?php foreach ($agg['byCountry'] as $c => $n): ?>
<tr><td><?= htmlspecialchars($c) ?></td><td><?= $n ?></td></tr>
<?php endforeach; ?>
</table>

<?php if (!empty($agg['byIntent'])): ?>
<h2>Por intención</h2>
<table><tr><th>Intención</th><th>Cant.</th></tr>
<?php foreach ($agg['byIntent'] as $k => $n): ?>
<tr><td><?= htmlspecialchars($k) ?></td><td><?= $n ?></td></tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<?php if (!empty($agg['byOutcome'])): ?>
<h2>Por resultado</h2>
<table><tr><th>Resultado</th><th>Cant.</th></tr>
<?php foreach ($agg['byOutcome'] as $k => $n): ?>
<tr><td><?= htmlspecialchars($k) ?></td><td><?= $n ?></td></tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<?php if (!empty($agg['byQuality'])): ?>
<h2>Calidad del bot</h2>
<table><tr><th>Calidad</th><th>Cant.</th></tr>
<?php foreach ($agg['byQuality'] as $k => $n): ?>
<tr><td class="q-<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($k) ?></td><td><?= $n ?></td></tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<h2>Conversaciones</h2>
<table>
<tr><th>Tel</th><th>País</th><th>Msgs<br><small>in/out</small></th><th>Dur.<br>min</th><th>Intento / Resultado</th><th>Calidad</th><th>HP-XXXX</th><th>Tools</th><th>Notas</th></tr>
<?php foreach ($convs as $c):
    $sem = $semantic['items'][$c['phone']] ?? [];
    $topTools = [];
    arsort($c['tools']);
    foreach (array_slice($c['tools'], 0, 4, true) as $tool => $n) $topTools[] = "{$tool}·{$n}";
?>
<tr>
  <td><small>+<?= htmlspecialchars($c['phone']) ?></small></td>
  <td><?= htmlspecialchars($c['country'][0]) ?></td>
  <td><?= $c['msgs_in'] ?> / <?= $c['msgs_out'] ?></td>
  <td><?= $c['duration_min'] ?></td>
  <td><?= htmlspecialchars($sem['intent'] ?? '—') ?><br><small><?= htmlspecialchars($sem['outcome'] ?? '—') ?></small></td>
  <td class="q-<?= htmlspecialchars($sem['quality'] ?? '') ?>"><?= htmlspecialchars($sem['quality'] ?? '—') ?><?php if (!empty($c['repeated_out'])): ?> <small>(<?= $c['repeated_out'] ?> rep.)</small><?php endif; ?></td>
  <td><?= $c['hp_codes'] ? '<b>'.htmlspecialchars(implode(', ', $c['hp_codes'])).'</b>' : '<small>—</small>' ?></td>
  <td><small><?= htmlspecialchars(implode(', ', $topTools)) ?></small></td>
  <td><small><?= htmlspecialchars($sem['notes'] ?? '') ?></small><?php
      if (!empty($sem['red_flags'])) echo '<br>'.implode('', array_map(fn($f) => '<span class="tag">🚩 '.htmlspecialchars($f).'</span>', $sem['red_flags']));
      if (!empty($sem['topics']))    echo '<br>'.implode('', array_map(fn($f) => '<span class="tag">'.htmlspecialchars($f).'</span>', $sem['topics']));
  ?></td>
</tr>
<?php endforeach; ?>
</table>

<p><small>Rango: <?= htmlspecialchars($from) ?> → <?= htmlspecialchars($to) ?>. Tokens: in=<?= number_format($t['in_tok']) ?>, out=<?= number_format($t['out_tok']) ?>, cache_create=<?= number_format($t['cache_create']) ?>, cache_read=<?= number_format($t['cache_read']) ?>. Costo estimado US$<?= number_format($t['cost_usd'],3) ?>.</small></p>
</body></html>
<?php
    return ob_get_clean();
}

function hp_cfg_safe_model(): string
{
    $cfg = require __DIR__ . '/config.php';
    return $cfg['claude']['model'] ?? 'unknown';
}

/* ---------- email (PHPMailer) ---------- */

function hpa_send_email(string $html, string $subject, string $to): bool
{
    $repoRoot = dirname(__DIR__);
    require_once $repoRoot . '/dev_env.php';
    $secretsFile = hp_secrets_path($repoRoot);
    $secrets = is_file($secretsFile) ? (require $secretsFile) : [];

    $smtpPass = (string)($secrets['smtp_password'] ?? '');
    if ($smtpPass === '') { hpa_log("SMTP password no configurada; skip email"); return false; }

    require_once $repoRoot . '/PHPMailer-master/src/Exception.php';
    require_once $repoRoot . '/PHPMailer-master/src/PHPMailer.php';
    require_once $repoRoot . '/PHPMailer-master/src/SMTP.php';

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->CharSet  = \PHPMailer\PHPMailer\PHPMailer::CHARSET_UTF8;
        $mail->isSMTP();
        $mail->Host       = 'c2721166.ferozo.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = 'confirmation@hostelplaza.com.ar';
        $mail->Password   = $smtpPass;
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = 465;
        $mail->Timeout    = 20;
        $mail->SMTPOptions = [
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true],
        ];
        $mail->setFrom('confirmation@hostelplaza.com.ar', 'Bot Analytics');
        $mail->addAddress($to, 'Administración');
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = strip_tags($html);
        $mail->send();
        hpa_log("Email enviado a {$to}");
        return true;
    } catch (\Throwable $e) {
        hpa_log("Email FAIL: " . $e->getMessage());
        return false;
    }
}

/* ---------- cache persistente (history.jsonl) ---------- */

function hpa_cache_path(): string
{
    return dirname(__DIR__) . '/logs/analytics/history.jsonl';
}

function hpa_cache_key(array $conv): string
{
    return $conv['phone'] . '|' . $conv['first_ts'];
}

function hpa_cache_load(): array
{
    $path = hpa_cache_path();
    if (!is_file($path)) return [];
    $out = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $e = json_decode($line, true);
        if (is_array($e) && !empty($e['phone']) && !empty($e['first_ts'])) {
            $out[hpa_cache_key($e)] = $e;
        }
    }
    return $out;
}

function hpa_cache_save(array $all): void
{
    $path = hpa_cache_path();
    $dir  = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $tmp  = $path . '.tmp';
    $fh   = fopen($tmp, 'w');
    foreach ($all as $e) {
        fwrite($fh, json_encode($e, JSON_UNESCAPED_UNICODE) . "\n");
    }
    fclose($fh);
    rename($tmp, $path);
}

/**
 * Merge: pone en el cache las convs del rango analizado. Si una conv ya existía
 * (mismo phone+first_ts) la reemplaza con la última versión (más msgs si llegaron
 * nuevos mensajes después del último run).
 */
function hpa_cache_merge(array $convs, array $semantic): int
{
    $cache = hpa_cache_load();
    $added = 0;
    foreach ($convs as $c) {
        $key = hpa_cache_key($c);
        $sem = $semantic['items'][$c['phone']] ?? [];
        $entry = [
            'phone'       => $c['phone'],
            'country'     => $c['country'],
            'first_ts'    => $c['first_ts'],
            'last_ts'     => $c['last_ts'],
            'duration_min'=> $c['duration_min'],
            'msgs_in'     => $c['msgs_in'],
            'msgs_out'    => $c['msgs_out'],
            'resets'      => $c['resets'],
            'tools'       => $c['tools'],
            'in_tok'      => $c['in_tok'],
            'out_tok'     => $c['out_tok'],
            'cache_create'=> $c['cache_create'],
            'cache_read'  => $c['cache_read'],
            'errors'      => $c['errors'],
            'assist_offers'=> $c['assist_offers'],
            'btn_clicks'  => $c['btn_clicks'],
            'hp_codes'    => $c['hp_codes'],
            'bd_reservations' => $c['bd_reservations'],
            'repeated_out'=> $c['repeated_out'],
            'semantic'    => $sem,
        ];
        if (!isset($cache[$key])) $added++;
        $cache[$key] = $entry;
    }
    hpa_cache_save($cache);
    return $added;
}

/**
 * Recupera del cache las conversaciones dentro del rango (por first_ts).
 * Reconstruye el shape que esperan hpa_aggregate y hpa_render_html.
 */
function hpa_cache_query(string $fromDate, string $toDate): array
{
    $from = $fromDate . ' 00:00:00';
    $to   = $toDate   . ' 23:59:59';
    $all  = hpa_cache_load();
    $convs = [];
    $semantic = ['items' => [], 'summary' => null];
    foreach ($all as $e) {
        if ($e['first_ts'] < $from || $e['first_ts'] > $to) continue;
        // Reconstruir shape de conv
        $conv = $e;
        $conv['events'] = []; // ya no están; el cache tiene las métricas agregadas
        unset($conv['semantic']);
        $convs[] = $conv;
        if (!empty($e['semantic'])) {
            $semantic['items'][$e['phone']] = $e['semantic'];
        }
    }
    // Orden por first_ts descendente
    usort($convs, fn($a,$b) => strcmp($b['first_ts'], $a['first_ts']));
    return ['convs' => $convs, 'semantic' => $semantic];
}

/* ---------- función unificada reusable desde web ---------- */

/**
 * Pipeline completo del sync: parsea logs del rango, filtra las convs ya
 * analizadas en el cache, llama a Claude para las nuevas, mergea al cache.
 * Devuelve un resumen útil (cantidades y tokens). No renderiza nada.
 *
 * Usada por insights.php (web) y por el main de CLI más abajo.
 */
function hpa_sync_range(array $cfg, string $fromDate, string $toDate, ?callable $logger = null): array
{
    $log = $logger ?? function ($m) { hpa_log($m); };
    $logsDir = dirname(__DIR__) . '/logs/whatsapp';
    $events = [];
    for ($d = new DateTime($fromDate); $d <= new DateTime($toDate); $d->modify('+1 day')) {
        $f = $logsDir . '/' . $d->format('Y-m-d') . '.log';
        if (is_file($f)) {
            $ev = hpa_parse_log_file($f);
            $log("  {$d->format('Y-m-d')}: " . count($ev) . " eventos");
            array_push($events, ...$ev);
        }
    }
    $log("Total eventos: " . count($events));

    $convs = hpa_group_by_phone($events);
    $log(count($convs) . " conversaciones únicas en el rango");

    $cache = hpa_cache_load();
    $toAnalyze = [];
    $fromCache = 0;
    foreach ($convs as $c) {
        $key = hpa_cache_key($c);
        if (isset($cache[$key])
            && (int)($cache[$key]['msgs_in']  ?? -1) === $c['msgs_in']
            && (int)($cache[$key]['msgs_out'] ?? -1) === $c['msgs_out']) {
            $fromCache++;
        } else {
            $toAnalyze[] = $c;
        }
    }
    $log("Reusando {$fromCache} del cache; analizando " . count($toAnalyze) . " nuevas/actualizadas.");

    $added = 0;
    $usage = null;
    if (!empty($toAnalyze)) {
        $sem   = hpa_semantic_analysis($cfg, $toAnalyze);
        $added = hpa_cache_merge($toAnalyze, $sem);
        $usage = $sem['usage'] ?? null;
        $log("Cache: {$added} conversaciones agregadas/actualizadas en history.jsonl");
    }

    return [
        'from'            => $fromDate,
        'to'              => $toDate,
        'events'          => count($events),
        'conversations'   => count($convs),
        'from_cache'      => $fromCache,
        'analyzed'        => count($toAnalyze),
        'added_to_cache'  => $added,
        'claude_usage'    => $usage,
    ];
}

/* ---------- main (solo cuando se corre por CLI) ---------- */

if (PHP_SAPI !== 'cli') return; // incluir desde web solo carga las funciones

$sendMail  = true;
$cacheOnly = false;
$history   = false;
$argvv     = $argv ?? [];
foreach (['--no-mail' => 'sendMail', '--cache-only' => 'cacheOnly', '--history' => 'history'] as $flag => $var) {
    if (($k = array_search($flag, $argvv)) !== false) {
        unset($argvv[$k]); $argvv = array_values($argvv);
        if ($var === 'sendMail') $sendMail = false;
        if ($var === 'cacheOnly') $cacheOnly = true;
        if ($var === 'history')   $history   = true;
    }
}

if ($history) {
    // Render con TODO el histórico del cache
    $cached = hpa_cache_load();
    if (empty($cached)) { hpa_log("Cache vacío. Corré primero el análisis de algún rango."); exit(1); }
    $firsts = array_map(fn($e) => $e['first_ts'], $cached);
    $fromDate = substr(min($firsts), 0, 10);
    $toDate   = substr(max($firsts), 0, 10);
    $n = count($cached);
    hpa_log("Rango histórico completo: {$fromDate} → {$toDate} ({$n} conversaciones en cache)");
} else {
    $toDate   = $argvv[2] ?? date('Y-m-d', strtotime('-1 day'));
    $fromDate = $argvv[1] ?? date('Y-m-d', strtotime($toDate . ' -6 days'));
    hpa_log("Rango: {$fromDate} → {$toDate}");
}

// ¿Viene desde cache o se parsean logs y se llama a Claude?
if ($history || $cacheOnly) {
    $q = hpa_cache_query($fromDate, $toDate);
    $convs    = $q['convs'];
    $semantic = $q['semantic'];
    hpa_log("Desde cache: " . count($convs) . " conversaciones en el rango.");
} else {
    // Parseo + análisis solo de las convs NUEVAS respecto del cache
    $logsDir   = dirname(__DIR__) . '/logs/whatsapp';
    $allEvents = [];
    for ($d = new DateTime($fromDate); $d <= new DateTime($toDate); $d->modify('+1 day')) {
        $f = $logsDir . '/' . $d->format('Y-m-d') . '.log';
        if (is_file($f)) {
            $ev = hpa_parse_log_file($f);
            hpa_log("  {$d->format('Y-m-d')}: " . count($ev) . " eventos");
            array_push($allEvents, ...$ev);
        }
    }
    hpa_log("Total eventos: " . count($allEvents));

    $convs = hpa_group_by_phone($allEvents);
    hpa_log(count($convs) . " conversaciones únicas en el rango");

    // Skip las que ya están analizadas en el cache (solo analizamos lo nuevo)
    $cache = hpa_cache_load();
    $toAnalyze = [];
    $fromCache = 0;
    $cachedSem = ['items' => [], 'summary' => null];
    foreach ($convs as $c) {
        $key = hpa_cache_key($c);
        // Reusamos el semantic del cache SIEMPRE que la conv no haya crecido
        // (mismos msgs_in/out). Si sumó mensajes nuevos, la re-analizamos.
        if (isset($cache[$key])
            && (int)($cache[$key]['msgs_in']  ?? -1) === $c['msgs_in']
            && (int)($cache[$key]['msgs_out'] ?? -1) === $c['msgs_out']) {
            if (!empty($cache[$key]['semantic'])) {
                $cachedSem['items'][$c['phone']] = $cache[$key]['semantic'];
            }
            $fromCache++;
        } else {
            $toAnalyze[] = $c;
        }
    }
    hpa_log("Reusando {$fromCache} del cache; analizando " . count($toAnalyze) . " nuevas/actualizadas.");

    $semantic = $cachedSem;
    if (!empty($toAnalyze)) {
        $freshSem = hpa_semantic_analysis($cfg, $toAnalyze);
        foreach ($freshSem['items'] ?? [] as $k => $v) $semantic['items'][$k] = $v;
        $semantic['summary'] = $freshSem['summary'] ?? $semantic['summary'];
        $semantic['usage']   = $freshSem['usage']   ?? null;

        // Merge al cache las analizadas (y las que cambiaron msgs)
        $added = hpa_cache_merge($toAnalyze, $freshSem);
        hpa_log("Cache: {$added} conversaciones nuevas agregadas a history.jsonl");
    }
}

$agg  = hpa_aggregate($convs, $semantic);
$html = hpa_render_html($fromDate, $toDate, $convs, $semantic, $agg);

// Guardar HTML
$outDir = dirname(__DIR__) . '/logs/analytics';
if (!is_dir($outDir)) @mkdir($outDir, 0775, true);
$outFile = $outDir . '/' . ($history ? 'history' : $toDate) . '.html';
file_put_contents($outFile, $html);
hpa_log("HTML guardado en {$outFile}");

if ($sendMail && !$history && !$cacheOnly) {
    $subject = "Report bot WhatsApp · {$fromDate} → {$toDate}";
    hpa_send_email($html, $subject, 'administracion@hostelplaza.com.ar');
}

hpa_log("Listo.");
