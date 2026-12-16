# Bot de WhatsApp · Hostel Plaza — Requerimientos actuales

Documento de referencia de **todo lo que el bot hace hoy** (features,
tools, flujos, reglas y guardrails). Se actualiza cuando se agrega una
capacidad nueva.

Para la parte de arquitectura, deploy, credenciales, caché y logs,
ver `README.md`. Este archivo es solo sobre **capacidades funcionales**.

---

## 1. Resumen ejecutivo

El bot atiende WhatsApp del hostel (`+54 9 261 259-2729`). Usa
**Claude Sonnet 4.5** como motor de lenguaje y **BananaDesk** como
fuente de verdad para precios y disponibilidad. Tiene memoria por número
de teléfono (`conversations.json`) con slots persistentes.

Objetivos declarados:

1. Responder consultas generales (servicios, políticas, tours, clima).
2. Mandar links de reserva pre-cargados con fechas y cantidad de huéspedes.
3. Completar la reserva end-to-end por WhatsApp (flujo asistido) sin que
   el huésped tenga que pasar por la web.
4. Dar info de reservas existentes a partir del código `HP-XXXX`.
5. Sugerir café, tours, Worldpackers, admin humano, según el caso.
6. No perder plata (ver sección 9, prompt caching).

---

## 2. Canales de entrada

El webhook (`webhook.php`) acepta:

- **Mensajes de texto**: se procesan tal cual.
- **Botones interactivos (type=interactive)**: se traducen a texto sintético
  `[BTN:<ID>] <título visible>` para que Claude los interprete
  (`ASSIST_YES`, `ASSIST_NO`, `ROOM_<id>`, `TERMS_ACCEPT`, `TERMS_READ`,
  `CONFIRM_YES`, `CONFIRM_NO`).
- **Otros tipos** (audio, imagen, ubicación, reacción, stickers, etc.):
  respuesta genérica cordial pidiendo texto. No se intenta transcribir.

---

## 3. Memoria y sesión

- `conversations.json` guarda por número: `history` (mensajes recientes) +
  `slots` (datos semánticos).
- `history_turns = 3` turnos de historia enviados a Claude por cada mensaje
  (reducido de 5 para bajar tokens tras activar caching).
- **Auto-reset**: si pasaron `reset_after_hours = 6` horas sin mensajes,
  se borra historial y slots → conversación arranca de cero.
- **Auto-purge**: cada ~20 guardados se limpian entradas con más de
  `purge_after_days = 30` días de inactividad.
- **Slots whitelisteados** al armar el system prompt (para no inflar tokens):
  `check_in`, `check_out`, `guests_count`, `room_id`, `room_type_id`,
  `proposed_link`, `guest_data`, `terms_accepted_at`, `bd_reservation_id`.

---

## 4. Idiomas

El bot detecta el idioma del último mensaje del huésped y responde en el
mismo. Testeado con ES / EN / PT. No hay mapeos fijos de respuestas — Claude
traduce todo de su conocimiento.

---

## 5. Horario de atención del staff humano

Hardcodeado: **8:00 – 22:00 hora Argentina** (`America/Argentina/Mendoza`).

- Si el staff está ABIERTO → el bot puede derivar a `+54 9 2615 37-2767`
  (admin del hostel) cuando corresponde.
- Si está CERRADO → el bot NO sugiere el número de admin; en su lugar, ofrece
  web, dice que responden desde las 8:00 o resuelve con el FAQ.

Se inyecta en el prompt dinámico de cada llamada como `staff_status`.

---

## 6. Tools (capacidades del bot)

Todas las tools están registradas en `hp_tools_definition()` y manejadas en
`hp_run_tool()` en `whatsapp/agent.php`.

### 6.1 Reservas nuevas

- **`generate_booking_link(check_in, check_out, guests_count)`**
  Arma el link a `hostelplaza.com.ar/book.php` con los parámetros y lo
  persiste en el slot `proposed_link`. Además devuelve `rooms_pricing`
  (precios reales de BananaDesk para ese rango, con `booking_unit` =
  `"room"` o `"bed"`) para que el bot pueda contestar consultas de precio
  sin inventar. Agenda un segundo mensaje automático con botones
  `ASSIST_YES / ASSIST_NO` ofreciendo reserva asistida.
  **Guardrail**: si `guests_count >= 5` → error `group_booking` (ver 7.5).

