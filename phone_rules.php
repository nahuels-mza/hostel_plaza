<?php
/**
 * Reglas de teléfono compartidas por el booking flow web (book.php) y el bot
 * de WhatsApp (whatsapp/agent.php). La allowlist de Mendoza se lee de
 * whatsapp/config.php —mismo archivo que usa whatsapp/agent.php::hp_is_mendoza_resident—
 * para no mantener dos listas distintas.
 */

function hp_normalize_phone(string $phone): string
{
    return preg_replace('/[^0-9]/', '', $phone) ?? '';
}

function hp_mendoza_allowlist(): array
{
    $configFile = __DIR__ . '/whatsapp/config.php';
    if (!is_file($configFile)) {
        return [];
    }
    $cfg = require $configFile;
    return $cfg['admin']['mendoza_allowlist'] ?? [];
}

/**
 * true si el teléfono tiene prefijo +54 9 261 (Mendoza capital / Gran Mendoza)
 * y no está en la allowlist de excepciones (admin, testing).
 */
function hp_is_mendoza_resident(string $phone): bool
{
    $p = hp_normalize_phone($phone);
    if (!str_starts_with($p, '549261')) {
        return false;
    }
    foreach (hp_mendoza_allowlist() as $allowed) {
        if (hp_normalize_phone((string)$allowed) === $p) {
            return false;
        }
    }
    return true;
}

/** true si el teléfono es argentino (+54 9...). */
function hp_is_argentina_phone(string $phone): bool
{
    return str_starts_with(hp_normalize_phone($phone), '549');
}

/**
 * Datos de transferencia para el depósito del 50% — mismos que usa el bot de
 * WhatsApp (whatsapp/agent.php) para huéspedes argentinos.
 */
function hp_deposit_transfer_info(): array
{
    return [
        'alias'   => 'HOSTELPLAZA',
        'titular' => 'Matías Daszkal',
        'cvu'     => '0000003100085395096184',
    ];
}
