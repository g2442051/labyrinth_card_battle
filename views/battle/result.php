<?php use App\Support\Csrf; ?>
<div class="result-box">
    <div class="title <?= !empty($isEndless) ? 'special-title' : '' ?>">
        <?= !empty($isEndless) ? '🎉 ENDLESS WON! 🎉' : (!empty($isFullClear) ? '🎉 MAZE CLEARED! 🎉' : 'BATTLE WON!') ?>
    </div>
    <div class="detail">撃破: <strong><?= e($enemyName) ?></strong>（<?= (int)$floor ?>F）</div>
    <div class="detail">クリアターン: <?= (int)$turns ?> Turn</div>
    <div class="gold">💰 獲得ゴールド: <?= number_format((int)$victory['reward_gold']) ?> G</div>

    <?php if (!empty($isEndless)): ?>
        <div class="detail" style="color:#8fd1ff; font-weight:bold;">輪廻を制覇！ 二つ名と環境変異は再戦ごとに再抽選されます。</div>
    <?php elseif (!empty($isFullClear)): ?>
        <div class="detail" style="color:#f0d98c; font-weight:bold;">迷宮本編を完全制覇！ 6Fエンドレスモードが解放されました。</div>
    <?php else: ?>
        <div class="detail">次の階層（<?= (int)$victory['next_floor'] ?>F）へ進めます。</div>
    <?php endif; ?>

    <div class="result-actions">
        <form method="post" action="/result">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="continue">
            <button type="submit" class="btn btn-continue">
                <?= !empty($isEndless) ? '🔄 もう一度挑戦する' : (!empty($isFullClear) ? '♾️ 6Fへ挑戦する' : '🗡️ 次の階層へ進む') ?>
            </button>
        </form>
        <form method="post" action="/result">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="mypage">
            <button type="submit" class="btn btn-secondary">🏰 拠点へ帰還する</button>
        </form>
    </div>
</div>
