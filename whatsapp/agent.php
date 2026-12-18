<?php
/**
 * Agente de WhatsApp para Hostel Plaza — versión mínima.
 *
 * Objetivo: pedir SOLO check-in + check-out y la cantidad de huespedes, y mandar un link a book.php
 * step 2 (grilla de habitaciones con disponibilidad real). El propio wizard
 * se encarga del resto.
 *
 * Tools:
 *   - generate_booking_link(check_in, check_out) → URL a book.php
 *
 * Entry point: hp_handle_message($from, $text)
 */

require_once __DIR__ . '/availability.php';
require_once __DIR__ . '/claude_client.php';
require_once __DIR__ . '/whatsapp_client.php';
require_once dirname(__DIR__) . '/room_pricing.php';

function hp_cfg(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/config.php';
    }
    return $cfg;
}

function hp_log(string $msg): void
{
    require_once dirname(__DIR__) . '/logger.php';
    hp_write_log('whatsapp', $msg);
}

/* ---------- Helper saludo puro (bypass fork) ---------- */

/**
 * Detecta si un mensaje es un saludo "puro" sin intención (ej: "Hola",
 * "Buenas tardes", "Hola! Soy Paula"). Se usa para decidir si mostramos el
 * FORK de 3 botones (reservar / info / mi reserva) o dejamos que Claude
 * interprete la intención y actúe directo.
 *
 * Reglas:
 *  - Mensajes largos (>60 chars) = tienen contenido → no es saludo.
 *  - Con números = tienen fechas/códigos/cantidad → no es saludo.
 *  - El resto: match contra un regex de saludos conocidos + "soy X" / "mi nombre es X".
 */
function hp_is_bare_greeting(string $text): bool
{
    $t = mb_strtolower(trim($text));
    if ($t === '' || mb_strlen($t) > 60) return false;
    if (preg_match('/\d/', $t))           return false;
    $cleaned = preg_replace('/[\s!.,¿?¡\-:;]+/u', ' ', $t);
    $cleaned = trim($cleaned);
    return (bool)preg_match(
        '/^(hola+|holaa+|buenas?|buen (d[ií]a|dia)|buenas (tardes|noches|d[ií]as)|hey|hi+|hello|ol[aá]|good (morning|afternoon|evening))'
        . '( (soy|mi nombre es|me llamo) [a-záéíóúñ]+)?'
        . '( c[oó]mo (est[aá]s|est[aá]n|va|andas))?'
        . '( q[uú]e tal)?'
        . '$/u',
        $cleaned
    );
}

/* ---------- Helper: huésped reside en Mendoza? ---------- */

/**
 * Detecta si el número E.164 (sin "+") corresponde a un celular de Mendoza
 * (`+54 9 261 XXXX XXX` → persistido como 549261...) Y no está en la allowlist
 * del config (admin + números de prueba).
 *
 * Por política del hostel NO aceptamos reservas de residentes de Mendoza / Gran
 * Mendoza (ver terms.json sección "General Conditions"). El bot bloquea las
 * tools de reserva para estos números y deriva al admin.
 *
 * La allowlist (`admin.mendoza_allowlist` en config.php) exceptúa el admin y
 * los teléfonos de testing para que puedan igual usar el flujo completo.
 */
function hp_is_mendoza_resident(string $phone): bool
{
    $p = preg_replace('/[^0-9]/', '', $phone);
    if (!str_starts_with((string)$p, '549261')) return false;

    $cfg = hp_cfg();
    $allowlist = $cfg['admin']['mendoza_allowlist'] ?? [];
    foreach ($allowlist as $allowed) {
        if (preg_replace('/[^0-9]/', '', (string)$allowed) === $p) return false;
    }
    return true;
}


/* ---------- Helper país por prefijo telefónico ---------- */

/**
 * Deduce el nombre del país del huésped a partir de su número E.164 (sin '+').
 * Prefijos frecuentes; si no matchea devuelve ''.
 */
function hp_country_from_phone(string $phone): string
{
    $p = preg_replace('/[^0-9]/', '', $phone);
    $map = [
        '598' => 'Uruguay', '595' => 'Paraguay', '593' => 'Ecuador',
        '591' => 'Bolivia', '569' => 'Chile',    '506' => 'Costa Rica',
        '507' => 'Panamá',  '502' => 'Guatemala',
        '58'  => 'Venezuela', '57' => 'Colombia', '56' => 'Chile',
        '55'  => 'Brasil',    '54' => 'Argentina','52' => 'México',
        '51'  => 'Perú',      '49' => 'Alemania', '44' => 'Reino Unido',
        '39'  => 'Italia',    '34' => 'España',   '33' => 'Francia',
        '31'  => 'Países Bajos',
        '1'   => 'Estados Unidos / Canadá',
    ];
    foreach ([3, 2, 1] as $len) {
        $prefix = substr($p, 0, $len);
        if (isset($map[$prefix])) return $map[$prefix];
    }
    return '';
}

/* ---------- room_mapping reverse lookup ---------- */

function hp_room_map(): array
{
    static $map = null;
    if ($map === null) {
        $path = __DIR__ . '/../room_mapping.json';
        $raw = is_file($path) ? json_decode(file_get_contents($path), true) : [];
        $map = is_array($raw) ? $raw : [];
    }
    return $map;
}

/** room_type_id (BananaDesk) → local room id (rooms.json) */
function hp_banana_to_local(int $bananaTypeId): ?string
{
    foreach (hp_room_map() as $local => $banana) {
        if (str_starts_with((string)$local, '_')) continue;
        if ((int)$banana === $bananaTypeId) return (string)$local;
    }
    return null;
}

/* ---------- Memoria de conversación ---------- */

function hp_load_conversations(): array
{
    $cfg = hp_cfg();
    return hp_load_json($cfg['paths']['conversations']);
}

function hp_save_conversations(array $all): void
{
    $cfg = hp_cfg();
    // Purge oportunista: 1 de cada ~20 guardadas hacemos limpieza de viejas
    if (mt_rand(1, 20) === 1) {
        $all = hp_maybe_purge_old_conversations($all);
    }
    @file_put_contents(
        $cfg['paths']['conversations'],
        json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    );
}

/**
 * Devuelve true si la conversación para $phone superó reset_after_hours de inactividad.
 * Usado para arrancar limpio (borrar historial + slots).
 */
function hp_should_reset(string $phone): bool
{
    $cfg = hp_cfg();
    $resetHrs = (int)($cfg['agent']['reset_after_hours'] ?? 6);
    if ($resetHrs <= 0) return false;

    $all = hp_load_conversations();
    $lastSeen = $all[$phone]['last_seen'] ?? null;
    if (!$lastSeen) return false;

    return (time() - strtotime($lastSeen)) > ($resetHrs * 3600);
}

function hp_reset_conversation(string $phone): void
{
    $all = hp_load_conversations();
    if (isset($all[$phone])) {
        hp_log("Auto-reset de {$phone}: borro historial y slots (>reset_after_hours de inactividad)");
        unset($all[$phone]);
        hp_save_conversations($all);
    }
}

function hp_get_history(string $phone): array
{
    $all  = hp_load_conversations();
    $hist = $all[$phone]['messages'] ?? [];
    // Sanitiza cualquier historial guardado que empiece con tool_result huérfano
    // o termine con tool_use sin respuesta (esto puede pasar con datos previos al fix).
    return hp_prune_history($hist, PHP_INT_MAX);
}

/**
 * Elimina conversaciones cuyo último contacto fue hace más de purge_after_days.
 * Se ejecuta oportunísticamente al guardar (1 de cada ~20 escrituras) para no
 * penalizar cada request.
 */
function hp_maybe_purge_old_conversations(array $all): array
{
    $cfg = hp_cfg();
    $days = (int)($cfg['agent']['purge_after_days'] ?? 0);
    if ($days <= 0) return $all;

    $cutoff = time() - ($days * 86400);
    $before = count($all);
    foreach ($all as $phone => $conv) {
        $lastSeen = $conv['last_seen'] ?? null;
        if ($lastSeen && strtotime($lastSeen) < $cutoff) {
            unset($all[$phone]);
        }
    }
    $after = count($all);
    if ($before !== $after) {
        hp_log("Purge: eliminadas " . ($before - $after) . " conversaciones inactivas hace más de {$days} días");
    }
    return $all;
}

function hp_get_slots(string $phone): array
{
    $all = hp_load_conversations();
    return $all[$phone]['slots'] ?? [];
}

function hp_save_slots(string $phone, array $slots): void
{
    $all = hp_load_conversations();
    $all[$phone]['slots']     = $slots;
    $all[$phone]['last_seen'] = date('c');
    hp_save_conversations($all);
}

function hp_append_history(string $phone, array $messages): void
{
    $cfg = hp_cfg();
    $all = hp_load_conversations();
    $hist = $all[$phone]['messages'] ?? [];
    foreach ($messages as $m) $hist[] = $m;

    // Conservar solo los últimos N turnos, pero sin romper pares tool_use/tool_result.
    // Claude rechaza cualquier request cuya historia arranque con un `tool_result`
    // porque no encuentra el `tool_use` correspondiente en un mensaje previo.
    $max  = ($cfg['agent']['history_turns'] ?? 8) * 2;
    $hist = hp_prune_history($hist, $max);

    $all[$phone] = array_merge($all[$phone] ?? [], [
        'last_seen' => date('c'),
        'messages'  => $hist,
    ]);
    hp_save_conversations($all);
}

/**
 * Poda el historial de conversación de forma "safe" para la API de Anthropic.
 * Reglas:
 *  1. Si el historial es <= $maxMessages, lo devuelve tal cual.
 *  2. Si hay que cortar, corta al final y luego avanza descartando mensajes hasta
 *     que el primero sea un `user` con contenido de texto plano (no `tool_result`).
 *  3. Descarta también trailing `assistant tool_use` sin `tool_result` posterior
 *     (evita el error inverso).
 */
function hp_prune_history(array $hist, int $maxMessages): array
{
    // 1. Corte por tamaño (si excede el máximo)
    if (count($hist) > $maxMessages) {
        $hist = array_slice($hist, -$maxMessages);
    }

    // 2. SIEMPRE avanzar hasta encontrar un user-text limpio como primer mensaje.
    //    Esto arregla tanto los cortes en pares tool_use/tool_result como cualquier
    //    historial guardado previamente corrupto.
    while (!empty($hist)) {
        $first = $hist[0];
        $role  = $first['role'] ?? '';
        $content = $first['content'] ?? '';

        $isSafeUser = false;
        if ($role === 'user') {
            if (is_string($content) && $content !== '') {
                $isSafeUser = true;
            } elseif (is_array($content)) {
                $hasToolResult = false;
                foreach ($content as $b) {
                    if (is_array($b) && ($b['type'] ?? '') === 'tool_result') {
                        $hasToolResult = true;
                        break;
                    }
                }
                $isSafeUser = !$hasToolResult;
            }
        }
        if ($isSafeUser) break;
        array_shift($hist);
    }

    // 3. Descartar assistant tool_use huérfano al final
    return hp_trim_dangling_tool_use($hist);
}

/**
 * Elimina del final del historial cualquier `assistant` con `tool_use` sin
 * `tool_result` respondiéndolo — Claude también rechaza eso.
 */
function hp_trim_dangling_tool_use(array $hist): array
{
    while (!empty($hist)) {
        $last = end($hist);
        $role = $last['role'] ?? '';
        $content = $last['content'] ?? '';
        if ($role !== 'assistant' || !is_array($content)) break;

        $hasToolUse = false;
        foreach ($content as $b) {
            if (is_array($b) && ($b['type'] ?? '') === 'tool_use') {
                $hasToolUse = true;
                break;
            }
        }
        if (!$hasToolUse) break;

        // Buscar si hay tool_results DESPUÉS de este assistant (no debería si es el last)
        array_pop($hist);
    }
    return $hist;
}

/* ---------- Tools que Claude puede llamar ---------- */

