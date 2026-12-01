<?php
require_once __DIR__ . '/../src/bootstrap.php';

/* =========================================================
 * 拠点・ステータス強化（レベリング）・出撃選択画面
 * - ログイン済みユーザーのuser_idをPHPセッションから取得する。
 * - レベリング、フロア選択、データ初期化をPOSTで処理するPRG/AJAX両対応構成。
 * ========================================================= */

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
$user_id = (int)$_SESSION['user_id'];

require_once __DIR__ . '/../src/db.php';

function fetch_user(PDO $pdo, int $user_id): ?array {
    $stmt = $pdo->prepare('SELECT id, username, current_floor, max_cleared_floor, gold, level_hp, level_shield, level_condition, level_hand FROM users WHERE id = ?');
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    return $user ?: null;
}

$message = null;
$error = null;

// AJAXリクエスト（Fetch APIからの送信）かどうかの判定。
// Fetch側で 'X-Requested-With: XMLHttpRequest' ヘッダーを付与している前提。
$is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
            strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $action = isset($_POST['action']) ? $_POST['action'] : '';
    $user = fetch_user($pdo, $user_id);

    if ($action === 'hard_reset') {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('UPDATE users SET current_floor = 1, max_cleared_floor = 0, gold = 0, level_hp = 0, level_shield = 0, level_condition = 0, level_hand = 0 WHERE id = ?');
            $stmt->execute([$user_id]);

            $stmt = $pdo->prepare('DELETE FROM battle_records WHERE user_id = ?');
            $stmt->execute([$user_id]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // DB初期化後に古い戦闘状態が復元されないよう、ユーザーID以外の戦闘セッションも破棄する。
        unset(
            $_SESSION['enemy'], $_SESSION['enemy_name'], $_SESSION['enemy_reward_gold'], $_SESSION['enemy_actions'],
            $_SESSION['player'], $_SESSION['deck'], $_SESSION['discard'], $_SESSION['hand'], $_SESSION['hand_limit'],
            $_SESSION['log'], $_SESSION['turn'], $_SESSION['floor'], $_SESSION['game_over'], $_SESSION['victory_result'],
            $_SESSION['floor_affix'], $_SESSION['floor_mutation'], $_SESSION['floor_mutation_key'], $_SESSION['error']
        );

        header('Location: mypage.php');
        exit;
    }

    if ($action === 'delete_account') {
        // users.id に紐づく battle_records は外部キー ON DELETE CASCADE により自動削除される。
        $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
        $stmt->execute([$user_id]);

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();

        header('Location: login.php');
        exit;
    }

    if ($user) {
        if ($action === 'level_up') {
            $target = isset($_POST['target']) ? $_POST['target'] : '';
            $cost_map = [
                'hp'        => ['col' => 'level_hp',        'lv' => (int)$user['level_hp'],        'unit' => 50],
                'shield'    => ['col' => 'level_shield',    'lv' => (int)$user['level_shield'],    'unit' => 60],
                'condition' => ['col' => 'level_condition', 'lv' => (int)$user['level_condition'], 'unit' => 80],
                'hand'      => ['col' => 'level_hand',      'lv' => (int)$user['level_hand']],
            ];

            if (!isset($cost_map[$target])) {
                $error = '不正な強化対象です。';
            } else {
                $info = $cost_map[$target];
                if ($target === 'hand') {
                    // 手札上限はエンドコンテンツ級の強力な恒久強化のため指数スケール（150G → 300G → 600G → ...）
                    $cost = 150 * (2 ** $info['lv']);
                } else {
                    $cost = ($info['lv'] + 1) * $info['unit'];
                }
                if ((int)$user['gold'] < $cost) {
                    $error = sprintf('ゴールドが不足しています（必要:%dG / 所持:%dG）。', $cost, $user['gold']);
                } else {
                    $col = $info['col'];
                    $stmt = $pdo->prepare("UPDATE users SET gold = gold - ?, {$col} = {$col} + 1 WHERE id = ? AND gold >= ?");
                    $stmt->execute([$cost, $user_id, $cost]);
                    if ($stmt->rowCount() > 0) {
                        $message = '強化が完了しました！';
                    } else {
                        $error = sprintf('ゴールドが不足しています（必要:%dG / 所持:%dG）。', $cost, $user['gold']);
                    }
                }
            }
        } elseif ($action === 'level_down') {
            $target = isset($_POST['target']) ? $_POST['target'] : '';
            $target_labels = ['hp' => 'HP強化', 'shield' => 'シールド強化', 'condition' => '闘志強化', 'hand' => '手札上限拡張'];
            $lv_map = [
                'hp'        => ['col' => 'level_hp',        'lv' => (int)$user['level_hp']],
                'shield'    => ['col' => 'level_shield',    'lv' => (int)$user['level_shield']],
                'condition' => ['col' => 'level_condition', 'lv' => (int)$user['level_condition']],
                'hand'      => ['col' => 'level_hand',      'lv' => (int)$user['level_hand']],
            ];

            if (!isset($lv_map[$target])) {
                $error = '不正な強化対象です。';
            } else {
                $info = $lv_map[$target];
                if ($info['lv'] <= 0) {
                    $error = 'これ以上レベルを下げられません。';
                } else {
                    // 直前のレベルを上げた際に消費したゴールドを1レベル分だけ払い戻す。
                    switch ($target) {
                        case 'hp':        $refund = (int)$user['level_hp'] * 50; break;
                        case 'shield':    $refund = (int)$user['level_shield'] * 60; break;
                        case 'condition': $refund = (int)$user['level_condition'] * 80; break;
                        case 'hand':      $refund = 150 * (2 ** ((int)$user['level_hand'] - 1)); break;
                        default:          $refund = 0;
                    }
                    $col = $info['col'];
                    $stmt = $pdo->prepare("UPDATE users SET gold = gold + ?, {$col} = {$col} - 1 WHERE id = ? AND {$col} >= 1");
                    $stmt->execute([$refund, $user_id]);
                    if ($stmt->rowCount() > 0) {
                        $message = sprintf('%sを1レベル下げ、%dGが返還されました。', $target_labels[$target], $refund);
                    } else {
                        $error = 'これ以上レベルを下げられません。';
                    }
                }
            }
        } elseif ($action === 'select_floor') {
            $target_floor = isset($_POST['target_floor']) ? (int)$_POST['target_floor'] : 0;
            $max_selectable = min(6, (int)$user['max_cleared_floor'] + 1);
            if ($target_floor < 1 || $target_floor > $max_selectable) {
                $error = '選択した階層にはまだ挑戦できません。';
            } else {
                $stmt = $pdo->prepare('UPDATE users SET current_floor = ? WHERE id = ?');
                $stmt->execute([$target_floor, $user_id]);
                // フロア選択は即座に出撃させる仕様のため、通常のメッセージ付きリダイレクトではなく
                // battle_seamless.php?init=1 へ直接遷移して戦闘を開始する。
                header('Location: battle_seamless.php?init=1');
                exit;
            }
        } elseif ($action === 'reset_levels') {
            $lv_hp = (int)$user['level_hp'];
            $lv_sd = (int)$user['level_shield'];
            $lv_cd = (int)$user['level_condition'];
            $lv_hand = (int)$user['level_hand'];

            if ($lv_hp === 0 && $lv_sd === 0 && $lv_cd === 0 && $lv_hand === 0) {
                $error = '強化されているステータスがありません。';
            } else {
                // 各Lvまでに消費した累計ゴールドを逆算して全額返還する。
                // HP/シールド/闘志は等差数列の和、手札上限は指数スケールのため等比級数の和で計算する。
                $refund_hp = ($lv_hp * ($lv_hp + 1) / 2) * 50;
                $refund_sd = ($lv_sd * ($lv_sd + 1) / 2) * 60;
                $refund_cd = ($lv_cd * ($lv_cd + 1) / 2) * 80;
                $refund_hand = $lv_hand > 0 ? (150 * ((2 ** $lv_hand) - 1)) : 0;
                $total_refund = (int)($refund_hp + $refund_sd + $refund_cd + $refund_hand);

                $stmt = $pdo->prepare('UPDATE users SET gold = gold + ?, level_hp = 0, level_shield = 0, level_condition = 0, level_hand = 0 WHERE id = ?');
                $stmt->execute([$total_refund, $user_id]);
                $message = sprintf('ステータスを初期化し、消費した %d G が全額返還されました！', $total_refund);
            }
        }
    }

    // PRGパターン：通常のフォーム送信時はPOST後にGETへリダイレクトして二重送信を防止する。
    // AJAX（Fetch）送信時はリダイレクトをスキップし、そのまま最新状態のHTML全体を出力する。
    // JS側でレスポンスHTMLから.wrapだけを抜き出して差し替えるため、ここで処理を止めない。
    if (!$is_ajax) {
        $qs = [];
        if ($message) $qs['msg'] = $message;
        if ($error) $qs['err'] = $error;
        header('Location: mypage.php' . (count($qs) > 0 ? ('?' . http_build_query($qs)) : ''));
        exit;
    }
}