- **`list_available_rooms(check_in?, check_out?, guests_count?)`**
  Consulta BananaDesk para las fechas y devuelve un array de habitaciones
  disponibles con precio, `booking_unit`, disponibilidad y min_stay.
  Default de fechas/huéspedes viene de slots si no se pasan.
  **Guardrail**: si `guests_count >= 5` → error `group_booking`.

- **`send_room_buttons(body, options[])`**
  Encola un mensaje interactivo con hasta 3 botones para elegir habitación;
  cada botón dispara `[BTN:ROOM_<room_type_id>]`.

- **`select_room(room_type_id)`**
  Mapea `room_type_id` (BananaDesk) a `room_id` local y persiste ambos
  slots.

- **`save_guest_reservation_data(guest_name?, country?, phone?, id_type?,
  id_number?, email?)`**
  Guarda incrementalmente los datos del huésped (uso: slot-filling). Reporta
  `complete: true/false` y qué falta en `missing[]`.
  Requeridos para `complete`: name, country, phone, id_type, id_number, email.

- **`send_terms_buttons()`**
  Encola mensaje con dos botones: `TERMS_ACCEPT` / `TERMS_READ`.

- **`send_terms_and_conditions()`**
  Manda las T&C completas como mensaje de texto (fuente: `terms.json`).

- **`mark_terms_accepted()`**
  Setea el slot `terms_accepted_at`.

- **`send_reservation_summary()`**
  Arma el resumen final desde slots (fechas, noches, habitación, huéspedes,
  nombre, país, teléfono, documento, email) y lo encola con dos botones:
  `CONFIRM_YES` / `CONFIRM_NO`.

- **`create_bananadesk_reservation()`**
  Valida todos los slots requeridos + `terms_accepted_at`, mapea `room_id →
  room_type_id`, llama a `hp_bananadesk_reserve()` y guarda también la
  reserva en `bookings.json` con un código `HP-YYMM-XXXXX` local. Si falla,
  sugiere el link web como fallback.
  **Side-effects al confirmar (ok:true):**
  - Calcula `totalPrice` (ARS) desde el cache de BananaDesk + recargo por
    huéspedes (misma lógica que `generate_booking_link`).
  - **Envía mail de confirmación** al huésped vía `hp_mail_booking()` +
    `hp_send_mail()` — mismo template que el flujo web; idioma default `es`.
  - **Solicitud de pago** (solo huéspedes argentinos, prefijo `+549`): encola
    un mensaje aparte con el **alias HOSTELPLAZA** (Matías Daszkal), el total
    y el **50% a transferir**. El bot no verifica la transferencia — solo deja
    el pedido para que lo resuelva el staff. El tool devuelve
    `payment_requested: true` y `payment_note` con instrucciones para que
    Claude NO repita la info en su texto.
  - Métricas del canal WhatsApp se miden desde `/insights`, no desde GA4.
    (GA4 queda solo para el canal web — ver `book.php`.)

### 6.2 Reservas existentes

- **`lookup_booking(reservation_id)`**
  Busca en `bookings.json` por código `HP-XXXX` o `HP-YYMM-XXXXX`
  (case-insensitive). Devuelve datos **no sensibles**: fechas, habitación,
  estado, total, notas. **Nunca** devuelve teléfono/email/DNI.

### 6.3 Clima y paso cordillerano

- **`get_weather(check_in?, check_out?)`**
  Open-Meteo gratis, sin API key. Si no se pasan fechas → clima de HOY.
  Si hay fechas → pronóstico día por día (hasta 16 días). Códigos WMO.
  Batch + cache por día en `whatsapp/cache/`.

- **`check_paso_cristo_redentor(date?)`**
  Estima estado del paso Argentina–Chile (~3200 m) según nieve, viento y
  visibilidad del día. Devuelve `likely_open / at_risk / likely_closed`,
  datos del pronóstico y un disclaimer con link oficial verificado
  (health-check con fallback cascada: `argentina.gob.ar` primero).

