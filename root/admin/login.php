<?php
session_start();

if (isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

require_once '../db_connect.php'; 

$error_message = '';

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = trim($_POST['username']);
    $password = $_POST['password'];

    if (empty($username) || empty($password)) {
        $error_message = "Username and password are required.";
    } else {
        $sql = "SELECT id, username, password_hash, role, can_change_password, totp_secret FROM users WHERE username = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && password_verify($password, $user['password_hash'])) {
            session_regenerate_id(true); 
            
            // Check for 2FA
            if (!empty($user['totp_secret'])) {
                $_SESSION['partial_login'] = true;
                $_SESSION['temp_user_id'] = $user['id'];
                header("Location: verify_2fa.php");
                exit;
            }

            // No 2FA, log in directly
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['can_change_password'] = $user['can_change_password'];
            
            header("Location: index.php");
            exit;
        } else {
            $error_message = "Invalid username or password.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>Admin Login</title>
    <?php include 'includes/favicon.php'; ?>
    <style>
        :root {
            color-scheme: dark;
            --bg-color: #121212;
            --card-bg: #1e1e1e;
            --text-color: #e0e0e0;
            --heading-color: #ffffff;
            --muted-text: #b3b3b3;
            --accent-color: #bb86fc;
            --accent-hover: #cba0ff;
            --border-color: #333333;
            --input-bg: #2c2c2c;
            --input-border: #757575;
            --error-bg: rgba(207, 102, 121, 0.18);
            --error-border: #cf6679;
            --error-text: #f4a3b0;
            accent-color: var(--accent-color);
        }

        body {
            margin: 0;
            padding: 1rem;
            box-sizing: border-box;
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            display: grid;
            place-items: center;
            min-height: 100vh;
            background: var(--bg-color);
            color: var(--text-color);
        }

        .login-container {
            width: min(360px, 100%);
            box-sizing: border-box;
            padding: 2em;
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.5);
        }

        h1 {
            text-align: center;
            margin-top: 0;
            color: var(--heading-color);
        }

        .form-group {
            margin-bottom: 1.5em;
        }

        .form-group label {
            display: block;
            margin-bottom: 0.5em;
            font-weight: bold;
            color: var(--muted-text);
        }

        .form-group input {
            width: 100%;
            padding: 0.8em;
            box-sizing: border-box;
            background: var(--input-bg);
            color: #ffffff;
            border: 1px solid var(--input-border);
            border-radius: 4px;
            font-size: 1em;
        }

        .form-group input:focus-visible {
            outline: 2px solid var(--accent-color);
            outline-offset: 2px;
            border-color: var(--accent-color);
        }

        .btn {
            display: block;
            width: 100%;
            padding: 0.9em 1em;
            background-color: var(--accent-color);
            color: #000000;
            border: 1px solid transparent;
            border-radius: 4px;
            cursor: pointer;
            font-size: 1em;
            font-weight: bold;
            transition: background-color 0.15s ease;
        }

        .btn:hover {
            background-color: var(--accent-hover);
        }

        .btn:focus-visible {
            outline: 2px solid var(--accent-color);
            outline-offset: 2px;
        }

        .error {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5em;
            text-align: center;
            background: var(--error-bg);
            color: var(--error-text);
            border: 1px solid var(--error-border);
            padding: 0.8em;
            border-radius: 4px;
            margin-bottom: 1em;
        }

        .public-schedule-link {
            margin-top: 1.25em;
            padding-top: 1em;
            border-top: 1px solid var(--border-color);
            text-align: center;
            font-size: 0.92em;
        }

        .public-schedule-link a {
            color: var(--accent-color);
            text-decoration: none;
            font-weight: 600;
        }

        .public-schedule-link a:hover {
            color: var(--accent-hover);
            text-decoration: underline;
        }

        .public-schedule-link a:focus-visible {
            outline: 2px solid var(--accent-color);
            outline-offset: 2px;
            border-radius: 2px;
        }

        @media (forced-colors: active) {
            .login-container,
            .error {
                border-color: CanvasText;
            }

            .btn {
                border-color: ButtonText;
            }

            .form-group input:focus-visible,
            .btn:focus-visible,
            .public-schedule-link a:focus-visible {
                outline-color: Highlight;
            }
        }
    </style>
</head>
<body>
    <div class="login-container">
        <h1>Admin Login</h1>

        <?php if (!empty($error_message)): ?>
            <div class="error" role="alert">
                <span aria-hidden="true">&#9888;</span>
                <span><?php echo htmlspecialchars($error_message); ?></span>
            </div>
        <?php endif; ?>

        <form action="login.php" method="POST">
            <div class="form-group">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" autocomplete="username" required>
            </div>
            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" autocomplete="current-password" required>
            </div>
            <button type="submit" class="btn">Login</button>
        </form>
        <div class="public-schedule-link">
            <a href="schedule.php">View Public Schedule (Read-Only) &rarr;</a>
        </div>
    </div>
</body>
</html>