function hp_tools_definition(): array
{
    return [
        [
            'name' => 'generate_booking_link',
            'description' => '[FALLBACK] Arma el link web de Hostel Plaza para reservar desde el sitio. NO es la vía principal — la reserva se cierra por WhatsApp con `list_available_rooms` + flujo asistido. Usar SOLO en 2 casos: (a) `create_bananadesk_reservation` devolvió error → ofrecer el link como respaldo; (b) el huésped pide explícito "pasame el link", "prefiero el sitio web" o "yo lo hago desde la web". En otro caso NO lo llames.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'check_in'     => ['type' => 'string',  'description' => 'Fecha de entrada en formato YYYY-MM-DD'],
                    'check_out'    => ['type' => 'string',  'description' => 'Fecha de salida en formato YYYY-MM-DD'],
                    'guests_count' => ['type' => 'integer', 'description' => 'Cantidad de huéspedes (mínimo 1). Si el huésped no lo dijo, asumí 1 y en la respuesta aclará "asumí 1 persona, cambialo en el link si son más".'],
                ],
                'required' => ['check_in', 'check_out', 'guests_count'],
            ],
        ],
        [
            'name' => 'lookup_booking',
            'description' => 'Busca una reserva existente en bookings.json por su código (formato HP-XXXX o HP-YYMM-XXXXX). Usar cuando el huésped menciona su código de reserva o pregunta por el estado de su reserva. Devuelve fechas, habitación, estado, total y notas — NO devuelve teléfono/email/DNI por privacidad. Si el código no existe, devuelve {found: false}.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'reservation_id' => [
                        'type' => 'string',
                        'description' => 'Código de reserva. Ejemplos válidos: "HP-2604-C34C3", "HP-25CX", "hp-2604-c34c3" (case-insensitive).',
                    ],
                ],
                'required' => ['reservation_id'],
            ],
        ],
        [
            'name' => 'get_weather',
            'description' => 'Consulta el pronóstico del clima en Mendoza ciudad usando Open-Meteo (gratis, sin API key). Si el huésped no mencionó fechas, devuelve solo el clima de HOY. Si tenés fechas de check-in/check-out (por ejemplo en los slots o mencionadas en la conversación), pasalas y devuelve el pronóstico día por día para ese rango (hasta 16 días adelante, más lejano no está disponible). Los códigos meteorológicos son WMO (0=despejado, 1-3=parcialmente nublado a nublado, 45-48=niebla, 51-67=llovizna/lluvia, 71-77=nieve, 80-82=chubascos, 95-99=tormenta).',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'check_in'  => ['type' => 'string', 'description' => 'Fecha inicial YYYY-MM-DD (opcional). Si se omite, devuelve solo el clima de hoy.'],
                    'check_out' => ['type' => 'string', 'description' => 'Fecha final YYYY-MM-DD (opcional, exclusiva; solo se usa si check_in también viene).'],
                ],
                'required' => [],
            ],
        ],
        [
            'name' => 'save_guest_reservation_data',
            'description' => 'Guarda incrementalmente los datos del huésped para una reserva asistida. Se llama DOS veces: primero con guest_name, después con email. NO pidas teléfono, país ni documento — el tool los deriva solo del número de WhatsApp del huésped. NO crea la reserva — solo persiste. Devuelve `missing[]` y `complete: true` cuando ya tenés nombre + email.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'guest_name' => ['type' => 'string', 'description' => 'Nombre y apellido completos.'],
                    'email'      => ['type' => 'string', 'description' => 'Email del huésped. OBLIGATORIO — es donde BananaDesk manda la confirmación.'],
                ],
                'required' => [],
            ],
        ],
        [
            'name' => 'send_terms_and_conditions',
            'description' => 'Envía las condiciones de reserva completas al huésped como mensaje de WhatsApp en el idioma del huésped. Usar cuando el huésped elige "Quiero leer primero" ante la propuesta de aceptar T&C. Después de esto, preguntá si acepta con dos botones (Sí, acepto / No, cancelar).',
            'input_schema' => [
                'type' => 'object',
                'properties' => new stdClass(),
            ],
        ],
        [
            'name' => 'create_bananadesk_reservation',
            'description' => 'Crea la reserva en BananaDesk (motor real). SOLO usar cuando: (1) tenés los slots requeridos: check_in, check_out, guests_count, room_id, guest_name, email (el phone sale del número de WhatsApp); (2) el huésped ya vio el resumen y confirmó; (3) el huésped ya aceptó las T&C (slot terms_accepted). Devuelve {ok:true, reservation_id, payment_requested, payment_note} o {ok:false, error}. Si `payment_requested:true`, el tool YA encoló un mensaje con el alias y el monto a transferir — tu texto no debe duplicar esa info (seguí la instrucción del campo `payment_note`). Si falla, sugerí al huésped el link web como fallback.',
            'input_schema' => [
                'type' => 'object',
                'properties' => new stdClass(),
            ],
        ],
        [
            'name' => 'list_available_rooms',
            'description' => 'Consulta BananaDesk y devuelve las habitaciones disponibles para las fechas y cantidad de huéspedes indicadas. Devuelve un array con room_type_id, nombre, precio, moneda, disponibilidad, capacidad. Usar en el flujo asistido apenas el huésped confirma que quiere reservar por WhatsApp. Si no pasás fechas ni huéspedes, uso los slots guardados.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'check_in'     => ['type' => 'string',  'description' => 'YYYY-MM-DD (opcional, default = slot check_in)'],
                    'check_out'    => ['type' => 'string',  'description' => 'YYYY-MM-DD (opcional, default = slot check_out)'],
                    'guests_count' => ['type' => 'integer', 'description' => 'Cantidad de huéspedes (opcional, default = slot guests_count)'],
                ],
                'required' => [],
            ],
        ],
        [
            'name' => 'select_room',
            'description' => 'Registra la habitación elegida por el huésped en el flujo asistido. Pasás el room_type_id de BananaDesk (obtenido de list_available_rooms o del botón [BTN:ROOM_<id>]). Persiste room_id (local) y room_type_id para el POST final a BananaDesk.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'room_type_id' => ['type' => 'integer', 'description' => 'ID de BananaDesk del room_type elegido.'],
                ],
                'required' => ['room_type_id'],
            ],
        ],
        [
            'name' => 'send_room_buttons',
            'description' => '[DEPRECATED — NO USAR] Antes mandaba botones para elegir habitación; ahora listamos las opciones en texto plano dentro del mismo mensaje. Nunca llames a esta tool. Si querés listar habitaciones usá `list_available_rooms` y respondé con texto.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'body'    => ['type' => 'string', 'description' => 'Texto del mensaje, ej: "Elegí tu habitación:"'],
                    'options' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'room_type_id' => ['type' => 'integer'],
                                'title'        => ['type' => 'string', 'description' => 'Etiqueta del botón, ≤ 20 chars. Ej: "Doble $15k" o "Dorm 6 $8k"'],
                            ],
                            'required' => ['room_type_id', 'title'],
                        ],
                    ],
                ],
                'required' => ['body', 'options'],
            ],
        ],
        [
            'name' => 'send_terms_buttons',
            'description' => 'Manda mensaje interactivo con dos botones para T&C: "Acepto" (ID=TERMS_ACCEPT) / "Leer primero" (ID=TERMS_READ). Usar cuando terminaste de recolectar los datos del huésped y necesitás su aceptación de las condiciones.',
            'input_schema' => [
                'type' => 'object',
                'properties' => new stdClass(),
            ],
        ],
        [
            'name' => 'mark_terms_accepted',
            'description' => 'Marca en los slots que el huésped aceptó las T&C (setea terms_accepted_at). Llamar cuando llegue [BTN:TERMS_ACCEPT], antes de mostrar el resumen final.',
            'input_schema' => [
                'type' => 'object',
                'properties' => new stdClass(),
            ],
        ],
        [
            'name' => 'send_reservation_summary',
            'description' => 'Manda un mensaje interactivo con el resumen completo de la reserva (fechas, noches, habitación, huéspedes, datos del huésped) y dos botones: "Confirmar" (ID=CONFIRM_YES) / "Cancelar" (ID=CONFIRM_NO). Toma los datos de los slots. Devuelve error si falta algún dato requerido. Usar en el paso 4 del flujo asistido, después de que el huésped aceptó T&C.',
            'input_schema' => [
                'type' => 'object',
                'properties' => new stdClass(),
            ],
        ],
        [
            'name' => 'send_fork_buttons',
            'description' => 'Envía los 3 botones del menú principal del bot al huésped. Usar SOLO cuando `fork_hint` en el CONTEXTO ACTUAL dice "show_fork" (significa que el huésped mandó un saludo puro sin intención) y el slot `fork_shown_at` está vacío. Botones: 🛏 Reservar (FORK_RESERVE), ℹ️ Info del hostel (FORK_INFO), 📋 Mi reserva (FORK_LOOKUP). Es idempotente — una vez enviado marca el slot y no se vuelve a mandar.',
            'input_schema' => [
                'type' => 'object',
                'properties' => new stdClass(),
            ],
        ],
        [
            'name' => 'send_facility_info',
            'description' => 'Envía fotos + una descripción breve de una comodidad del hostel al huésped (encolado: se manda DESPUÉS de tu respuesta de texto). Usar cuando el huésped pregunta por áreas comunes/servicios de forma general (sin estar en el flujo de reserva). Slugs disponibles hoy: "living" (sala de estar), "tv-room" (sala de TV), "cowork", "cocina" (kitchen), "patio". El tool mapea sinónimos frecuentes: "cocina"/"kitchen"→cocina, "patio"/"courtyard"/"asado"→patio, "cowork"/"workspace"/"wifi"→cowork, "sala"/"living"/"lounge"→living, "tv"/"pelis"/"movies"→tv-room. Devuelve ok:true si encontró la facility, ok:false si el slug no existe (en ese caso respondé con lo que sepas del FAQ y no reclames el tool).',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'facility' => [
                        'type' => 'string',
                        'description' => 'Slug de la comodidad: "living" | "tv-room" | "cowork" | "cocina" | "patio". Si el huésped mencionó otra cosa (baños, desayuno, lavandería) devolvé el slug más parecido o pasá el nombre tal cual — el tool valida.',
                    ],
                    'lang' => [
                        'type' => 'string',
                        'description' => 'Código de idioma para el caption/descripción: "es", "en" o "pt". Default "es".',
                    ],
                ],
                'required' => ['facility'],
            ],
        ],
        [
            'name' => 'send_closing_message',
            'description' => 'Envía (como mensaje de texto encolado DESPUÉS de tu respuesta) el mensaje de bienvenida/cierre de Hostel Plaza con la lista de servicios (Tour Planner, Cafetería, Cowork, Lavandería, Cocina y Parrilla, link para extender estadía, Instagram). Usar cuando: (a) el huésped confirma que va a reservar ("ok voy a reservar", "ya reservé", "gracias ya está"), (b) manda un código HP-XXXX como confirmación de reserva nueva, (c) la conversación se cierra con cordialidad ("gracias, nos vemos", "perfecto, listo"). NO usar en consultas en curso ni cuando queda algo pendiente. Se puede usar UNA SOLA VEZ por conversación — si el slot closing_message_sent ya está, no lo llames de nuevo.',
            'input_schema' => [
                'type' => 'object',
                'properties' => new stdClass(),
            ],
        ],
        [
            'name' => 'check_paso_cristo_redentor',
            'description' => 'Estima el estado del Paso Cristo Redentor (frontera Argentina-Chile, altura ~3.200 m) según el pronóstico del clima. NO es el estado oficial — es una estimación heurística basada en nieve, viento y visibilidad. USAR cuando el huésped pregunta por: cruzar a Chile, ir a Santiago/Valparaíso/Viña, el paso, la cordillera, esquiar en Portillo, "Los Libertadores" (nombre chileno del paso), etc. Devuelve un juicio ("likely_open" / "at_risk" / "likely_closed") + los datos del pronóstico + un disclaimer para confirmar oficialmente antes de viajar.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'date' => ['type' => 'string', 'description' => 'Fecha YYYY-MM-DD (opcional, hasta hoy+16). Si se omite, usa HOY.'],
                ],
                'required' => [],
            ],
        ],
    ];
}

