<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/throttle.php';
require_once '../config/audit.php';

if (isDonorLoggedIn()) {
    redirect_to('donor/dashboard.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $email = trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : '');
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if ($email === '' || $password === '') {
        $error = 'Please enter both email and password.';
    } elseif (login_is_locked('donor', $email)) {
        $error = login_locked_message();
    } else {
        $conn = getDbConnection();
        $stmt = $conn->prepare("SELECT id, password_hash FROM donors WHERE contact_email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password_hash'])) {
            login_record('donor', $email, true);
            loginSession('donor', $user['id']);
            audit_log('auth.login', 'donor', (int)$user['id']);
            redirect_to('donor/dashboard.php');
        }
        login_record('donor', $email, false);
        $error = 'Invalid email or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Donor Login - Community Plate</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <div class="container">
            <h1>🍽️ Community Plate</h1>
            <nav>
                <ul>
                    <li><a href="../index.php">Home</a></li>
                    <li><a href="../leaderboard.php">Leaderboard</a></li>
                </ul>
            </nav>
        </div>
    </header>

    <div class="form-container">
        <h2>Donor Login</h2>
        
        <?php if ($error): ?>
            <div class="alert alert-error"><?php echo $error; ?></div>
        <?php endif; ?>
        
        <form method="POST" action="login.php"><?php echo csrf_field(); ?>
            <div class="form-group">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" required>
            </div>
            
            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" required>
            </div>
            
            <button type="submit" class="btn">Login</button>
        </form>
        
        <p style="text-align: center; margin-top: 1rem;">
            Don't have an account? <a href="register.php">Register here</a>
        </p>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
</body>
</html>