if (isset($_GET['msg'])) $message = $_GET['msg'];
if (isset($_GET['err'])) $error = $_GET['err'];

$user = fetch_user($pdo, $user_id);
if (!$user) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php');
    exit;
}

$level_hp = (int)$user['level_hp'];
$level_shield = (int)$user['level_shield'];
$level_condition = (int)$user['level_condition'];
$level_hand = (int)$user['level_hand'];

$derived_max_hp = 60 + ($level_hp * 15);   // 基礎HP60、1Lvごとに+15
$derived_shield = $level_shield * 5;       // 初期シールド：Lv×5
$derived_shield_auto = $level_shield * 2;  // 毎ターン自動付与されるシールド：Lv×2
$derived_condition = $level_condition * 3; // 初期闘志：Lv×3
// 毎ターン自動上昇する闘志量（battle_seamless.phpの闘気高揚パッシブと同じ計算式。上限なし）
$derived_condition_auto = $level_condition > 0 ? max(1, (int)ceil($level_condition / 5)) : 0;
$derived_hand_limit = 7 + $level_hand;     // 手札上限：基本7枚 + Lv×1

$cost_hp = ($level_hp + 1) * 50;
$cost_shield = ($level_shield + 1) * 60;
$cost_condition = ($level_condition + 1) * 80;
$cost_hand = 150 * (2 ** $level_hand); // 手札上限は指数スケール：150G → 300G → 600G → 1200G …