### 6.4 Comodidades / áreas comunes (fotos)

- **`send_facility_info(facility, lang?)`**
  Envía 1–2 fotos de una comodidad del hostel (living, tv-room, cowork,
  cocina, patio) con caption corto en el idioma del huésped. Las fotos
  salen de `whatsapp/facilities.json` (links de Drive), se cachean
  localmente en `whatsapp/photos/<slug>-N.jpg` por 30 días y se sirven
  públicamente a WhatsApp desde `hostelplaza.com.ar/whatsapp/photos/`.
  El tool resuelve sinónimos ("kitchen"→cocina, "courtyard"→patio, etc.).
  Devuelve también `more_url` para que el bot acompañe con un link al sitio.

### 6.5 Cierre de conversación

- **`send_closing_message()`**
  Encola el mensaje de servicios + redes (Tour Planner, Cafetería, Cowork,
  Lavandería, Cocina y Parrilla, link a `hostelplaza.com.ar`, Instagram
  `@hostel.plaza`). Se dispara cuando el huésped confirma reserva, pasa
  `HP-XXXX`, o la conversación cierra con cordialidad. Idempotente — se
  marca `closing_message_sent_at` para no duplicar.

---

## 7. Flujos conversacionales

### 7.1 Menú principal (FORK) — default para saludos puros

Cuando el huésped manda un saludo puro ("Hola", "Buenas tardes", "Hola! Soy X")
el bot responde corto y encola **3 botones interactivos**:

- 🛏 **Reservar** (`[BTN:FORK_RESERVE]`)
- ℹ️ **Info del hostel** (`[BTN:FORK_INFO]`)
- 📋 **Mi reserva** (`[BTN:FORK_LOOKUP]`)

Detección: `hp_is_bare_greeting($text)` — regex sobre el mensaje del huésped.
Pasa el resultado al prompt vía campo `fork_hint: show_fork|none` en el bloque
dinámico. Claude llama `send_fork_buttons` solo si el hint lo indica. Idempotente
por slot `fork_shown_at`.

**Fallback no-texto** (sticker/imagen/audio): el `webhook.php` responde con
texto cordial + encola el mismo fork, sin pasar por Claude.

### 7.2 Bypass del fork (intención clara)

Si el primer mensaje del huésped ya tiene intención (fechas, "disponibilidad",
"precio", "tengo una reserva", "voluntariado", "cómo es la cocina", código HP-),
el bot **omite el fork** y actúa directo:

- Reserva → inicia el flujo asistido (7.3).
- Reserva existente → `lookup_booking` o deriva al admin (si es problema físico).
- Info específica → `send_facility_info` o FAQ.
- Trabajo / voluntariado → deriva a Worldpackers.

### 7.3 Flujo de reserva asistida (vía PRINCIPAL end-to-end por WhatsApp)

Disparado por `[BTN:FORK_RESERVE]` o por intención de reserva directa. Pasos:

0. **Juntar datos básicos** (si faltan): fechas + cantidad de huéspedes.
   Si solo hay 1 fecha o duda entre noches → asumir 1 noche.
1. **Elegir habitación**: `list_available_rooms` → listar en texto + `send_room_buttons`.
2. **Datos del huésped (2 turnos)**: nombre → email. El tool auto-completa phone y
   país desde el número de WhatsApp.
3. **T&C**: `send_terms_buttons` → `TERMS_ACCEPT` o `TERMS_READ`.
4. **Resumen + confirmación**: `send_reservation_summary` con `CONFIRM_YES` / `CONFIRM_NO`.
5. **Ejecutar**: `create_bananadesk_reservation`. Éxito → HP-XXXX + closing.
   Fallo → fallback a `generate_booking_link` (link web).

### 7.4 Rama INFO (`[BTN:FORK_INFO]`)

El bot pregunta "¿Qué querés saber?" y el huésped escribe. Según lo que diga:

- **Comodidad con fotos** (cocina, cowork, patio, living, tv-room) →
  `send_facility_info` (1-2 fotos + caption).