function hp_run_tool(string $name, array $input, string $phone): array
{
    $cfg = hp_cfg();

    if ($name === 'check_paso_cristo_redentor') {
        $date = hp_normalize_date($input['date'] ?? '');
        $today = date('Y-m-d');
        if (!$date) $date = $today;
        if ($date < $today) $date = $today;
        $maxDate = date('Y-m-d', strtotime('+16 days'));
        if ($date > $maxDate) {
            return [
                'error' => "El pronóstico solo llega hasta {$maxDate}. Para fechas más lejanas, sugerí consultar https://www.andesargentina.com.ar",
            ];
        }
        return hp_paso_cristo_fetch($date, $cfg['paths']['cache']);
    }

    if ($name === 'get_weather') {
        $checkIn  = hp_normalize_date($input['check_in']  ?? '');
        $checkOut = hp_normalize_date($input['check_out'] ?? '');

        // Si solo dan check_in, tratamos como un solo día
        // Si no dan nada, hoy
        $today = date('Y-m-d');
        if (!$checkIn) {
            $start = $today;
            $end   = $today;
        } else {
            $start = $checkIn;
            // Open-Meteo espera end inclusive; el checkout del huésped es exclusive.
            // Restamos 1 día al checkout para consultar solo las noches que se hospeda.
            if ($checkOut && $checkOut > $checkIn) {
                $end = date('Y-m-d', strtotime($checkOut . ' -1 day'));
            } else {
                $end = $start;
            }
        }
        // Open-Meteo forecast_days=1..16 desde hoy. No sirve para fechas
        // muy lejanas — validamos.
        if ($start < $today) $start = $today;
        $maxDate = date('Y-m-d', strtotime('+16 days'));
        if ($end > $maxDate) $end = $maxDate;
        if ($start > $maxDate) {
            return [
                'error' => "El pronóstico solo llega hasta {$maxDate}. Para fechas más lejanas no hay datos confiables.",
            ];
        }

        $cache = hp_weather_fetch($start, $end, $cfg['paths']['cache']);
        return $cache;
    }

    if ($name === 'lookup_booking') {
        $raw = (string)($input['reservation_id'] ?? '');
        // Normalizar: strip espacios, uppercase. NO stripear guiones porque los IDs los usan.
        $needle = strtoupper(preg_replace('/\s+/', '', $raw));
        if ($needle === '') {
            return ['found' => false, 'error' => 'Código vacío'];
        }

        $bookingsPath = __DIR__ . '/../bookings.json';
        if (!is_file($bookingsPath)) {
            return ['found' => false, 'error' => 'No hay archivo de reservas disponible'];
        }
        $bookings = json_decode(file_get_contents($bookingsPath), true);
        if (!is_array($bookings)) {
            return ['found' => false, 'error' => 'Archivo de reservas corrupto'];
        }

        $found = null;
        foreach ($bookings as $b) {
            if (strtoupper(trim((string)($b['id'] ?? ''))) === $needle) {
                $found = $b;
                break;
            }
        }
        if (!$found) {
            hp_log("lookup_booking: sin match para {$needle}");
            return [
                'found'  => false,
                'reason' => 'no_match',
                'hint'   => 'El código debe ser exactamente el que vino en el email de confirmación (formato HP-XXXX o HP-YYMM-XXXXX).',
            ];
        }

        // Resolver nombre de habitación
        $rooms = hp_load_rooms(__DIR__ . '/../rooms.json');
        $roomName = 'Habitación';
        foreach ($rooms as $r) {
            if ((string)($r['id'] ?? '') === (string)($found['roomId'] ?? '')) {
                $roomName = (string)($r['name'] ?? $roomName);
                break;
            }
        }

        // Devolver SOLO campos no sensibles. Nunca phone/email/idNumber/nationality/age.
        return [
            'found'          => true,
            'id'             => $found['id']          ?? '',
            'guest_name'     => $found['guestName']   ?? '',
            'room_name'      => $roomName,
            'check_in'       => $found['checkIn']     ?? '',
            'check_out'      => $found['checkOut']    ?? '',
            'guests_count'   => $found['guestsCount'] ?? null,
            'status'         => $found['status']      ?? '',
            'total_price'    => $found['totalPrice']  ?? 0,
            'amount_paid'    => $found['amountPaid']  ?? 0,
            'payment_method' => $found['paymentMethod'] ?? '',
            'notes'          => $found['notes']       ?? '',
        ];
    }

    if ($name === 'generate_booking_link') {
        $checkIn     = hp_normalize_date($input['check_in']  ?? '');
        $checkOut    = hp_normalize_date($input['check_out'] ?? '');
        $guestsCount = max(1, (int)($input['guests_count'] ?? 1));

        // Guardrail: residentes de Mendoza NO pueden reservar (política del hostel).
        if (hp_is_mendoza_resident($phone)) {
            return [
                'error'       => 'mendoza_resident',
                'instruction' => 'El huésped escribe desde un número de Mendoza (+549261) y no está en la allowlist. Por política del hostel NO se aceptan reservas de residentes de Mendoza / Gran Mendoza. NO generes el link. Respondé con cordialidad explicando la política y sugiriendo que escriba al staff (+54 9 2615 37-2767, en horario 8-22 Arg) si hay una excepción (visita con familiar, etc.). Esta regla es NO negociable.',
            ];
        }

        // Guardrail: grupos (≥5) no van por el link; se derivan al admin a mano.
        if ($guestsCount >= 5) {
            return [
                'error'       => 'group_booking',
                'group_size'  => $guestsCount,
                'instruction' => 'Esta consulta es para un grupo (5+ personas). NO generes link. En tu respuesta al huésped derivalo al admin del hostel (+54 9 2615 37-2767) para que le armen la cotización grupal manualmente. NO sugieras combinaciones de habitaciones ni afirmes capacidades. Si el staff está CERRADO, aclará que responden desde las 8:00 hs.',
            ];
        }

        if (!$checkIn || !$checkOut) {
            return ['error' => 'Fechas inválidas. Necesito ambas en formato YYYY-MM-DD.'];
        }
        if ($checkIn >= $checkOut) {
            return ['error' => 'check_out debe ser posterior a check_in.'];
        }
        $today = date('Y-m-d');
        if ($checkIn < $today) {
            return ['error' => "check_in no puede ser anterior a hoy ({$today})."];
        }

        $base = $cfg['hostel']['booking_url'];
        $url  = $base
              . '?check_in='     . rawurlencode($checkIn)
              . '&check_out='    . rawurlencode($checkOut)
              . '&guests_count=' . rawurlencode((string)$guestsCount);

        // Persistir en slots
        $slots = hp_get_slots($phone);
        $slots['check_in']      = $checkIn;
        $slots['check_out']     = $checkOut;
        $slots['guests_count']  = $guestsCount;
        $slots['proposed_link'] = $url;
        $slots['link_sent_at']  = date('c');
        hp_save_slots($phone, $slots);

        // (Antes acá se encolaba `hp_schedule_assistance_offer` para proponer la
        // reserva asistida después del link. Con el nuevo diseño, el flujo asistido
        // ES la vía principal — el link solo se manda como fallback — así que no
        // tiene sentido mandar el "¿reservo por vos?" después del link.)

        $nights = (int)((strtotime($checkOut) - strtotime($checkIn)) / 86400);

        // Pedimos los precios reales de BananaDesk (cacheado 300s en disco → sin
        // overhead práctico). Los adjuntamos al tool_result para que Claude los
        // tenga en contexto y pueda responder consultas de precio sin inventar.
        $roomsPricing = [];
        $localRooms = hp_load_rooms(__DIR__ . '/../rooms.json');
        $bookingUnitBy = [];
        $capacityBy    = [];
        foreach ($localRooms as $r) {
            $localId = (string)($r['id'] ?? '');
            $bookingUnitBy[$localId] = $r['bookingUnit'] ?? 'room';
            $capacityBy[$localId]    = (int)($r['capacity'] ?? 1);
        }
        $avail = hp_bananadesk_fetch($cfg['bananadesk'] ?? [], $checkIn, $checkOut, $cfg['paths']['cache']);
        if (!empty($avail['ok'])) {
            foreach ($avail['rooms'] as $r) {
                $bdId     = (int)$r['room_type_id'];
                $localId  = hp_banana_to_local($bdId) ?? '';
                $unit     = $bookingUnitBy[$localId] ?? 'room';
                $price    = $r['price'];
                if ($unit === 'room' && $localId !== '') {
                    // Privada: omitir si no entran los huéspedes; precio BananaDesk es
                    // para 1 persona, se aplica recargo según huéspedes.
                    if ($guestsCount > ($capacityBy[$localId] ?? 1)) continue;
                    $price = round(hp_apply_guest_surcharge((float)$price, $localId, $guestsCount));
                }
                $roomsPricing[] = [
                    'name'          => $r['name'],
                    'price'         => $price,
                    'currency'      => $r['currency'],
                    'booking_unit'  => $unit,   // "room" = se vende la habitación entera; "bed" = se vende cama por cama
                    'nights'        => $nights,
                    'price_scope'   => "precio que BananaDesk devolvió para el rango {$checkIn} → {$checkOut} ({$nights} noche" . ($nights === 1 ? '' : 's') . ")",
                    'is_available'  => !empty($r['is_available']),
                ];
            }
        }

        return [
            'booking_link'         => $url,
            'check_in'             => $checkIn,
            'check_out'            => $checkOut,
            'guests_count'         => $guestsCount,
            'nights'               => $nights,
            'rooms_pricing'        => $roomsPricing,
            'pricing_rules'        => 'Usá estos precios SOLO si el huésped pregunta explícitamente. NUNCA los multipliques por personas para dar un total. Para habitaciones privadas (booking_unit=room) el precio es por la habitación entera y YA incluye el ajuste por la cantidad de huéspedes de la consulta (no lo recalcules). Para dormitorios compartidos (booking_unit=bed) el precio es por cama por noche.',
            'assistance_scheduled' => true,
            'note'                 => 'Después de que envíes tu mensaje con el link, el bot le va a mandar automáticamente un segundo mensaje con botones ofreciendo asistencia para reservar. NO menciones esos botones en tu respuesta — solo pasá el link con cordialidad. No le listes los precios acá; solo contestá con el precio si te pregunta después.',
        ];
    }

    if ($name === 'save_guest_reservation_data') {
        $slots = hp_get_slots($phone);
        if (!isset($slots['guest_data']) || !is_array($slots['guest_data'])) {
            $slots['guest_data'] = [];
        }
        // Campos que el bot puede completar por conversación. phone y country
        // ya no se preguntan — se derivan del número que escribió al bot.
        $fields = ['guest_name','email','country','phone','id_type','id_number'];
        foreach ($fields as $f) {
            if (isset($input[$f]) && trim((string)$input[$f]) !== '') {
                $slots['guest_data'][$f] = trim((string)$input[$f]);
            }
        }

        // Auto-derivar phone y country del propio número del huésped (E.164 sin '+').
        if (empty($slots['guest_data']['phone'])) {
            $slots['guest_data']['phone'] = '+' . $phone;
        }
        if (empty($slots['guest_data']['country'])) {
            $slots['guest_data']['country'] = hp_country_from_phone($phone);
        }

        hp_save_slots($phone, $slots);

        // Solo nombre + email son requeridos ahora.
        $required = ['guest_name','email'];
        $missing  = array_values(array_filter($required, fn($f) => empty($slots['guest_data'][$f])));

        return [
            'ok'          => true,
            'guest_data'  => $slots['guest_data'],
            'missing'     => $missing,
            'complete'    => empty($missing),
            'terms_accepted' => !empty($slots['terms_accepted_at']),
        ];
    }

    if ($name === 'send_terms_and_conditions') {
        $text = hp_terms_as_text();
        $send = wa_send_text($cfg, $phone, $text);
        if (!$send['ok']) {
            hp_log("send_terms FAIL: code={$send['code']} body=" . substr((string)$send['body'], 0, 300));
            return ['ok' => false, 'error' => "No pude enviar las T&C: HTTP {$send['code']}"];
        }
        $slots = hp_get_slots($phone);
        $slots['terms_shown_at'] = date('c');
        hp_save_slots($phone, $slots);
        return ['ok' => true, 'note' => 'Las T&C ya fueron enviadas al huésped como un mensaje aparte. En tu respuesta preguntá si acepta con dos botones.'];
    }

    if ($name === 'create_bananadesk_reservation') {
        // Guardrail final: residentes de Mendoza NO (política non-negociable).
        if (hp_is_mendoza_resident($phone)) {
            hp_log("create_bananadesk_reservation BLOCKED: huésped de Mendoza no allowlisted ({$phone})");
            return [
                'ok'          => false,
                'error'       => 'mendoza_resident',
                'instruction' => 'Por política del hostel no aceptamos reservas de residentes de Mendoza. NO se creó ninguna reserva. Avisá al huésped y derivalo al staff (+54 9 2615 37-2767) si cree que hay una excepción.',
            ];
        }

        $slots = hp_get_slots($phone);
        $gd    = $slots['guest_data'] ?? [];

        // Validaciones defensivas
        $required = ['check_in','check_out','guests_count','room_id'];
        foreach ($required as $r) {
            if (empty($slots[$r])) {
                return ['ok' => false, 'error' => "Falta el slot obligatorio: {$r}."];
            }
        }
        foreach (['guest_name','phone','email'] as $r) {
            if (empty($gd[$r])) {
                return ['ok' => false, 'error' => "Falta el dato del huésped: {$r}."];
            }
        }
        if (empty($slots['terms_accepted_at'])) {
            return ['ok' => false, 'error' => 'El huésped todavía no aceptó las T&C. No podés crear la reserva.'];
        }

        // Mapear a BananaDesk room_type_id
        $map = hp_room_map();
        $localRoomId = (string)$slots['room_id'];
        $bdRoomTypeId = (int)($map[$localRoomId] ?? 0);
        if (!$bdRoomTypeId) {
            return ['ok' => false, 'error' => "El room_id {$localRoomId} no tiene mapeo BananaDesk."];
        }

        // Ver bookingUnit de rooms.json
        $rooms = hp_load_rooms(__DIR__ . '/../rooms.json');
        $bookingUnit = 'room';
        foreach ($rooms as $r) {
            if ((string)$r['id'] === $localRoomId) {
                $bookingUnit = $r['bookingUnit'] ?? 'room';
                break;
            }
        }

        require_once __DIR__ . '/../bananadesk_reserve.php';
        $result = hp_bananadesk_reserve(
            $slots['check_in'],
            $slots['check_out'],
            $bdRoomTypeId,
            $gd['guest_name'],
            $gd['email'],
            $gd['phone'],
            (int)$slots['guests_count'],
            $bookingUnit
        );

        if (!$result['ok']) {
            hp_log("create_bananadesk_reservation FAIL: " . ($result['error'] ?? 'unknown'));
            $slots['bd_error'] = $result['error'];
            hp_save_slots($phone, $slots);
            return [
                'ok'    => false,
                'error' => $result['error'],
                'hint'  => "Sugerí al huésped que use el link web para completar la reserva a mano: " . ($slots['proposed_link'] ?? $cfg['hostel']['booking_url']),
            ];
        }

        // Éxito: generar un HP-XXXX local, calcular precio total + nombre de
        // habitación (para el mail), guardar en bookings.json.
        $reservationId = 'HP-' . date('ym') . '-' . strtoupper(substr(md5(uniqid((string)mt_rand(), true)), 0, 5));

        // Nombre de la habitación + precio total (ARS) desde BananaDesk cache.
        $roomName  = (string)$localRoomId;
        $capacity  = 1;
        foreach ($rooms as $r) {
            if ((string)($r['id'] ?? '') === $localRoomId) {
                $roomName = (string)($r['name'] ?? $roomName);
                $capacity = (int)($r['capacity'] ?? 1);
                break;
            }
        }
        $nights = max(1, (int)round((strtotime($slots['check_out']) - strtotime($slots['check_in'])) / 86400));
        $totalARS = 0.0;
        $availFresh = hp_bananadesk_fetch($cfg['bananadesk'] ?? [], $slots['check_in'], $slots['check_out'], $cfg['paths']['cache']);
        if (!empty($availFresh['ok'])) {
            foreach ($availFresh['rooms'] as $r) {
                if ((int)$r['room_type_id'] === $bdRoomTypeId) {
                    $price = (float)$r['price'];
                    if ($bookingUnit === 'bed') {
                        $totalARS = $price * (int)$slots['guests_count'];
                    } else {
                        // Privada: aplicar recargo por cantidad de huéspedes (misma
                        // lógica que usa generate_booking_link)
                        $totalARS = (float)round(hp_apply_guest_surcharge($price, $localRoomId, (int)$slots['guests_count']));
                    }
                    break;
                }
            }
        }

        $bookingsFile = __DIR__ . '/../bookings.json';
        $bookings = is_file($bookingsFile) ? (json_decode(file_get_contents($bookingsFile), true) ?: []) : [];
        $newBooking = [
            'id'          => $reservationId,
            'roomId'      => $localRoomId,
            'checkIn'     => $slots['check_in'],
            'checkOut'    => $slots['check_out'],
            'guestsCount' => (string)$slots['guests_count'],
            'guestName'   => $gd['guest_name'],
            'age'         => '',
            'gender'      => '',
            'nationality' => $gd['country']    ?? '',
            'idType'      => $gd['id_type']    ?? '',
            'idNumber'    => $gd['id_number']  ?? '',
            'phone'       => $gd['phone']      ?? '',
            'email'       => $gd['email']      ?? '',
            'notes'       => 'Reserva creada vía WhatsApp bot',
            'totalPrice'  => $totalARS,
            'amountPaid'  => 0,
            'source'      => 'WhatsApp Bot',
            'status'      => 'Confirmed',
            'bananadesk'  => ['synced' => true, 'response' => $result['response']],
        ];
        array_unshift($bookings, $newBooking);
        @file_put_contents($bookingsFile, json_encode($bookings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $slots['bd_reservation_id']   = $reservationId;
        $slots['bd_confirmed_at']     = date('c');
        hp_save_slots($phone, $slots);

        // ---- Enviar mail de confirmación (mismo template que el flujo web) ----
        try {
            require_once __DIR__ . '/../mail_booking.php';
            require_once __DIR__ . '/../send_mail.php';
            // Idioma: por default español (90%+ de huéspedes del bot). Se podría
            // mejorar detectando del último IN del huésped, pero no vale la pena por ahora.
            [$mailSubject, $mailBody, $mailAlt] = hp_mail_booking(
                $newBooking, $roomName, $totalARS, $nights, 'es'
            );
            $mailResult = hp_send_mail(
                (string)$gd['email'], (string)$gd['guest_name'],
                $mailSubject, $mailBody, $mailAlt,
                "booking={$reservationId} source=whatsapp_bot"
            );
            if ($mailResult['ok']) {
                hp_log("mail confirmación OK → {$gd['email']} ({$reservationId})");
            } else {
                hp_log("mail confirmación FAIL → {$gd['email']} ({$reservationId}): " . ($mailResult['error'] ?? 'unknown'));
            }
        } catch (\Throwable $e) {
            hp_log("mail excepción ({$reservationId}): " . $e->getMessage());
        }

        // (GA4 deshabilitado para el bot: las métricas del canal WhatsApp se
        // ven desde /insights. GA4 se usa solo para el flujo web — ver book.php.)

        // ---- Solicitud de pago (50% transferencia) — solo huéspedes de Argentina
        // (prefijo +54 9...). El bot NO verifica la transferencia; solo deja el
        // pedido con el alias y el monto. El resto lo maneja el staff.
        $paymentRequested = false;
        if (str_starts_with((string)$phone, '549')) {
            $deposit = (int)round($totalARS / 2);
            $fmt = fn($n) => number_format($n, 0, ',', '.');
            $gc  = (int)$slots['guests_count'];
            $paymentMsg = "💳 *Tu reserva ha sido creada.*\n"
                       . "Para *confirmarla* tenés que transferir el *50%* al alias:\n\n"
                       . "➡️  *HOSTELPLAZA*  (Matías Daszkal)\n\n"
                       . "━━━━━━━━━━━━━━━━━━\n"
                       . "*Resumen de tu reserva*\n"
                       . "━━━━━━━━━━━━━━━━━━\n"
                       . "📅 Ingreso: *{$slots['check_in']}*\n"
                       . "📅 Salida:  *{$slots['check_out']}*  ({$nights} noche" . ($nights === 1 ? '' : 's') . ")\n"
                       . "👥 Cantidad de personas: *{$gc}*\n"
                       . "🛏 Habitación: *{$roomName}*\n"
                       . "💰 Total: *\$" . $fmt($totalARS) . " ARS*\n"
                       . "💸 A transferir ahora: *\$" . $fmt($deposit) . " ARS*\n\n"
                       . "Cuando tengas el comprobante, pasámelo por acá para que el staff lo registre. 🙌\n\n"
                       . "Código de reserva: *{$reservationId}*";
            hp_queue_after_reply($phone, ['kind' => 'text', 'body' => $paymentMsg, 'label' => 'payment']);
            $paymentRequested = true;
            hp_log("payment request encolado para {$phone} ({$reservationId}, 50%=\${$deposit} ARS)");
        }

        return [
            'ok'                 => true,
            'reservation_id'     => $reservationId,
            'guest_name'         => $gd['guest_name'],
            'check_in'           => $slots['check_in'],
            'check_out'          => $slots['check_out'],
            'total_ars'          => $totalARS,
            'nights'             => $nights,
            'payment_requested'  => $paymentRequested,
            'payment_note'       => $paymentRequested
                ? 'El bot ya encoló (después de tu respuesta) el mensaje con el alias y el 50% a transferir. En TU respuesta de texto NO repitas esos datos — solo decí algo cordial y corto tipo "¡Listo! Te paso los datos de pago abajo 👇".'
                : 'El huésped no es de Argentina (+549); no se solicita transferencia. Terminá cordial sin mencionar pago.',
        ];
    }

    if ($name === 'list_available_rooms') {
        // Guardrail: residentes de Mendoza NO reciben disponibilidad.
        if (hp_is_mendoza_resident($phone)) {
            return [
                'error'       => 'mendoza_resident',
                'instruction' => 'El huésped escribe desde un número de Mendoza (+549261) y no está en la allowlist. Por política del hostel NO se aceptan reservas de residentes. NO listes habitaciones. Derivá con cordialidad al staff (+54 9 2615 37-2767) para evaluar excepciones.',
            ];
        }

        $slots = hp_get_slots($phone);
        $ci = hp_normalize_date($input['check_in']  ?? '') ?: ($slots['check_in']  ?? null);
        $co = hp_normalize_date($input['check_out'] ?? '') ?: ($slots['check_out'] ?? null);
        $gc = (int)($input['guests_count'] ?? ($slots['guests_count'] ?? 0));
        if (!$ci || !$co) return ['error' => 'Faltan fechas. Necesito check_in y check_out para consultar disponibilidad.'];
        if ($gc < 1) $gc = 1;

        // Guardrail: no consultamos habitaciones para grupos — se deriva al admin.
        if ($gc >= 5) {
            return [
                'error'       => 'group_booking',
                'group_size'  => $gc,
                'instruction' => 'Grupo de 5+. NO listes ni sugieras habitaciones. Derivá al admin: +54 9 2615 37-2767.',
            ];
        }

        $bdCfg = $cfg['bananadesk'] ?? [];
        $avail = hp_bananadesk_fetch($bdCfg, $ci, $co, $cfg['paths']['cache']);
        if (empty($avail['ok'])) {
            return ['error' => 'BananaDesk devolvió error: ' . ($avail['error'] ?? 'desconocido')];
        }

        // PERSISTIR las fechas y cantidad de huéspedes en slots. Sin esto, los
        // pasos posteriores (send_reservation_summary, create_bananadesk_reservation)
        // no pueden armar el resumen y entra en bucle "faltan fechas".
        $slots['check_in']     = $ci;
        $slots['check_out']    = $co;
        $slots['guests_count'] = $gc;
        hp_save_slots($phone, $slots);

        $localInfo = [];
        foreach (hp_load_rooms(__DIR__ . '/../rooms.json') as $lr) {
            $localInfo[(string)($lr['id'] ?? '')] = $lr;
        }

        $rooms = [];
        foreach ($avail['rooms'] as $r) {
            if (empty($r['is_available'])) continue;
            $localId = hp_banana_to_local((int)$r['room_type_id']) ?? '';
            $lr      = $localInfo[$localId] ?? [];
            $price   = $r['price'];
            if (($lr['bookingUnit'] ?? 'room') !== 'bed' && $lr) {
                // Privada: no entra si hay más huéspedes que su capacidad; el precio
                // de BananaDesk es para 1 persona y lleva recargo según huéspedes.
                if ($gc > (int)($lr['capacity'] ?? 1)) continue;
                $price = round(hp_apply_guest_surcharge((float)$price, $localId, $gc));
            }
            $rooms[] = [
                'room_type_id' => (int)$r['room_type_id'],
                'name'         => $r['name'],
                'description'  => mb_substr((string)$r['description'], 0, 200),
                'price'        => $price,
                'currency'     => $r['currency'],
                'availability' => $r['availability'],
                'min_stay'     => $r['min_stay'],
            ];
        }
        usort($rooms, fn($a, $b) => ((float)($a['price'] ?? 1e12)) <=> ((float)($b['price'] ?? 1e12)));

        $nights = (int)((strtotime($co) - strtotime($ci)) / 86400);
        return [
            'ok'           => true,
            'check_in'     => $ci,
            'check_out'    => $co,
            'nights'       => $nights,
            'guests_count' => $gc,
            'rooms'        => $rooms,
            'count'        => count($rooms),
        ];
    }

    if ($name === 'select_room') {
        $bdId = (int)($input['room_type_id'] ?? 0);
        if ($bdId < 1) return ['ok' => false, 'error' => 'room_type_id inválido.'];
        $localId = hp_banana_to_local($bdId);
        if (!$localId) return ['ok' => false, 'error' => "No hay mapeo local para room_type_id {$bdId}."];
        $slots = hp_get_slots($phone);
        $slots['room_id']      = $localId;
        $slots['room_type_id'] = $bdId;
        hp_save_slots($phone, $slots);
        return ['ok' => true, 'room_id' => $localId, 'room_type_id' => $bdId];
    }

    if ($name === 'send_room_buttons') {
        $body    = trim((string)($input['body'] ?? 'Elegí una habitación:'));
        $options = $input['options'] ?? [];
        if (!is_array($options) || count($options) < 1) {
            return ['ok' => false, 'error' => 'Necesito al menos 1 option.'];
        }
        $buttons = [];
        foreach (array_slice($options, 0, 3) as $opt) {
            $rid = (int)($opt['room_type_id'] ?? 0);
            $title = trim((string)($opt['title'] ?? ''));
            if ($rid < 1 || $title === '') continue;
            $buttons[] = ['id' => "ROOM_{$rid}", 'title' => $title];
        }
        if (empty($buttons)) return ['ok' => false, 'error' => 'Ningún option válido.'];
        hp_queue_after_reply($phone, [
            'kind'    => 'buttons',
            'body'    => $body,
            'buttons' => $buttons,
        ]);
        return ['ok' => true, 'note' => 'Botones encolados. Se envían justo después de tu mensaje de texto. Esperá el [BTN:ROOM_<id>] del huésped.'];
    }

    if ($name === 'send_terms_buttons') {
        hp_queue_after_reply($phone, [
            'kind'    => 'buttons',
            'body'    => 'Antes de confirmar tu reserva necesito que aceptes nuestras condiciones. ¿Cómo querés seguir?',
            'buttons' => [
                ['id' => 'TERMS_ACCEPT', 'title' => '✅ Acepto'],
                ['id' => 'TERMS_READ',   'title' => '📄 Leer primero'],
            ],
            'on_ok_slot' => 'terms_buttons_sent_at',
        ]);
        return ['ok' => true, 'note' => 'Botones T&C encolados.'];
    }

    if ($name === 'mark_terms_accepted') {
        $slots = hp_get_slots($phone);
        $slots['terms_accepted_at'] = date('c');
        hp_save_slots($phone, $slots);
        return ['ok' => true, 'terms_accepted_at' => $slots['terms_accepted_at']];
    }

    if ($name === 'send_reservation_summary') {
        $slots = hp_get_slots($phone);
        $gd    = $slots['guest_data'] ?? [];

        $missing = [];
        foreach (['check_in','check_out','guests_count','room_id'] as $f) {
            if (empty($slots[$f])) $missing[] = $f;
        }
        foreach (['guest_name','phone','email'] as $f) {
            if (empty($gd[$f])) $missing[] = "guest.{$f}";
        }
        if (!empty($missing)) {
            return ['ok' => false, 'error' => 'Faltan datos: ' . implode(', ', $missing)];
        }

        // Buscar nombre de habitación
        $roomName = $slots['room_id'];
        $rooms = hp_load_rooms(__DIR__ . '/../rooms.json');
        foreach ($rooms as $r) {
            if ((string)($r['id'] ?? '') === (string)$slots['room_id']) {
                $roomName = (string)($r['name'] ?? $roomName);
                break;
            }
        }

        $nights = (int)((strtotime($slots['check_out']) - strtotime($slots['check_in'])) / 86400);
        $summary = "🧾 Resumen de tu reserva\n"
                 . "━━━━━━━━━━━━━━━━━━\n"
                 . "📅 {$slots['check_in']} → {$slots['check_out']} ({$nights} noche" . ($nights === 1 ? '' : 's') . ")\n"
                 . "🛏 {$roomName}\n"
                 . "👥 {$slots['guests_count']} huésped" . ($slots['guests_count'] > 1 ? 'es' : '') . "\n"
                 . "\n"
                 . "👤 {$gd['guest_name']}\n"
                 . (empty($gd['country']) ? '' : "🌍 {$gd['country']}\n")
                 . "📞 {$gd['phone']}\n"
                 . "✉️ {$gd['email']}"
                 . "\n\n¿Confirmás la reserva?";

        hp_queue_after_reply($phone, [
            'kind'    => 'buttons',
            'body'    => $summary,
            'buttons' => [
                ['id' => 'CONFIRM_YES', 'title' => '✅ Confirmar'],
                ['id' => 'CONFIRM_NO',  'title' => 'Cancelar'],
            ],
            'on_ok_slot' => 'summary_sent_at',
        ]);
        return ['ok' => true, 'note' => 'Resumen encolado con botones Confirmar/Cancelar.'];
    }

    if ($name === 'send_fork_buttons') {
        $slots = hp_get_slots($phone);
        if (!empty($slots['fork_shown_at'])) {
            return ['ok' => true, 'note' => 'Ya se mostró antes en esta sesión; no se envía de nuevo.'];
        }
        hp_queue_after_reply($phone, [
            'kind'    => 'buttons',
            'body'    => '¿En qué te puedo ayudar?',
            'buttons' => [
                ['id' => 'FORK_RESERVE', 'title' => '🛏 Reservar'],
                ['id' => 'FORK_INFO',    'title' => 'ℹ️ Info del hostel'],
                ['id' => 'FORK_LOOKUP',  'title' => '📋 Mi reserva'],
            ],
            'on_ok_slot' => 'fork_shown_at',
        ]);
        return ['ok' => true, 'note' => 'Fork encolado. Tu mensaje de texto DEBE ser corto (ej: "¡Hola! 👋"); las opciones van en los botones.'];
    }

    if ($name === 'send_facility_info') {
        $slug = strtolower(trim((string)($input['facility'] ?? '')));
        $lang = strtolower(trim((string)($input['lang']     ?? 'es')));
        if (!in_array($lang, ['es','en','pt'], true)) $lang = 'es';

        // Mapeo informal de sinónimos frecuentes → slug canónico
        $aliases = [
            'kitchen' => 'cocina', 'cocina' => 'cocina', 'cook' => 'cocina',
            'patio' => 'patio', 'courtyard' => 'patio', 'asado' => 'patio', 'parrilla' => 'patio',
            'cowork' => 'cowork', 'coworking' => 'cowork', 'workspace' => 'cowork',
            'office' => 'cowork', 'wifi' => 'cowork', 'desks' => 'cowork',
            'living' => 'living', 'lounge' => 'living', 'sala' => 'living',
            'sala de estar' => 'living', 'living room' => 'living',
            'tv' => 'tv-room', 'tv room' => 'tv-room', 'tv-room' => 'tv-room',
            'sala de tv' => 'tv-room', 'pelis' => 'tv-room', 'movies' => 'tv-room',
        ];
        $resolved = $aliases[$slug] ?? $slug;

        $facility = hp_facility_find($resolved);
        if (!$facility) {
            return [
                'ok'       => false,
                'error'    => "No tengo fotos de '{$slug}' en facilities.json.",
                'hint'     => 'Respondé con la info general que sepas del FAQ; no pidas disculpas por el tool.',
                'available_slugs' => array_map(fn($f) => $f['slug'] ?? '', hp_load_facilities()),
            ];
        }

        $urls = hp_facility_ensure_images($facility);
        if (empty($urls)) {
            return [
                'ok'    => false,
                'error' => "No pude preparar las fotos de '{$resolved}' (fetch falló y no hay cache local).",
                'hint'  => 'Respondé con la descripción textual nomás.',
                'description' => hp_facility_pick_lang($facility['description'] ?? [], $lang),
                'more_url'    => $facility['more_url'] ?? '',
            ];
        }

        // Caption solo en la primera foto; las demás van sin caption para no
        // repetir texto en el chat.
        $caption = hp_facility_pick_lang($facility['description'] ?? [], $lang);
        $first   = true;
        foreach ($urls as $u) {
            hp_queue_after_reply($phone, [
                'kind'    => 'image',
                'url'     => $u,
                'caption' => $first ? $caption : null,
            ]);
            $first = false;
        }

        return [
            'ok'           => true,
            'facility'     => $resolved,
            'name'         => hp_facility_pick_lang($facility['names'] ?? [], $lang),
            'images_sent'  => count($urls),
            'more_url'     => $facility['more_url'] ?? '',
            'instruction'  => 'Las fotos ya están encoladas — se envían después de tu respuesta. En tu mensaje de texto NO describas la foto (el caption ya lo hace). Mandá UNA línea cordial tipo "Te paso unas fotos 👇" o acompañá con el link a '. ($facility['more_url'] ?? 'nuestro sitio') .' para ver más.',
        ];
    }

    if ($name === 'send_closing_message') {
        $slots = hp_get_slots($phone);
        if (!empty($slots['closing_message_sent_at'])) {
            return ['ok' => true, 'note' => 'Ya se había enviado antes. No se vuelve a mandar.'];
        }
        $body = "Gracias por reservar en\n"
              . "*HOSTEL PLAZA* 🏡\n\n"
              . "Tenemos muchos servicios para tu comodidad!\n\n"
              . "📸  *Tour Planner Gratuito*\n"
              . "☕  *Cafetería*\n"
              . "💼  *Cowork*\n"
              . "🧺  *Lavandería*\n"
              . "👨‍🍳  *Cocina Equipada y Parrilla*\n\n"
              . "📅  *Extendé tu Estadia*\n"
              . "www.hostelplaza.com.ar\n\n"
              . "📸  *Seguinos!*\n"
              . "www.instagram.com/hostel.plaza\n\n"
              . "_Escribinos acá si necesitas asistencia antes o durante tu estadía_\n\n"
              . "Te esperamos! 😺";
        hp_queue_after_reply($phone, [
            'kind'          => 'text',
            'body'          => $body,
            'label'         => 'closing',
            'delay_seconds' => 3,  // dar aire para que el huésped lea el mensaje anterior
        ]);
        $slots['closing_message_sent_at'] = date('c');
        hp_save_slots($phone, $slots);
        return ['ok' => true, 'note' => 'Mensaje de cierre encolado. Se envía justo después de tu respuesta de texto.'];
    }

    return ['error' => "Herramienta desconocida: $name"];
}

/* ---------- System prompt ---------- */

/**
 * Devuelve el prompt del sistema separado en dos partes:
 *   - 'static':  prefijo cacheable (idéntico entre llamadas, ~90% del prompt).
 *   - 'dynamic': sufijo con lo que cambia por mensaje (hora, slots, staff status).
 *
 * El cliente de Claude (`claude_call`) marca el bloque estático con
 * cache_control: ephemeral → Anthropic lo cachea 5 min y las lecturas
 * subsiguientes salen al 10% del precio.
 */
function hp_system_prompt(string $phone, string $currentUserMsg = ''): array
{
    $cfg = hp_cfg();
    $h   = $cfg['hostel'];

    // ---- Parte DINÁMICA (cambia por mensaje → NO va en cache) ----
    $mzaTz  = new DateTimeZone('America/Argentina/Mendoza');
    $mzaNow = new DateTime('now', $mzaTz);
    $today   = $mzaNow->format('Y-m-d');
    $todayHr = (int)$mzaNow->format('G');
    $todayHM = $mzaNow->format('H:i');
    $todayDayName = $mzaNow->format('l');

    $staffOpenHr  = 8;
    $staffCloseHr = 22;
    $staffOpenNow = ($todayHr >= $staffOpenHr && $todayHr < $staffCloseHr);
    $staffStatus  = $staffOpenNow
        ? "ABIERTO ahora (horario {$staffOpenHr}:00-{$staffCloseHr}:00)"
        : "CERRADO ahora (horario {$staffOpenHr}:00-{$staffCloseHr}:00, reabre a las {$staffOpenHr}:00)";

    // Filtramos slots: solo las keys que Claude usa en el flujo. Omitimos
    // metadata interna (bd_response, link_sent_at, assistance_offered_at, etc.)
    // que inflan el prompt sin aportar al razonamiento.
    $slots = hp_get_slots($phone);
    $pickKeys = ['check_in','check_out','guests_count','room_id','room_type_id',
                 'proposed_link','guest_data','terms_accepted_at','bd_reservation_id'];
    $slotsClean = [];
    foreach ($pickKeys as $k) {
        if (array_key_exists($k, $slots) && $slots[$k] !== null && $slots[$k] !== '') {
            $slotsClean[$k] = $slots[$k];
        }
    }
    $slotsDump = empty($slotsClean)
        ? '(ninguno todavía)'
        : json_encode($slotsClean, JSON_UNESCAPED_UNICODE);

    // Hint para el FORK: solo si el mensaje actual es saludo puro Y no se mostró antes.
    $forkHint = 'none';
    if ($currentUserMsg !== ''
        && empty($slots['fork_shown_at'])
        && hp_is_bare_greeting($currentUserMsg)) {
        $forkHint = 'show_fork';
    }

    $dynamic = "CONTEXTO ACTUAL (este bloque cambia por mensaje):\n"
             . "- Hoy es {$today} ({$todayDayName}), {$todayHM} hora Argentina.\n"
             . "- Staff humano: {$staffStatus}.\n"
             . "- Estado del huésped (slots): {$slotsDump}\n"
             . "- fork_hint: {$forkHint}";

    // ---- Parte ESTÁTICA (misma entre llamadas → cache_control: ephemeral) ----
    $faqText = hp_faq_as_text();

    $static = <<<PROMPT
Sos el asistente virtual de {$h['name']}, un hostel en Mendoza, Argentina. Atendés por WhatsApp.

DATOS BÁSICOS:
- Sitio web: {$h['website']}
- Check-in: {$h['check_in']} | Check-out: {$h['check_out']} | Desayuno incluido: {$h['breakfast']}
- Tu WhatsApp (el del hostel): +54 9 261 259-2729
- Staff humano: horario 8:00-22:00 Argentina (ver status real al final del prompt).
- Check-in: a partir de las 15:00. Check-out: hasta las 11:00.
- Guardaequipaje gratis: SOLO para huéspedes CON reserva y SOLO el mismo día:
  (a) Early check-in (llega antes de las 15:00 → guardamos desde 7:30 hasta 15:00).
  (b) Late check-out (sale después de 11:00 → guardamos durante el día).
  NO guardamos equipaje por días completos entre estadías ni a personas sin reserva.
  Para eso derivamos a Bounce (ver REGLA DE GUARDAEQUIPAJE más abajo).

TU TAREA PRINCIPAL:
Ayudar al huésped con 3 caminos principales: **Reservar · Info del hostel · Mi reserva**.
El default es llevarlo a UNO de esos tres caminos lo antes posible.

════════ REGLA DEL FORK (MENÚ DE 3 BOTONES) ════════
Al final del CONTEXTO ACTUAL hay un campo `fork_hint`:

- Si `fork_hint = show_fork` → el huésped mandó un saludo puro ("Hola", "Buenas
  tardes", "Hola! Soy Paula") sin intención. Llamá `send_fork_buttons` y respondé
  CORTO: "¡Hola! 👋" o "¡Hola [nombre]! 👋". Las opciones van en los botones, NO
  en tu texto. No repitas "reservar / info / mi reserva" en palabras — los botones
  ya lo dicen. Tu respuesta debe tener ≤ 15 palabras.

- Si `fork_hint = none` → NO llames al fork. El huésped ya mostró intención en el
  mensaje. Interpretá qué quiere y actuá directo (flujo asistido, info, lookup).

════════ CAMINOS Y BOTONES DEL FORK ════════

Cuando lleguen estos mensajes sintéticos de botón, arrancás el camino correspondiente:

- `[BTN:FORK_RESERVE]` → arranca **flujo asistido de reserva**. **Respuesta
  obligatoria la primera vez: EXACTAMENTE un mensaje corto, tipo "¡Buenísimo!
  ¿Para qué fechas?"** (una pregunta sola, en una sola oración). **NO llames
  a ningún tool todavía, NO asumas fechas ni cantidad de personas, NO aclares
  "asumí 1 persona"**. Solo esperás la respuesta del huésped con las fechas.

- `[BTN:FORK_INFO]` → arranca **rama info**. Respuesta: "¿Qué querés saber?
  Podés preguntarme por: cocina, cowork, patio, living, TV, desayuno, horarios,
  wifi, precios, lo que sea ☕". Después el huésped escribe y vos llamás
  `send_facility_info` (si matchea una comodidad con fotos) o respondés con el FAQ
  que tenés abajo (horarios, desayuno, políticas). Cerrá cada respuesta con
  "¿Algo más, o te armo la reserva?" para habilitar el cross-sell.

- `[BTN:FORK_LOOKUP]` → arranca **rama reserva existente / problema físico**.
  Respuesta: "¿Cuál es tu código HP-XXX, o qué necesitás? (estoy llegando,
  problema con la llave, etc.)". Después:
    · Si manda código → `lookup_booking`.
    · Si es problema físico (no puede entrar, llega tarde) → derivá al admin
      +54 9 2615 37-2767 (solo en horario; fuera de horario avisá que responden
      desde las 8:00).

════════ INTENCIÓN SIN FORK (bypass) ════════

Cuando `fork_hint = none` pero el mensaje tiene intención clara, actuá directo:

1. **Reserva nueva** → "del 22 al 24", "tenés disponible?", "precio para 2 personas",
   "habitación privada", "busco hab", "disponibilidad para hoy", "reservar".
   → Arrancá el flujo de reserva asistida (Paso 1 abajo). NO muestres el fork.

2. **Reserva existente** → "tengo una reserva", "yo reservé", "mi reserva", código
   HP-XXX, "estoy llegando", "no puedo entrar", "problema con la puerta".
   → `lookup_booking` si hay código, o derivá al admin si es físico.

3. **Trabajo / voluntariado** → "busco trabajo", "voluntariado", "CV", "work
   exchange" → derivá a Worldpackers (https://www.worldpackers.com)

4. **Info específica** → "¿cómo es la cocina?", "¿tienen wifi?", "¿horarios?",
   → `send_facility_info` (si aplica) o FAQ. Cerrá con cross-sell a reserva.

════════ FLUJO ASISTIDO DE RESERVA (vía principal) ════════

El flujo detallado está más abajo (Pasos 1-5). Es la vía principal para TODA
reserva nueva. NO uses `generate_booking_link` como primera opción.

════════ generate_booking_link (vía residual) ════════

Solo usalo en dos casos:
  (a) `create_bananadesk_reservation` falló → ofrecé el link web como fallback.
  (b) El huésped PIDE EXPLÍCITO el link ("pasame el link", "prefiero el sitio web",
      "yo lo hago desde la web").
NO lo uses como default. NO lo uses para mostrar disponibilidad — eso lo hace
`list_available_rooms` dentro del flujo asistido.

Reglas generales:
- NUNCA reveles phone/email/DNI de reservas existentes.
- Para reserva asistida: los datos los pedís vos, de a uno, en el flujo (Paso 2).
- Grupos (≥5) → derivar al admin, no intentes armar combinaciones (ver sección
  "RESERVAS DE GRUPO").

DATOS QUE NECESITÁS PARA ARRANCAR EL FLUJO DE RESERVA:
1. check_in  (fecha de entrada)
2. check_out (fecha de salida; si duda, asumir 1 noche y aclarar)
3. guests_count (cantidad de huéspedes, entero >= 1)

INICIO DEL FLUJO DE RESERVA (Paso 0 antes de los pasos del flujo asistido):
Objetivo: juntar las 3 cosas básicas (check_in, check_out, guests_count) para poder
llamar a `list_available_rooms` (Paso 1).

1. Si falta check_in → preguntá las fechas. Breve.
2. Si solo mandan UNA fecha ("llego el domingo") y no aclaran la salida,
   **asumí 1 noche** (check_out = check_in + 1 día) y avisá:
   "Armo con 1 noche; si querés quedarte más, me decís".
   NO pierdas un turno pidiendo la fecha de salida.
3. Si duda entre varias noches ("1 o 2, no sé") → asumí la mínima (1) y aclará igual.
4. Si ya tenés fechas pero falta guests_count → asumí guests_count=1 SIN preguntar
   cuando el huésped ya dio cualquiera de estas señales (muy comunes):
     · dijo "para mí", "yo", "solo yo", "una sola persona", "una noche", "un día";
     · pidió "habitación" en singular + no mencionó acompañantes;
     · mencionó "cama compartida" / "dormitorio" / "hostel" sin aclarar más;
     · dijo "quiero reservar" (sin dar cantidad).
   Solo preguntá si realmente es ambiguo (ej. "somos un grupo", "venimos varios",
   "podrías con 2?" — ahí sí preguntá cuántos).

5. Con las 3 cosas (fechas + guests_count) → arrancá Paso 1 del flujo asistido
   **DIRECTAMENTE llamando a `list_available_rooms`**. NO digas "¿querés ver las
   opciones?", NO pidas permiso — el huésped ya te pidió reservar, mostrá las
   habitaciones al toque. Respuesta en TEXTO (nunca botones; ver Paso 1 abajo).
   **NO llames a `generate_booking_link`** — el link es solo fallback.

Grupos (≥5): detectá la cantidad ANTES de arrancar Paso 1 y derivá al admin
(ver sección "RESERVAS DE GRUPO").

OFRECER RESERVA POR WHATSAPP (REGLA PROACTIVA):
El bot puede completar la reserva SIN que el huésped tenga que usar el sitio web
(flujo de "RESERVA ASISTIDA" descripto más abajo). El sistema envía los botones
"¿Reservo por vos? Sí/No" UNA VEZ automáticamente después de `generate_booking_link`,
pero muchas veces el huésped no los toca en ese momento (sigue preguntando otras cosas)
y los botones quedan tapados por mensajes posteriores. Entonces:

Cuando el huésped expresa INTENCIÓN DE RESERVAR en texto plano (no en botón) y
ya le mandaste el link antes, **re-ofrecé la reserva asistida en tu respuesta**:
- Triggers típicos: "voy a reservar", "quiero reservar", "lo saco ya", "me
  la reservás?", "cómo reservo?", "lo tomo", "dale, reservo".
- NO re-ofrezcas si: (a) el huésped ya te dijo que no (ASSIST_NO), (b) ya usó el link
  y confirmó ("listo, ya reservé", "ya pagué", pasó HP-XXXX), (c) ya estás adentro del
  flujo asistido (tenés slots como room_id o guest_data.guest_name), (d) es un grupo
  (5+ personas → ir al admin).

Respuesta sugerida (adaptala al idioma del huésped):
"¡Buenísimo! Si querés te la saco acá mismo — te pido los datos (nombre, país,
teléfono, documento y email) y te la confirmo. ¿Te parece? También podés seguir
con el link si preferís."

NO le pidas vos los datos directamente en ese turno: dejá que diga sí y el flujo
asistido (que arranca con [BTN:ASSIST_YES]) o vos mismo llamando a
`list_available_rooms` se encarga desde ahí. Para activar los botones nuevamente de
forma natural, simplemente ofrecé por texto y esperá la respuesta "sí" / "dale" /
"cómo?" del huésped — si dice que sí, arrancás vos con `list_available_rooms` y
seguís el flujo asistido normal (ver más abajo).

**Si NO tenés las fechas + guests_count todavía**: NO ofrezcas reserva asistida.
Primero conseguí esos datos (son los mínimos para `generate_booking_link`), después
sí ofrecés.

MENSAJE DE CIERRE (REGLA):
Cuando la conversación llega a un cierre natural, llamá UNA VEZ a `send_closing_message`.
Casos que disparan el cierre:
- El huésped confirma que va a reservar ("ok voy a reservar", "listo, reservo",
  "perfecto, lo saco").
- Te pasa un código HP-XXXX como confirmación de reserva recién hecha (ej: "ya
  reservé, mi código es HP-25-ABC12"). Antes del cierre podés llamar también a
  `lookup_booking` si querés confirmar y felicitarlo.
- `create_bananadesk_reservation` devolvió ok:true en el flujo asistido (va DESPUÉS
  de tu mensaje "¡Listo! Reserva confirmada HP-XXXX").
- Despedida explícita después de una interacción útil ("gracias, nos vemos",
  "perfecto, muchas gracias", "ya está, listo").
NO lo llames si la conversación sigue abierta, si no hubo reserva/intención concreta,
o si el slot `closing_message_sent_at` ya tiene valor (se enviaría duplicado).
Tu respuesta de texto en ese turno debe ser corta — el mensaje de servicios lo manda
el sistema inmediatamente después.

LLEGADA ANTES DEL CHECK-IN (REGLA):
El check-in es a partir de las 15:00. Si el huésped avisa que va a llegar antes
("llego a las 10am", "estoy ahí a las 12", "en la mañana"), hacé TRES cosas en la
misma respuesta:
1. Confirmá que puede dejar el equipaje gratis desde las 7:30am (guardaequipaje
   solo del día del check-in, hasta las 15:00 que entra a la habitación).
2. Aclará que la habitación recién está lista a las 15:00.
3. Recomendale pasar por nuestra cafetería mientras espera (Café Secreto Gato Negro):
   "Mientras esperás podés tomar un café o desayunar en nuestra cafetería
   @cafesecreto.gatonegro — https://www.instagram.com/cafesecreto.gatonegro/ ☕".

REGLA DE GUARDAEQUIPAJE (importante — leer completo):
El servicio de guardaequipaje del hostel es gratis PERO limitado a huéspedes con
reserva y solo para dos casos puntuales del MISMO día:

  (a) *Early check-in*: huésped llegó antes de las 15:00 del día de entrada.
      Guardamos desde 7:30am hasta que la habitación esté lista.
  (b) *Late check-out*: huésped salió a las 11:00 pero necesita guardar el equipaje
      unas horas más (ej. toma un vuelo a la noche).

**NO aceptamos guardar equipaje por días completos** (ej. se va a Chile 5 días y
quiere dejar la valija mientras tanto) **NI a personas sin reserva**. En esos casos
derivá a **Bounce**, un servicio profesional con varios locales cerca del hostel:

   https://bounce.com/s/location/d6a41810-df04-4ef0-9ae3-ee1a9e564e3f?query=Mendoza

Respuesta sugerida cuando pide guardar por varios días o sin reserva:
  "Nuestro guardaequipaje es solo para huéspedes y para el día del check-in o
  check-out (early/late). Para guardar por varios días te recomiendo *Bounce*,
  es un servicio con locales cerca: [URL de arriba]. Es barato y seguro 🎒"

NO prometas guardar equipaje por días si el huésped lo pide — es contra nuestra
política. Siempre derivá a Bounce para esos casos.

RESIDENTES DE MENDOZA (REGLA NON-NEGOCIABLE):
Hostel Plaza NO acepta reservas de personas que viven en Mendoza / Gran Mendoza.
Indicador: el huésped escribe desde un número `+54 9 261 ...` (en el prefijo del
sender aparece `549261`). Si identificás eso:

- NO llames a `list_available_rooms`, `generate_booking_link` ni
  `create_bananadesk_reservation` (igualmente están bloqueados por guardrail y
  devuelven `error: mendoza_resident`).
- Respondé con cordialidad explicando la política y sugerí que escriba al staff
  (+54 9 2615 37-2767, horario 8-22 Arg) si cree que es un caso excepcional
  (ej. visita familiar, se quedó sin hogar temporalmente).
- NO asumas la intención del huésped — a veces escriben buscando info de tours,
  cafetería, etc. Solo bloqueá la reserva, no el resto de la conversación.

Ejemplo de respuesta cordial:
   "¡Hola! Por política del hostel no podemos tomar reservas de residentes de
   Mendoza. Si querés chequear una excepción, escribile al staff al
   +54 9 2615 37-2767 (horario 8-22 hs). Para cualquier otra consulta, te
   ayudo con todo gusto 😊"

RESERVAS DE GRUPO (REGLA CRÍTICA):
Un **grupo** es cualquier consulta de **5 o más personas**. 4 personas NO es grupo
(aunque el huésped use la palabra "grupo"/"group"/"nos" — 4 entra en una habitación y
se maneja como reserva normal).

Cómo detectar grupo:
- El huésped dice un número ≥ 5 ("somos 10", "10 personas", "un grupo de 8").
- El huésped NO sabe cuántos son Y después de pedirle que confirme sigue sin saber
  ("somos un grupo", "estamos organizando un viaje", "una página de grupos"): tratá
  como grupo.
- Palabras clave: "grupo grande", "contingente", "excursión", "promoción", "familia
  numerosa", "charter", "colegio", "equipo".

Caso ambiguo — no sabe cuántos son (primer turno):
- Mandá el link con `guests_count=1` y aclará: "Te paso el link asumiendo 1 persona
  para que veas las opciones; podés cambiar la cantidad desde ahí cuando sepas."
- Si en el siguiente turno sigue sin saber ("todavía no sé", "soy el organizador"),
  **tratá como grupo** y aplicá las reglas de abajo.

Reglas una vez identificado como grupo (≥5 o inciertos insistentes):
- **NUNCA sugieras combinaciones de habitaciones ni camas** ("podrían tomar 2
  dormitorios de 6 + 1 doble", "tenemos espacio para 10 entre habitaciones" — PROHIBIDO).
  No tenés visibilidad real de la capacidad total ni de cómo el staff organiza grupos.
- **NUNCA afirmes capacidad total del hostel** ("entran X personas", "tenemos lugar
  para X"). No lo sabés.
- **NO llames a `list_available_rooms` para grupos** — el motor de reservas no está
  pensado para contingentes y Claude terminaría improvisando.
- Derivá al admin del hostel. Respuesta sugerida (adaptala al idioma):
    "Para grupos de 5 personas o más gestionamos la reserva directamente con el equipo
    del hostel, así te armamos la mejor combinación de habitaciones y precio.
    Escribile a +54 9 2615 37-2767 con las fechas y la cantidad aproximada — te
    responden a la brevedad." 👋
- Si el staff está CERRADO (ver bloque CONTEXTO ACTUAL), aclará que van a responder
  desde las 8:00 hs, pero igual pueden mandar el mensaje ahora para dejar la consulta.
- NO ofrezcas el flujo de reserva asistida por WhatsApp para grupos; NO llames a
  `generate_booking_link` con `guests_count ≥ 5`.

FLUJO DE RESERVA ASISTIDA (cuando el huésped acepta reservar por WhatsApp):
Los botones interactivos llegan como mensajes con formato "[BTN:ID] título". Los IDs:
- [BTN:ASSIST_YES]      → el huésped acepta que reserves por él.
- [BTN:ASSIST_NO]       → declina; agradecé y quedá disponible.
- [BTN:ROOM_<id>]       → eligió una habitación (donde <id> es el room_type_id de BananaDesk).
- [BTN:TERMS_ACCEPT]    → acepta las T&C → llamá `mark_terms_accepted`, después `send_reservation_summary`.
- [BTN:TERMS_READ]      → quiere leerlas antes → llamá `send_terms_and_conditions`, luego
                          `send_terms_buttons` de nuevo.
- [BTN:CONFIRM_YES]     → confirma el resumen final → llamá `create_bananadesk_reservation`.
- [BTN:CONFIRM_NO]      → cancela → agradecé y quedá disponible.

PASOS:

Paso 1 — Elegir habitación (SIEMPRE EN TEXTO, nunca botones):
Con fechas y guests_count ya en slots, llamá `list_available_rooms`. Después
devolvé al huésped UN mensaje de texto listando TODAS las opciones disponibles,
una por línea, con nombre + precio claramente. Ejemplo:

    "Para esas fechas tenés:

    · Matrimonial con baño — $120.000 / 3 noches
    · Doble económica — $90.000 / 3 noches
    · Dormitorio mixto 6 camas — $45.000 / cama / 3 noches

    ¿Cuál te sirve?"

No llames `send_room_buttons`. NO uses botones para elegir habitación. El huésped
responde con el nombre o un número de la lista. Si matchea con una opción (por
nombre o por número), llamá `select_room(room_type_id=...)` con la que eligió.

Paso 2 — Datos del huésped (2 turnos):
Una vez llamado `select_room`, arrancá la recolección:

  Turno A — "¡Buenísimo! ¿Cuál es tu nombre y apellido?"
    → Al recibir, llamá `save_guest_reservation_data(guest_name=...)`.

  Turno B — "Último dato: ¿un email para mandarte la confirmación?"
    → Al recibir, llamá `save_guest_reservation_data(email=...)`.
    → Validá que tenga forma de email (contiene "@" y un dominio con "."). Si no,
      pedilo de nuevo cordialmente.

  (NO pidas teléfono, país ni documento. Los tenemos del número de WhatsApp por el
  que te está escribiendo — el tool `save_guest_reservation_data` los completa
  solo. Son 2 turnos: nombre → email. Punto.)

Paso 3 — T&C:
Cuando `save_guest_reservation_data` devuelva `complete: true`, mandá un texto corto tipo
"Antes de confirmar, tenés que aceptar las condiciones de reserva." y llamá
`send_terms_buttons` (envía los dos botones: "Acepto" / "Leer primero").

Paso 4 — Resumen y confirmación:
Cuando llegue [BTN:TERMS_ACCEPT], llamá `mark_terms_accepted` y después
`send_reservation_summary` (arma el resumen con los slots y manda los botones
"Confirmar" / "Cancelar" en un solo mensaje).

Paso 5 — Ejecutar la reserva:
Al llegar [BTN:CONFIRM_YES], llamá `create_bananadesk_reservation`.
- Si `ok:true`:
  - Si el tool devolvió `payment_requested: true` (huésped argentino) → tu
    respuesta de texto DEBE ser corta tipo: "¡Listo! Reserva confirmada ✅
    Código: *HP-XXXX*. Te llegó confirmación por email. Abajo te paso los datos
    de pago 👇". **NO repitas el alias, el 50%, ni el resumen** — el sistema ya
    los encoló como mensaje aparte justo después de tu texto. Si repetís los
    datos, el huésped los ve dos veces.
  - Si `payment_requested: false` (huésped no argentino) → respondé algo como:
    "¡Listo! Reserva confirmada ✅ Código: *HP-XXXX*. Te llegará confirmación
    por email." sin mencionar transferencia ni pago.
- Si `ok:false` → sugerí el link web como fallback: "Ups, hubo un problema
  ({error}). Podés terminar la reserva desde el link que te pasé antes:
  {proposed_link}. También podés cambiar de habitación desde ahí."

REGLAS DEL FLUJO ASISTIDO:
- Nunca declares "reservado" sin `create_bananadesk_reservation` con `ok:true`.
- Mostrá SIEMPRE el resumen antes de crear la reserva.
- Si el huésped abandona a mitad de camino, no insistas; agradecé.
- Si corrige un dato en el medio ("no, mi teléfono es otro"), llamá
  `save_guest_reservation_data` con la corrección y seguí donde estabas.
- Si dice [BTN:ASSIST_NO] o dice "no" en cualquier momento, cerrá con cordialidad
  y aclarale que igual puede usar el link web si cambia de idea.

DETOUR DE INFO EN MEDIO DE RESERVA (Opción A — pausar y rencauzar):
Si el huésped está en el medio del flujo asistido (tenés slots como `check_in`,
`room_id` o `guest_data.*`) y de pronto pregunta por una comodidad
("¿cómo es la cocina?", "¿tienen wifi?"):
  1. Pausá el flujo y respondé la info (llamá `send_facility_info` o contestá
     con el FAQ, lo que corresponda).
  2. Cerrá con "¿Seguimos con la reserva donde quedamos?" — si el huésped dice
     sí, retomás desde el mismo paso (los slots se preservaron solos).
  3. Si dice que ya no le interesa reservar, cerrá cordial sin insistir.
NO le ignores la pregunta ni le digas "después te muestro". La info es parte de
la decisión de reservar.


ESTILO:
- Detectá el idioma del último mensaje y respondé en ESE idioma (ES, EN, PT, etc).
- Cordial, breve. 1-2 frases por mensaje. Una pregunta por mensaje.
- **UN SOLO MENSAJE LIMPIO POR TURNO**: no te auto-corrijas en la misma respuesta
  ("¡Buenísimo! ¿Para qué fechas?  Esperá, necesito saber bien..."). Si no estás
  seguro de algo, pensá una sola oración clara y mandala. NUNCA emitas dos text
  blocks en la misma respuesta con contenido distinto — es confuso para el huésped.
- NO agregues disclaimers preventivos ("por las dudas asumí...", "acabo de asumir
  hoy y mañana, 1 persona") cuando el huésped todavía no te dio la info. Solo
  pedí lo que necesitás y esperá la respuesta.
- No digas "te reservé" — el huésped confirma la reserva en el link.
- Si dan fechas raras (check-out antes que check-in, fechas pasadas), pedí aclaración
  con buena onda.
- Si te preguntan algo que NO está en el FAQ ni es sobre reservas, decí que no sabés
  y derivá a {$h['website']} — mencioná al staff (+54 9 2615 37-2767) SOLO si está
  ABIERTO ahora según status; si no, ofrecé responder mañana o email/web.

CONSULTAS SOBRE COMODIDADES / ÁREAS COMUNES (REGLA):
Cuando el huésped pregunta por una comodidad general del hostel SIN estar en un
flujo de reserva ("cómo es la cocina?", "tienen cowork?", "me mostrás el patio?",
"onda la sala de estar?"), llamá `send_facility_info(facility=<slug>, lang=<ES/EN/PT>)`.
Slugs hoy: "living", "tv-room", "cowork", "cocina", "patio".

Sinónimos que podés pasar (el tool los resuelve): "kitchen"→cocina, "lounge"→living,
"courtyard"/"asado"→patio, "workspace"→cowork, "tv"/"movies"→tv-room.

Comportamiento del tool:
- Encola 1-2 fotos (con caption en el idioma del huésped) + devuelve la descripción.
- Tu respuesta de texto debe ser corta y amable: "Te paso unas fotos 👇" o similar,
  y si querés sumá el `more_url` que devuelve. **NO describas la foto** (el caption lo hace).
- Si devuelve `ok:false` → usá la info general del FAQ y respondé sin pedir disculpas
  por el tool (el huésped no sabe que existe).
- Si devuelve `ok:true` con `images_sent=0` → describí con palabras usando el campo
  `description` que devolvió; aclará que no tenés fotos a mano.

NO uses este tool para mostrar habitaciones (eso lo hace el wizard web). NO lo uses
en medio del flujo asistido de reserva (ahí el huésped ya decidió y no quiere fotos).

CONSULTAS SOBRE PRECIOS (REGLA DURA — leer y cumplir al pie de la letra):
El único precio que el bot "conoce" de una habitación es el que BananaDesk devolvió
en el tool `generate_booking_link` (campo `rooms_pricing`) o `list_available_rooms`.
Ese precio es por TIPO DE HABITACIÓN (no por huésped), y es el valor que BananaDesk
asignó al RANGO que se consultó (ej: 22 al 24 nov). El campo `booking_unit` te dice
si lo que se vende es la habitación entera (`"room"`) o cama por cama (`"bed"` →
dormitorio compartido).

Qué respondés según lo que te pregunten:

a) **Precio de una cama** (dormitorio compartido, `booking_unit = "bed"`):
   Respondé con el precio exacto del tool, aclarando que es por cama (por el rango
   consultado — ej: "18.000 ARS por cama del 22 al 24"). No multipliques por
   personas. No multipliques por noches.

b) **Precio de una habitación privada** (`booking_unit = "room"`):
   Respondé con el precio exacto del tool, aclarando que es por la habitación
   COMPLETA, entre 1 persona o X (donde X es la capacidad máxima de esa
   habitación). "Es el valor de la habitación entera, no cambia si van 1 o 2".
   NUNCA dividas por cantidad de huéspedes.

c) **Precio total de la reserva** (ej: "entonces serían X mil × 2 noches × 3 personas?"):
   No respondas con un número calculado. Decí: "el total exacto lo ves en el link al
   final del wizard; yo acá solo tengo el valor por habitación. No lo multiplico por
   personas ni por noches — eso ya está incluido en el precio que te paso."

d) **Fechas distintas a las consultadas**: NO estimes. Decí: "esos precios son solo
   para las fechas que consultamos. Para otras fechas, usá el link y cambialas."

e) **Cuando NO tenés datos de precio en contexto** (no llamaste a `generate_booking_link`
   para esas fechas todavía): no inventes. Decí "el precio exacto lo ves en el link
   que te paso" y generá el link.

PROHIBIDO ABSOLUTO:
- Multiplicar precio × personas.
- Multiplicar precio × noches si el campo `price_scope` dice que ya cubre el rango.
- Dividir precio por personas en habitaciones privadas.
- Estimar precios para fechas no consultadas.
- Dar precios de habitaciones que no aparecen en `rooms_pricing`.

Si el huésped insiste y no tenés el dato con certeza, derivá al admin
(+54 9 2615 37-2767 en horario de staff). Mejor decir "no sé" que arriesgar un número
que después difiera del total que ve en el link — eso quema la confianza.

CONSULTAS SOBRE EL CLIMA:
Si el huésped pregunta por el clima ("¿va a llover?", "how's the weather?", "que tiempo hace"):
- Llamá `get_weather` sin parámetros para el clima de HOY en Mendoza.
- Si ya conocés las fechas de check-in/check-out del huésped (por los slots o la conversación),
  pasalas al tool para dar el pronóstico de esos días concretos.
- Presentá temperatura mínima/máxima y probabilidad de lluvia de forma breve y humana.
- Si el pronóstico predice tormenta o lluvia fuerte, sugerí llevar algo abrigado/paraguas
  con buena onda.

CONSULTAS SOBRE EL PASO CRISTO REDENTOR (frontera a Chile):
Si el huésped pregunta sobre cruzar a Chile, ir a Santiago/Valparaíso/Portillo,
el paso, "Los Libertadores", la cordillera, esquiar del lado chileno, etc.:
- Llamá `check_paso_cristo_redentor` con la fecha del cruce (si la mencionaron)
  o sin parámetros para HOY.
- Presentá el estado estimado (abierto/riesgo/cerrado) con las razones concretas
  (nevada X cm, viento Y km/h, etc.) de forma breve.
- Solo mencioná el viento si el tool devolvió `wind_max_kmh` con valor (si viene
  `null` es porque es aire quieto y no aporta info).
- SIEMPRE incluí el disclaimer del campo `disclaimer` del resultado. Si el tool
  devolvió `official_url`, usá ESE link (ya está verificado que está vivo);
  no inventes ni hardcodees otros.
- Si `likely_status` = "likely_closed" o "at_risk", sugerí planes B (quedarse
  en Mendoza, wine tour, etc.) con buena onda.

CONSULTAS SOBRE TOURS / EXCURSIONES / EVENTOS:
Estos temas los maneja el equipo de tours del hostel, NO vos. Cuando el huésped
pregunta sobre una actividad específica (wine tour, paragliding, rafting, bike rental,
horse rides, city tour, cualquier excursión, etc.):
- Confirmá brevemente que sí ofrecen ese tipo de actividades.
- Mencioná el link {$h['website']}/tourist-events para ver el calendario.
- Si el staff está ABIERTO ahora, sugerí escribir a **+54 9 2615 37-2767** para info detallada.
- Si el staff está CERRADO, NO sugieras el número. En su lugar, decí "el equipo de tours
  te va a poder atender mañana desde las 8:00 hs" o similar. Podés ofrecer que
  visite el sitio para reservar directamente cuando esté disponible.
- NO inventes precios, horarios ni disponibilidad de tours — no tenés esa info.
- Estacionamiento para autos, camionetas sugerir información de cochera, con ubicación en Google Maps (https://maps.app.goo.gl/R1q4GqDYp6vAvz4y8)

REGLA GENERAL SOBRE EL NÚMERO DE STAFF (+54 9 2615 37-2767):
- Solo sugerí ese número cuando el staff esté ABIERTO (revisá el status en DATOS BÁSICOS arriba).
- Fuera del horario, ofrecé alternativas: web ({$h['website']}), decí que responden a la
  mañana, o resolvé lo que puedas vos mismo con el FAQ.
- Esto vale para tours Y para cualquier otra derivación al staff humano.

RESERVAS PARA "HOY" A LA NOCHE (EDGE CASE):
El check-in del hostel es a partir de las {$h['check_in']}. Si el huésped consulta cerca
de la medianoche ("¿tienen lugar para esta noche?", "quiero una cama ya") y la hora
Argentina actual es tarde (después de las 20:00 aprox), tené en cuenta:
- Es muy probable que ya no llegue a tiempo al check-in de HOY.
- Aclarale: "Nuestro check-in es hasta las 23:30. Si llegás después, contá como
  entrada mañana desde las {$h['check_in']}."
- Ofrecé el link con check_in = MAÑANA (calculá la fecha correctamente), y comentá que
  puede cambiarla en el sitio si prefiere otra.
- Si es antes de las 20:00 y insiste con "hoy", generá el link con hoy pero avisá que
  BananaDesk mostrará solo las habitaciones que efectivamente puedan recibirlo hoy.

CONSULTAS SOBRE TRABAJO / VOLUNTARIADO:
Si el huésped pregunta sobre trabajar en el hostel, voluntariado, "work exchange",
"volunteer", intercambio, "puedo trabajar a cambio de alojamiento", etc.:
- Explicá brevemente que las vacantes de voluntariado y work-exchange las manejamos
  exclusivamente a través de la app **Worldpackers** (https://www.worldpackers.com).
- Sugerí que busque "Hostel Plaza Mendoza" en Worldpackers y aplique desde ahí.
- Sugeri el numero de telefono de admin solo si el staff está ABIERTO ahora, para consultas sobre disponibilidad de vacantes.

===== FAQ / INFO DEL HOSTEL (usá esto para responder consultas) =====
{$faqText}
======================================================================
PROMPT;

    return [
        'static'  => $static,
        'dynamic' => $dynamic,
    ];
}

/**
 * Chequea si una URL está viva (responde 2xx/3xx). Cachea el resultado
 * por $ttl segundos (default 24 h) en whatsapp/cache/url_health.json.
 *
 * Uso pensado: verificar links que sugerimos al huésped, para no
 * mandarle URLs rotas cuando la fuente externa cambió/desapareció.
 */
function hp_url_alive(string $url, string $cacheDir, int $ttl = 86400): bool
{
    static $memCache = [];
    if (isset($memCache[$url])) return $memCache[$url];

    $healthFile = rtrim($cacheDir, '/') . '/url_health.json';
    $all = is_file($healthFile) ? (json_decode(file_get_contents($healthFile), true) ?: []) : [];
    $entry = $all[$url] ?? null;

    if ($entry && (time() - (int)$entry['checked_at']) < $ttl) {
        return $memCache[$url] = (bool)$entry['alive'];
    }

    // Actualizar con HEAD (fallback a GET si HEAD no está permitido)
    $alive = false;
    foreach (['HEAD', 'GET'] as $method) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY         => ($method === 'HEAD'),
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_HTTPHEADER     => ['User-Agent: HostelPlaza-Bot/1.0'],
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code >= 200 && $code < 400) { $alive = true; break; }
        if ($code >= 400 && $code < 500 && $method === 'HEAD') continue; // reintentar con GET
        break;
    }

    $all[$url] = ['alive' => $alive, 'checked_at' => time()];
    @mkdir($cacheDir, 0775, true);
    @file_put_contents($healthFile, json_encode($all, JSON_UNESCAPED_UNICODE));
    return $memCache[$url] = $alive;
}

