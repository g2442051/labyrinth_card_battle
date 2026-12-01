<?php use App\Support\Csrf; ?>
<div class="login-box">
    <h1>⚜️ 迷宮のトランプバトル</h1>

    <div class="auth-tabs">
        <a href="/login" class="auth-tab active">🔑 ログイン</a>
        <a href="/register" class="auth-tab">✨ 新規登録</a>
    </div>

    <p class="auth-lead">登録済みのユーザー名とパスワードでログインします。</p>

    <?php if (!empty($error)): ?>
        <div class="error"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="/login">
        <?= Csrf::field() ?>
        <div class="form-group">
            <label for="username">ユーザー名</label>
            <input id="username" type="text" name="username" maxlength="50" value="<?= e($usernameValue ?? '') ?>" required autofocus autocomplete="username">
        </div>
        <div class="form-group">
            <label for="password">パスワード</label>
            <input id="password" type="password" name="password" required autocomplete="current-password">
        </div>
        <button type="submit" class="btn">ログイン</button>
    </form>

    <div class="auth-switch">
        初めてプレイする方は <a href="/register">新規アカウント作成はこちら</a>
    </div>
</div>
