<?php
require_once __DIR__ . '/../src/bootstrap.php';

// すでにログイン済みの場合はマイページへ
if (isset($_SESSION['user_id'])) {
    header('Location: mypage.php');
    exit;
}

$error = '';
$username_value = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $username = trim(isset($_POST['username']) ? (string)$_POST['username'] : '');
    $password = isset($_POST['password']) ? (string)$_POST['password'] : '';
    $username_value = $username;

    if ($username === '' || $password === '') {
        $error = 'ユーザー名とパスワードを入力してください。';
    } elseif ((function_exists('mb_strlen') ? mb_strlen($username, 'UTF-8') : strlen($username)) > 50) {
        $error = 'ユーザー名は50文字以内で入力してください。';
    } else {
        require_once __DIR__ . '/../src/db.php';

        $stmt = $pdo->prepare('SELECT id, password_hash FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user) {
            // 既存ユーザーのログイン判定
            if (password_verify($password, $user['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['user_id'] = (int)$user['id'];
                header('Location: mypage.php');
                exit;
            }
            $error = 'パスワードが間違っています。';
        } else {
            // 未登録ユーザー名なら新規登録して、そのままログインする。
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare('INSERT INTO users (username, password_hash, current_floor, max_cleared_floor, gold) VALUES (?, ?, 1, 0, 0) RETURNING id');
            try {
                $stmt->execute([$username, $hash]);
                $new_user_id = (int)$stmt->fetchColumn();
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['user_id'] = $new_user_id;
                header('Location: mypage.php');
                exit;
            } catch (Throwable $e) {
                error_log('[Register Error] ' . $e->getMessage());
                $error = '登録に失敗しました。別のユーザー名でお試しください。';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ログイン - 迷宮のトランプバトル</title>
<style>
:root { --bg: #14101c; --panel: #221a30; --accent: #c9a84c; }
* { box-sizing: border-box; }
body {
    margin: 0;
    min-height: 100vh;
    padding: 20px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: radial-gradient(circle at top, #251b36 0%, var(--bg) 70%);
    color: #ece6f5;
    font-family: "Segoe UI", "Hiragino Kaku Gothic ProN", "Meiryo", sans-serif;
}
.login-box {
    background: linear-gradient(180deg, var(--panel), #1a1424);
    border: 2px solid var(--accent);
    border-radius: 12px;
    padding: 30px;
    width: 100%;
    max-width: 400px;
    box-shadow: 0 10px 30px rgba(0,0,0,0.8);
    text-align: center;
}
h1 { color: var(--accent); font-size: 1.5em; margin: 0 0 20px; }
.form-group { margin-bottom: 15px; text-align: left; }
.form-group label { display: block; margin-bottom: 5px; font-size: 0.9em; }
.form-group input {
    width: 100%;
    padding: 10px;
    border-radius: 6px;
    border: 1px solid #4a3a68;
    background: #14101c;
    color: #ece6f5;
    font-size: 1em;
}
.form-group input:focus { outline: 2px solid rgba(201,168,76,0.45); border-color: var(--accent); }
.btn {
    width: 100%;
    background: linear-gradient(135deg, #c9a84c, #8c6f1f);
    border: none;
    color: #1a1424;
    padding: 12px;
    border-radius: 8px;
    font-weight: bold;
    cursor: pointer;
    font-size: 1em;
    margin-top: 10px;
}
.btn:hover { filter: brightness(1.1); }
.error {
    background: #3a1420;
    border: 1px solid #e0455f;
    color: #ffb3c0;
    padding: 10px;
    border-radius: 6px;
    margin-bottom: 15px;
    font-size: 0.9em;
}
</style>
</head>
<body>
<div class="login-box">
    <h1>⚜️ 迷宮のトランプバトル</h1>
    <p style="font-size:0.85em; opacity:0.8; margin-bottom:20px;">未登録のユーザー名を入力した場合、<br>自動的に新規作成されます。</p>
    <?php if ($error): ?><div class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <form method="post">
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="username">ユーザー名</label>
            <input id="username" type="text" name="username" maxlength="50" value="<?= htmlspecialchars($username_value, ENT_QUOTES, 'UTF-8') ?>" required autofocus autocomplete="username">
        </div>
        <div class="form-group">
            <label for="password">パスワード</label>
            <input id="password" type="password" name="password" required autocomplete="current-password">
        </div>
        <button type="submit" class="btn">ログイン / 新規はじめる</button>
    </form>
</div>
</body>
</html>