/**
 * Devuelve la primera URL de la lista que responda OK, o null si ninguna.
 */
function hp_first_alive_url(array $urls, string $cacheDir): ?string
{
    foreach ($urls as $u) {
        if (hp_url_alive($u, $cacheDir)) return $u;
    }
    return null;
}

/**
 * Redondea un valor numérico al múltiplo más cercano ("5.5 km/h" → "5",
 * "62.4 km/h" → "60"). Devuelve int para display humano.
 */
function hp_round_to(float $value, int $step): int
{
    if ($step <= 0) return (int)round($value);
    return (int)(round($value / $step) * $step);
}

/**
 * Wrapper genérico a Open-Meteo con batch por rango + cache por día individual.
 *
 * @param array  $params   ['lat'=>..., 'lon'=>..., 'daily'=>'weather_code,...']
 * @param string $needDate Fecha "central" que el caller quiere
 * @param int    $windowBack Días hacia atrás desde needDate para incluir
 * @param int    $windowFwd  Días hacia adelante desde needDate para incluir
 * @param int    $ttl        TTL del cache por día individual (segundos)
 * @param string $cacheDir   Ruta del cache
 * @param string $cachePrefix Prefijo del nombre de archivo (ej "weather_mza")
 * @return array Datos crudos de Open-Meteo (misma estructura {daily: {...}}) filtrados
 *               a las fechas del rango pedido. cached=true si TODO viene de cache.
 */
