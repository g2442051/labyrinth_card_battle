<?php
use App\Support\Csrf;
use App\Support\View;

$animClass = static function (int $diff): string {
    if ($diff === 0) return '';
    return $diff > 0 ? ' stat-anim-up' : ' stat-anim-down';
};

$formatDiff = static function (int $val): string {
    if ($val > 0) return "<span class='diff-plus'>+{$val}</span>";
    if ($val < 0) return "<span class='diff-minus'>{$val}</span>";
    return "<span class='diff-zero'>±0</span>";
};

$conditionVal = (int)$player['condition'];
?>
<div class="wrap">
    <h1 style="display:flex; align-items:center; justify-content:center; gap:12px; flex-wrap:wrap;">
        ⚜️ 迷宮のトランプバトル ⚜️
        <button type="button" class="btn-rule-trigger" id="openRuleBtn">📖 ルール確認</button>
    </h1>

    <!-- 敵エリア -->
    <div class="panel enemy-panel">
        <div class="enemy-top">
            <div class="enemy-info">
                <div class="enemy-name" style="cursor:help;" title="<?= (int)$floor ?>F のボスエネミーです。HPを0にすると勝利になります。">
                    <?= e($enemyName) ?>（<?= (int)$floor ?>F）
                </div>
                <div class="bar-outer<?= $animClass((int)($statDiff['e_hp'] ?? 0)) ?>">
                    <div class="bar-inner bar-hp-enemy" style="--prev-width: <?= (int)$prevEnemyHpPct ?>%; --current-width: <?= (int)$enemyHpPct ?>%;"></div>
                    <div class="bar-text"><?= (int)$enemy['hp'] ?> / <?= (int)$enemy['max_hp'] ?></div>
                </div>
                <div class="stat-row">
                    <div class="stat-chip<?= $animClass((int)($statDiff['e_sh'] ?? 0)) ?>">🛡️ シールド: <?= (int)$enemy['shield'] ?></div>
                    <div class="stat-chip">🂠 山札: <?= (int)$deckCount ?> 枚</div>
                    <div class="stat-chip">🗑️ 捨て札: <?= (int)$discardCount ?> 枚</div>
                </div>
                <div class="buff-tags" style="margin-top:6px;">
                    <?php if (!empty($affixMeta)): ?>
                        <span class="buff-tag" style="border-color:#e0455f; color:#ffb3c0; cursor:help;" title="<?= e($affixMeta['desc']) ?>"><?= e($affixMeta['label']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($floorMutation)): ?>
                        <span class="buff-tag" style="border-color:var(--accent); color:var(--accent); cursor:help;" title="<?= e($floorMutation['desc']) ?>">🌍 <?= e($floorMutation['name']) ?></span>
                    <?php endif; ?>
                </div>
                <form method="post" action="/battle" data-no-ajax style="display:inline;">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="retreat">
                    <button type="submit" class="reset-btn" style="color:#ffb3c0; border-color:#8c2e2e;" onclick="return confirm('戦闘から逃走して拠点に戻りますか？\n（ペナルティはありませんが、この戦闘の途中経過は破棄されます）');">🏃 拠点へ撤退する</button>
                </form>
            </div>
            <div class="next-action-badge" style="cursor:help;" title="敵が次のターンに行う予定の行動です。「nDm+x」は、m面ダイスをn回振り、その合計値に+xした値になることを示します。">
                次の敵の行動予告
                <div class="dice-formula"><?= e($nextActionPreview) ?></div>
            </div>
        </div>
    </div>

    <?php View::partial('rule_modal', ['showShopRule' => false]); ?>

    <!-- ターン詳細チャット表示用モーダル -->
    <div id="chatModal" class="rule-modal-overlay" style="display:none;">
        <div class="rule-modal-card" style="max-width:500px;">
            <div class="rule-modal-header">
                <h2 id="chatModalTitle">💬 ターン詳細</h2>
                <button type="button" class="rule-modal-close" id="closeChatBtn">&times;</button>
            </div>
            <div class="chat-modal-body" id="chatModalBody"></div>
        </div>
    </div>

    <!-- ログ・エラーエリア -->
    <div class="panel log-panel">
        <?php if (!empty($error)): ?>
            <div class="error-box">⚠️ <?= e($error) ?></div>
        <?php endif; ?>
        <div class="log-area">
            <?php if (count($logs) === 0): ?>
                <div class="log-entry"><div class="log-line">戦闘開始！手札から行動を選択してください。</div></div>
            <?php endif; ?>
            <?php foreach ($logs as $entry): ?>
                <div class="log-entry">
                    <div class="log-title">Turn <?= (int)$entry['turn'] ?> - <?= e($entry['title']) ?></div>

                    <?php if (!empty($entry['summary'])): $s = $entry['summary']; ?>
                        <div class="log-summary">
                            <div class="sum-row">👤 あなた: HP <?= $formatDiff((int)$s['p_hp']) ?> / 🛡️ <?= $formatDiff((int)$s['p_sh']) ?> / 🔥 <?= $formatDiff((int)$s['p_cd']) ?></div>
                            <div class="sum-row">👿 敵ボス: HP <?= $formatDiff((int)$s['e_hp']) ?> / 🛡️ <?= $formatDiff((int)$s['e_sh']) ?></div>
                        </div>
                    <?php endif; ?>

                    <button type="button" class="btn-chat-trigger" data-turn="<?= (int)$entry['turn'] ?>">💬 ターン詳細をチャットで見る</button>

                    <div class="chat-data-html" style="display:none;">
                        <?php foreach ($entry['chatItems'] as $item): ?>
                            <div class="chat-row <?= e($item['phase']) ?>">
                                <div class="chat-bubble">
                                    <?php if ($item['phase'] !== 'system'): ?>
                                        <div class="chat-speaker"><?= e($item['speaker']) ?></div>
                                    <?php endif; ?>
                                    <?= e($item['text']) ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- プレイヤーエリア -->
    <div class="panel player-panel">
        <div class="bar-outer<?= $animClass((int)($statDiff['p_hp'] ?? 0)) ?>">
            <div class="bar-inner bar-hp-player" style="--prev-width: <?= (int)$prevHpPct ?>%; --current-width: <?= (int)$hpPct ?>%;"></div>
            <div class="bar-text"><?= (int)$player['hp'] ?> / <?= (int)$player['max_hp'] ?></div>
        </div>
        <div class="player-stats">
            <div class="stat-chip<?= $animClass((int)($statDiff['p_sh'] ?? 0)) ?>">🛡️ シールド: <?= (int)$player['shield'] ?></div>
            <div class="stat-chip<?= $animClass((int)($statDiff['p_cd'] ?? 0)) ?>">🔥 闘志: <?= $conditionVal >= 0 ? '+' . $conditionVal : $conditionVal ?></div>
        </div>
        <div class="buff-tags">
            <?php if ((int)$player['mirror_reflect_turns'] > 0): ?>
                <span class="buff-tag" style="cursor:help;" title="ダイヤのQ（奥義）効果：敵から受けたダメージをシールドで防いだ分だけ、敵に跳ね返して反撃します。">🪞 鏡面反射 (残り<?= (int)$player['mirror_reflect_turns'] ?>T / x<?= e($player['mirror_reflect_mult']) ?>)</span>
            <?php endif; ?>
            <?php if ((int)$player['condition_lock_turns'] > 0): ?>
                <span class="buff-tag" style="cursor:help;" title="クラブのQ（奥義）効果：毎ターン終了時の闘志の自然減衰（0への収束）を無効化します。敵の攻撃による闘志減少は防げません。">🔒 闘志固定 (残り<?= (int)$player['condition_lock_turns'] ?>T)</span>
            <?php endif; ?>
        </div>

        <?php if ($gameOver === 'lose'): ?>
            <div class="gameover-box">
                <div class="gameover-title lose">GAME OVER</div>
                <p>あなたは<?= e($enemyName) ?>（<?= (int)$floor ?>F）の前に力尽きた…</p>
                <p>敗北してしまった…拠点でステータスを強化して再挑戦しよう。</p>
                <a href="/mypage" class="restart-btn" style="display:inline-block; text-decoration:none; text-align:center;">🏰 拠点へ戻る</a>
            </div>
        <?php elseif ($gameOver === 'win'): ?>
            <div class="gameover-box">
                <div class="gameover-title win">ENEMY DEFEATED!</div>
                <p style="color:var(--accent);">撃破！ リザルト画面へ移行しています...</p>
                <input type="hidden" id="winRedirect" value="/result">
            </div>
        <?php else: ?>
            <form method="post" action="/battle">
                <?= Csrf::field() ?>
                <?php if ((int)$maxCleared >= 5): ?>
                    <div class="hand-controls" style="margin-bottom:8px; display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                        <button type="button" class="btn-ctrl" onclick="sortHand()">並び替え</button>
                        <button type="button" class="btn-ctrl" onclick="selectAllBySuit('SPADE')">♠ 全選択</button>
                        <button type="button" class="btn-ctrl" onclick="selectAllBySuit('DIAMOND')">♦ 全選択</button>
                        <button type="button" class="btn-ctrl" onclick="selectAllBySuit('HEART')">♥ 全選択</button>
                        <button type="button" class="btn-ctrl" onclick="selectAllBySuit('CLUB')">♣ 全選択</button>
                    </div>
                <?php endif; ?>
                <div class="hand-area" id="handArea">
                    <?php foreach ($handCards as $card): ?>
                        <label class="card-label <?= e($card['colorClass']) ?><?= e($card['drawClass']) ?>" data-suit="<?= e($card['suit']) ?>" data-rank="<?= (int)$card['rank'] ?>" title="<?= e($card['tooltip']) ?>">
                            <input type="checkbox" name="cards[]" value="<?= (int)$card['index'] ?>">
                            <span class="card-face">
                                <span class="card-corner"><span class="rank"><?= e($card['label']) ?></span><span class="suit"><?= e($card['symbol']) ?></span></span>
                                <?php if ($card['suit'] !== 'JOKER'): ?>
                                    <span class="card-suit-big"><?= e($card['symbol']) ?></span>
                                <?php endif; ?>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div class="action-bar">
                    <button type="submit" name="action" value="play" class="btn btn-play">🂡 選択したカードをプレイ</button>
                    <button type="submit" name="action" value="pass" class="btn btn-pass">🌀 パス＆生贄交換（選択カードを捨てて引き直し＋2枚ドロー）</button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
