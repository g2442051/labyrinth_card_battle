<?php
require_once __DIR__ . '/../src/bootstrap.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../src/db.php';

// 勝利記録のみを対象に、高階層・少ターン・早期達成の順でトップ20を取得する。
$sql = "
    SELECT
        u.username,
        b.floor_reached,
        b.turns_taken,
        b.cleared_at
    FROM battle_records b
    JOIN users u ON b.user_id = u.id
    WHERE b.result = 'WIN'
    ORDER BY b.floor_reached DESC, b.turns_taken ASC, b.cleared_at ASC
    LIMIT 20
";
$stmt = $pdo->query($sql);
$rankings = $stmt ? $stmt->fetchAll() : [];
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>英雄の殿堂（ランキング） - 迷宮のトランプバトル</title>
<style>
:root { --bg: #14101c; --panel: #221a30; --accent: #c9a84c; }
* { box-sizing: border-box; }
body {
    margin: 0;
    padding: 20px;
    min-height: 100vh;
    background: radial-gradient(circle at top, #251b36 0%, var(--bg) 70%);
    color: #ece6f5;
    font-family: "Segoe UI", "Hiragino Kaku Gothic ProN", "Meiryo", sans-serif;
}
.wrap {
    max-width: 720px;
    margin: 0 auto;
    background: linear-gradient(180deg, var(--panel), #1a1424);
    border: 2px solid var(--accent);
    border-radius: 12px;
    padding: 20px;
    box-shadow: 0 10px 30px rgba(0,0,0,0.8);
}
h1 { text-align: center; color: var(--accent); margin-top: 0; }
.rank-scroll { overflow-x: auto; }
.rank-table { width: 100%; min-width: 570px; border-collapse: collapse; margin-top: 20px; }
.rank-table th, .rank-table td { padding: 10px; border-bottom: 1px solid #4a3a68; text-align: center; }
.rank-table th { color: var(--accent); font-size: 0.9em; background: rgba(0,0,0,0.15); }
.rank-table tbody tr:nth-child(1) td { font-weight: bold; color: #ffd700; font-size: 1.05em; }
.rank-table tbody tr:nth-child(2) td { font-weight: bold; color: #c0c0c0; }
.rank-table tbody tr:nth-child(3) td { font-weight: bold; color: #cd7f32; }
.rank-table tbody tr:hover td { background: rgba(201,168,76,0.07); }
.btn-back {
    display: block;
    width: fit-content;
    margin: 20px auto 0;
    background: #3a2e52;
    color: #ece6f5;
    text-decoration: none;
    padding: 10px 20px;
    border-radius: 8px;
    border: 1px solid #5a4a7a;
    font-weight: bold;
}
.btn-back:hover { background: #4a3a68; }
</style>
</head>
<body>
<div class="wrap">
    <h1>👑 英雄の殿堂 👑</h1>
    <p style="text-align:center; font-size:0.85em; opacity:0.8;">勝利記録のみ表示（階層が高い順 ＞ ターン数が少ない順）</p>
    <div class="rank-scroll">
        <table class="rank-table">
            <thead>
                <tr><th>順位</th><th>プレイヤー</th><th>到達階層</th><th>ターン数</th><th>達成日</th></tr>
            </thead>
            <tbody>
                <?php if (count($rankings) === 0): ?>
                    <tr><td colspan="5" style="padding:20px; opacity:0.7;">まだ記録がありません。</td></tr>
                <?php else: ?>
                    <?php foreach ($rankings as $index => $row): ?>
                        <tr>
                            <td><?= $index + 1 ?></td>
                            <td><?= htmlspecialchars($row['username'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= (int)$row['floor_reached'] ?>F</td>
                            <td><?= (int)$row['turns_taken'] ?></td>
                            <td style="font-size:0.8em; opacity:0.8;"><?= date('n/j H:i', strtotime($row['cleared_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <a href="mypage.php" class="btn-back">🏰 拠点へ戻る</a>
</div>
</body>
</html>