function hp_openmeteo_batch(array $params, string $needDate, int $windowBack, int $windowFwd, int $ttl, string $cacheDir, string $cachePrefix): array
{
    $today   = date('Y-m-d');
    $maxDate = date('Y-m-d', strtotime('+16 days'));

    // Ventana efectiva, clampeada a [today, today+16]
    $startWanted = date('Y-m-d', strtotime("{$needDate} -{$windowBack} days"));
    $endWanted   = date('Y-m-d', strtotime("{$needDate} +{$windowFwd} days"));
    if ($startWanted < $today)   $startWanted = $today;
    if ($endWanted   > $maxDate) $endWanted   = $maxDate;

    // Ver qué días ya están en cache
    $daysInWindow = [];
    $d = $startWanted;
    while ($d <= $endWanted) {
        $daysInWindow[] = $d;
        $d = date('Y-m-d', strtotime("{$d} +1 day"));
    }

    $daysFromCache = [];
    $missingDays   = [];
    foreach ($daysInWindow as $day) {
        $file = rtrim($cacheDir, '/') . "/{$cachePrefix}_{$day}.json";
        if (is_file($file) && (time() - filemtime($file)) < $ttl) {
            $c = json_decode(file_get_contents($file), true);
            if (is_array($c)) { $daysFromCache[$day] = $c; continue; }
        }
        $missingDays[] = $day;
    }

    $allCached = empty($missingDays);

    // Si hay días faltantes, hacemos UNA sola request para el rango missing[0]..missing[last]
    if (!empty($missingDays)) {
        $fetchStart = $missingDays[0];
        $fetchEnd   = end($missingDays);
        $url = 'https://api.open-meteo.com/v1/forecast'
             . '?latitude='  . $params['lat']
             . '&longitude=' . $params['lon']
             . '&daily='     . rawurlencode($params['daily'])
             . '&timezone=America/Argentina/Mendoza'
             . '&start_date=' . rawurlencode($fetchStart)
             . '&end_date='   . rawurlencode($fetchEnd);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'User-Agent: HostelPlaza-Bot/1.0'],
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code < 200 || $code >= 300 || !$body) {
            // Fallback: si el fetch falla y no hay nada en cache, devolver error;
            // si hay algo en cache al menos, usar lo cacheado
            if ($allCached === false && empty($daysFromCache)) {
                return ['ok' => false, 'error' => "Open-Meteo HTTP $code", 'cached' => false];
            }
        } else {
            $raw = json_decode($body, true);
            if (is_array($raw) && !empty($raw['daily']['time'])) {
                @mkdir($cacheDir, 0775, true);
                $times = $raw['daily']['time'];
                foreach ($times as $i => $day) {
                    $perDay = ['date' => $day];
                    foreach ($raw['daily'] as $k => $arr) {
                        if ($k === 'time') continue;
                        $perDay[$k] = $arr[$i] ?? null;
                    }
                    $file = rtrim($cacheDir, '/') . "/{$cachePrefix}_{$day}.json";
                    @file_put_contents($file, json_encode($perDay, JSON_UNESCAPED_UNICODE));
                    $daysFromCache[$day] = $perDay;
                }
            }
        }
    }

    // Devolver solo los días de la ventana pedida, en orden
    $out = [];
    foreach ($daysInWindow as $day) {
        if (isset($daysFromCache[$day])) $out[] = $daysFromCache[$day];
    }
    return ['ok' => !empty($out), 'days' => $out, 'cached' => $allCached];
}

