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
                            <td><?= (int)$index + 1 ?></td>
                            <td><?= e($row['username']) ?></td>
                            <td><?= (int)$row['floor_reached'] ?>F</td>
                            <td><?= (int)$row['turns_taken'] ?></td>
                            <td style="font-size:0.8em; opacity:0.8;"><?= date('n/j H:i', strtotime((string)$row['cleared_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <a href="/mypage" class="btn-back">🏰 拠点へ戻る</a>
</div>
