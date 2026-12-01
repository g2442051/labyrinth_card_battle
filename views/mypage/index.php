<?php
use App\Support\Csrf;
use App\Support\View;

$levelHp = (int)$derived['level_hp'];
$levelShield = (int)$derived['level_shield'];
$levelCondition = (int)$derived['level_condition'];
$levelHand = (int)$derived['level_hand'];
$gold = (int)$user['gold'];
$maxCleared = (int)$user['max_cleared_floor'];
$currentFloor = (int)$user['current_floor'];
$allLevelsZero = ($levelHp === 0 && $levelShield === 0 && $levelCondition === 0 && $levelHand === 0);
?>
<div class="wrap">
    <h1 style="display:flex; align-items:center; justify-content:center; gap:12px; flex-wrap:wrap;">
        🏰 冒険者の拠点 🏰
        <button type="button" class="btn-rule-trigger" id="openRuleBtn">📖 ルール確認</button>
    </h1>

    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
        <a href="/ranking" style="color:#f0d98c; text-decoration:none; font-size:0.9em; font-weight:bold; padding:4px 8px; border:1px solid #c9a84c; border-radius:4px; background:rgba(201,168,76,0.1);">👑 英雄の殿堂（ランキング）</a>
        <form method="post" action="/logout" data-no-ajax style="margin:0;">
            <?= Csrf::field() ?>
            <button type="submit" style="background:transparent; color:#ffb3c0; font-size:0.85em; padding:4px 8px; border:1px solid #ffb3c0; border-radius:4px; cursor:pointer; font-family:inherit;">🚪 ログアウト</button>
        </form>
    </div>

    <?php View::partial('rule_modal', ['showShopRule' => true]); ?>

    <?php if (!empty($message)): ?>
        <div class="msg-box msg-ok">✅ <?= e($message) ?></div>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
        <div class="msg-box msg-err">⚠️ <?= e($error) ?></div>
    <?php endif; ?>

    <div class="panel">
        <h2>冒険者情報</h2>
        <div class="user-stats">
            <div class="stat-chip">👤 <b><?= e($user['username']) ?></b></div>
            <div class="stat-chip gold-chip">💰 <?= $gold ?> G</div>
            <div class="stat-chip">🏆 最高撃破: <?= $maxCleared ?>F</div>
        </div>
        <div class="derived-grid">
            <div class="derived-item">
                <div class="label">基礎最大HP（60 + Lv×15）</div>
                <div class="value"><?= (int)$derived['max_hp'] ?></div>
            </div>
            <div class="derived-item">
                <div class="label">初期シールド（Lv×5）</div>
                <div class="value"><?= (int)$derived['init_shield'] ?></div>
            </div>
            <div class="derived-item">
                <div class="label">毎ターン自動シールド（Lv×2）</div>
                <div class="value">+<?= (int)$derived['auto_shield'] ?></div>
            </div>
            <div class="derived-item">
                <div class="label">初期闘志（Lv×3）</div>
                <div class="value">+<?= (int)$derived['init_condition'] ?></div>
            </div>
            <div class="derived-item">
                <div class="label">毎ターン自動上昇する闘志（上限なし）</div>
                <div class="value">+<?= (int)$derived['auto_condition'] ?></div>
            </div>
            <div class="derived-item">
                <div class="label">手札上限（7 + Lv）</div>
                <div class="value"><?= (int)$derived['hand_limit'] ?> 枚</div>
            </div>
        </div>
    </div>

    <div class="panel">
        <h2>⚒️ ステータス強化（ショップ）</h2>

        <div class="level-row">
            <div class="info">
                <div class="name">💚 HP強化 Lv.<?= $levelHp ?>（現在最大HP: <?= (int)$derived['max_hp'] ?>）</div>
                <div class="desc">1Lvごとに最大HP+15（基礎60）。次のLvアップ：<?= (int)$costs['hp'] ?> G / 払い戻し：<?= (int)$refunds['hp'] ?> G</div>
            </div>
            <div style="display:flex; gap:8px; align-items:center;">
                <form method="post" action="/mypage" style="display:inline;">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="level_down">
                    <input type="hidden" name="target" value="hp">
                    <button type="submit" class="btn btn-reset" <?= $levelHp <= 0 ? 'disabled style="opacity:0.4; cursor:not-allowed;"' : '' ?>>
                        − 1Lv（+<?= (int)$refunds['hp'] ?>G）
                    </button>
                </form>
                <form method="post" action="/mypage" style="display:inline;">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="level_up">
                    <input type="hidden" name="target" value="hp">
                    <button type="submit" class="btn btn-levelup" <?= $gold < (int)$costs['hp'] ? 'disabled' : '' ?>>
                        ＋ 強化（<?= (int)$costs['hp'] ?>G）
                    </button>
                </form>
            </div>
        </div>

        <div class="level-row">
            <div class="info">
                <div class="name">🛡️ シールド強化 Lv.<?= $levelShield ?>（初期シールド: <?= (int)$derived['init_shield'] ?> / 毎ターン自動+<?= (int)$derived['auto_shield'] ?>）</div>
                <div class="desc">1Lvごとに初期シールド+5、毎ターン自動シールド付与+Lv×2。次のLvアップ：<?= (int)$costs['shield'] ?> G / 払い戻し：<?= (int)$refunds['shield'] ?> G</div>
            </div>
            <div style="display:flex; gap:8px; align-items:center;">
                <form method="post" action="/mypage" style="display:inline;">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="level_down">
                    <input type="hidden" name="target" value="shield">
                    <button type="submit" class="btn btn-reset" <?= $levelShield <= 0 ? 'disabled style="opacity:0.4; cursor:not-allowed;"' : '' ?>>
                        − 1Lv（+<?= (int)$refunds['shield'] ?>G）
                    </button>
                </form>
                <form method="post" action="/mypage" style="display:inline;">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="level_up">
                    <input type="hidden" name="target" value="shield">
                    <button type="submit" class="btn btn-levelup" <?= $gold < (int)$costs['shield'] ? 'disabled' : '' ?>>
                        ＋ 強化（<?= (int)$costs['shield'] ?>G）
                    </button>
                </form>
            </div>
        </div>

        <div class="level-row">
            <div class="info">
                <div class="name">🔥 闘志強化 Lv.<?= $levelCondition ?>（初期闘志: +<?= (int)$derived['init_condition'] ?> / 毎ターン自動+<?= (int)$derived['auto_condition'] ?>）</div>
                <div class="desc">1Lvごとに初期闘志+3。さらに毎ターン終了時、上限なしで闘志が自動上昇します（闘気高揚パッシブ）。次のLvアップ：<?= (int)$costs['condition'] ?> G / 払い戻し：<?= (int)$refunds['condition'] ?> G</div>
            </div>
            <div style="display:flex; gap:8px; align-items:center;">
                <form method="post" action="/mypage" style="display:inline;">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="level_down">
                    <input type="hidden" name="target" value="condition">
                    <button type="submit" class="btn btn-reset" <?= $levelCondition <= 0 ? 'disabled style="opacity:0.4; cursor:not-allowed;"' : '' ?>>
                        − 1Lv（+<?= (int)$refunds['condition'] ?>G）
                    </button>
                </form>
                <form method="post" action="/mypage" style="display:inline;">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="level_up">
                    <input type="hidden" name="target" value="condition">
                    <button type="submit" class="btn btn-levelup" <?= $gold < (int)$costs['condition'] ? 'disabled' : '' ?>>
                        ＋ 強化（<?= (int)$costs['condition'] ?>G）
                    </button>
                </form>
            </div>
        </div>

        <div class="level-row">
            <div class="info">
                <div class="name">🃏 手札上限拡張 Lv.<?= $levelHand ?>（現在手札上限: <?= (int)$derived['hand_limit'] ?> 枚）</div>
                <div class="desc">1Lvごとに手札上限+1枚。次のLvアップ：<?= (int)$costs['hand'] ?> G / 払い戻し：<?= (int)$refunds['hand'] ?> G</div>
                <div class="desc">※強力な能力のため、レベルが上がるごとに必要ゴールドが倍増します（150G→300G→600G→1200G…）。</div>
            </div>
            <div style="display:flex; gap:8px; align-items:center;">
                <form method="post" action="/mypage" style="display:inline;">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="level_down">
                    <input type="hidden" name="target" value="hand">
                    <button type="submit" class="btn btn-reset" <?= $levelHand <= 0 ? 'disabled style="opacity:0.4; cursor:not-allowed;"' : '' ?>>
                        − 1Lv（+<?= (int)$refunds['hand'] ?>G）
                    </button>
                </form>
                <form method="post" action="/mypage" style="display:inline;">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="level_up">
                    <input type="hidden" name="target" value="hand">
                    <button type="submit" class="btn btn-levelup" <?= $gold < (int)$costs['hand'] ? 'disabled' : '' ?>>
                        ＋ 強化（<?= (int)$costs['hand'] ?>G）
                    </button>
                </form>
            </div>
        </div>

        <div style="margin-top: 16px; border-top: 1px dashed var(--panel-border); padding-top: 12px; text-align: right;">
            <form method="post" action="/mypage" onsubmit="return confirm('ステータスを全てリセットし、消費したゴールドを全額払い戻します。よろしいですか？');" style="display:inline;">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="reset_levels">
                <button type="submit" class="btn-reset" <?= $allLevelsZero ? 'disabled style="opacity:0.4; cursor:not-allowed;"' : '' ?>>
                    🔄 能力リセット（全額返還）
                </button>
            </form>
        </div>
    </div>

    <div class="panel">
        <h2>⚔️ 出撃（挑戦するフロアを選択）</h2>
        <div class="floor-grid">
            <?php for ($f = 1; $f <= (int)$maxFloor; $f++): ?>
                <?php
                    $isEndless = ($f === 6);
                    $isCleared = $isEndless ? false : ($f <= $maxCleared);
                    $isCurrent = ($f === $currentFloor);
                    $isAvailable = $isEndless ? ($maxCleared >= 5) : ($f <= $maxCleared + 1);

                    if ($isEndless) {
                        $cardCls = $isAvailable ? ($isCurrent ? 'current' : '') : 'locked';
                        $statusCls = $isAvailable ? 'available' : 'locked';
                        $statusLabel = $isAvailable ? '♾️ 周回可能' : '🔒 未解放';
                    } elseif ($isCleared) {
                        $cardCls = 'cleared';
                        $statusCls = 'cleared';
                        $statusLabel = '✅ 撃破済';
                    } elseif ($isAvailable) {
                        $cardCls = $isCurrent ? 'current' : '';
                        $statusCls = 'available';
                        $statusLabel = '⚔️ 挑戦可能';
                    } else {
                        $cardCls = 'locked';
                        $statusCls = 'locked';
                        $statusLabel = '🔒 未解放';
                    }
                ?>
                <div class="floor-card <?= $cardCls ?>">
                    <div class="floor-label">第<?= $f ?>階層<?php if ($isCurrent): ?> <span class="floor-status current">📍選択中</span><?php endif; ?></div>
                    <div class="floor-name"><?= e($floorNames[$f] ?? ('第' . $f . '階層')) ?></div>
                    <span class="floor-status <?= $statusCls ?>"><?= $statusLabel ?></span>
                    <form method="post" action="/mypage" data-no-ajax>
                        <?= Csrf::field() ?>
                        <input type="hidden" name="action" value="select_floor">
                        <input type="hidden" name="target_floor" value="<?= $f ?>">
                        <button type="submit" class="btn-floor-select" <?= $isAvailable ? '' : 'disabled' ?>>🗡️ 出撃する</button>
                    </form>
                </div>
            <?php endfor; ?>
        </div>
    </div>

    <div style="text-align:center; margin-top:20px;">
        <form method="post" action="/mypage" data-no-ajax onsubmit="return confirm('⚠️本当にすべてのセーブデータ（育成状況・ゴールド・到達階層）を消去して初期状態に戻しますか？\nこの操作は取り消せません。');">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="hard_reset">
            <button type="submit" class="btn" style="background:transparent; border:1px solid #ffb3c0; color:#ffb3c0; font-size:0.8em; padding:4px 10px;">⚠️ 全セーブデータを初期化する</button>
        </form>
    </div>

    <div style="text-align:center; margin-top:30px; padding-top:20px; border-top:1px solid #4a3a68;">
        <form method="post" action="/mypage" data-no-ajax onsubmit="return confirm('⚠️本当に退会（アカウント削除）しますか？\nすべてのデータが完全に消去され、復旧できません。');">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="delete_account">
            <button type="submit" class="btn" style="background:transparent; border:1px solid #e0455f; color:#e0455f; font-size:0.8em; padding:4px 10px;">🗑️ アカウントを削除して退会する</button>
        </form>
    </div>
</div>
