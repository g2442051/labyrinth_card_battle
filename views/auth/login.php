<?php use App\Support\Csrf; ?>
<div class="login-box">
    <h1>⚜️ 迷宮のトランプバトル</h1>
    <p style="font-size:0.85em; opacity:0.8; margin-bottom:20px;">未登録のユーザー名を入力した場合、<br>自動的に新規作成されます。</p>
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
        <button type="submit" class="btn">ログイン / 新規はじめる</button>
    </form>
</div>