- **Info sin fotos** (desayuno, horarios, wifi, precios, políticas) → responde
  usando el FAQ (`hostel_faq.json`) del system prompt.

Cada respuesta cierra con texto suelto: *"¿Algo más, o te armo la reserva?"* —
si dice sí, salta al flujo asistido (cross-sell).

### 7.5 Rama LOOKUP (`[BTN:FORK_LOOKUP]`)

El bot pregunta "¿Cuál es tu código HP-XXX, o qué necesitás?". Si hay código →
`lookup_booking`. Si es problema físico (no puede entrar, llega tarde) → deriva
a `+54 9 2615 37-2767` (horario) o avisa que responden desde las 8:00.

### 7.6 Detour de info en medio de reserva (Opción A)

Si el huésped está en el flujo asistido (tiene slots `check_in` / `room_id` /
`guest_data`) y pregunta por info ("¿cómo es la cocina?"), el bot:
1. Pausa el flujo y responde la info.
2. Cierra con "¿Seguimos con la reserva donde quedamos?".
3. Si dice sí, retoma desde el mismo paso (slots preservados).

### 7.7 Rol residual de `generate_booking_link`

Ya NO es la vía principal. Se llama solo en 2 casos:
- `create_bananadesk_reservation` falla → ofrecerlo como fallback.
- El huésped pide explícito ("pasame el link", "prefiero la web").

### 7.8 Precios — regla dura

El único precio que el bot "conoce" es el devuelto por BananaDesk en el
tool. Reglas:

- Habitación compartida (`booking_unit="bed"`): precio por cama.
- Habitación privada (`booking_unit="room"`): precio por la habitación
  entera, no por persona.
- **Prohibido**: multiplicar por personas, multiplicar por noches (ya
  incluido en el precio), dividir por personas, estimar fechas distintas,
  inventar habitaciones.
- Si piden el "total de la reserva" calculado, derivar al link.
- Si no tiene datos, derivar al link o al admin (en horario).

### 7.8bis Residentes de Mendoza (política non-negociable)

Hostel Plaza NO acepta reservas de personas que viven en Mendoza / Gran Mendoza
(ver `terms.json` → General Conditions). Detección: el bot mira el prefijo del
sender; si es `+54 9 261 ...` (en E.164: `549261...`), asume residente de Mendoza.

Guardrail en 3 tools:
- `generate_booking_link` → devuelve `error: mendoza_resident`.
- `list_available_rooms` → idem.
- `create_bananadesk_reservation` → idem (última capa, bloquea aunque Claude
  ignore las otras).

Regla en el system prompt: respuesta cordial explicando la política, derivar al
staff (+54 9 2615 37-2767 en horario) por si hay excepción. El resto de la
conversación (info, tours, etc.) sigue disponible normalmente — solo se bloquea
la reserva.

Falsos positivos posibles: turista con SIM de Mendoza. Edge case raro; se
resuelve por derivación manual al staff.

### 7.9 Grupos (5 o más personas)

- Detección: huésped dice ≥5, o no sabe cuántos son y lo mantiene tras
  insistir, o usa palabras como "grupo grande", "contingente", "charter",
  "colegio", "equipo".
- 4 personas NO es grupo aunque digan "grupo".
- Acción: derivar al admin `+54 9 2615 37-2767`, respetando horario. **No**
  sugerir combinaciones de habitaciones ni afirmar capacidad total del
  hostel. **No** llamar a `list_available_rooms` ni a
  `generate_booking_link` con 5+ (bloqueado por guardrail además).

### 7.10 Llegada antes del check-in

El check-in es 15:00. Si el huésped avisa que llega antes:

1. Confirmar guardaequipaje gratis desde las 7:30.
2. Aclarar que la habitación está lista recién a las 15:00.
3. Recomendar la cafetería del hostel:
   `@cafesecreto.gatonegro — https://www.instagram.com/cafesecreto.gatonegro/`.

### 7.11 Edge case: reserva "para esta noche" tarde

Si la hora Argentina es > 20:00 y piden alojamiento para HOY:

- Avisar que el check-in cierra a las 23:30.
- Ofrecer el link con fecha de MAÑANA, aclarando que se puede modificar.

