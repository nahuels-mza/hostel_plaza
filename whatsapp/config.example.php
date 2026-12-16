<?php
/**
 * Configuración del agente de WhatsApp para Hostel Plaza
 *
 * Copia este archivo como `config.php` y reemplaza los valores.
 * `config.php` NUNCA debería subirse al repositorio.
 */
return [
    // --- WhatsApp Cloud API (Meta) ---
    'whatsapp' => [
        // ID del número de teléfono dentro de Meta Business Manager
        'phone_number_id' => 'YOUR_PHONE_NUMBER_ID',
        // Token de acceso permanente del System User
        'access_token'    => 'YOUR_PERMANENT_ACCESS_TOKEN',
        // Cadena arbitraria que tú eliges; debe coincidir con la que cargues
        // en la configuración del webhook en Meta Business
        'verify_token'    => 'cambia_esto_por_algo_secreto',
        // Versión de Graph API
        'graph_version'   => 'v21.0',
    ],

    // --- Claude API (Anthropic) ---
    'claude' => [
        'api_key'    => 'sk-ant-YOUR_KEY',
        'model'      => 'claude-sonnet-4-5',
        'max_tokens' => 1024,
    ],

    // --- Notificaciones al administrador ---
    'admin' => [
        // Número del hostel en formato E.164 sin '+'.
        // Ejemplo: +54 9 2615 37-2767 → 5492615372767
        'phone'    => '5492615372767',
        // true => recibís un WhatsApp con cada consulta entrante
        'forward'  => true,
        // Teléfonos con prefijo +549261 (Mendoza) autorizados a reservar.
        // Por política, los residentes de Mendoza no pueden reservar; esta lista
        // es la excepción (admin, testing). Ver hp_is_mendoza_resident en agent.php.
        'mendoza_allowlist' => [
            '5492615372767',  // admin
        ],
    ],

    // --- BananaDesk (motor de reservas, fuente de disponibilidad real) ---
    'bananadesk' => [
        'base_url'    => 'https://bananadesk.com',
        'hostel_slug' => 'hostel-plaza',
        'cache_ttl'   => 300,   // segundos. 5 min es razonable: balancea
                                 // datos frescos con no martillar el endpoint.
        'timeout'     => 15,
    ],

    // --- Rutas a los archivos del sitio ---
    'paths' => [
        'rooms'         => __DIR__ . '/../rooms.json',     // opcional: enriquecer
        'config_site'   => __DIR__ . '/../config.json',
        // Carpeta de logs (un archivo por día, ver logger.php en la raíz)
        'log_dir'       => __DIR__ . '/../logs/whatsapp',
        'conversations' => __DIR__ . '/conversations.json',
        'cache'         => __DIR__ . '/cache',
    ],

    // --- Datos del hostel (para el contexto del agente) ---
    'hostel' => [
        'name'         => 'Hostel Plaza',
        'website'      => 'https://hostelplaza.com.ar',
        'booking_url'  => 'https://hostelplaza.com.ar/book.php',
        'check_in'     => '14:00',
        'check_out'    => '11:00',
        'breakfast'    => '08:00 - 10:00',
    ],

    // --- Comportamiento ---
    'agent' => [
        // Cuántos turnos previos mantener en memoria por número de teléfono
        'history_turns' => 8,
        // Si true, el bot solo responde durante horario; fuera de horario
        // envía un mensaje genérico. Dejá false para responder 24/7.
        'office_hours_only' => false,
    ],
];
