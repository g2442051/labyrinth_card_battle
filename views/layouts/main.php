<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title ?? '迷宮のトランプバトル') ?></title>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body class="<?= e($bodyClass ?? '') ?>">
<?= $content ?>
<?php if (!empty($includeJs)): ?>
    <script src="/assets/js/app.js"></script>
<?php endif; ?>
</body>
</html>
