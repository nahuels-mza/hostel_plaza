<?php
/**
 * TEMPLATE de secrets — copiar a /storagedir/secrets.php en el servidor
 * y completar con los valores reales. NUNCA subir con valores a Git.
 *
 * Ruta esperada por la aplicación: un nivel arriba de public_html
 *   /storagedir/secrets.php
 */
return [
    // Panel admin/staff (/administracion) — login propio en administracion/login.php,
    // mismo patrón que cafetería e insights. Cambiar estos valores antes de usar en serio.
    'admin_user' => '',
    'admin_pass' => '',
    'staff_user' => '',
    'staff_pass' => '',

    // SMTP — usado por book.php y admin.php para enviar mails de reserva
    'smtp_password' => '',   // contraseña de confirmation@hostelplaza.com.ar en Ferozo

    // Claude API — usado por whatsapp/config.php para el bot
    'claude_api_key' => '',  // sk-ant-api03-...

    // WhatsApp Cloud API — Meta for Developers → App → WhatsApp → Configuration
    'wa_phone_number_id' => '',  // ID numérico del número en Meta (no el número E.164)
    'wa_access_token'    => '',  // Token permanente del sistema
    'wa_verify_token'    => '',  // Token libre que pusiste en el webhook de Meta

    // Payway (Decidir) — usado por payway_lib.php / pay.php / payway_charge.php.
    // 'payway_env' es la ÚNICA variable a cambiar para pasar de test a producción.
    'payway_env'              => 'test',  // 'test' | 'prod'
    'payway_test_public_key'  => '',      // Portal Payway → Credenciales → Sandbox
    'payway_test_private_key' => '',
    'payway_test_site_id'     => '',      // Portal Payway → "Site ID" de Sandbox
    'payway_test_template_id' => '',      // Portal Payway → "Template ID" de Sandbox
    'payway_prod_public_key'  => '',      // Portal Payway → Credenciales → Producción
    'payway_prod_private_key' => '',
    'payway_prod_site_id'     => '',      // Portal Payway → "Site ID" de Producción
    'payway_prod_template_id' => '',      // Portal Payway → "Template ID" de Producción

    // PayPal — usado por paypal_lib.php / pay.php / paypal_create_order.php /
    // paypal_capture_order.php. 'paypal_env' es la ÚNICA variable a cambiar
    // para pasar de sandbox a producción.
    'paypal_env'                 => 'sandbox',  // 'sandbox' | 'live'
    'paypal_sandbox_client_id'   => '',         // developer.paypal.com → Apps & Credentials → Sandbox
    'paypal_sandbox_secret'      => '',
    'paypal_live_client_id'      => '',         // developer.paypal.com → Apps & Credentials → Live
    'paypal_live_secret'         => '',

    // Cafetería Gato Negro (/cafeteriagatonegro) — login propio, independiente
    // del de staff/admin. Ver cafeteria/login.php y cafeteria/helpers.php.
    // cafeteria_user/pass: usuario general (comanda y eventos únicamente).
    // cafeteria_admin_user/pass: usuario admin (todas las secciones, incluida
    // carga de stock/insumos y los reportes de costos/ventas).
    'cafeteria_user' => '',
    'cafeteria_pass' => '',
    'cafeteria_admin_user' => '',
    'cafeteria_admin_pass' => '',

    // Insights del bot de WhatsApp (/insights) — login propio, independiente
    // del de staff/admin y cafetería. Ver insights.php.
    'insights_user' => '',
    'insights_pass' => '',

];