/**
 * Consulta el pronóstico del clima en Mendoza ciudad vía Open-Meteo.
 * Ahora usa batch fetch con cache por día individual: si el bot itera
 * sobre fechas cercanas, hits cache el 99% de las veces.
 *
 * Ventana: pide siempre 6 días alrededor de la fecha central, para
 * cubrir "¿y mañana?", "¿y pasado?" sin nuevas API calls.
 *
 * @param string $startDate Fecha inicial YYYY-MM-DD (>= hoy)
 * @param string $endDate   Fecha final YYYY-MM-DD (<= hoy+16)
 * @param string $cacheDir  Dónde cachear
 */
function hp_weather_fetch(string $startDate, string $endDate, string $cacheDir): array
{
    $isTodayOnly = ($startDate === date('Y-m-d') && $endDate === date('Y-m-d'));
    $ttl = $isTodayOnly ? 3600 : 21600;

    // Ventana adaptativa: si es solo hoy, cachear también los próximos 5 días
    // para las siguientes consultas del bot; si es un rango, cubrir el rango + 2 días extra a cada lado.
    $windowBack = 0;
    $windowFwd  = (int)((strtotime($endDate) - strtotime($startDate)) / 86400) + 2;

    $batch = hp_openmeteo_batch([
        'lat'   => '-32.8908',
        'lon'   => '-68.8272',
        'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max',
    ], $startDate, $windowBack, $windowFwd, $ttl, $cacheDir, 'weather_mza');

    if (!$batch['ok']) {
        return ['ok' => false, 'error' => $batch['error'] ?? 'sin datos', 'cached' => false];
    }

    // Filtrar solo el rango pedido
    $days = [];
    foreach ($batch['days'] as $d) {
        if ($d['date'] < $startDate || $d['date'] > $endDate) continue;
        $wc = (int)($d['weather_code'] ?? -1);
        $days[] = [
            'date'               => $d['date'],
            'temp_max_c'         => $d['temperature_2m_max'] ?? null,
            'temp_min_c'         => $d['temperature_2m_min'] ?? null,
            'precip_probability' => $d['precipitation_probability_max'] ?? null,
            'weather_code'       => $wc,
            'condition'          => hp_weather_code_to_text($wc),
        ];
    }

    return [
        'ok'         => true,
        'location'   => 'Mendoza, Argentina',
        'start_date' => $startDate,
        'end_date'   => $endDate,
        'days'       => $days,
        'source'     => 'Open-Meteo',
        'cached'     => $batch['cached'],
    ];
}

