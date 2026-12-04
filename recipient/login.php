<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/throttle.php';
require_once '../config/audit.php';
require_once '../includes/layout.php';

if (isRecipientLoggedIn()) {
    redirect_to('recipient/dashboard.php');
}

$error = '';
if (isset($_GET['deactivated'])) {
    $error = 'This account has been deactivated. Please contact an administrator.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $email = trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : '');
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if ($email === '' || $password === '') {
        $error = 'Please enter both email and password.';
    } elseif (login_is_locked('recipient', $email)) {
        $error = login_locked_message();
    } else {
        $conn = getDbConnection();
        $stmt = $conn->prepare("SELECT id, password_hash, is_active FROM recipients WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password_hash'])) {
            if (!(int)$user['is_active']) {
                // Only revealed after the correct password, so it cannot be used to discover accounts.
                $error = 'This account has been deactivated. Please contact an administrator.';
            } else {
                login_record('recipient', $email, true);
                loginSession('recipient', $user['id']);
                audit_log('auth.login', 'recipient', (int)$user['id']);
                redirect_to('recipient/dashboard.php');
            }
        } else {
            login_record('recipient', $email, false);
            $error = 'Invalid email or password.';
        }
    }
}

page_header('NGO Login', ['Home' => '../index.php', 'Leaderboard' => '../leaderboard.php', 'Register' => 'register.php']);
?>
    <div class="form-container">
        <h2>Organisation Login</h2>
        <?php if ($error) { echo alert_html('error', e($error)); } ?>
        <form method="POST" action="login.php"><?php echo csrf_field(); ?>
            <div class="form-group">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" required autocomplete="username">
            </div>
            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" required autocomplete="current-password">
            </div>
            <button type="submit" class="btn">Login</button>
        </form>
        <p style="text-align: center; margin-top: 1rem;">New organisation? <a href="register.php">Register here</a></p>
    </div>
<?php page_footer(); ?>
