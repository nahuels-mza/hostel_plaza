<?php
require __DIR__ . '/helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!empty($_SESSION['cafeteria_logged_in'])) {
    header('Location: /cafeteriagatonegro');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $secrets = hp_cafeteria_secrets();

    $accounts = [
        'admin' => [
            'user' => (string)($secrets['cafeteria_admin_user'] ?? ''),
            'pass' => (string)($secrets['cafeteria_admin_pass'] ?? ''),
        ],
        'general' => [
            'user' => (string)($secrets['cafeteria_user'] ?? ''),
            'pass' => (string)($secrets['cafeteria_pass'] ?? ''),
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

    if ($matchedRole !== null) {
        $_SESSION['cafeteria_logged_in'] = true;
        $_SESSION['cafeteria_role'] = $matchedRole;
        $_SESSION['cafeteria_username'] = $username;
        header('Location: /cafeteriagatonegro');
        exit;
    }
    $error = 'Usuario o contraseña incorrectos.';
}

$loginTitle = 'Gato Negro';
$loginSubtitle = 'Cafetería · Comanda';
$loginError = $error;
include __DIR__ . '/../componentes/login.php';
exit;
