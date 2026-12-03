<?php
/**
 * Pantalla de login compartida para las áreas internas con su propio login
 * independiente (hoy: /cafeteriagatonegro e /insights — cada una valida sus
 * propias credenciales contra secrets.php, este componente solo dibuja la
 * pantalla).
 *
 * Uso — la página que incluye este archivo debe, ANTES de incluirlo:
 *   - Manejar el POST de login (validar credenciales, setear $_SESSION, redirigir)
 *   - Si no hay sesión válida, definir:
 *       $loginTitle     string  Ej: 'Gato Negro', 'Insights del Bot'
 *       $loginSubtitle  string  Ej: 'Cafetería · Comanda' (opcional)
 *       $loginError     string  Mensaje de error a mostrar (vacío si no hay)
 *     y luego:
 *       include __DIR__ . '/../componentes/login.php';
 *       exit;
 *
 * El <form> postea a la misma URL (sin action) con los campos "username" y
 * "password", más un campo oculto action=login por si el handler lo espera
 * (como insights.php) — no molesta a los que no lo chequean (como cafetería).
 */

$loginTitle    = $loginTitle    ?? 'Hostel Plaza';
$loginSubtitle = $loginSubtitle ?? '';
$loginError    = $loginError    ?? '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ingresar | <?php echo htmlspecialchars($loginTitle); ?></title>
    <link rel="icon" href="/iconwhite.ico" sizes="any">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = { theme: { extend: { colors: { teal: { DEFAULT: '#1c5457', hover: '#144042' } } } } }
    </script>
</head>
<body class="bg-slate-100 min-h-screen flex items-center justify-center p-6 font-sans">
    <div class="max-w-sm w-full bg-white rounded-2xl shadow-xl p-8">
        <h1 class="text-2xl font-bold text-center mb-1"><?php echo htmlspecialchars($loginTitle); ?></h1>
        <?php if ($loginSubtitle !== ''): ?>
            <p class="text-slate-500 text-center text-sm mb-6"><?php echo htmlspecialchars($loginSubtitle); ?></p>
        <?php else: ?>
            <div class="mb-6"></div>
        <?php endif; ?>

        <?php if ($loginError): ?>
            <div class="bg-red-50 text-red-600 border border-red-200 rounded-lg p-3 mb-4 text-sm">
                <?php echo htmlspecialchars($loginError); ?>
            </div>
        <?php endif; ?>

        <form method="POST" class="space-y-4">
            <input type="hidden" name="action" value="login">
            <div>
                <label class="text-xs font-bold text-slate-500 uppercase block mb-1">Usuario</label>
                <input type="text" name="username" required autofocus class="w-full border border-slate-200 rounded-lg px-3 py-2 outline-none focus:ring-2 focus:ring-teal">
            </div>
            <div>
                <label class="text-xs font-bold text-slate-500 uppercase block mb-1">Contraseña</label>
                <input type="password" name="password" required class="w-full border border-slate-200 rounded-lg px-3 py-2 outline-none focus:ring-2 focus:ring-teal">
            </div>
            <button type="submit" class="w-full bg-teal text-white py-3 rounded-lg font-bold hover:bg-teal-hover transition">
                Ingresar
            </button>
        </form>
    </div>
</body>
</html>