### 7.12 Voluntariado / trabajo

Si preguntan por trabajar en el hostel, work-exchange, voluntariado, etc.:
derivar a **Worldpackers** (`https://www.worldpackers.com`), sugiriendo
buscar "Hostel Plaza Mendoza".

### 7.13 Tours y excursiones

Confirmar que sí ofrecen, mandar link a `/tourist-events`, y sugerir al
staff `+54 9 2615 37-2767` **solo si está abierto**. No inventar precios ni
horarios de tours.

---

## 8. Mensajería interactiva (botones)

Cliente de WhatsApp Graph: `wa_send_buttons(cfg, to, body, buttons[],
header?, footer?)` — hasta 3 botones por mensaje (límite de WhatsApp),
títulos truncados a 20 caracteres.

**Cola `hp_queue_after_reply`**: las tools que mandan botones o mensajes
adicionales los encolan y se despachan DESPUÉS de que el bot envía su
mensaje de texto principal. Esto evita que WhatsApp agrupe todo en la misma
burbuja y respeta el orden visual.

IDs de botones usados:

| ID | Dispara |
|---|---|
| `ASSIST_YES` / `ASSIST_NO` | ofrece reserva asistida tras el link |
| `ROOM_<room_type_id>` | elige habitación en flujo asistido |
| `TERMS_ACCEPT` / `TERMS_READ` | aceptar o leer T&C |
| `CONFIRM_YES` / `CONFIRM_NO` | confirmar/cancelar resumen final |

---

## 9. Costo y prompt caching

Modelo: `claude-sonnet-4-5` (`claude-sonnet-4-5-20250929`). Config:
`max_tokens = 1024`.

**System prompt** separado en dos bloques:

- **static** (~8k tokens, mismo entre llamadas): DATOS BÁSICOS, flujos,
  reglas, FAQ, T&C del flujo asistido, estilo, clima, Paso Cristo, tours,
  trabajo. Va con `cache_control: {type: "ephemeral"}`.
- **dynamic** (~200–400 tokens, cambia por mensaje): fecha+hora de hoy,
  staff status, slots (filtrados).

**Tools definitions**: la última tool se marca con
`cache_control: ephemeral` también → se cachea todo el bloque de tools.

Metrica medida tras activar caching:

- Cache hit ratio ~90 % en conversaciones de ≥2 mensajes.
- Costo real diario ~57 % menor que la línea base sin caching.

Cada llamada loguea `cache_create=X cache_read=Y` para verificar el hit.

---

## 10. Observabilidad y notificaciones

- Log diario: `/logs/whatsapp/AAAA-MM-DD.log` (fuera del webroot público).
  Formatos:
  - `IN <phone>: <text>`
  - `OUT <phone>: <text>`
  - `tool_use <name> input=... | out=...`
  - `claude turn=N stop=... blocks=[...] in_tok=... out_tok=... cache_create=... cache_read=...`
  - `EMPTY_REPLY: ...` (diagnóstico cuando Claude no produce texto)
- **Admin forward**: cada mensaje de un huésped se reenvía al admin
  (`+54 9 2615 37-2767` por default) como copia, con un resumen de los
  slots conocidos — así pueden ver qué pasa en tiempo real.

---

## 11. Guardrails activos

- **Fechas inválidas** en `generate_booking_link`: `check_in >= check_out`
  o `check_in < today` → error con mensaje claro.
- **Grupos (≥5)**: bloqueo en `generate_booking_link` y
  `list_available_rooms`.
- **Email requerido** en el flujo asistido: `save_guest_reservation_data`
  solo reporta `complete: true` si hay email válido.
- **Reserva solo con T&C aceptadas**: `create_bananadesk_reservation`
  valida `terms_accepted_at` antes de ejecutar.
- **Privacidad en `lookup_booking`**: nunca se devuelven phone/email/DNI
  aunque el código exista.
- **Botones solo una vez**: `assistance_offer` y `closing_message` se marcan
  con slots para evitar duplicados.
- **Mensajes vacíos**: si Claude solo ejecuta tools sin texto final, el bot
  omite `wa_send_text` en vez de mandar "no pude responder esta consulta".
