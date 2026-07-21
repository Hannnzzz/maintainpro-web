<?php
session_start();
require 'vendor/autoload.php';
use Google\Auth\Credentials\ServiceAccountCredentials;

function getAccessToken() {
    $scopes = ['https://www.googleapis.com/auth/datastore'];
    $creds = new ServiceAccountCredentials($scopes, __DIR__ . '/firebase-credentials.json');
    $token = $creds->fetchAuthToken();
    return $token['access_token'];
}

$projectId = 'arlegacy-maintenance';
$apiKey    = 'AIzaSyDA1UK9JxxRzrhMqCMzuubdWIByi3SK2i0';
$error     = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = $_POST['email']    ?? '';
    $password = $_POST['password'] ?? '';

    $authUrl = "https://identitytoolkit.googleapis.com/v1/accounts:signInWithPassword?key=$apiKey";
    $ch = curl_init($authUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'email'             => $email,
        'password'          => $password,
        'returnSecureToken' => true,
    ]));
    $response = curl_exec($ch);
    curl_close($ch);
    $authData = json_decode($response, true);

    if (isset($authData['localId'])) {
        $uid   = $authData['localId'];
        $token = getAccessToken();
        $url   = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/users/$uid";
        $ch    = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $token"]);
        $userResponse = curl_exec($ch);
        curl_close($ch);
        $userData = json_decode($userResponse, true);

        $role     = $userData['fields']['role']['stringValue']      ?? '';
        $fullName = $userData['fields']['full_name']['stringValue'] ?? 'User';

        if ($role === 'admin' || $role === 'manager') {
            $_SESSION['uid']       = $uid;
            $_SESSION['role']      = $role;
            $_SESSION['full_name'] = $fullName;
            header('Location: dashboard.php');
            exit;
        } else {
            $error = 'This account does not have dashboard access.';
        }
    } else {
        $error = 'Incorrect email or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MaintainPro — Login</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: Arial, sans-serif;
            background: #F0F2F5;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
        }

        .login-wrap {
            width: 360px;
        }

        /* Logo area */
        .login-brand {
            text-align: center;
            margin-bottom: 28px;
        }
        .login-logo-img {
            width: 64px;
            height: 64px;
            border-radius: 16px;
            object-fit: contain;
            margin-bottom: 12px;
            border: 2px solid #D0D8E8;
        }
        .login-logo-fallback {
            width: 64px;
            height: 64px;
            border-radius: 16px;
            background: #1E3A5F;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 12px;
            font-size: 28px;
        }
        .login-brand h1 {
            font-size: 24px;
            font-weight: 700;
            color: #1E3A5F;
            letter-spacing: -.5px;
        }
        .login-brand p {
            font-size: 13px;
            color: #6B7A99;
            margin-top: 3px;
        }

        /* Card */
        .login-card {
            background: white;
            border: 1.5px solid #D0D8E8;
            border-radius: 16px;
            padding: 28px;
        }

        .login-card h2 {
            font-size: 16px;
            font-weight: 600;
            color: #1E3A5F;
            margin-bottom: 20px;
        }

        .error-box {
            background: #FCEBEB;
            border: 1px solid #A32D2D;
            color: #A32D2D;
            padding: 10px 12px;
            border-radius: 8px;
            font-size: 13px;
            margin-bottom: 16px;
        }

        .form-group { margin-bottom: 14px; }
        .form-group label {
            display: block;
            font-size: 11px;
            font-weight: 600;
            color: #6B7A99;
            text-transform: uppercase;
            letter-spacing: .04em;
            margin-bottom: 5px;
        }
        .form-group input {
            width: 100%;
            padding: 11px 12px;
            border: 1.5px solid #D0D8E8;
            border-radius: 8px;
            font-size: 13px;
            color: #1A2940;
            background: white;
        }
        .form-group input:focus {
            outline: none;
            border-color: #4A90D9;
        }

        .login-btn {
            width: 100%;
            padding: 12px;
            background: #1E3A5F;
            color: white;
            border: none;
            border-radius: 10px;
            font-weight: 600;
            font-size: 14px;
            cursor: pointer;
            margin-top: 6px;
            transition: background .15s;
        }
        .login-btn:hover { background: #162C48; }

        .login-footer {
            text-align: center;
            margin-top: 20px;
            font-size: 11px;
            color: #6B7A99;
        }
    </style>
</head>
<body>
    <div class="login-wrap">

        <!-- Brand -->
        <div class="login-brand">
            <img src="logo.jpeg" alt="MaintainPro Logo" class="login-logo-img"
                onerror="this.style.display='none';document.getElementById('logo-fallback').style.display='inline-flex';">
            <div class="login-logo-fallback" id="logo-fallback" style="display:none;">🔧</div>
            <h1>MaintainPro</h1>
            <p>AR Legacy Sdn. Bhd.</p>
        </div>

        <!-- Login card -->
        <div class="login-card">
            <h2>Manager / Admin Login</h2>

            <?php if ($error): ?>
                <div class="error-box"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="POST">
                <div class="form-group">
                    <label>Email</label>
                    <input type="email" name="email" placeholder="your@email.com" required
                        value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Password</label>
                    <input type="password" name="password" placeholder="••••••••" required>
                </div>
                <button type="submit" class="login-btn">Log in →</button>
            </form>
        </div>

        <div class="login-footer">
            Only Manager and Admin accounts can access this dashboard.
        </div>
    </div>
</body>
</html>