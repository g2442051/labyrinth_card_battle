<?php use App\Support\Csrf; ?>
<div class="login-box">
    <h1>⚜️ 迷宮のトランプバトル</h1>

    <div class="auth-tabs">
        <a href="/login" class="auth-tab">🔑 ログイン</a>
        <a href="/register" class="auth-tab active">✨ 新規登録</a>
    </div>

    <p class="auth-lead">新しい冒険者アカウントを作成してゲームを始めます。</p>

    <?php if (!empty($error)): ?>
        <div class="error"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="/register">
        <?= Csrf::field() ?>
        <div class="form-group">
            <label for="username">ユーザー名（50文字以内）</label>
            <input id="username" type="text" name="username" maxlength="50" value="<?= e($usernameValue ?? '') ?>" required autofocus autocomplete="username">
        </div>
        <div class="form-group">
            <label for="password">パスワード（4文字以上）</label>
            <input id="password" type="password" name="password" minlength="4" required autocomplete="new-password">
        </div>
        <div class="form-group">
            <label for="password_confirm">パスワード（確認用）</label>
            <input id="password_confirm" type="password" name="password_confirm" minlength="4" required autocomplete="new-password">
        </div>
        <button type="submit" class="btn">アカウントを作成してはじめる</button>
    </form>

    <div class="auth-switch">
        すでにアカウントをお持ちの方は <a href="/login">ログインはこちら</a>
    </div>
</div>
