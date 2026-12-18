<?php
/**
 * Login del panel admin/staff — mismo patrón que cafeteria/login.php e
 * insights.php: credenciales en secrets.php (do_not_upload/ en localhost,
 * storagedir/ en producción), pantalla compartida en componentes/login.php.
 *
 * Secrets requeridos (ver secrets.example.php):
 *   'admin_user' / 'admin_pass'
 *   'staff_user' / 'staff_pass'
 */

function hp_admin_secrets(): array
{
    $repoRoot = dirname(__DIR__);
    require_once $repoRoot . '/dev_env.php';
    $secretsPath = hp_secrets_path($repoRoot);
    return is_file($secretsPath) ? (require $secretsPath) : [];
}

session_start();

if (!empty($_SESSION['admin_logged_in'])) {
    header('Location: /administracion/admin');
    exit;
} elseif (!empty($_SESSION['staff_logged_in'])) {
    header('Location: /administracion/staff');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $secrets = hp_admin_secrets();

    $accounts = [
        'admin' => [
            'user' => (string)($secrets['admin_user'] ?? ''),
            'pass' => (string)($secrets['admin_pass'] ?? ''),
        ],
        'staff' => [
            'user' => (string)($secrets['staff_user'] ?? ''),
            'pass' => (string)($secrets['staff_pass'] ?? ''),
        ],
    ];

    $matchedRole = null;
    foreach ($accounts as $role => $creds) {
        if ($creds['user'] !== '' && $creds['pass'] !== ''
            && hash_equals($creds['user'], $username)
            && hash_equals($creds['pass'], $password)
        ) {
            $matchedRole = $role;
            break;
        }
    }

    if ($matchedRole === 'admin') {
        $_SESSION['admin_logged_in'] = true;
        header('Location: /administracion/admin');
        exit;
    } elseif ($matchedRole === 'staff') {
        $_SESSION['staff_logged_in'] = true;
        header('Location: /administracion/staff');
        exit;
    }
    $error = 'Usuario o contraseña incorrectos.';
}

$loginTitle = 'Hostel Plaza';
$loginSubtitle = 'Panel de administración';
$loginError = $error;
include dirname(__DIR__) . '/componentes/login.php';
exit;