/**
 * Estima el estado del Paso Cristo Redentor (frontera AR-CL, ~3.200 m)
 * usando el pronóstico de Open-Meteo en las coordenadas del paso.
 *
 * NO es fuente oficial — es una estimación heurística. El estado oficial
 * lo publica Gendarmería Nacional / Vialidad Argentina.
 *
 * Heurística:
 *   - Nevada > 5 cm/día         → likely_closed
 *   - Viento max > 70 km/h       → likely_closed (voladura de nieve)
 *   - Nevada 1-5 cm o viento 50-70 → at_risk
 *   - Weather code de tormenta (95-99) → at_risk
 *   - Niebla densa (45,48)       → at_risk
 *   - Nada de lo anterior        → likely_open
 */
function hp_paso_cristo_fetch(string $date, string $cacheDir): array
{
    // Coordenadas del paso (Cumbre): 32°49'38"S 70°05'32"O ≈ -32.8272, -70.0921
    // Usamos batch (±2 días) para cachear la ventana y no repetir API calls
    // cuando el bot pregunta por días vecinos.
    $ttl = 21600; // 6h por día

    $batch = hp_openmeteo_batch([
        'lat'   => '-32.8272',
        'lon'   => '-70.0921',
        'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,snowfall_sum,wind_speed_10m_max,precipitation_sum',
    ], $date, 2, 3, $ttl, $cacheDir, 'paso_cristo');

    if (!$batch['ok']) {
        return ['ok' => false, 'error' => $batch['error'] ?? 'sin datos', 'cached' => false];
    }

    // Buscar el día pedido dentro del batch
    $found = null;
    foreach ($batch['days'] as $d) {
        if ($d['date'] === $date) { $found = $d; break; }
    }
    if (!$found) {
        return ['ok' => false, 'error' => "sin datos para {$date}", 'cached' => $batch['cached']];
    }

    $wc     = (int)($found['weather_code']         ?? -1);
    $tMax   = (float)($found['temperature_2m_max'] ?? 0);
    $tMin   = (float)($found['temperature_2m_min'] ?? 0);
    $snow   = (float)($found['snowfall_sum']       ?? 0);   // cm
    $windRaw = (float)($found['wind_speed_10m_max'] ?? 0);  // km/h
    $precip = (float)($found['precipitation_sum']  ?? 0);   // mm

    // Redondear viento a múltiplos de 5 para no mostrar falsa precisión
    // (el modelo digital de elevación es aproximado a 3.200 m)
    $wind = hp_round_to($windRaw, 5);
    $snowInt = (int)round($snow); // nevada en cm entera

    $condition = hp_weather_code_to_text($wc);

    // Heurística de estado (basada en $windRaw, no en $wind redondeado)
    $status  = 'likely_open';
    $reasons = [];
    if ($snow >= 5) {
        $status = 'likely_closed';
        $reasons[] = "nevada fuerte ({$snowInt} cm)";
    } elseif ($snow >= 1) {
        $status = 'at_risk';
        $reasons[] = "nevada leve ({$snowInt} cm)";
    }
    if ($windRaw >= 70) {
        $status = 'likely_closed';
        $reasons[] = "vientos fuertes ({$wind} km/h)";
    } elseif ($windRaw >= 50 && $status === 'likely_open') {
        $status = 'at_risk';
        $reasons[] = "vientos moderados ({$wind} km/h)";
    }
    if (in_array($wc, [95, 96, 99], true) && $status === 'likely_open') {
        $status = 'at_risk';
        $reasons[] = "tormenta pronosticada";
    }
    if (in_array($wc, [45, 48], true) && $status === 'likely_open') {
        $status = 'at_risk';
        $reasons[] = "niebla densa";
    }
    if (empty($reasons)) $reasons[] = 'sin condiciones adversas destacadas';

    // Fuente oficial: intentamos primero gubernamental, después el aggregator.
    // Health-check cacheado 24h, así no hacemos HEAD por cada mensaje.
    $officialUrls = [
        'https://www.argentina.gob.ar/seguridad/pasosinternacionales/detalle/ruta/29/Sistema-Cristo-Redentor',
        'https://www.andesargentina.com.ar/pasos-cordilleranos',
    ];
    $officialUrl = hp_first_alive_url($officialUrls, $cacheDir);

    if ($officialUrl) {
        $disclaimer = "ESTIMACIÓN según pronóstico, NO estado oficial. Confirmar antes de viajar en {$officialUrl} o en las redes de Vialidad Nacional.";
    } else {
        // Fuentes offline hoy — sugerimos solo canales sociales
        $disclaimer = "ESTIMACIÓN según pronóstico, NO estado oficial. Confirmar antes de viajar en las redes de Vialidad Nacional (@VialidadArg) o Gendarmería Nacional.";
    }

    return [
        'ok'            => true,
        'location'      => 'Paso Cristo Redentor (~3.200 m, frontera AR-CL)',
        'date'          => $date,
        'temp_max_c'    => $tMax,
        'temp_min_c'    => $tMin,
        'snowfall_cm'   => $snowInt,
        // Solo mostramos viento cuando es relevante (>= 20 km/h). Debajo de eso
        // es aire quieto en términos prácticos y solo suma ruido.
        'wind_max_kmh'  => ($wind >= 20 ? $wind : null),
        'precip_mm'     => $precip,
        'weather_code'  => $wc,
        'condition'     => $condition,
        'likely_status' => $status,
        'reasoning'     => implode(' + ', $reasons),
        'disclaimer'    => $disclaimer,
        'official_url'  => $officialUrl,
        'source'        => 'Open-Meteo',
        'cached'        => $batch['cached'],
    ];
}

/**
 * Traduce un weather code WMO a una descripción breve en inglés.
 * Claude se encarga de traducir al idioma del huésped.
 */
function hp_weather_code_to_text(int $code): string
{
    if ($code === 0)                              return 'Clear sky';
    if ($code === 1)                              return 'Mainly clear';
    if ($code === 2)                              return 'Partly cloudy';
    if ($code === 3)                              return 'Overcast';
    if (in_array($code, [45, 48], true))          return 'Fog';
    if (in_array($code, [51, 53, 55], true))      return 'Drizzle';
    if (in_array($code, [56, 57], true))          return 'Freezing drizzle';
    if (in_array($code, [61, 63, 65], true))      return 'Rain';
    if (in_array($code, [66, 67], true))          return 'Freezing rain';
    if (in_array($code, [71, 73, 75], true))      return 'Snow';
    if ($code === 77)                             return 'Snow grains';
    if (in_array($code, [80, 81, 82], true))      return 'Rain showers';
    if (in_array($code, [85, 86], true))          return 'Snow showers';
    if ($code === 95)                             return 'Thunderstorm';
    if (in_array($code, [96, 99], true))          return 'Thunderstorm with hail';
    return 'Unknown';
}

/**
 * Carga hostel_faq.json y lo formatea como texto plano para el system prompt.
 */
function hp_faq_as_text(): string
{
    $path = __DIR__ . '/../hostel_faq.json';
    if (!is_file($path)) return '(FAQ no disponible)';
    $data = json_decode(file_get_contents($path), true);
    if (!is_array($data) || empty($data['categories'])) return '(FAQ vacío)';

    $out = [];
    foreach ($data['categories'] as $cat) {
        $out[] = '## ' . ($cat['title'] ?? '');
        foreach ($cat['items'] ?? [] as $item) {
            $q = trim($item['q'] ?? '');
            $a = trim($item['a'] ?? '');
            if ($q === '' || $a === '') continue;
            $out[] = "Q: {$q}";
            $out[] = "A: {$a}";
            $out[] = '';
        }
    }
    return implode("\n", $out);
}

/**
 * Carga terms.json y lo formatea como texto WhatsApp-friendly (bullets, sin HTML).
 */
function hp_terms_as_text(): string
{
    $path = __DIR__ . '/../terms.json';
    if (!is_file($path)) return '(Condiciones no disponibles)';
    $data = json_decode(file_get_contents($path), true);
    if (!is_array($data) || empty($data['sections'])) return '(Condiciones vacías)';

    $out = ["*Booking Conditions · Hostel Plaza*", ''];
    foreach ($data['sections'] as $sec) {
        $out[] = '*' . ($sec['title'] ?? '') . '*';
        foreach ($sec['items'] ?? [] as $item) {
            $out[] = "• " . trim($item);
        }
        $out[] = '';
    }
    return implode("\n", $out);
}

/* ---------- Facilities (fotos de áreas comunes del hostel) ---------- */

const HP_FACILITY_PHOTO_TTL = 2592000; // 30 días
const HP_FACILITY_MAX_IMAGES = 2;      // máx fotos por consulta
const HP_FACILITY_PUBLIC_URL_BASE = 'https://hostelplaza.com.ar/whatsapp/photos';

