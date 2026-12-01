<?php
require_once __DIR__ . '/../src/bootstrap.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (!isset($_SESSION['victory_result'], $_SESSION['floor'], $_SESSION['enemy_name'])) {
    header('Location: mypage.php');
    exit;
}

$victory = $_SESSION['victory_result'];
$floor = (int)$_SESSION['floor'];
$enemy_name = $_SESSION['enemy_name'];
$turns = isset($victory['turns']) ? (int)$victory['turns'] : (isset($_SESSION['turn']) ? (int)$_SESSION['turn'] : 0);
$is_endless = !empty($victory['is_endless']);
$is_full_clear = !empty($victory['is_full_clear']);

function clear_battle_session() {
    unset(
        $_SESSION['enemy'], $_SESSION['enemy_name'], $_SESSION['enemy_reward_gold'], $_SESSION['enemy_actions'],
        $_SESSION['player'], $_SESSION['deck'], $_SESSION['discard'], $_SESSION['hand'], $_SESSION['hand_limit'],
        $_SESSION['log'], $_SESSION['turn'], $_SESSION['floor'], $_SESSION['game_over'], $_SESSION['victory_result'],
        $_SESSION['floor_affix'], $_SESSION['floor_mutation'], $_SESSION['floor_mutation_key'], $_SESSION['error']
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = isset($_POST['action']) ? $_POST['action'] : 'mypage';
    clear_battle_session();

    if ($action === 'continue') {
        header('Location: battle_seamless.php?init=1');
    } else {
        header('Location: mypage.php');
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>戦闘結果 - 迷宮のトランプバトル</title>
<style>
:root {
    --bg: #14101c;
    --panel: #221a30;
    --panel-border: #4a3a68;
    --accent: #c9a84c;
}
* { box-sizing: border-box; }
body {
    margin: 0;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 24px;
    background: radial-gradient(circle at top, #251b36 0%, var(--bg) 70%);
    color: #ece6f5;
    font-family: "Segoe UI", "Hiragino Kaku Gothic ProN", "Meiryo", sans-serif;
    text-align: center;
}
.result-box {
    background: linear-gradient(180deg, var(--panel), #1a1424);
    border: 2px solid var(--accent);
    border-radius: 14px;
    max-width: 560px;
    width: 100%;
    padding: 32px;
    box-shadow: 0 10px 30px rgba(0,0,0,0.8), 0 0 28px rgba(201,168,76,0.22);
}
.title {
    font-size: 2.4em;
    color: var(--accent);
    margin-bottom: 20px;
    text-shadow: 0 0 15px rgba(201,168,76,0.8);
    font-weight: 900;
}
.special-title { color: #8fd1ff; text-shadow: 0 0 15px rgba(78,161,224,0.8); }
.detail { font-size: 1.05em; margin: 10px 0; }
.gold { color: #f0d98c; font-size: 1.5em; font-weight: bold; margin: 20px 0; }
.result-actions { display: flex; justify-content: center; gap: 12px; flex-wrap: wrap; margin-top: 22px; }
.result-actions form { margin: 0; }
.btn {
    display: inline-block;
    border: none;
    background: linear-gradient(135deg, #c9a84c, #8c6f1f);
    color: #1a1424;
    text-decoration: none;
    padding: 12px 22px;
    border-radius: 8px;
    font-weight: bold;
    font-size: 1em;
    cursor: pointer;
}
.btn:hover { filter: brightness(1.1); }
.btn-secondary { background: #3a2e52; color: #ece6f5; border: 1px solid #5a4a7a; }
.btn-continue { background: linear-gradient(135deg, #1f8f5a, #16633e); color: #fff; border: 1px solid #3ad68b; }
</style>
</head>
<body>
<div class="result-box">
    <div class="title <?= $is_endless ? 'special-title' : '' ?>">
        <?= $is_endless ? '🎉 ENDLESS WON! 🎉' : ($is_full_clear ? '🎉 MAZE CLEARED! 🎉' : 'BATTLE WON!') ?>
    </div>
    <div class="detail">撃破: <strong><?= htmlspecialchars($enemy_name, ENT_QUOTES, 'UTF-8') ?></strong>（<?= $floor ?>F）</div>
    <div class="detail">クリアターン: <?= $turns ?> Turn</div>
    <div class="gold">💰 獲得ゴールド: <?= number_format((int)$victory['reward_gold']) ?> G</div>

    <?php if ($is_endless): ?>
        <div class="detail" style="color:#8fd1ff; font-weight:bold;">輪廻を制覇！ 二つ名と環境変異は再戦ごとに再抽選されます。</div>
    <?php elseif ($is_full_clear): ?>
        <div class="detail" style="color:#f0d98c; font-weight:bold;">迷宮本編を完全制覇！ 6Fエンドレスモードが解放されました。</div>
    <?php else: ?>
        <div class="detail">次の階層（<?= (int)$victory['next_floor'] ?>F）へ進めます。</div>
    <?php endif; ?>

    <div class="result-actions">
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="continue">
            <button type="submit" class="btn btn-continue">
                <?= $is_endless ? '🔄 もう一度挑戦する' : ($is_full_clear ? '♾️ 6Fへ挑戦する' : '🗡️ 次の階層へ進む') ?>
            </button>
        </form>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="mypage">
            <button type="submit" class="btn btn-secondary">🏰 拠点へ帰還する</button>
        </form>
    </div>
</div>
</body>
</html>