- **Normalización de tool_use.input**: si Claude pasa `{}` lo PHP lo
  decodifica como `[]`; `_claude_normalize_messages()` lo re-castea a
  `stdClass` antes de reenviar al API (Anthropic rechaza `input: []`).

---

## 12. Datos externos de los que depende el bot

| Fuente | Archivo/API | Uso |
|---|---|---|
| BananaDesk (endpoint público) | `room-type-availability` | Disponibilidad y precios en vivo (cacheado 300 s) |
| BananaDesk (POST) | `reserve-and-bank-transfer` | Crear reserva en flujo asistido |
| Open-Meteo | `api.open-meteo.com` | Clima + estimación Paso Cristo |
| `rooms.json` | local | Catálogo de habitaciones y `bookingUnit` |
| `room_mapping.json` | local | Map `room_id ↔ room_type_id` (BananaDesk) |
| `bookings.json` | local | Historial de reservas (append al confirmar) |
| `terms.json` | local | Contenido de T&C (compartido con `book.php`) |
| `faq.php` / `faq.json` | local | Preguntas frecuentes del hostel |
| `conversations.json` | local | Memoria por número de teléfono |
| `facilities.json` | local | Fotos+descripciones de áreas comunes para `send_facility_info` |
| `whatsapp/photos/` | local (público) | Cache de imágenes descargadas desde Drive (TTL 30 días) |

---

## 13. Secreto y configuración

- `whatsapp/config.php` → tokens WhatsApp, Claude API key, admin phone,
  BananaDesk base URL, TTLs, history_turns, office_hours_only.
- Secretos reales en `/storagedir/secrets.php` (producción) o
  `do_not_upload/secrets.php` (localhost), según `dev_env.php`.
- `config.example.php` y `secrets.example.php` para onboarding.

---

## 14. Analytics semanal (`whatsapp/analytics.php`)

Script CLI que genera un report semanal del bot combinando métricas
deterministas con análisis semántico de Claude.

**Uso:**

```
php whatsapp/analytics.php                  # últimos 7 días (hasta ayer)
php whatsapp/analytics.php FROM TO           # rango custom YYYY-MM-DD
php whatsapp/analytics.php FROM TO --no-mail # solo HTML, no manda email
```

**Cron recomendado (lunes 9hs Argentina):**

```
0 9 * * MON php /path/to/whatsapp/analytics.php >> /path/to/logs/analytics/cron.log 2>&1
```

**Pipeline:**

1. Lee `/logs/whatsapp/YYYY-MM-DD.log` de cada día del rango.
2. Parsea eventos (IN, OUT, tool_use, claude, error, reset, assistance_offer).
3. Agrupa por teléfono → arma conversaciones con métricas deterministas:
   país por prefijo, msgs in/out, resets, tokens, costo estimado,
   HP-XXXX creados, botones tocados, repeticiones del bot, errores.
4. Llama a Claude 1 vez con todas las conversaciones del rango → devuelve
   JSON con `intent`, `outcome`, `quality`, `topics`, `red_flags`, `notes`
   por conversación + un `summary` con `key_insights` y `recommendations`.
5. Renderiza HTML con KPIs + tablas por país/intención/resultado/calidad +
   lista detallada de conversaciones.
6. Guarda el HTML en `/logs/analytics/<to>.html`.
7. Envía el HTML por email a `administracion@hostelplaza.com.ar` via SMTP
   (PHPMailer, mismo setup que confirmaciones de reserva).

**Protegido:** `whatsapp/.htaccess` bloquea el acceso web a `analytics.php`.
Solo corre por CLI.

## 15. Limitaciones conocidas

- Solo texto: no entendemos audios, imágenes ni ubicaciones (fallback cordial).
- El pronóstico de Open-Meteo solo llega 16 días adelante.
- No hay tool de disponibilidad para grupos — se deriva a humano.
- El precio por BananaDesk es el que viene para el rango consultado; si el
  rango es distinto el bot no estima.
- Cambios en la reserva post-confirmación (modificar, cancelar) se derivan
  al staff humano en horario; no hay tool para operar sobre reservas
  existentes.
