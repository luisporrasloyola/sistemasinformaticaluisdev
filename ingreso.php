<?php
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/config/database.php';

if (current_user()) {
    redirect('panel.php');
}

$error = '';
$alertClass = 'alert-danger';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        refresh_csrf_token();
        $alertClass = 'alert-warning';
        $error = "La sesi\u{00F3}n del formulario venci\u{00F3} por seguridad. Vuelva a ingresar sus credenciales e int\u{00E9}ntelo nuevamente.";
    } else {
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            $error = "Ingrese credenciales v\u{00E1}lidas.";
        } else {
            $stmt = db()->prepare('SELECT * FROM users WHERE email = :email AND status = 1 LIMIT 1');
            $stmt->execute(['email' => $email]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password'])) {
                session_regenerate_id(true);
                refresh_csrf_token();
                $_SESSION['user'] = [
                    'id' => (int) $user['id'],
                    'name' => $user['name'],
                    'email' => $user['email'],
                    'role' => $user['role'] ?? 'Administrador',
                    'worker_id' => !empty($user['worker_id']) ? (int) $user['worker_id'] : null,
                ];
                redirect(default_user_landing_path());
            }

            $error = "Correo o contrase\u{00F1}a incorrectos.";
        }
    }
}

require __DIR__ . '/includes/header.php';
?>
<div class="login-panel login-panel-centered">
    <form class="login-card needs-validation" method="post" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="login-logo-wrap">
            <img class="login-brand-logo" src="<?= e(APP_URL) ?>/img/logolife_transparente.webp" alt="Logo Life Maquinarias" width="80" height="80">
            <div class="login-brand-name">LIFE<span>MAQUINARIAS</span></div>
        </div>
        <div class="login-heading">
            <span class="login-eyebrow">PORTAL CORPORATIVO</span>
            <h1>Bienvenido de nuevo</h1>
            <p>Accede a la gesti&oacute;n de personal, equipos y documentaci&oacute;n.</p>
        </div>
        <?php if ($error): ?>
            <div class="alert <?= e($alertClass) ?>" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <div class="mb-3">
            <label class="form-label" for="loginEmail">Correo electr&oacute;nico</label>
            <div class="input-group login-input-group">
                <span class="input-group-text"><i class="fa-regular fa-envelope"></i></span>
                <input class="form-control" type="email" name="email" id="loginEmail" autocomplete="username" placeholder="nombre@empresa.com" required autofocus>
            </div>
            <div class="invalid-feedback">Ingrese un correo v&aacute;lido.</div>
        </div>
        <div class="mb-4">
            <label class="form-label" for="loginPassword">Contrase&ntilde;a</label>
            <div class="input-group login-input-group login-password-group">
                <span class="input-group-text"><i class="fa-solid fa-lock"></i></span>
                <input class="form-control" type="password" name="password" id="loginPassword" autocomplete="current-password" placeholder="Ingrese su contrase&ntilde;a" required>
                <button class="login-password-toggle" type="button" id="loginPasswordToggle" aria-label="Mostrar contraseña" aria-controls="loginPassword" aria-pressed="false"><i class="fa-regular fa-eye" aria-hidden="true"></i></button>
            </div>
            <div class="invalid-feedback">Ingrese su contrase&ntilde;a.</div>
        </div>
        <button class="btn btn-primary w-100 login-submit" type="submit"><span>Ingresar al panel</span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
    </form>
    <div class="login-photo-panel" aria-label="Grúa de Life Maquinarias en operación">
        <div class="login-photo-caption">
            <span class="login-eyebrow">LIFE MAQUINARIAS</span>
            <h2>Experiencia que eleva<br><span>cada proyecto.</span></h2>
            <p>Equipos de izaje y un equipo humano comprometido.</p>
        </div>
    </div>
</div>
<script defer src="<?= e(APP_URL) ?>/recursos/js/ingreso.js?v=<?= filemtime(__DIR__ . '/recursos/js/ingreso.js') ?>"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