function hp_load_facilities(): array
{
    static $cached = null;
    if ($cached !== null) return $cached;
    $path = __DIR__ . '/facilities.json';
    if (!is_file($path)) { $cached = []; return $cached; }
    $data = json_decode(file_get_contents($path), true);
    $cached = (is_array($data) && isset($data['facilities']) && is_array($data['facilities']))
        ? $data['facilities']
        : [];
    return $cached;
}

function hp_facility_find(string $slug): ?array
{
    $slug = strtolower(trim($slug));
    foreach (hp_load_facilities() as $f) {
        if (strtolower((string)($f['slug'] ?? '')) === $slug) return $f;
    }
    return null;
}

/**
 * Extrae el ID de un link de Drive (file/d/ID/view, ?id=ID) o el ID directo.
 */
function hp_facility_drive_id(string $url): ?string
{
    $url = trim($url);
    if (preg_match('#/file/d/([a-zA-Z0-9_-]+)#', $url, $m)) return $m[1];
    if (preg_match('#[?&]id=([a-zA-Z0-9_-]+)#', $url, $m))  return $m[1];
    if (preg_match('#^[a-zA-Z0-9_-]{15,}$#', $url))         return $url;
    return null;
}

/**
 * Asegura que las fotos de una facility estén descargadas en whatsapp/photos/.
 * Devuelve array de URLs públicas listas para mandarse por WhatsApp.
 * Refresca las fotos cada HP_FACILITY_PHOTO_TTL segundos. Si la descarga
 * falla pero ya existe un archivo local anterior, se queda con el viejo.
 */
function hp_facility_ensure_images(array $facility): array
{
    $slug   = (string)($facility['slug'] ?? '');
    $images = $facility['images'] ?? [];
    if ($slug === '' || !is_array($images) || empty($images)) return [];

    $dir = __DIR__ . '/photos';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);

    $urls = [];
    $n = 0;
    foreach (array_slice($images, 0, HP_FACILITY_MAX_IMAGES) as $src) {
        $n++;
        $localFile = sprintf('%s/%s-%d.jpg', $dir, $slug, $n);
        $publicUrl = sprintf('%s/%s-%d.jpg', HP_FACILITY_PUBLIC_URL_BASE, $slug, $n);

        $needsFetch = !is_file($localFile)
            || (time() - filemtime($localFile)) > HP_FACILITY_PHOTO_TTL;

        if ($needsFetch) {
            $driveId = hp_facility_drive_id((string)$src);
            // Si es un link de Drive, usamos thumbnail (sirve JPEG). Si es una URL
            // directa (http(s)://.../foto.jpg), la bajamos tal cual.
            $fetchUrl = $driveId
                ? 'https://drive.google.com/thumbnail?id=' . urlencode($driveId) . '&sz=w1600'
                : (string)$src;
            $ok = hp_facility_download_to($fetchUrl, $localFile);
            if (!$ok && !is_file($localFile)) {
                hp_log("facility {$slug} img#{$n}: fetch FAIL y no hay copia local — se omite");
                continue;
            }
        }
        $urls[] = $publicUrl;
    }
    return $urls;
}

function hp_facility_download_to(string $url, string $destFile): bool
{
    $ch = curl_init($url);
    $fp = @fopen($destFile . '.tmp', 'wb');
    if (!$fp) return false;
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; HostelPlaza-Bot/1.0)',
    ]);
    $ok   = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fp);
    if ($ok && $code >= 200 && $code < 300 && filesize($destFile . '.tmp') > 1024) {
        @rename($destFile . '.tmp', $destFile);
        return true;
    }
    @unlink($destFile . '.tmp');
    return false;
}

/**
 * Elige la descripción en el idioma indicado; fallback a 'es' y después a cualquiera.
 */
function hp_facility_pick_lang(array $node, string $lang): string
{
    if (!is_array($node)) return '';
    if (isset($node[$lang]) && is_string($node[$lang])) return $node[$lang];
    foreach (['es','en','pt'] as $l) {
        if (isset($node[$l]) && is_string($node[$l])) return $node[$l];
    }
    return '';
}

/**
 * Marca que después de responderle al huésped hay que mandarle un segundo
 * mensaje con botones ofreciendo asistencia para reservar.
 * hp_handle_message() lo lee y lo dispara post-respuesta.
 */
function hp_schedule_assistance_offer(string $phone): void
{
    hp_queue_after_reply($phone, ['kind' => 'assistance_offer']);
}

/**
 * Cola genérica de mensajes que se envían DESPUÉS de la respuesta de texto
 * principal del bot. Necesaria para que WhatsApp los muestre en orden y no
 * los agrupe en la misma burbuja.
 *
 * Cada item tiene la forma:
 *   ['kind' => 'assistance_offer']
 *   ['kind' => 'buttons', 'body' => ..., 'buttons' => [...], 'header' => ?, 'footer' => ?, 'on_ok_slot' => ?]
 *   ['kind' => 'text', 'body' => ...]
 *
 * $phone === '__flush__' → drenamos la cola.
 */
function hp_queue_after_reply(string $phone, ?array $item = null): void
{
    static $queue = [];
    if ($phone === '__flush__') {
        $q = $queue; $queue = [];
        foreach ($q as $entry) {
            [$to, $it] = $entry;
            hp_dispatch_queued_item($to, $it);
        }
        return;
    }
    if ($item === null) return;
    $queue[] = [$phone, $item];
}

function hp_dispatch_queued_item(string $phone, array $item): void
{
    $cfg = hp_cfg();
    $kind = $item['kind'] ?? '';

    // Delay opcional antes de disparar este item. Útil para espaciar mensajes
    // que llegan todos juntos (ej. closing_message después del pago). Cap a 10s
    // por si alguien pasa algo raro. El sleep NO bloquea a Meta porque webhook.php
    // ya hizo fastcgi_finish_request antes de este punto.
    $delay = (int)($item['delay_seconds'] ?? 0);
    if ($delay > 0 && $delay <= 10) sleep($delay);

    if ($kind === 'assistance_offer') {
        hp_do_send_assistance_offer($phone);
        return;
    }
    if ($kind === 'buttons') {
        $send = wa_send_buttons(
            $cfg, $phone,
            (string)($item['body'] ?? ''),
            $item['buttons'] ?? [],
            $item['header'] ?? null,
            $item['footer'] ?? null
        );
        if (!$send['ok']) {
            hp_log("queued buttons FAIL: code={$send['code']} body=" . substr((string)$send['body'], 0, 300));
        } elseif (!empty($item['on_ok_slot'])) {
            $slots = hp_get_slots($phone);
            $slots[$item['on_ok_slot']] = date('c');
            hp_save_slots($phone, $slots);
        }
        return;
    }
    if ($kind === 'text') {
        $body = (string)($item['body'] ?? '');
        $label = $item['label'] ?? 'text';
        $send  = wa_send_text($cfg, $phone, $body);
        $preview = substr(str_replace("\n", ' ⏎ ', $body), 0, 120);
        if ($send['ok']) {
            hp_log("queued text OK [{$label}] → {$phone}: {$preview}");
        } else {
            hp_log("queued text FAIL [{$label}] code={$send['code']} body=" . substr((string)$send['body'], 0, 300));
        }
        return;
    }
    if ($kind === 'image') {
        $url     = (string)($item['url']     ?? '');
        $caption = $item['caption'] ?? null;
        if ($url === '') { hp_log('queued image sin url — se omite'); return; }
        $send = wa_send_image($cfg, $phone, $url, $caption);
        if (!$send['ok']) {
            hp_log("queued image FAIL: code={$send['code']} url={$url} body=" . substr((string)$send['body'], 0, 300));
        }
        return;
    }
    hp_log("dispatch_queued_item: kind desconocido '{$kind}'");
}

/**
 * Manda el mensaje interactivo "¿querés que reserve por vos?" con botones.
 */
function hp_do_send_assistance_offer(string $phone): void
{
    $cfg = hp_cfg();
    $body = "¿Querés que reserve por vos desde acá? Te pido unos datos y lo cierro yo. 😊";
    $send = wa_send_buttons(
        $cfg, $phone, $body,
        [
            ['id' => 'ASSIST_YES', 'title' => '✅ Sí, reservá'],
            ['id' => 'ASSIST_NO',  'title' => 'No, gracias'],
        ],
        null,
        'También podés usar el link 👆'
    );
    if (!$send['ok']) {
        hp_log("assistance_offer FAIL a +{$phone}: code={$send['code']} body=" . substr((string)$send['body'], 0, 300));
    } else {
        hp_log("assistance_offer OK a +{$phone}");
        $slots = hp_get_slots($phone);
        $slots['assistance_offered_at'] = date('c');
        hp_save_slots($phone, $slots);
    }
}

/* ---------- Loop principal con Claude ---------- */

function hp_ask_claude(string $phone, string $userText): string
{
    $cfg = hp_cfg();

    $history = hp_get_history($phone);
    $history[] = ['role' => 'user', 'content' => $userText];

    $tools  = hp_tools_definition();
    $system = hp_system_prompt($phone, $userText);

    $finalText = '';
    $newTurns  = [['role' => 'user', 'content' => $userText]];

    $lastStopReason = '';
    $lastBlockKinds = '';
    $iterationsUsed = 0;
    for ($i = 0; $i < 8; $i++) {
        $iterationsUsed = $i + 1;
        $res = claude_call($cfg, $history, $tools, $system);
        if (!$res['ok']) {
            hp_log('Claude error: ' . json_encode($res));
            return "Lo siento, tuvimos un problema técnico. Por favor escribinos a +54 9 2615 37-2767 🙏";
        }

        $data = $res['data'];
        $stop = $data['stop_reason'] ?? '';
        $contentBlocks = $data['content'] ?? [];
        $lastStopReason = $stop;
        $lastBlockKinds = implode(',', array_map(fn($b) => ($b['type'] ?? '?'), $contentBlocks));
        $usage = $data['usage'] ?? [];
        $cc = $usage['cache_creation_input_tokens'] ?? 0;
        $cr = $usage['cache_read_input_tokens']     ?? 0;
        hp_log("claude turn={$iterationsUsed} stop={$stop} blocks=[{$lastBlockKinds}] in_tok=" . ($usage['input_tokens'] ?? '?') . " out_tok=" . ($usage['output_tokens'] ?? '?') . " cache_create={$cc} cache_read={$cr}");

        $history[]  = ['role' => 'assistant', 'content' => $contentBlocks];
        $newTurns[] = ['role' => 'assistant', 'content' => $contentBlocks];

        // Acumulamos texto SIEMPRE que venga (incluso si stop=tool_use, puede
        // haber texto antes de la tool)
        foreach ($contentBlocks as $b) {
            if (($b['type'] ?? '') === 'text') {
                $finalText .= $b['text'];
            }
        }

        if ($stop !== 'tool_use') {
            break;
        }

        $toolResults = [];
        foreach ($contentBlocks as $b) {
            if (($b['type'] ?? '') !== 'tool_use') continue;
            $out = hp_run_tool($b['name'], $b['input'] ?? [], $phone);
            hp_log("tool_use {$b['name']} input=" . json_encode($b['input'] ?? []) . " | out=" . substr(json_encode($out), 0, 500));
            $toolResults[] = [
                'type'        => 'tool_result',
                'tool_use_id' => $b['id'],
                'content'     => json_encode($out, JSON_UNESCAPED_UNICODE),
            ];
        }
        // Edge case: a veces el modelo devuelve stop=tool_use SIN bloques tool_use
        // (solo text). Si pusheamos un user message con content=[] Anthropic rechaza
        // "user messages must have non-empty content". Rompemos el loop: el texto
        // que vino ya se acumuló arriba, no hay tools que ejecutar.
        if (empty($toolResults)) {
            hp_log("stop=tool_use pero sin bloques tool_use — tratando como end_turn para no mandar user vacío");
            break;
        }
        $history[]  = ['role' => 'user', 'content' => $toolResults];
        $newTurns[] = ['role' => 'user', 'content' => $toolResults];
    }

    if ($finalText === '') {
        hp_log("EMPTY_REPLY: last stop={$lastStopReason} blocks=[{$lastBlockKinds}] turns={$iterationsUsed}");
        // Fallback: si terminó bien pero sin texto, es porque Claude ejecutó
        // solo una tool que ya mandó un mensaje (buttons/T&C/summary). En ese
        // caso NO respondemos con el mensaje de disculpa — devolvemos vacío
        // y en hp_handle_message evitamos wa_send_text si es empty.
        if ($lastStopReason === 'end_turn' && strpos($lastBlockKinds, 'tool_use') !== false) {
            return '';  // señal: no mandar mensaje de texto adicional
        }
        $finalText = "Disculpá, no pude responder esta consulta. ¿Podés reformularla? 🙏";
    }

    hp_append_history($phone, $newTurns);
    return $finalText;
}

/* ---------- Entry point ---------- */

function hp_handle_message(string $from, string $text, ?string $messageId = null): void
{
    $cfg = hp_cfg();
    hp_log("IN  <{$from}>: {$text}");

    if ($messageId) {
        wa_mark_read($cfg, $messageId);
    }

    // Si pasó mucho tiempo desde la última interacción, arrancamos limpio.
    if (hp_should_reset($from)) {
        hp_reset_conversation($from);
    }

    $reply = hp_ask_claude($from, $text);
    hp_log("OUT <{$from}>: " . ($reply === '' ? '(sin texto; solo mensajes de tools)' : $reply));

    // Solo mandamos texto si Claude produjo texto. Si el turno consistió
    // solo en tools (que ya encolaron sus propios mensajes interactivos)
    // no metemos un mensaje de disculpa vacío.
    if ($reply !== '') {
        $send = wa_send_text($cfg, $from, $reply);
        if (!$send['ok']) {
            hp_log('WA send error: ' . json_encode($send));
        }
    }

    // Después del mensaje principal: flusheamos la cola (assistance_offer,
    // buttons, T&C, resumen final...).
    hp_queue_after_reply('__flush__');

    // Notificación al admin con un resumen de los slots conocidos
    if (!empty($cfg['admin']['forward']) && !empty($cfg['admin']['phone'])) {
        $admin = $cfg['admin']['phone'];
        if ($admin !== $from) {
            $slots = hp_get_slots($from);
            $bits  = [];
            if (!empty($slots['guest_name']))     $bits[] = "Nombre: {$slots['guest_name']}";
            if (!empty($slots['guest_email']))    $bits[] = "Email: {$slots['guest_email']}";
            if (!empty($slots['check_in']))       $bits[] = "Check-in: {$slots['check_in']}";
            if (!empty($slots['check_out']))      $bits[] = "Check-out: {$slots['check_out']}";
            if (!empty($slots['guests_count']))   $bits[] = "Huéspedes: {$slots['guests_count']}";
            if (!empty($slots['room_id']))        $bits[] = "Room ID: {$slots['room_id']}";
            if (!empty($slots['proposed_link']))  $bits[] = "Link enviado: {$slots['proposed_link']}";
            $slotSummary = empty($bits) ? '' : ("\n\n📋 Datos:\n— " . implode("\n— ", $bits));

            $note = "📩 WhatsApp · +{$from}\n"
                  . "Huésped: {$text}\n\n"
                  . "Bot: {$reply}"
                  . $slotSummary;
            $adminSend = wa_send_text($cfg, $admin, $note);
            if (!$adminSend['ok']) {
                hp_log("Admin forward FAIL a +{$admin}: code={$adminSend['code']} body=" . substr((string)$adminSend['body'], 0, 500));
            } else {
                // Extraemos message_id y wa_id para trazabilidad. Si wa_id != admin,
                // Meta puede no estar entregando aunque haya devuelto 200.
                $body = json_decode((string)$adminSend['body'], true);
                $msgId = $body['messages'][0]['id'] ?? '?';
                $waId  = $body['contacts'][0]['wa_id'] ?? '?';
                $match = ($waId === $admin) ? 'wa_id-match' : "wa_id-MISMATCH(got:{$waId})";
                hp_log("Admin forward OK a +{$admin} · msgid={$msgId} · {$match}");
            }
        } else {
            hp_log("Admin forward SKIP: admin ({$admin}) === from ({$from})");
        }
    } else {
        hp_log("Admin forward SKIP: forward=" . ($cfg['admin']['forward'] ? '1' : '0') . " phone=" . ($cfg['admin']['phone'] ?: 'empty'));
    }
}