// 1レベル下げた際に払い戻される額（＝現在のレベルを購入した際のコスト）
$refund_unit_hp = $level_hp * 50;
$refund_unit_shield = $level_shield * 60;
$refund_unit_condition = $level_condition * 80;
$refund_unit_hand = $level_hand > 0 ? 150 * (2 ** ($level_hand - 1)) : 0;

$floor_names = [
    1 => '彷徨う泥人形（1F）',
    2 => '迷宮のガーディアン（2F）',
    3 => '深淵の魔導竜（3F）',
    4 => '幽冥の死霊騎士（4F）',
    5 => '虚無の覇王（5F・最深部）',
    6 => '輪廻の黄金竜（6F・エンドレス）',
];
$current_floor = (int)$user['current_floor'];
$current_floor_name = isset($floor_names[$current_floor]) ? $floor_names[$current_floor] : ('第' . $current_floor . '階層');
$max_floor = 6;
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>拠点 - 迷宮のトランプバトル</title>
<style>
:root {
    --bg: #14101c;
    --panel: #221a30;
    --panel-border: #4a3a68;
    --accent: #c9a84c;
    --cond-plus: #3ad6b5;
}
* { box-sizing: border-box; }
body {
    margin: 0;
    padding: 20px;
    min-height: 100vh;
    background: radial-gradient(circle at top, #251b36 0%, var(--bg) 70%);
    color: #ece6f5;
    font-family: "Segoe UI", "Hiragino Kaku Gothic ProN", "Meiryo", sans-serif;
}
.wrap { max-width: 760px; margin: 0 auto; }
h1 {
    text-align: center;
    font-size: 1.5em;
    letter-spacing: 2px;
    color: var(--accent);
    text-shadow: 0 0 10px rgba(201,168,76,0.6);
    margin-bottom: 16px;
}
.panel {
    background: linear-gradient(180deg, var(--panel), #1a1424);
    border: 1px solid var(--panel-border);
    border-radius: 12px;
    padding: 18px 22px;
    margin-bottom: 16px;
    box-shadow: 0 4px 14px rgba(0,0,0,0.5);
}
.panel h2 {
    margin: 0 0 12px 0;
    font-size: 1.1em;
    color: var(--accent);
    border-bottom: 1px solid var(--panel-border);
    padding-bottom: 6px;
}
.user-stats { display: flex; flex-wrap: wrap; gap: 16px; margin-bottom: 4px; }
.stat-chip {
    background: #1b1428;
    border: 1px solid #3a2e52;
    border-radius: 8px;
    padding: 8px 16px;
    font-size: 0.95em;
}
.stat-chip b { color: var(--accent); }
.gold-chip { border-color: var(--accent); color: var(--accent); font-weight: bold; }
.derived-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 10px;
    margin-top: 10px;
}
.derived-item {
    background: #1b1428;
    border: 1px solid #3a2e52;
    border-radius: 8px;
    padding: 10px 14px;
    text-align: center;
}
.derived-item .label { font-size: 0.8em; opacity: 0.75; }
.derived-item .value { font-size: 1.3em; font-weight: bold; color: var(--cond-plus); margin-top: 2px; }
.level-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    background: #1b1428;
    border: 1px solid #3a2e52;
    border-radius: 8px;
    padding: 10px 14px;
    margin-bottom: 10px;
    flex-wrap: wrap;
}
.level-row .info { flex: 1; min-width: 200px; }
.level-row .info .name { font-weight: bold; }
.level-row .info .desc { font-size: 0.82em; opacity: 0.75; margin-top: 2px; }
.btn {
    border: none;
    border-radius: 8px;
    padding: 8px 16px;
    font-size: 0.9em;
    font-weight: bold;
    cursor: pointer;
}
.btn-levelup { background: linear-gradient(135deg, #c9a84c, #8c6f1f); color: #1a1424; }
.btn-levelup:hover { filter: brightness(1.1); }
.btn-levelup:disabled { opacity: 0.4; cursor: not-allowed; filter: none; }
.btn-dungeon {
    display: inline-block;
    background: linear-gradient(135deg, #8c2e2e, #5c1b1b);
    color: #fff;
    border: 2px solid #f0a0a0;
    border-radius: 10px;
    padding: 14px 28px;
    font-size: 1.1em;
    font-weight: bold;
    text-decoration: none;
    text-align: center;
    box-shadow: 0 0 16px rgba(240,80,80,0.4);
}
.btn-dungeon:hover { filter: brightness(1.1); }
.floor-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 12px;
}
.floor-card {
    background: #1b1428;
    border: 1px solid #3a2e52;
    border-radius: 10px;
    padding: 14px 16px;
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.floor-card.cleared { border-color: #3ad68b; }
.floor-card.current { border-color: var(--accent); box-shadow: 0 0 10px rgba(201,168,76,0.4); }
.floor-card.locked { opacity: 0.5; }
.floor-card .floor-label { font-size: 0.8em; opacity: 0.75; }
.floor-card .floor-name { font-weight: bold; font-size: 1.05em; }
.floor-card .floor-status {
    font-size: 0.78em;
    font-weight: bold;
    display: inline-block;
    padding: 2px 8px;
    border-radius: 10px;
    width: fit-content;
}
.floor-status.cleared { background: rgba(58,214,139,0.15); color: #3ad68b; }
.floor-status.available { background: rgba(201,168,76,0.15); color: var(--accent); }
.floor-status.locked { background: rgba(255,255,255,0.08); color: #999; }
.floor-status.current { background: rgba(201,168,76,0.3); color: var(--accent); margin-left: 4px; }
.btn-floor-select {
    margin-top: 4px;
    background: linear-gradient(135deg, #8c2e2e, #5c1b1b);
    color: #fff;
    border: 1px solid #f0a0a0;
    border-radius: 8px;
    padding: 8px 14px;
    font-size: 0.88em;
    font-weight: bold;
    cursor: pointer;
}
.btn-floor-select:hover { filter: brightness(1.1); }
.btn-floor-select:disabled { opacity: 0.4; cursor: not-allowed; filter: none; }
.btn-reset {
    background: #3a2e52;
    color: #ece6f5;
    border: 1px solid #5a4a7a;
    border-radius: 8px;
    padding: 8px 16px;
    cursor: pointer;
    font-size: 0.85em;
}
.btn-reset:hover { background: #4a3a68; }
.action-row { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; justify-content: space-between; }
.msg-box {
    border-radius: 8px;
    padding: 10px 14px;
    margin-bottom: 16px;
    font-weight: bold;
}
.msg-ok { background: #16321f; border: 1px solid #3ad68b; color: #a8f0c6; }
.msg-err { background: #3a1420; border: 1px solid #e0455f; color: #ffb3c0; }

/* ルール・カード効果モーダル（battle_seamless.phpと共通デザイン） */
.btn-rule-trigger {
    background: #2a2040;
    border: 1px solid var(--accent);
    color: var(--accent);
    border-radius: 8px;
    padding: 6px 14px;
    font-size: 0.85em;
    font-weight: bold;
    cursor: pointer;
    transition: all 0.2s;
}
.btn-rule-trigger:hover {
    background: var(--accent);
    color: #1a1424;
}
.rule-modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.75);
    backdrop-filter: blur(4px);
    z-index: 9999;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 16px;
}
.rule-modal-card {
    background: linear-gradient(180deg, #251b36, #14101c);
    border: 2px solid var(--accent);
    border-radius: 12px;
    max-width: 680px;
    width: 100%;
    max-height: 85vh;
    display: flex;
    flex-direction: column;
    box-shadow: 0 10px 30px rgba(0,0,0,0.8);
    color: #ece6f5;
}
.rule-modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 14px 20px;
    border-bottom: 1px solid var(--panel-border);
}
.rule-modal-header h2 {
    margin: 0;
    font-size: 1.15em;
    color: var(--accent);
}
.rule-modal-close {
    background: none;
    border: none;
    color: #ece6f5;
    font-size: 1.6em;
    cursor: pointer;
    line-height: 1;
}
.rule-modal-close:hover { color: var(--accent); }
.rule-modal-body {
    padding: 16px 22px;
    overflow-y: auto;
    max-height: 80vh;
    font-size: 0.9em;
    line-height: 1.6;
}
.rule-modal-body h3 {
    color: #f0d98c;
    font-size: 1em;
    margin: 14px 0 6px 0;
    border-bottom: 1px dashed #4a3a68;
    padding-bottom: 4px;
}
.rule-modal-body ul { margin: 4px 0 10px 20px; padding: 0; }
.rule-modal-body li { margin-bottom: 6px; }
.rule-table {
    width: 100%;
    border-collapse: collapse;
    margin: 8px 0 14px 0;
    font-size: 0.85em;
}
.rule-table th, .rule-table td {
    border: 1px solid #4a3a68;
    padding: 6px 10px;
    text-align: left;
}
.rule-table th {
    background: #1b1428;
    color: var(--accent);
}
.rule-table td {
    background: rgba(25, 18, 36, 0.6);
}
</style>
</head>
<body>
<div class="wrap">
<h1 style="display:flex; align-items:center; justify-content:center; gap:12px; flex-wrap:wrap;">
    🏰 冒険者の拠点 🏰
    <button type="button" class="btn-rule-trigger" id="openRuleBtn">📖 ルール確認</button>
</h1>
<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
    <a href="ranking.php" style="color:#f0d98c; text-decoration:none; font-size:0.9em; font-weight:bold; padding:4px 8px; border:1px solid #c9a84c; border-radius:4px; background:rgba(201,168,76,0.1);">👑 英雄の殿堂（ランキング）</a>
    <form method="post" action="logout.php" data-no-ajax style="margin:0;">
        <?= csrf_field() ?>
        <button type="submit" style="background:transparent; color:#ffb3c0; font-size:0.85em; padding:4px 8px; border:1px solid #ffb3c0; border-radius:4px; cursor:pointer; font-family:inherit;">🚪 ログアウト</button>
    </form>
</div>

<!-- ルール・カード効果モーダル -->
<div id="ruleModal" class="rule-modal-overlay" style="display:none;">
    <div class="rule-modal-card">
        <div class="rule-modal-header">
            <h2>📜 迷宮のトランプバトル 冒険の手引き</h2>
            <button type="button" class="rule-modal-close" id="closeRuleBtn">&times;</button>
        </div>
        <div class="rule-modal-body">
            <div class="rule-sec">
                <h3>■ 基本ルール</h3>
                <p>同じマークのカードをまとめて出せます。威力は<b>「カード合計値 ＋ 闘志」</b>です。</p>
            </div>

            <div class="rule-sec">
                <h3>■ 4つのマーク（スート）</h3>
                <table class="rule-table">
                    <tr><th>マーク</th><th>役割</th><th>効果</th><th>ターン終了時の減衰</th></tr>
                    <tr><td><b>♠ スペード</b></td><td>攻撃</td><td>敵に直接ダメージ（敵シールドで軽減）</td><td>-</td></tr>
                    <tr><td><b>♦ ダイヤ</b></td><td>防御</td><td>シールドを獲得して身を守る</td><td>1D6 ずつ風化</td></tr>
                    <tr><td><b>♥ ハート</b></td><td>回復</td><td>HPを回復（闘志の影響なし）</td><td>-</td></tr>
                    <tr><td><b>♣ クラブ</b></td><td>闘志</td><td>「闘志」を上昇させ、攻撃・防御を底上げ</td><td>1D4 ずつ 0 へ収束</td></tr>
                </table>
            </div>

            <div class="rule-sec">
                <h3>■ 絵札＆特殊カード</h3>
                <table class="rule-table">
                    <tr><th>カード</th><th>名前</th><th>効果</th></tr>
                    <tr><td><b>A</b></td><td>底上げ</td><td><b>小牌を大強化！</b> 2〜6の数字を 12〜8 に底上げ（7以上はそのまま）。</td></tr>
                    <tr><td><b>J</b></td><td>全ドロー</td><td>プレイ枚数と同数を山札から即座にドロー（JOKER併用で+2枚）。</td></tr>
                    <tr><td><b>Q</b></td><td>奥義</td><td>
                        ♠：シールド貫通（無視）<br>
                        ♦：<b>鏡面反射（防いだダメージを敵に反射・3T持続）</b><br>
                        ♥：溢流（最大HPを超えた回復分をシールド化）<br>
                        ♣：<b>闘志固定（闘志の自然減衰を無効化・3T持続）</b>
                    </td></tr>
                    <tr><td><b>K</b></td><td>増幅</td><td>最終ダメージ・回復・シールド量を <b>1.5倍</b>（JOKER併用で <b>2.5倍</b>）。</td></tr>
                    <tr><td><b>JOKER</b></td><td>万能</td><td>単体で15ダメージ。他と出すと全絵札の効果を極大強化！</td></tr>
                </table>
            </div>

            <div class="rule-sec">
                <h3>■ パス＆生贄交換</h3>
                <p>不要なカードを選んで「パス＆生贄交換」を押すと、<b>捨てた枚数分を引き直し ＋ 2枚追加ドロー</b>できます（シールドは増えません）。</p>
            </div>

            <div class="rule-sec">
                <h3>■ 拠点でのステータス強化</h3>
                <p>ゴールドを消費してHP・シールド・闘志・手札上限を恒久強化できます。HP強化は1Lvごとに最大HP+15（基礎60）と大幅強化。闘志強化は1Lvごとに初期闘志+3、さらに毎ターン終了時に闘志が上限なしで自動上昇するパッシブ能力（闘気高揚）です。手札上限拡張のみレベルが上がるごとに必要ゴールドが倍増する特別な強化です。「−1Lv」ボタンで1段階ずつ、または「能力リセット」で全額ゴールドを払い戻して再構成できます。</p>
            </div>
        </div>
    </div>
</div>

<?php if ($message): ?><div class="msg-box msg-ok">✅ <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if ($error): ?><div class="msg-box msg-err">⚠️ <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

<div class="panel">
    <h2>冒険者情報</h2>
    <div class="user-stats">
        <div class="stat-chip">👤 <b><?= htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8') ?></b></div>
        <div class="stat-chip gold-chip">💰 <?= (int)$user['gold'] ?> G</div>
        <div class="stat-chip">🏆 最高撃破: <?= (int)$user['max_cleared_floor'] ?>F</div>
    </div>
    <div class="derived-grid">
        <div class="derived-item">
            <div class="label">基礎最大HP（60 + Lv×15）</div>
            <div class="value"><?= $derived_max_hp ?></div>
        </div>
        <div class="derived-item">
            <div class="label">初期シールド（Lv×5）</div>
            <div class="value"><?= $derived_shield ?></div>
        </div>
        <div class="derived-item">
            <div class="label">毎ターン自動シールド（Lv×2）</div>
            <div class="value">+<?= $derived_shield_auto ?></div>
        </div>
        <div class="derived-item">
            <div class="label">初期闘志（Lv×3）</div>
            <div class="value">+<?= $derived_condition ?></div>
        </div>
        <div class="derived-item">
            <div class="label">毎ターン自動上昇する闘志（上限なし）</div>
            <div class="value">+<?= $derived_condition_auto ?></div>
        </div>
        <div class="derived-item">
            <div class="label">手札上限（7 + Lv）</div>
            <div class="value"><?= $derived_hand_limit ?> 枚</div>
        </div>
    </div>
</div>

<div class="panel">
    <h2>⚒️ ステータス強化（ショップ）</h2>
    <div class="level-row">
        <div class="info">
            <div class="name">💚 HP強化 Lv.<?= $level_hp ?>（現在最大HP: <?= $derived_max_hp ?>）</div>
            <div class="desc">1Lvごとに最大HP+15（基礎60）。次のLvアップ：<?= $cost_hp ?> G / 払い戻し：<?= $refund_unit_hp ?> G</div>
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
            <form method="post" style="display:inline;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="level_down">
                <input type="hidden" name="target" value="hp">
                <button type="submit" class="btn btn-reset" <?= $level_hp <= 0 ? 'disabled style="opacity:0.4; cursor:not-allowed;"' : '' ?>>
                    − 1Lv（+<?= $refund_unit_hp ?>G）
                </button>
            </form>
            <form method="post" style="display:inline;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="level_up">
                <input type="hidden" name="target" value="hp">
                <button type="submit" class="btn btn-levelup" <?= $user['gold'] < $cost_hp ? 'disabled' : '' ?>>
                    ＋ 強化（<?= $cost_hp ?>G）
                </button>
            </form>
        </div>
    </div>
    <div class="level-row">
        <div class="info">
            <div class="name">🛡️ シールド強化 Lv.<?= $level_shield ?>（初期シールド: <?= $derived_shield ?> / 毎ターン自動+<?= $derived_shield_auto ?>）</div>
            <div class="desc">1Lvごとに初期シールド+5、毎ターン自動シールド付与+Lv×2。次のLvアップ：<?= $cost_shield ?> G / 払い戻し：<?= $refund_unit_shield ?> G</div>
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
            <form method="post" style="display:inline;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="level_down">
                <input type="hidden" name="target" value="shield">
                <button type="submit" class="btn btn-reset" <?= $level_shield <= 0 ? 'disabled style="opacity:0.4; cursor:not-allowed;"' : '' ?>>
                    − 1Lv（+<?= $refund_unit_shield ?>G）
                </button>
            </form>
            <form method="post" style="display:inline;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="level_up">
                <input type="hidden" name="target" value="shield">
                <button type="submit" class="btn btn-levelup" <?= $user['gold'] < $cost_shield ? 'disabled' : '' ?>>
                    ＋ 強化（<?= $cost_shield ?>G）
                </button>
            </form>
        </div>
    </div>
    <div class="level-row">
        <div class="info">
            <div class="name">🔥 闘志強化 Lv.<?= $level_condition ?>（初期闘志: +<?= $derived_condition ?> / 毎ターン自動+<?= $derived_condition_auto ?>）</div>
            <div class="desc">1Lvごとに初期闘志+3。さらに毎ターン終了時、上限なしで闘志が自動上昇します（闘気高揚パッシブ）。次のLvアップ：<?= $cost_condition ?> G / 払い戻し：<?= $refund_unit_condition ?> G</div>
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
            <form method="post" style="display:inline;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="level_down">
                <input type="hidden" name="target" value="condition">
                <button type="submit" class="btn btn-reset" <?= $level_condition <= 0 ? 'disabled style="opacity:0.4; cursor:not-allowed;"' : '' ?>>
                    − 1Lv（+<?= $refund_unit_condition ?>G）
                </button>
            </form>
            <form method="post" style="display:inline;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="level_up">
                <input type="hidden" name="target" value="condition">
                <button type="submit" class="btn btn-levelup" <?= $user['gold'] < $cost_condition ? 'disabled' : '' ?>>
                    ＋ 強化（<?= $cost_condition ?>G）
                </button>
            </form>
        </div>
    </div>
    <div class="level-row">
        <div class="info">
            <div class="name">🃏 手札上限拡張 Lv.<?= $level_hand ?>（現在手札上限: <?= $derived_hand_limit ?> 枚）</div>
            <div class="desc">1Lvごとに手札上限+1枚。次のLvアップ：<?= $cost_hand ?> G / 払い戻し：<?= $refund_unit_hand ?> G</div>
            <div class="desc">※強力な能力のため、レベルが上がるごとに必要ゴールドが倍増します（150G→300G→600G→1200G…）。</div>
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
            <form method="post" style="display:inline;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="level_down">
                <input type="hidden" name="target" value="hand">
                <button type="submit" class="btn btn-reset" <?= $level_hand <= 0 ? 'disabled style="opacity:0.4; cursor:not-allowed;"' : '' ?>>
                    − 1Lv（+<?= $refund_unit_hand ?>G）
                </button>
            </form>
            <form method="post" style="display:inline;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="level_up">
                <input type="hidden" name="target" value="hand">
                <button type="submit" class="btn btn-levelup" <?= $user['gold'] < $cost_hand ? 'disabled' : '' ?>>
                    ＋ 強化（<?= $cost_hand ?>G）
                </button>
            </form>
        </div>
    </div>
    <div style="margin-top: 16px; border-top: 1px dashed var(--panel-border); padding-top: 12px; text-align: right;">
        <form method="post" onsubmit="return confirm('ステータスを全てリセットし、消費したゴールドを全額払い戻します。よろしいですか？');" style="display:inline;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reset_levels">
            <button type="submit" class="btn-reset" <?= ($level_hp === 0 && $level_shield === 0 && $level_condition === 0 && $level_hand === 0) ? 'disabled style="opacity:0.4; cursor:not-allowed;"' : '' ?>>
                🔄 能力リセット（全額返還）
            </button>
        </form>
    </div>
</div>

<div class="panel">
    <h2>⚔️ 出撃（挑戦するフロアを選択）</h2>
    <?php $max_cleared = (int)$user['max_cleared_floor']; ?>
    <div class="floor-grid">
        <?php for ($f = 1; $f <= $max_floor; $f++): ?>
            <?php
                $is_endless = ($f === 6);
                // 6F（エンドレス）は5F撃破後に解放され、以降は何度でも挑戦可能。
                $is_cleared = $is_endless ? false : ($f <= $max_cleared);
                $is_current = $f === $current_floor;
                $is_available = $is_endless ? ($max_cleared >= 5) : ($f <= $max_cleared + 1);
                if ($is_endless) {
                    $card_cls = $is_available ? ($is_current ? 'current' : '') : 'locked';
                    $status_cls = $is_available ? 'available' : 'locked';
                    $status_label = $is_available ? '♾️ 周回可能' : '🔒 未解放';
                } elseif ($is_cleared) {
                    $card_cls = 'cleared';
                    $status_cls = 'cleared';
                    $status_label = '✅ 撃破済';
                } elseif ($is_available) {
                    $card_cls = $is_current ? 'current' : '';
                    $status_cls = 'available';
                    $status_label = '⚔️ 挑戦可能';
                } else {
                    $card_cls = 'locked';
                    $status_cls = 'locked';
                    $status_label = '🔒 未解放';
                }
            ?>
            <div class="floor-card <?= $card_cls ?>">
                <div class="floor-label">第<?= $f ?>階層<?php if ($is_current): ?> <span class="floor-status current">📍選択中</span><?php endif; ?></div>
                <div class="floor-name"><?= htmlspecialchars($floor_names[$f], ENT_QUOTES, 'UTF-8') ?></div>
                <span class="floor-status <?= $status_cls ?>"><?= $status_label ?></span>
                <form method="post" data-no-ajax>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="select_floor">
                    <input type="hidden" name="target_floor" value="<?= $f ?>">
                    <button type="submit" class="btn-floor-select" <?= $is_available ? '' : 'disabled' ?>>🗡️ 出撃する</button>
                </form>
            </div>
        <?php endfor; ?>
    </div>
</div>

<div style="text-align:center; margin-top:20px;">
    <form method="post" data-no-ajax onsubmit="return confirm('⚠️本当にすべてのセーブデータ（育成状況・ゴールド・到達階層）を消去して初期状態に戻しますか？\nこの操作は取り消せません。');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="hard_reset">
        <button type="submit" class="btn" style="background:transparent; border:1px solid #ffb3c0; color:#ffb3c0; font-size:0.8em; padding:4px 10px;">⚠️ 全セーブデータを初期化する</button>
    </form>
</div>

<div style="text-align:center; margin-top:30px; padding-top:20px; border-top:1px solid #4a3a68;">
    <form method="post" data-no-ajax onsubmit="return confirm('⚠️本当に退会（アカウント削除）しますか？\nすべてのデータが完全に消去され、復旧できません。');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete_account">
        <button type="submit" class="btn" style="background:transparent; border:1px solid #e0455f; color:#e0455f; font-size:0.8em; padding:4px 10px;">🗑️ アカウントを削除して退会する</button>
    </form>
</div>

</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.addEventListener('submit', async (e) => {
        const form = e.target;
        if (!form.closest('.wrap')) return;

        // フロア選択・全データ初期化・退会・ログアウトなど画面遷移を伴うフォームは通常のPOST送信に任せる。
        if (form.hasAttribute('data-no-ajax')) return;
        const actionInput = form.querySelector('input[name="action"]');
        if (actionInput && (actionInput.value === 'select_floor' || actionInput.value === 'hard_reset' || actionInput.value === 'delete_account')) return;

        e.preventDefault();

        const formData = new FormData(form);
        const submitter = e.submitter;
        if (submitter && submitter.name) {
            formData.append(submitter.name, submitter.value);
        }

        // ボタン二重押し防止
        const btns = form.querySelectorAll('button');
        btns.forEach(b => b.disabled = true);

        try {
            const res = await fetch('mypage.php', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });

            if (!res.ok) throw new Error('通信エラー');

            if (res.redirected) {
                window.location.href = res.url;
                return;
            }

            const html = await res.text();
            const parser = new DOMParser();
            const doc = parser.parseFromString(html, 'text/html');

            const newWrap = doc.querySelector('.wrap');
            const currentWrap = document.querySelector('.wrap');

            if (newWrap && currentWrap) {
                currentWrap.innerHTML = newWrap.innerHTML;
            } else {
                window.location.reload();
            }
        } catch (err) {
            console.error('通信失敗:', err);
            form.submit(); // エラー時は通常送信へフォールバック
        }
    });
});

// ルール・カード効果モーダルの開閉制御
document.addEventListener('click', (e) => {
    if (e.target.closest('#openRuleBtn')) {
        const m = document.getElementById('ruleModal');
        if (m) m.style.display = 'flex';
    }
    if (e.target.closest('#closeRuleBtn') || e.target.id === 'ruleModal') {
        const m = document.getElementById('ruleModal');
        if (m) m.style.display = 'none';
    }
});
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        const m = document.getElementById('ruleModal');
        if (m) m.style.display = 'none';
    }
});
</script>
</body>
</html>
