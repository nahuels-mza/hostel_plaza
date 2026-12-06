<?php
/**
 * [DESHABILITADO] Cliente de GA4 Measurement Protocol para disparar eventos
 * server-side desde el bot.
 *
 * Diseño original: cuando el bot creaba una reserva, disparaba a GA4 un evento
 * `purchase` con `source=whatsapp_bot` para comparar canales con el `source=web`
 * que dispara book.php.
 *
 * Decisión actual (ver conversación): las métricas del canal WhatsApp se miden
 * desde /insights (dashboard propio, lee logs/analytics/history.jsonl). GA4
 * queda solo para el canal web. Por eso NO se llama a este archivo desde
 * agent.php. Se mantiene como stub por si en el futuro se reactiva.
 *
 * Para reactivarlo:
 *   1. Restaurar la función hp_ga4_send_purchase() (ver git history).
 *   2. Agregar 'ga4_measurement_id' y 'ga4_api_secret' a secrets.php.
 *   3. Descomentar la llamada en whatsapp/agent.php →
 *      create_bananadesk_reservation (buscar "GA4 deshabilitado").
 */
