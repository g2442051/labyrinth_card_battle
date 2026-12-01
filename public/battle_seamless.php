<?php
require_once __DIR__ . '/../src/bootstrap.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../src/db.php';

/**
 * DBからユーザーの現在階層・強化レベルを取得する。
 */
function fetch_user_progress(PDO $pdo, $user_id) {
    $stmt = $pdo->prepare('SELECT current_floor, max_cleared_floor, gold, level_hp, level_shield, level_condition, level_hand FROM users WHERE id = ?');
    $stmt->execute([(int)$user_id]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    return $row;
}

/**
 * floor_level に対応する敵マスタと行動ルーチン一覧をDBから取得する。
 * 戻り値: ['name'=>, 'max_hp'=>, 'base_shield'=>, 'reward_gold'=>, 'actions'=>[step_order順の配列]]
 */
function fetch_enemy_by_floor(PDO $pdo, $floor_level) {
    $stmt = $pdo->prepare('SELECT id, name, max_hp, base_shield, reward_gold FROM enemies WHERE floor_level = ?');
    $stmt->execute([(int)$floor_level]);
    $enemy_row = $stmt->fetch();

    if (!$enemy_row) {
        // マスタ未投入時のフォールバック（init_db.sql未実行時にゲームが落ちないようにする保険）
        return [
            'name' => '迷宮のガーディアン', 'max_hp' => 120, 'base_shield' => 0, 'reward_gold' => 150,
            'actions' => [
                ['action_name' => '⚔️ 通常攻撃', 'action_type' => 'attack', 'dice_num' => 2, 'dice_sides' => 6, 'fixed_val' => 2, 'shield_gain' => 0, 'condition_debuff' => 0, 'preview_text' => '⚔️ 通常攻撃：2D6+2 (4〜14)'],
                ['action_name' => '🛡️ 硬化＆小突撃', 'action_type' => 'shield_attack', 'dice_num' => 1, 'dice_sides' => 8, 'fixed_val' => 2, 'shield_gain' => 15, 'condition_debuff' => 0, 'preview_text' => '🛡️ 硬化＆小突撃：1D8+2 (3〜10)'],
                ['action_name' => '☠️ 衰弱の呪い', 'action_type' => 'debuff_attack', 'dice_num' => 1, 'dice_sides' => 6, 'fixed_val' => 2, 'shield_gain' => 0, 'condition_debuff' => 6, 'preview_text' => '☠️ 衰弱の呪い：闘志-6 ＆ 1D6+2 (3〜8)'],
                ['action_name' => '⚠️ 力溜め', 'action_type' => 'charge', 'dice_num' => 0, 'dice_sides' => 0, 'fixed_val' => 0, 'shield_gain' => 0, 'condition_debuff' => 0, 'preview_text' => '⚠️ 力溜め中…（次は 💥必殺：破滅の一撃！）'],
                ['action_name' => '💥 必殺：破滅の一撃', 'action_type' => 'special_attack', 'dice_num' => 3, 'dice_sides' => 8, 'fixed_val' => 6, 'shield_gain' => 0, 'condition_debuff' => 0, 'preview_text' => '💥 必殺：破滅の一撃：3D8+6 (9〜30)'],
            ],
        ];
    }

    $stmt2 = $pdo->prepare('SELECT action_name, action_type, dice_num, dice_sides, fixed_val, shield_gain, condition_debuff, preview_text FROM enemy_actions WHERE enemy_id = ? ORDER BY step_order ASC');
    $stmt2->execute([(int)$enemy_row['id']]);
    $actions = $stmt2->fetchAll();

    $enemy_row['actions'] = $actions;
    return $enemy_row;
}

/* =========================================================
 * トランプ・ローグライクカードバトル 戦闘プロトタイプ v3（シームレスAJAX版）
 * 1ファイル完結 / セッションのみで状態管理
 * - 通常アクセス・フォーム送信時：PRG（Post-Redirect-Get）パターンを維持
 * - Fetch API（XMLHttpRequestヘッダー）経由の送信時：リダイレクトをスキップし、
 *   そのまま最新状態のHTML全体を返却。JS側で.wrap要素のみを差し替えて
 *   ページ全体のリロードなしに画面を更新する（Vanilla JSのみ、外部ライブラリ不使用）。
 * - ゲームロジック（ダイスロール、スート効果、絵札効果、1D6シールド風化、
 *   1D4闘志減衰、手札・山札管理）はbattle_prototype.phpから完全に継承。
 * ========================================================= */

define('SUITS', ['SPADE', 'DIAMOND', 'HEART', 'CLUB']);
// 手札上限は拠点の「手札上限拡張」強化レベルに応じて動的に変わるため、
// 固定定数ではなく $_SESSION['hand_limit']（init_game()で 7 + level_hand を設定）を参照する。
// hand_limit() は未初期化時のフォールバック(7枚)込みで安全に値を取得するヘルパー。
function hand_limit() {
    return isset($_SESSION['hand_limit']) ? (int)$_SESSION['hand_limit'] : 7;
}

function suit_symbol($suit) {
    switch ($suit) {
        case 'SPADE':   return '♠';
        case 'DIAMOND': return '♦';
        case 'HEART':   return '♥';
        case 'CLUB':    return '♣';
        case 'JOKER':   return '★';
    }
    return '?';
}

function suit_color_class($suit) {
    if ($suit === 'HEART' || $suit === 'DIAMOND') return 'red';
    if ($suit === 'JOKER') return 'joker';
    return 'black';
}

function suit_jp_name($suit) {
    switch ($suit) {
        case 'SPADE':   return 'スペード（物理攻撃）';
        case 'DIAMOND': return 'ダイヤ（防御シールド）';
        case 'HEART':   return 'ハート（HP回復）';
        case 'CLUB':    return 'クラブ（闘志変動）';
    }
    return $suit;
}

/**
 * 手札のカード1枚にマウスを乗せた際に表示するツールチップ文言。
 */
function card_tooltip_text($card) {
    $suit = $card['suit'];
    $rank = $card['rank'];

    if ($suit === 'JOKER') {
        return "JOKER：単体では15ダメージの通常攻撃として機能する万能ワイルドカード。\n他のスートと同時に出すと、そのスートの効果を引き継いだ上で\nK【増幅】をx1.5→x2.5に強化／J【即時全ドロー】を+2枚ボーナス／Q効果を強化（♠は敵シールド完全破壊／♦は反射1.5倍、持続は3ターンのまま）する。";
    }

    $base = [
        'SPADE'   => '物理攻撃：同時に出したカードの合計値＋現在の「闘志」の分だけ、敵に直接ダメージを与える（敵シールドで軽減）。',
        'DIAMOND' => '防御シールド：同時に出したカードの合計値＋現在の「闘志」の分だけ、自分にシールドを獲得する（ターン終了時に1D6ダイスで風化しつつ持続）。',
        'HEART'   => 'HP回復：同時に出したカードの合計値の分だけ、自分のHPを回復する（闘志の影響は受けない）。',
        'CLUB'    => '闘志変動：同時に出したカードの合計値の分だけ、自分の「闘志」を上昇させる（闘志はターン終了時に1D4ダイスで0へ収束）。',
    ][$suit];

    $bonus = '';
    if ($rank === 1) {
        $bonus = "\n✨A【底上げ】：同時に出した数牌（2〜10）があれば max(rank, 14-rank) で底上げ（2→12, 3→11 ... 6→8 / 7以上はそのまま）。";
    } elseif ($rank === 11) {
        $bonus = "\n✨J【即時全ドロー】：プレイした枚数と同数を即座に追加ドロー（JOKER併用でさらに+2枚）。";
    } elseif ($rank === 12) {
        $bonus_by_suit = [
            'SPADE'   => "\n✨Q【シールド貫通】：敵シールドを無視してダメージ（JOKER併用で敵シールドを完全破壊）。",
            'DIAMOND' => "\n✨Q【鏡面反射】：3ターンの間、自分のシールドが防いだダメージをそっくり敵に反射する（JOKER併用で1.5倍）。",
            'HEART'   => "\n✨Q【溢流】：HPが最大値を超えた回復分を、そのままシールドに変換する。",
            'CLUB'    => "\n✨Q【闘志固定】：3ターンの間、闘志のダイス減衰（1D4）を無効化する。",
        ];
        $bonus = $bonus_by_suit[$suit];
    } elseif ($rank === 13) {
        $bonus = "\n✨K【増幅】：このプレイの最終ダメージ／シールド／回復量を x1.5倍（JOKER併用でx2.5倍）にする。";
    }

    return $base . $bonus;
}

function card_label($rank) {
    if ($rank === 1) return 'A';
    if ($rank === 11) return 'J';
    if ($rank === 12) return 'Q';
    if ($rank === 13) return 'K';
    if ($rank === 15) return 'JOKER';
    return (string)$rank;
}

function build_full_deck() {
    $deck = [];
    foreach (SUITS as $s) {
        for ($r = 1; $r <= 13; $r++) {
            $deck[] = ['suit' => $s, 'rank' => $r];
        }
    }
    $deck[] = ['suit' => 'JOKER', 'rank' => 15];
    return $deck;
}

/* 山札が尽きたら捨て札をシャッフルして循環させつつ必要枚数引く */
function draw_cards(&$deck, &$discard, $n) {
    $drawn = [];
    for ($i = 0; $i < $n; $i++) {
        if (count($deck) === 0) {
            if (count($discard) === 0) break;
            $deck = $discard;
            $discard = [];
            shuffle($deck);
        }
        $card = array_pop($deck);
        $card['is_new'] = true;
        $drawn[] = $card;
    }
    return $drawn;
}

/**
 * TRPG風ダイスロール。
 * 戻り値: ['rolls' => [出目...], 'total' => 合計(出目合計+bonus), 'num'=>, 'sides'=>, 'bonus'=>]
 */
function roll_dice($num, $sides, $bonus = 0) {
    $rolls = [];
    for ($i = 0; $i < $num; $i++) {
        $rolls[] = random_int(1, $sides);
    }
    $total = array_sum($rolls) + $bonus;
    return ['rolls' => $rolls, 'total' => $total, 'num' => $num, 'sides' => $sides, 'bonus' => $bonus];
}

/** ダイス式の最小〜最大ダメージ範囲 [min, max] */
function dice_range($num, $sides, $bonus) {
    return [$num * 1 + $bonus, $num * $sides + $bonus];
}

/** ダイス出目を「[4, 6]+2 = 12」の形式の文字列にする */
function format_dice_result($roll) {
    return sprintf('出目[%s]+%d = %d', implode(', ', $roll['rolls']), $roll['bonus'], $roll['total']);
}

/**
 * 敵の行動パターン設定。$_SESSION['enemy_actions']（DBから取得しinit_game時に保存した配列）
 * の step_order 順の1件を、既存ロジックが扱いやすい形（dice/skip等）に変換して返す。
 */
function enemy_action_config($step) {
    $actions = $_SESSION['enemy_actions'];
    $n = count($actions);
    $row = $actions[$step % $n];

    $is_charge = ($row['action_type'] === 'charge');
    return [
        'name' => $row['action_name'],
        'dice' => $is_charge ? null : [(int)$row['dice_num'], (int)$row['dice_sides'], (int)$row['fixed_val']],
        'shield_gain' => (int)$row['shield_gain'],
        'condition_debuff' => (int)$row['condition_debuff'],
        'skip' => $is_charge,
        'preview_text' => $row['preview_text'],
    ];
}

/** 行動予告バッジ用の文字列（DBのpreview_textをそのまま利用。ダイス式＋ダメージ範囲を明記済み） */
function enemy_action_preview($step) {
    $cfg = enemy_action_config($step);
    return $cfg['preview_text'];
}

/**
 * 勝利時のDB更新：ゴールド加算、階層進行（6Fはエンドレスのためnext_floorを6のまま固定）、battle_recordsへINSERT。
 * 戻り値: ['reward_gold'=>, 'next_floor'=>, 'is_full_clear'=>, 'is_endless'=>]
 */
function apply_victory_rewards(PDO $pdo, $user_id, $floor, $reward_gold, $turns_taken) {
    $is_endless = ($floor >= 6);
    $is_full_clear = ($floor >= 5 && !$is_endless); // 5F撃破時のみ「完全クリア」。6Fはエンドレス周回。
    $next_floor = $is_endless ? 6 : ($floor + 1);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('UPDATE users SET gold = gold + ?, current_floor = ?, max_cleared_floor = GREATEST(max_cleared_floor, ?) WHERE id = ?');
        $stmt->execute([(int)$reward_gold, (int)$next_floor, (int)$floor, (int)$user_id]);

        $stmt2 = $pdo->prepare('INSERT INTO battle_records (user_id, floor_reached, result, turns_taken) VALUES (?, ?, ?, ?)');
        $stmt2->execute([(int)$user_id, (int)$floor, 'WIN', (int)$turns_taken]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'reward_gold' => $reward_gold,
        'next_floor' => $next_floor,
        'is_full_clear' => $is_full_clear,
        'is_endless' => $is_endless,
        'turns' => $turns_taken,
    ];
}

/** 敗北時のDB更新：階層リセットは行わず、battle_recordsへLOSE記録のみ行う。 */
function apply_defeat_penalty(PDO $pdo, $user_id, $floor, $turns_taken) {
    $stmt = $pdo->prepare('INSERT INTO battle_records (user_id, floor_reached, result, turns_taken) VALUES (?, ?, ?, ?)');
    $stmt->execute([(int)$user_id, (int)$floor, 'LOSE', (int)$turns_taken]);
}

function init_game() {
    $user_id = (int)$_SESSION['user_id'];
    $pdo = $GLOBALS['pdo'];
    $progress = fetch_user_progress($pdo, $user_id);
    if (!$progress) {
        $_SESSION = [];
        session_destroy();
        header('Location: login.php');
        exit;
    }
    $floor = max(1, (int)$progress['current_floor']);
    $enemy_data = fetch_enemy_by_floor($pdo, $floor);

    // 拠点での強化レベルをプレイヤー基礎値に反映する
    $level_hp = (int)$progress['level_hp'];
    $level_shield = (int)$progress['level_shield'];
    $level_condition = (int)$progress['level_condition'];
    $level_hand = (int)$progress['level_hand'];
    $max_hp = 60 + ($level_hp * 15);     // 基礎HP60、1Lvごとに+15の大幅強化
    $init_shield = $level_shield * 5;    // 初期シールド：Lv×5（1D6風化に耐えうる実用値に増量）
    $init_condition = $level_condition * 3; // 初期闘志：Lv×3（毎ターン自動回復パッシブの上限もこの値）
    $hand_limit = 7 + $level_hand;       // 手札上限：基本7枚 + 手札上限拡張Lv×1

    $_SESSION['hand_limit'] = $hand_limit;

    $deck = build_full_deck();
    shuffle($deck);
    $discard = [];
    $hand = draw_cards($deck, $discard, $hand_limit);

    $_SESSION['deck'] = $deck;
    $_SESSION['discard'] = $discard;
    $_SESSION['hand'] = $hand;
    $_SESSION['player'] = [
        'hp' => $max_hp, 'max_hp' => $max_hp, 'shield' => $init_shield, 'condition' => $init_condition,
        // condition_lock は旧仕様の名残（互換性チェック用途）。実際の持続制御は condition_lock_turns で行う。
        'condition_lock' => 0,
        // mirror_reflect_turns: ♦Qの鏡面反射が有効な残りターン数（0なら無効）
        'mirror_reflect_turns' => 0,
        // mirror_reflect_mult: ♦Qでこのターン反射が有効なら倍率(1.5 or 2.5)、0なら無効
        'mirror_reflect_mult' => 0,
        // condition_lock_turns: ♣Qの闘志固定が有効な残りターン数（0なら無効）
        'condition_lock_turns' => 0,
        // 拠点の強化レベルを戦闘中も参照できるよう保持（自動装甲パッシブ・闘志下限保証に使用）
        'level_shield' => $level_shield,
        'level_condition' => $level_condition,
    ];
    $_SESSION['enemy'] = [
        'hp' => (int)$enemy_data['max_hp'], 'max_hp' => (int)$enemy_data['max_hp'],
        'shield' => (int)$enemy_data['base_shield'], 'step' => 0,
    ];
    $_SESSION['enemy_name'] = $enemy_data['name'];
    $_SESSION['enemy_reward_gold'] = (int)$enemy_data['reward_gold'];
    $_SESSION['enemy_actions'] = $enemy_data['actions'];
    $_SESSION['floor'] = $floor;
    unset($_SESSION['victory_result']);
    $_SESSION['log'] = [];

    // 6Fはエンドレスボーナスフロア：毎回「二つ名」と「環境変異」がランダム抽選され、周回のたびに戦闘内容が変化する。
    if ($floor === 6) {
        // 1. 二つ名の抽選
        $affixes = [
            'diamond' => ['prefix' => '金剛の', 'hp' => 600, 'shield' => 100, 'gold' => 2200, 'desc' => '敵のシールド風化が無効化されている！'],
            'frenzy'  => ['prefix' => '狂乱の', 'hp' => 450, 'shield' => 0,   'gold' => 2500, 'desc' => '敵の攻撃ダイス数が常時+1個！'],
            'greed'   => ['prefix' => '強欲の', 'hp' => 700, 'shield' => 50,  'gold' => 3500, 'desc' => '超高額賞金首！ パス時のドロー数が+1枚！'],
            'mirage'  => ['prefix' => '幻惑の', 'hp' => 550, 'shield' => 30,  'gold' => 2000, 'desc' => '毎ターン終了時に闘志が激しく乱高下する！'],
        ];
        $affix_key = array_rand($affixes);
        $affix = $affixes[$affix_key];

        $_SESSION['enemy_name'] = $affix['prefix'] . '輪廻竜';
        $_SESSION['enemy']['max_hp'] = $affix['hp'];
        $_SESSION['enemy']['hp'] = $affix['hp'];
        $_SESSION['enemy']['shield'] = $affix['shield'];
        $_SESSION['enemy_reward_gold'] = $affix['gold'];
        $_SESSION['floor_affix'] = $affix_key;

        // 2. 環境変異（フロアルール）の抽選
        $mutations = [
            'spade_boost' => ['name' => '♠ 剣撃の共鳴', 'desc' => '物理攻撃（スペード）の威力 +15%'],
            'shield_boost'=> ['name' => '♦ 結晶の加護', 'desc' => 'シールド獲得量（ダイヤ） +25%'],
            'overheal'    => ['name' => '♥ 生命の泉',   'desc' => '超過回復が常時シールドに変換'],
        ];
        $mut_key = array_rand($mutations);
        $_SESSION['floor_mutation'] = $mutations[$mut_key];
        $_SESSION['floor_mutation_key'] = $mut_key;

        // 3. 行動パターンの動的選出：大技（最後のstep、special_attack）以外をランダムにシャッフルする。
        //    これにより enemy_action_config() のロジックはそのままに、周回ごとに行動順序が変化する。
        $actions = $_SESSION['enemy_actions'];
        $special = [];
        $others = [];
        foreach ($actions as $a) {
            if ($a['action_type'] === 'special_attack') {
                $special[] = $a;
            } else {
                $others[] = $a;
            }
        }
        shuffle($others);
        $_SESSION['enemy_actions'] = array_merge($others, $special);

        // ログ出力
        $_SESSION['log'][] = [
            'title' => '6F エンドレスフロア突入',
            'lines' => [
                sprintf('強敵出現：%s（HP:%d / 懸賞金:%dG）', $_SESSION['enemy_name'], $affix['hp'], $affix['gold']),
                '特性：' . $affix['desc'],
                '環境変異：' . $mutations[$mut_key]['name'] . '（' . $mutations[$mut_key]['desc'] . '）',
            ],
            'turn' => 1,
        ];
    } else {
        unset($_SESSION['floor_affix'], $_SESSION['floor_mutation'], $_SESSION['floor_mutation_key']);
    }
    $_SESSION['error'] = null;
    $_SESSION['game_over'] = null;
    $_SESSION['turn'] = 1;
}

/** 増減サマリー表示用：正負ゼロに応じて色分けしたHTMLスパンを生成する。 */
function format_diff($val) {
    if ($val > 0) return "<span class='diff-plus'>+{$val}</span>";
    if ($val < 0) return "<span class='diff-minus'>{$val}</span>";
    return "<span class='diff-zero'>±0</span>";
}

function push_log($title, $lines, $summary = null) {
    $_SESSION['log'][] = [
        'title' => $title,
        'lines' => $lines,
        'turn' => $_SESSION['turn'],
        'summary' => $summary,
    ];
    // 以前は古いターン履歴を8件に制限していたが、全ターンの履歴を残すよう撤廃した。
}

/**
 * $defender（プレイヤーまたは敵の配列参照）にダメージを与える。
 * シールドで吸収した分 $absorbed、本体に通った分 $hp_dmg を返す。
 */
function apply_damage(&$defender, $dmg) {
    $absorbed = min($defender['shield'], $dmg);
    $defender['shield'] -= $absorbed;
    $hp_dmg = $dmg - $absorbed;
    $defender['hp'] -= $hp_dmg;
    return [$absorbed, $hp_dmg];
}

function clampf($v, $min, $max) {
    return max($min, min($max, $v));
}

function action_is_pass($action) {
    return $action === 'pass';
}

function queen_effect_name($suit) {
    switch ($suit) {
        case 'SPADE':   return 'シールド貫通';
        case 'DIAMOND': return '鏡面反射';
        case 'HEART':   return '溢流';
        case 'CLUB':    return '闘志固定';
    }
    return '';
}

/** プレイしたカードを手札から取り除き捨て札へ送る共通処理 */
function discard_selected($hand, $indices, $selected) {
    foreach ($indices as $idx) {
        unset($hand[$idx]);
    }
    $hand = array_values($hand);
    $_SESSION['hand'] = $hand;
    $_SESSION['discard'] = array_merge($_SESSION['discard'], $selected);
}

/**
 * プレイヤーのカードプレイ処理本体。
 * $indices : 手札のインデックス配列（$_SESSION['hand'] のキー）
 * 戻り値: ['ok' => bool, 'error' => string|null, 'lines' => array]
 */
function process_play_cards($indices) {
    $hand = $_SESSION['hand'];

    if (!is_array($indices) || count($indices) === 0) {
        return ['ok' => false, 'error' => 'カードを1枚以上選択してください。', 'lines' => []];
    }

    $indices = array_values(array_unique(array_map('intval', $indices)));
    $selected = [];
    foreach ($indices as $idx) {
        if (!isset($hand[$idx])) {
            return ['ok' => false, 'error' => '不正なカードが選択されています。', 'lines' => []];
        }
        $selected[] = $hand[$idx];
    }

    $non_joker_suits = [];
    foreach ($selected as $c) {
        if ($c['suit'] !== 'JOKER' && !in_array($c['suit'], $non_joker_suits, true)) {
            $non_joker_suits[] = $c['suit'];
        }
    }
    if (count($non_joker_suits) > 1) {
        return ['ok' => false, 'error' => '異なるスート（マーク）のカードを同時に出すことはできません（JOKERを除く）。', 'lines' => []];
    }

    // JOKER単体プレイ：15ダメージの通常攻撃として機能
    if (count($non_joker_suits) === 0) {
        $enemy = &$_SESSION['enemy'];
        $player = &$_SESSION['player'];
        $lines = [];
        $lines[] = sprintf('★JOKER を %d 枚プレイ（単体効果：通常攻撃）', count($selected));

        // 基礎ダメージ（15×枚数）にプレイヤーの闘志を上乗せし、負値の場合は0に丸める。
        $raw_dmg = (15 * count($selected)) + $player['condition'];
        $final = max(0, $raw_dmg);

        [$absorbed, $hp_dmg] = apply_damage($enemy, $final);
        $lines[] = sprintf('⚔️JOKER攻撃！ 敵に %d ダメージ（シールド %d 吸収 / 本体 %d）', $final, $absorbed, $hp_dmg);
        discard_selected($hand, $indices, $selected);
        return ['ok' => true, 'error' => null, 'lines' => $lines];
    }

    $effective_suit = $non_joker_suits[0];

    $has_ace = false; $has_jack = false; $has_queen = false; $has_king = false; $has_joker = false;
    foreach ($selected as $c) {
        if ($c['rank'] === 1) $has_ace = true;
        if ($c['rank'] === 11) $has_jack = true;
        if ($c['rank'] === 12) $has_queen = true;
        if ($c['rank'] === 13) $has_king = true;
        if ($c['suit'] === 'JOKER') $has_joker = true;
    }

    // A【底上げ】：Aと数牌（2〜10）が同時に含まれている場合、各数牌を max(rank, 14-rank) で底上げする。
    // 小さい数字（2〜6）は 14-rank の方が大きいため跳ね上がり、大きい数字（7〜10）はそのまま維持され弱体化しない。
    $base_total = 0;
    $rev_applied = false;
    foreach ($selected as $c) {
        if ($has_ace && $c['rank'] >= 2 && $c['rank'] <= 10) {
            $boosted = max($c['rank'], 14 - $c['rank']);
            if ($boosted > $c['rank']) $rev_applied = true;
            $base_total += $boosted;
        } else {
            $base_total += $c['rank'];
        }
    }

    $king_mult = $has_joker ? 2.5 : 1.5;

    $player = &$_SESSION['player'];
    $enemy  = &$_SESSION['enemy'];
    $lines = [];

    $bonus_names = [];
    if ($has_king) $bonus_names[] = ($has_joker ? 'K+JOKER【超増幅 x2.5】' : 'K【増幅 x1.5】');
    if ($has_queen) $bonus_names[] = 'Q【' . queen_effect_name($effective_suit) . '】';
    if ($has_jack)  $bonus_names[] = ($has_joker ? 'J+JOKER【超全ドロー】' : 'J【即時全ドロー】');

    $lines[] = sprintf(
        '%s を %d 枚プレイ（%s / 合計値:%d）',
        implode(' ', array_map(function ($c) { return suit_symbol($c['suit']) . card_label($c['rank']); }, $selected)),
        count($selected),
        suit_jp_name($effective_suit),
        $base_total
    );
    if (count($bonus_names) > 0) {
        $lines[] = '✨ 絵札ボーナス発動：' . implode(' / ', $bonus_names);
    }
    if ($rev_applied) {
        $lines[] = '✨ 絵札ボーナス発動：A【底上げ】（小さい数字が強化！ 2→12, 3→11, 4→10, 5→9, 6→8 / 7以上はそのまま）';
    }
    switch ($effective_suit) {
        case 'SPADE': {
            $raw = max(0, $base_total + $player['condition']);
            $final = $has_king ? (int)floor($raw * $king_mult) : $raw;
            // 6F環境変異【♠ 剣撃の共鳴】：物理攻撃の威力+15%
            if (isset($_SESSION['floor_mutation_key']) && $_SESSION['floor_mutation_key'] === 'spade_boost') {
                $final = (int)ceil($final * 1.15);
            }
            if ($has_queen) {
                if ($has_joker) {
                    $enemy['shield'] = 0;
                    $lines[] = '敵のシールドを完全破壊！';
                }
                $enemy['hp'] -= $final;
                $lines[] = sprintf('⚔️貫通攻撃！ 敵に %d ダメージ（シールド無視）', $final);
            } else {
                [$absorbed, $hp_dmg] = apply_damage($enemy, $final);
                $lines[] = sprintf('⚔️攻撃！ 敵に %d ダメージ（シールド %d 吸収 / 本体 %d）', $final, $absorbed, $hp_dmg);
            }
            break;
        }
        case 'DIAMOND': {
            $raw = max(0, $base_total + $player['condition']);
            $final = $has_king ? (int)floor($raw * $king_mult) : $raw;
            // 6F環境変異【♦ 結晶の加護】：シールド獲得量+25%
            if (isset($_SESSION['floor_mutation_key']) && $_SESSION['floor_mutation_key'] === 'shield_boost') {
                $final = (int)ceil($final * 1.25);
            }
            $player['shield'] += $final;
            $lines[] = sprintf('🛡️シールド +%d を獲得！（現在シールド:%d）', $final, $player['shield']);
            if ($has_queen) {
                $player['mirror_reflect_turns'] = 3;
                $player['mirror_reflect_mult'] = $has_joker ? 1.5 : 1.0;
                $lines[] = '🪞鏡面反射が3ターン持続！ シールドで防いだダメージを敵に反射する！';
            }
            break;
        }
        case 'HEART': {
            $raw = $base_total;
            $final = $has_king ? (int)floor($raw * $king_mult) : $raw;
            $before = $player['hp'];
            $healed_capped = (int)clampf($player['hp'] + $final, 0, $player['max_hp']) - $before;
            $overheal = $final - $healed_capped;
            $player['hp'] = $before + $healed_capped;
            $lines[] = sprintf('💚HPを %d 回復！（現在HP:%d/%d）', $healed_capped, $player['hp'], $player['max_hp']);
            // 6F環境変異【♥ 生命の泉】：Qなしでも超過回復が常時シールドに変換される
            $is_overheal_mutation = isset($_SESSION['floor_mutation_key']) && $_SESSION['floor_mutation_key'] === 'overheal';
            if (($has_queen || $is_overheal_mutation) && $overheal > 0) {
                $player['shield'] += $overheal;
                $lines[] = sprintf('🌊溢流！ 超過回復分 %d をシールドに変換！（現在シールド:%d）', $overheal, $player['shield']);
            }
            break;
        }
        case 'CLUB': {
            $raw = $base_total;
            $final = $has_king ? (int)floor($raw * $king_mult) : $raw;
            $player['condition'] += $final;
            $lines[] = sprintf('🔥闘志が %+d 変動！（現在闘志:%+d）', $final, $player['condition']);
            if ($has_queen) {
                $player['condition_lock_turns'] = 3;
                $lines[] = '🔒闘志固定が3ターン持続！ 闘志の自然減衰を無効化する！';
            }
            break;
        }
    }

    discard_selected($hand, $indices, $selected);

    if ($has_jack) {
        $deck = $_SESSION['deck'];
        $discard = $_SESSION['discard'];
        $n = count($selected) + ($has_joker ? 2 : 0);
        $drawn = draw_cards($deck, $discard, $n);
        $_SESSION['deck'] = $deck;
        $_SESSION['discard'] = $discard;
        $_SESSION['hand'] = array_merge($_SESSION['hand'], $drawn);
        if (count($_SESSION['hand']) > hand_limit()) {
            $_SESSION['hand'] = array_slice($_SESSION['hand'], 0, hand_limit());
        }
        $lines[] = sprintf('📦即時全ドロー！ 山札から %d 枚追加ドロー！', count($drawn));
    }

    return ['ok' => true, 'error' => null, 'lines' => $lines];
}

/**
 * パス＆生贄交換処理。
 * $indices : 交換（生贄）に出す手札インデックス配列（空なら基本ドローのみの処理）。
 * 選択したカードは捨て札へ送られ、その同数を含めて山札から引き直す「カード交換」になる。
 * シールド付与は行わない（純粋な手札交換とドローのみ）。
 */
function process_pass_and_charge($indices = []) {
    $hand = $_SESSION['hand'];
    $sacrificed_count = 0;
    $sacrificed_cards = [];
    $limit = hand_limit();

    // 1. 生贄処理：選択された不要カードを手札から捨て札へ送る
    if (is_array($indices) && count($indices) > 0) {
        $indices = array_values(array_unique(array_map('intval', $indices)));
        foreach ($indices as $idx) {
            if (isset($hand[$idx])) {
                $sacrificed_cards[] = $hand[$idx];
                unset($hand[$idx]);
            }
        }
        $hand = array_values($hand);
        $_SESSION['hand'] = $hand;
        $_SESSION['discard'] = array_merge($_SESSION['discard'], $sacrificed_cards);
        $sacrificed_count = count($sacrificed_cards);
    }

    $deck = $_SESSION['deck'];
    $discard = $_SESSION['discard'];

    // 2. ドロー処理：生贄枚数分の引き直し ＋ 基本ドロー2枚
    // 6F二つ名【強欲の輪廻竜】：パス時のドロー数が+1枚される。
    $base_draw = 2;
    if (isset($_SESSION['floor_affix']) && $_SESSION['floor_affix'] === 'greed') {
        $base_draw += 1;
    }
    $total_draw = $sacrificed_count + $base_draw;
    $drawn = draw_cards($deck, $discard, $total_draw);

    $_SESSION['deck'] = $deck;
    $_SESSION['discard'] = $discard;
    $_SESSION['hand'] = array_merge($_SESSION['hand'], $drawn);
    if (count($_SESSION['hand']) > $limit) {
        $_SESSION['hand'] = array_slice($_SESSION['hand'], 0, $limit);
    }

    // 3. ログの生成（シールド付与は行わない）
    $lines = [];
    if ($sacrificed_count > 0) {
        $lines[] = sprintf('🔄生贄交換！ 不要な手札 %d 枚を捨て、新たに引き直した！（+2枚ドロー / 現在手札:%d枚）', $sacrificed_count, count($_SESSION['hand']));
    } else {
        $lines[] = sprintf('パス＆ドロー！ 山札から 2 枚ドローした。（現在手札:%d枚）', count($_SESSION['hand']));
    }
    return $lines;
}

/** 敵のターン処理。戻り値はログ行配列 */
function process_enemy_turn() {
    $player = &$_SESSION['player'];
    $enemy  = &$_SESSION['enemy'];
    $lines = [];

    $action_count = count($_SESSION['enemy_actions']);
    $step = $enemy['step'] % $action_count;
    $cfg = enemy_action_config($step);
    $lines[] = sprintf('敵の行動：%s', $cfg['name']);

    if ($cfg['shield_gain'] > 0) {
        $enemy['shield'] += $cfg['shield_gain'];
        $lines[] = sprintf('敵はシールド+%d を獲得！（現在敵シールド:%d）', $cfg['shield_gain'], $enemy['shield']);
    }
    if ($cfg['condition_debuff'] > 0) {
        $player['condition'] -= $cfg['condition_debuff'];
        $lines[] = sprintf('☠️衰弱の呪い！ プレイヤーの闘志が -%d（現在闘志:%+d）', $cfg['condition_debuff'], $player['condition']);
    }

    if ($cfg['skip']) {
        $lines[] = '敵は力を溜めている…何も起こらなかった。';
        $enemy['step'] = ($enemy['step'] + 1) % $action_count;
        return $lines;
    }

    [$n, $s, $b] = $cfg['dice'];
    // 6F二つ名【狂乱の輪廻竜】：攻撃ダイスの個数が常時+1個される。
    if (isset($_SESSION['floor_affix']) && $_SESSION['floor_affix'] === 'frenzy') {
        $n += 1;
    }
    $roll = roll_dice($n, $s, $b);
    $lines[] = sprintf('敵の攻撃ダイス：%s', format_dice_result($roll));
    [$absorbed, $hp_dmg] = apply_damage($player, $roll['total']);
    $lines[] = sprintf('%s！ プレイヤーに %d ダメージ（シールド %d 吸収 / 本体 %d）', $cfg['name'], $roll['total'], $absorbed, $hp_dmg);

    if ($player['mirror_reflect_turns'] > 0 && $absorbed > 0) {
        $reflect = (int)floor($absorbed * $player['mirror_reflect_mult']);
        $enemy['hp'] -= $reflect;
        $lines[] = sprintf('🪞ダイヤQ【鏡面反射】！ シールドで防いだ %d ダメージを敵に反射した！（敵に %d ダメージ / 残り%dターン）', $absorbed, $reflect, $player['mirror_reflect_turns']);
    }

    $enemy['step'] = ($enemy['step'] + 1) % $action_count;
    return $lines;
}

function end_of_turn_update() {
    $player = &$_SESSION['player'];
    $enemy  = &$_SESSION['enemy'];
    $lines = [];

    // 1. シールドのダイス風化（敵味方共通：1D6）。全消滅はさせず持続しつつ減衰させる。
    if ($player['shield'] > 0) {
        $decay = mt_rand(1, 6);
        $before = $player['shield'];
        $player['shield'] = max(0, $player['shield'] - $decay);
        $lines[] = sprintf('🎲シールド風化[1D6:%d]：プレイヤーのシールドが %d → %d に減少。', $decay, $before, $player['shield']);
    }
    // 6F二つ名【金剛の輪廻竜】：敵のシールド風化が無効化される。
    $is_diamond_affix = isset($_SESSION['floor_affix']) && $_SESSION['floor_affix'] === 'diamond';
    if ($is_diamond_affix && $enemy['shield'] > 0) {
        $lines[] = '🔶金剛の加護！ 敵のシールドは風化を無効化している。';
    } elseif ($enemy['shield'] > 0) {
        $decay = mt_rand(1, 6);
        $before = $enemy['shield'];
        $enemy['shield'] = max(0, $enemy['shield'] - $decay);
        $lines[] = sprintf('🎲シールド風化[1D6:%d]：敵のシールドが %d → %d に減少。', $decay, $before, $enemy['shield']);
    }

    // 🛡️シールド強化（自動装甲パッシブ）：拠点の強化Lvに応じて毎ターン終了時に自動でシールドを付与する。
    $level_shield = isset($player['level_shield']) ? (int)$player['level_shield'] : 0;
    if ($level_shield > 0) {
        $auto_shield = $level_shield * 2;
        $player['shield'] += $auto_shield;
        $lines[] = sprintf('🛡️自動装甲パッシブ！ シールド強化Lv.%d の効果でシールド+%d（現在シールド:%d）', $level_shield, $auto_shield, $player['shield']);
    }

    // 2. 闘志のダイス収束減衰（1D4：0へ収束）
    // condition_lock_turns：♣Qの闘志固定が有効な残りターン数（3ターン持続）。
    // 🔥闘志強化（下限値の保証）：拠点の強化Lv分（level_condition）までしか自然減衰で下がらない。
    // 呪いデバフ（敵の衰弱の呪い等）で直接マイナスされた場合はこの限りではないが、
    // ターン終了時の自然収束（浄化）はこの下限値を下回らない。
    $condition_floor = isset($player['level_condition']) ? (int)$player['level_condition'] : 0;

    if ($player['condition_lock_turns'] > 0) {
        $lines[] = sprintf('🔒闘志固定（残り%dターン）：闘志の自然減衰を無効化。', $player['condition_lock_turns']);
        $player['condition_lock_turns']--;
    } else {
        if ($player['condition'] > $condition_floor) {
            $decay = mt_rand(1, 4);
            $before = $player['condition'];
            $player['condition'] = max($condition_floor, $player['condition'] - $decay);
            $lines[] = sprintf('🎲闘志減衰[1D4:%d]：闘志が %+d → %+d に落ち着いた。', $decay, $before, $player['condition']);
        } elseif ($player['condition'] < $condition_floor) {
            $recover = mt_rand(1, 4);
            $before = $player['condition'];
            $player['condition'] = min($condition_floor, $player['condition'] + $recover);
            $lines[] = sprintf('🎲呪い浄化[1D4:%d]：闘志が %+d → %+d に回復した。', $recover, $before, $player['condition']);
        }
    }

    // 🔥闘気高揚パッシブ：シールドの自動装甲と同様に上限なしで毎ターン確実に発動する。
    // 拠点の強化Lvに応じて、毎ターン終了時に闘志を無条件で自動上昇させる。
    $level_cond = isset($player['level_condition']) ? (int)$player['level_condition'] : 0;
    if ($level_cond > 0) {
        // 強化レベルに応じた毎ターンの自動上昇量（Lv.15なら+3など）。上限なしでレベルに応じて無限に上昇する。
        $gain = max(1, (int)ceil($level_cond / 5));
        $player['condition'] += $gain;
        $lines[] = sprintf('🔥闘気高揚パッシブ！ 闘志強化Lv.%d の効果で闘志が +%d 上昇！（現在闘志:%+d）', $level_cond, $gain, $player['condition']);
    }

    // ♦Qの鏡面反射のターン経過：残りターン数を1減らし、0になったら倍率もリセットする。
    if ($player['mirror_reflect_turns'] > 0) {
        $player['mirror_reflect_turns']--;
        if ($player['mirror_reflect_turns'] === 0) {
            $player['mirror_reflect_mult'] = 0;
        }
    }

    // 6F二つ名【幻惑の輪廻竜】：毎ターン終了時に闘志が -6〜+6 でランダムに乱高下する。
    if (isset($_SESSION['floor_affix']) && $_SESSION['floor_affix'] === 'mirage') {
        $swing = mt_rand(-6, 6);
        $player['condition'] += $swing;
        $lines[] = sprintf('🌀幻惑の乱気流！ 闘志が %+d 変動した。（現在闘志:%+d）', $swing, $player['condition']);
    }

    $deck = $_SESSION['deck'];
    $discard = $_SESSION['discard'];
    $drawn = draw_cards($deck, $discard, 1);
    $_SESSION['deck'] = $deck;
    $_SESSION['discard'] = $discard;
    if (count($drawn) > 0 && count($_SESSION['hand']) < hand_limit()) {
        $_SESSION['hand'] = array_merge($_SESSION['hand'], $drawn);
        $lines[] = 'ターン終了：山札から1枚補充した。';
    } elseif (count($drawn) > 0) {
        $_SESSION['discard'][] = $drawn[0];
        $lines[] = '手札が上限のため補充カードはそのまま捨て札に送られた。';
    }

    return $lines;
}

// ---------------------------------------------------------
// リクエスト処理（PRG: Post-Redirect-Get）
// ---------------------------------------------------------
// 初期化チェック：
// マイページで階層が進んだ／リセットされたのに、前回の戦闘セッションが残っていると
// init_game() が呼ばれず古い階層の敵のまま戦闘してしまう問題を防ぐため、
// DB上の current_floor とセッションの floor を突き合わせて判定する。
$user_id = (int)$_SESSION['user_id'];
$progress = fetch_user_progress($pdo, $user_id);
if (!$progress) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php');
    exit;
}
$current_db_floor = max(1, (int)$progress['current_floor']);

// 1. GETリクエスト時：明示的な ?init=1 または ?reset=1 を受け取ったら、
//    init_game() を実行したうえでURLパラメータのない battle_seamless.php へ即座にリダイレクトする。
//    こうしないと、Fetch（AJAX）が毎回 window.location.href（?init=1 付き）にPOSTするたびに
//    $_GET['init'] === '1' が再評価されてターンが進むたびに init_game() が呼ばれ、
//    「Turn 1」にリセットされ続けてしまう。
if ($_SERVER['REQUEST_METHOD'] === 'GET' && (isset($_GET['init']) || isset($_GET['reset']))) {
    init_game();
    header('Location: battle_seamless.php');
    exit;
}

// 旧バージョンのセッション（mirror_reflect_mult/condition_lockキーや、DB連動前のenemy_actionsキー、
// あるいは自動装甲パッシブ・闘志下限保証に使うlevel_shield/level_condition、
// 動的手札上限に使うhand_limitキーを持たない）が残っている場合は
// 「Undefined array key」警告の原因になるため、互換性がなければ強制的に再初期化する。
$session_outdated = isset($_SESSION['player']) &&
    (!array_key_exists('mirror_reflect_mult', $_SESSION['player'])
        || !isset($_SESSION['enemy_actions'])
        || !array_key_exists('level_shield', $_SESSION['player'])
        || !array_key_exists('level_condition', $_SESSION['player'])
        || !isset($_SESSION['hand_limit'])
        || !array_key_exists('mirror_reflect_turns', $_SESSION['player'])
        || !array_key_exists('condition_lock_turns', $_SESSION['player']));

// 2. 自動初期化チェック（セッション未作成、互換性なし、決着済み、DB階層との不一致）
$need_init = !isset($_SESSION['player'])                                              // 1. 初回アクセス時
    || $session_outdated                                                              // 2. セッション互換性なし
    || (isset($_SESSION['game_over']) && $_SESSION['game_over'] !== null)             // 3. 前回の戦闘が決着済み
    || (isset($_SESSION['floor']) && (int)$_SESSION['floor'] !== $current_db_floor);  // 4. DBの階層とセッションの階層が不一致

// ※POSTリクエスト（カードプレイ・パス）の実行中は、上記の自動判定で勝手に初期化しない。
// next_floor アクションは後続のPOST分岐内で明示的に init_game() を呼ぶため問題ない。
if ($need_init && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    init_game();
}

// AJAXリクエスト（Fetch APIからの送信）かどうかの判定。
// Fetch側で 'X-Requested-With: XMLHttpRequest' ヘッダーを付与している前提。
$is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
            strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = isset($_POST['action']) ? $_POST['action'] : '';

    if ($action === 'retreat') {
        $retreat_user_id = (int)$_SESSION['user_id'];
        $retreat_floor = isset($_SESSION['floor']) ? (int)$_SESSION['floor'] : 1;
        $retreat_turn = isset($_SESSION['turn']) ? (int)$_SESSION['turn'] : 1;

        $stmt = $pdo->prepare('INSERT INTO battle_records (user_id, floor_reached, result, turns_taken) VALUES (?, ?, ?, ?)');
        $stmt->execute([$retreat_user_id, $retreat_floor, 'RETREAT', $retreat_turn]);

        // ユーザーID以外の戦闘セッションを破棄して拠点へ戻す。
        unset(
            $_SESSION['enemy'], $_SESSION['enemy_name'], $_SESSION['enemy_reward_gold'], $_SESSION['enemy_actions'],
            $_SESSION['player'], $_SESSION['deck'], $_SESSION['discard'], $_SESSION['hand'], $_SESSION['hand_limit'],
            $_SESSION['log'], $_SESSION['turn'], $_SESSION['floor'], $_SESSION['game_over'], $_SESSION['victory_result'],
            $_SESSION['floor_affix'], $_SESSION['floor_mutation'], $_SESSION['floor_mutation_key'], $_SESSION['error']
        );

        header('Location: mypage.php');
        exit;
    }

    if ($action === 'next_floor') {
        // 最新のDB状態（current_floor）を元にinit_game()し直して次の戦闘へ入る。
        init_game();
        if (!$is_ajax) {
            header('Location: battle_seamless.php');
            exit;
        }
    }

    if ($_SESSION['game_over'] === null && ($action === 'play' || action_is_pass($action))) {
        $turn_lines = [];
        $title = '';
        $proceed = true;

        // ターン開始前のステータスを保存し、後でサマリー（増減）を算出するために使う。
        $state_before = [
            'p_hp' => $_SESSION['player']['hp'],
            'p_sh' => $_SESSION['player']['shield'],
            'p_cd' => $_SESSION['player']['condition'],
            'e_hp' => $_SESSION['enemy']['hp'],
            'e_sh' => $_SESSION['enemy']['shield'],
        ];
        $generate_summary = function () use ($state_before) {
            $p = $_SESSION['player'];
            $e = $_SESSION['enemy'];
            return [
                'p_hp' => $p['hp'] - $state_before['p_hp'],
                'p_sh' => $p['shield'] - $state_before['p_sh'],
                'p_cd' => $p['condition'] - $state_before['p_cd'],
                'e_hp' => $e['hp'] - $state_before['e_hp'],
                'e_sh' => $e['shield'] - $state_before['e_sh'],
            ];
        };

        if ($action === 'play') {
            $indices = isset($_POST['cards']) ? $_POST['cards'] : [];
            $result = process_play_cards($indices);
            if (!$result['ok']) {
                $_SESSION['error'] = $result['error'];
                $proceed = false;
            } else {
                $_SESSION['error'] = null;
                $title = 'あなたのターン';
                $turn_lines = array_merge($turn_lines, $result['lines']);
            }
        } elseif ($action === 'pass') {
            $_SESSION['error'] = null;
            $title = 'あなたのターン（パス＆チャージ）';
            $sacrifice_indices = isset($_POST['cards']) ? $_POST['cards'] : [];
            $turn_lines = array_merge($turn_lines, process_pass_and_charge($sacrifice_indices));
        }

        if ($proceed) {
            if ($_SESSION['enemy']['hp'] <= 0) {
                $_SESSION['enemy']['hp'] = 0;
                $_SESSION['game_over'] = 'win';
                $victory = apply_victory_rewards($pdo, (int)$_SESSION['user_id'], (int)$_SESSION['floor'], (int)$_SESSION['enemy_reward_gold'], (int)$_SESSION['turn']);
                $_SESSION['victory_result'] = $victory;
                $turn_lines[] = sprintf('🏆%s を撃破！ %dゴールドを獲得した！', $_SESSION['enemy_name'], $victory['reward_gold']);
                push_log($title, $turn_lines, $generate_summary());
            } else {
                $enemy_lines = process_enemy_turn();
                $turn_lines = array_merge($turn_lines, $enemy_lines);

                // 敵が自身の攻撃に対する鏡面反射ダメージで自滅したかどうかの判定。
                // 従来はプレイヤーのカードプレイ直後にしか勝利判定をしておらず、
                // process_enemy_turn() 内の反射処理で敵が倒れたケースが漏れていたため追加。
                if ($_SESSION['enemy']['hp'] <= 0) {
                    $_SESSION['enemy']['hp'] = 0;
                    $_SESSION['game_over'] = 'win';
                    $victory = apply_victory_rewards($pdo, (int)$_SESSION['user_id'], (int)$_SESSION['floor'], (int)$_SESSION['enemy_reward_gold'], (int)$_SESSION['turn']);
                    $_SESSION['victory_result'] = $victory;
                    $turn_lines[] = sprintf('🪞反射ダメージで %s が自滅した！ 🏆%dゴールドを獲得！', $_SESSION['enemy_name'], $victory['reward_gold']);
                    push_log($title, $turn_lines, $generate_summary());
                } elseif ($_SESSION['player']['hp'] <= 0) {
                    $_SESSION['player']['hp'] = 0;
                    $_SESSION['game_over'] = 'lose';
                    apply_defeat_penalty($pdo, (int)$_SESSION['user_id'], (int)$_SESSION['floor'], (int)$_SESSION['turn']);
                    push_log($title, $turn_lines, $generate_summary());
                } else {
                    $eot_lines = end_of_turn_update();
                    $turn_lines = array_merge($turn_lines, $eot_lines);
                    push_log($title, $turn_lines, $generate_summary());
                    $_SESSION['turn'] += 1;
                }
            }
        }
    }

    // AJAX/PRG後の画面描画時に、変動したステータスだけを1回アニメーションさせる。
    if (isset($state_before, $_SESSION['player'], $_SESSION['enemy'])) {
        $_SESSION['stat_diff'] = [
            'p_hp' => $_SESSION['player']['hp'] - $state_before['p_hp'],
            'p_sh' => $_SESSION['player']['shield'] - $state_before['p_sh'],
            'p_cd' => $_SESSION['player']['condition'] - $state_before['p_cd'],
            'e_hp' => $_SESSION['enemy']['hp'] - $state_before['e_hp'],
            'e_sh' => $_SESSION['enemy']['shield'] - $state_before['e_sh'],
        ];
    }

    if (!$is_ajax) {
        header('Location: battle_seamless.php');
        exit;
    }
    // AJAXリクエストの場合はリダイレクトせず、そのまま最新状態のHTML全体を出力する。
    // JS側でレスポンスHTMLから.wrapだけを抜き出して差し替えるため、ここで処理を止めない。
}

$player = $_SESSION['player'];
$enemy = $_SESSION['enemy'];
$hand = $_SESSION['hand'];
$error = $_SESSION['error'];
$log = array_reverse($_SESSION['log']);
$game_over = $_SESSION['game_over'];
$deck_count = count($_SESSION['deck']);
$discard_count = count($_SESSION['discard']);
$next_action_preview = enemy_action_preview($enemy['step']);
$hp_pct = (int)round($player['hp'] / $player['max_hp'] * 100);
$enemy_hp_pct = (int)round($enemy['hp'] / $enemy['max_hp'] * 100);
$enemy_name = $_SESSION['enemy_name'];
$floor = (int)$_SESSION['floor'];
$reward_gold = (int)$_SESSION['enemy_reward_gold'];
$max_cleared = (int)$progress['max_cleared_floor'];
$stat_diff = isset($_SESSION['stat_diff']) ? $_SESSION['stat_diff'] : [];
function get_anim_class($diff) {
    if (!isset($diff) || $diff === 0) return '';
    return $diff > 0 ? ' stat-anim-up' : ' stat-anim-down';
}

// HPバーアニメーション用のターン前HP割合。
// AJAX POST中は$state_beforeを優先し、PRG後のGETでは保存済み差分から直前値を逆算する。
$prev_p_hp = isset($state_before)
    ? (int)$state_before['p_hp']
    : ((int)$player['hp'] - (int)($stat_diff['p_hp'] ?? 0));
$prev_e_hp = isset($state_before)
    ? (int)$state_before['e_hp']
    : ((int)$enemy['hp'] - (int)($stat_diff['e_hp'] ?? 0));
$prev_hp_pct = (int)round(max(0, $prev_p_hp) / $player['max_hp'] * 100);
$prev_enemy_hp_pct = (int)round(max(0, $prev_e_hp) / $enemy['max_hp'] * 100);
// 差分は今回のHTML出力で消費し、次回アクセスで同じ演出が再生されないようにする。
unset($_SESSION['stat_diff']);
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>迷宮のトランプバトル</title>
<style>
:root {
    --bg: #14101c;
    --panel: #221a30;
    --panel-border: #4a3a68;
    --accent: #c9a84c;
    --hp-color: #e0455f;
    --shield-color: #4ea1e0;
    --cond-plus: #3ad6b5;
    --cond-minus: #b85ce0;
}
* { box-sizing: border-box; }
html, body {
    height: 100%;
    margin: 0;
}
body {
    padding: 0;
    background: radial-gradient(circle at top, #251b36 0%, var(--bg) 70%);
    color: #ece6f5;
    font-family: "Segoe UI", "Hiragino Kaku Gothic ProN", "Meiryo", sans-serif;
}
.wrap {
    display: flex;
    flex-direction: column;
    min-height: 100vh;
    min-height: 100dvh; /* モバイルブラウザのアドレスバー考慮。100vh非対応環境へのフォールバックとして上の行も残す */
    max-width: 960px;
    margin: 0 auto;
    padding: 10px 16px;
    box-sizing: border-box;
    justify-content: space-between;
}
h1 {
    flex-shrink: 0;
    text-align: center;
    font-size: 1.2em;
    letter-spacing: 2px;
    color: var(--accent);
    text-shadow: 0 0 10px rgba(201,168,76,0.6);
    margin: 0 0 8px 0;
}
.panel {
    background: linear-gradient(180deg, var(--panel), #1a1424);
    border: 1px solid var(--panel-border);
    border-radius: 12px;
    padding: 8px 12px;
    margin-bottom: 6px;
    box-shadow: 0 4px 14px rgba(0,0,0,0.5);
    flex-shrink: 0;
}
.enemy-panel { padding: 8px 12px; }
.enemy-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    flex-wrap: wrap;
    gap: 6px;
}
.enemy-info { flex: 1; min-width: 260px; }
.enemy-name { font-size: 1.2em; font-weight: bold; color: #f0d98c; }
.bar-outer {
    background: #0d0a14;
    border: 1px solid #3a2e52;
    border-radius: 8px;
    height: 16px;
    overflow: hidden;
    margin: 4px 0;
    position: relative;
}
.bar-inner {
    height: 100%;
    width: var(--current-width);
    transition: background 0.3s ease;
    animation: bar-slide 0.5s ease-out;
}
@keyframes bar-slide {
    0% { width: var(--prev-width); }
    100% { width: var(--current-width); }
}
.bar-hp-enemy { background: linear-gradient(90deg, #8f1f2b, #e0455f); }
.bar-hp-player { background: linear-gradient(90deg, #1f8f5a, #3ad68b); }
.bar-text {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 0.75em;
    text-shadow: 1px 1px 2px #000;
}
.stat-row { display: flex; gap: 12px; font-size: 0.85em; margin-top: 2px; flex-wrap: wrap; }
.stat-chip {
    background: #1b1428;
    border: 1px solid #3a2e52;
    border-radius: 6px;
    padding: 1px 8px;
}
@keyframes stat-flash-up {
    0% { box-shadow: 0 0 0 rgba(58,214,139,0); }
    50% { box-shadow: 0 0 15px rgba(58,214,139,0.8); background-color: rgba(58,214,139,0.25); transform: scale(1.05); }
    100% { box-shadow: 0 0 0 rgba(58,214,139,0); transform: scale(1); }
}
@keyframes stat-flash-down {
    0% { box-shadow: 0 0 0 rgba(224,69,95,0); }
    50% { box-shadow: 0 0 15px rgba(224,69,95,0.8); background-color: rgba(224,69,95,0.25); transform: scale(1.05); }
    100% { box-shadow: 0 0 0 rgba(224,69,95,0); transform: scale(1); }
}
.stat-anim-up { animation: stat-flash-up 0.5s ease-out; }
.stat-anim-down { animation: stat-flash-down 0.5s ease-out; }
.next-action-badge {
    background: linear-gradient(135deg, #5c1b1b, #8c2e2e);
    border: 1px solid #f0a0a0;
    border-radius: 6px;
    padding: 6px 12px;
    font-weight: bold;
    font-size: 0.85em;
    text-align: center;
    width: 320px;
    max-width: 100%;
    flex: 0 0 auto;
    box-shadow: 0 0 10px rgba(240,80,80,0.3);
    animation: pulse 2s infinite;
}
@keyframes pulse {
    0%, 100% { box-shadow: 0 0 10px rgba(240,80,80,0.4); }
    50% { box-shadow: 0 0 22px rgba(240,80,80,0.8); }
}
.next-action-badge .dice-formula {
    display: block;
    font-weight: normal;
    font-size: 0.9em;
    opacity: 1;
    margin-top: 2px;
    color: #ffe9a8;
}
.reset-btn {
    display: inline-block;
    margin-top: 8px;
    background: #3a2e52;
    color: #ece6f5;
    border: 1px solid #5a4a7a;
    border-radius: 6px;
    padding: 4px 10px;
    cursor: pointer;
    font-size: 0.85em;
}
.reset-btn:hover { background: #4a3a68; }
/* ログパネルはflexで中央エリアとして伸縮し、内部のログ一覧だけが独立してスクロールする */
.log-panel {
    flex: 1 1 auto;
    min-height: 80px;
    max-height: 150px;
    display: flex;
    flex-direction: column;
    overflow: hidden;
}
.log-area {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    display: flex;
    flex-direction: column-reverse;
    gap: 6px;
}
.log-entry {
    background: #1b1428;
    border-left: 4px solid var(--accent);
    border-radius: 6px;
    padding: 5px 10px;
}
.log-entry .log-title { font-weight: bold; color: var(--accent); margin-bottom: 2px; font-size: 0.9em; }
.log-entry .log-line { font-size: 0.82em; line-height: 1.35; opacity: 0.92; }
.log-entry .log-line.enemy { color: #f2a0a8; }
.log-entry .log-line.bonus { color: #f0d98c; }
.log-entry .log-line.dice { color: #8fd1ff; font-weight: bold; }
.log-entry .log-line.reflect { color: #e8c766; font-weight: bold; }
.log-summary {
    background: rgba(0, 0, 0, 0.2);
    border-radius: 6px;
    padding: 6px 10px;
    margin: 6px 0;
    font-size: 0.85em;
    font-weight: bold;
}
.log-summary .sum-row { margin-bottom: 3px; }
.log-summary .sum-row:last-child { margin-bottom: 0; }
.diff-plus { color: #3ad68b; }
.diff-minus { color: #ff6b84; }
.diff-zero { color: #888; opacity: 0.7; }

/* ターン詳細チャットモーダル */
.chat-modal-body {
    padding: 16px;
    overflow-y: auto;
    max-height: 70vh;
    display: flex;
    flex-direction: column;
    gap: 12px;
    background: #14101c;
}
.chat-row {
    display: flex;
    width: 100%;
}
.chat-row.player { justify-content: flex-end; }
.chat-row.enemy { justify-content: flex-start; }
.chat-row.system { justify-content: center; }
.chat-bubble {
    max-width: 80%;
    padding: 8px 12px;
    border-radius: 12px;
    font-size: 0.85em;
    line-height: 1.4;
    position: relative;
    box-shadow: 0 2px 6px rgba(0,0,0,0.5);
}
.chat-row.player .chat-bubble {
    background: linear-gradient(135deg, #2a5e8c, #1f4566);
    color: #fff;
    border-bottom-right-radius: 2px;
}
.chat-row.enemy .chat-bubble {
    background: linear-gradient(135deg, #8c2e2e, #5c1b1b);
    color: #fff;
    border-bottom-left-radius: 2px;
}
.chat-row.system .chat-bubble {
    background: rgba(255, 255, 255, 0.1);
    color: #ccc;
    border: 1px solid #4a3a68;
    border-radius: 8px;
    font-size: 0.75em;
    text-align: center;
}
.chat-speaker {
    font-size: 0.7em;
    font-weight: bold;
    margin-bottom: 4px;
    opacity: 0.8;
}
.chat-row.player .chat-speaker { color: #8fd1ff; text-align: right; }
.chat-row.enemy .chat-speaker { color: #ffb3c0; }
.btn-chat-trigger {
    background: #2a2040;
    border: 1px solid var(--accent);
    color: var(--accent);
    border-radius: 6px;
    padding: 4px 12px;
    font-size: 0.8em;
    cursor: pointer;
    margin-top: 6px;
    display: inline-block;
}
.btn-chat-trigger:hover { background: var(--accent); color: #14101c; }
.btn-ctrl {
    background: #2a2040;
    border: 1px solid #5a4a7a;
    color: #ece6f5;
    border-radius: 4px;
    padding: 4px 8px;
    font-size: 0.75em;
    cursor: pointer;
}
.btn-ctrl:hover { background: #4a3a68; border-color: var(--accent); }
.error-box {
    background: #3a1420;
    border: 1px solid #e0455f;
    color: #ffb3c0;
    border-radius: 8px;
    padding: 6px 12px;
    margin-bottom: 6px;
    font-weight: bold;
    font-size: 0.85em;
    flex-shrink: 0;
}
.player-panel { flex-shrink: 0; margin-bottom: 0; padding: 8px 12px; }
.player-stats { display: flex; gap: 20px; flex-wrap: wrap; align-items: center; margin-bottom: 6px; }
.buff-tags { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 6px; min-height: 0; }
.buff-tag {
    font-size: 0.78em;
    background: #2a2040;
    border: 1px solid var(--accent);
    color: var(--accent);
    border-radius: 12px;
    padding: 2px 10px;
}
.hand-area {
    display: flex;
    flex-wrap: wrap;
    gap: 0;
    row-gap: 12px;
    padding: 16px 12px 2px 12px;
    min-height: 0;
}
.card-label {
    position: relative;
    display: block;
    width: 72px;
    height: 104px;
    margin-left: -24px;
    background: #fdfdf7;
    border-radius: 6px;
    box-shadow: 0 3px 8px rgba(0,0,0,0.6);
    border: 2px solid #ccc;
    cursor: pointer;
    transition: transform 0.18s ease, box-shadow 0.18s ease, z-index 0s;
    user-select: none;
    flex-shrink: 0;
    overflow: hidden;
}
.card-label:first-child { margin-left: 0; }
.card-label:hover { transform: translateY(-16px); z-index: 50; box-shadow: 0 10px 18px rgba(0,0,0,0.7); }
.card-label:has(input:checked) {
    transform: translateY(-16px);
    z-index: 60;
    border-color: var(--accent);
    box-shadow: 0 0 0 3px rgba(201,168,76,0.6), 0 10px 20px rgba(0,0,0,0.7);
}
.card-label input { position: absolute; opacity: 0; pointer-events: none; }
.card-face {
    position: relative;
    width: 100%;
    height: 100%;
    padding: 6px;
    display: block;
}
/* 左上の数字とマークが重ならないよう縦積みレイアウトに固定し、行間・余白を確保 */
.card-corner {
    display: flex;
    flex-direction: column;
    align-items: center;
    width: 20px;
    font-size: 1em;
    font-weight: bold;
    line-height: 1.2;
    gap: 2px;
}
.card-corner .rank {
    display: block;
    white-space: nowrap;
}
.card-corner .suit {
    display: block;
    font-size: 0.95em;
}
.card-suit-big {
    position: absolute !important;
    top: 50% !important;
    left: 50% !important;
    transform: translate(-50%, -50%) !important;
    font-size: 2.8em !important;
    line-height: 1 !important;
    opacity: 0.15 !important;
    margin: 0 !important;
    padding: 0 !important;
    pointer-events: none !important;
    bottom: auto !important;
    right: auto !important;
    text-align: center !important;
    width: 100% !important;
}
.card-label.black .card-corner, .card-label.black .card-suit-big { color: #1a1a1a; }
.card-label.red .card-corner, .card-label.red .card-suit-big { color: #c6283d; }
.card-label.joker {
    background: linear-gradient(160deg, #2c1a4a, #140a24);
    border: 2px solid #c9a84c;
}
.card-label.joker .card-corner { display: none !important; }
.card-label.joker .card-suit-big { display: none !important; }
.card-label.joker .card-face::after {
    content: "JOKER\A★";
    white-space: pre-wrap !important;
    text-align: center !important;
    line-height: 1.5 !important;
    position: absolute !important;
    top: 50% !important;
    left: 50% !important;
    transform: translate(-50%, -50%) !important;
    font-size: 1.1em !important;
    letter-spacing: 2px !important;
    color: #e8c766 !important;
    font-weight: bold !important;
    opacity: 0.95 !important;
    width: 100% !important;
}
.card-label[title] { cursor: help; }
@keyframes card-anim-play {
    0% { transform: translateY(-16px) scale(1); opacity: 1; }
    100% { transform: translateY(-60px) scale(0.9); opacity: 0; }
}
.card-anim-play {
    animation: card-anim-play 0.3s ease-in forwards !important;
}
@keyframes card-anim-pass {
    0% { transform: translateY(-16px) scale(1); opacity: 1; }
    100% { transform: translateY(60px) scale(0.9); opacity: 0; }
}
.card-anim-pass {
    animation: card-anim-pass 0.3s ease-in forwards !important;
}
@keyframes card-draw {
    0% { transform: translateY(-40px) scale(0.9); opacity: 0; }
    100% { transform: translateY(0) scale(1); opacity: 1; }
}
.card-anim-draw {
    animation: card-draw 0.4s ease-out backwards;
}
.action-bar {
    display: flex;
    gap: 10px;
    margin-top: 16px; /* カードとの間隔を広げ、重なりにくくする */
    flex-wrap: wrap;
    position: relative; /* z-indexを効かせるためスタッキングコンテキストを作る */
    z-index: 100;       /* カードがホバー/選択で前面に出ても、ボタンが常に最前面に表示されるようにする */
}
.btn {
    border: none;
    border-radius: 8px;
    padding: 8px 18px;
    font-size: 0.92em;
    font-weight: bold;
    cursor: pointer;
}
.btn-play { background: linear-gradient(135deg, #c9a84c, #8c6f1f); color: #1a1424; }
.btn-play:hover { filter: brightness(1.1); }
.btn-pass { background: linear-gradient(135deg, #4ea1e0, #2a5e8c); color: #fff; }
.btn-pass:hover { filter: brightness(1.1); }
.gameover-box { text-align: center; padding: 16px 20px; }
.gameover-title {
    font-size: 2em;
    font-weight: 900;
    letter-spacing: 4px;
    margin-bottom: 12px;
}
.gameover-title.win { color: #f0d98c; text-shadow: 0 0 20px rgba(240,217,140,0.8); }
.gameover-title.lose { color: #e0455f; text-shadow: 0 0 20px rgba(224,69,95,0.8); }
.reward-text { font-size: 1.2em; font-weight: bold; color: var(--accent); margin: 8px 0; }
.restart-btn {
    background: linear-gradient(135deg, #c9a84c, #8c6f1f);
    color: #1a1424;
    border: none;
    border-radius: 8px;
    padding: 12px 30px;
    font-size: 1.1em;
    font-weight: bold;
    cursor: pointer;
}
.restart-btn:hover { filter: brightness(1.1); }
.deck-info { font-size: 0.85em; opacity: 0.8; margin-top: 6px; }

/* ルール・カード効果モーダル */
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
    ⚜️ 迷宮のトランプバトル ⚜️
    <button type="button" class="btn-rule-trigger" id="openRuleBtn">📖 ルール確認</button>
</h1>
<!-- 敵エリア -->
<div class="panel enemy-panel">
    <div class="enemy-top">
        <div class="enemy-info">
            <div class="enemy-name" style="cursor:help;" title="<?= (int)$floor ?>F のボスエネミーです。HPを0にすると勝利になります。">
                <?= htmlspecialchars($enemy_name, ENT_QUOTES, 'UTF-8') ?>（<?= (int)$floor ?>F）
            </div>
            <div class="bar-outer<?= get_anim_class($stat_diff['e_hp'] ?? 0) ?>">
                <div class="bar-inner bar-hp-enemy" style="--prev-width: <?= $prev_enemy_hp_pct ?>%; --current-width: <?= $enemy_hp_pct ?>%;"></div>
                <div class="bar-text"><?= $enemy['hp'] ?> / <?= $enemy['max_hp'] ?></div>
            </div>
            <div class="stat-row">
                <div class="stat-chip<?= get_anim_class($stat_diff['e_sh'] ?? 0) ?>">🛡️ シールド: <?= $enemy['shield'] ?></div>
                <div class="stat-chip">🂠 山札: <?= $deck_count ?> 枚</div>
                <div class="stat-chip">🗑️ 捨て札: <?= $discard_count ?> 枚</div>
            </div>
            <div class="buff-tags" style="margin-top:6px;">
                <?php if (isset($_SESSION['floor_affix'])): ?>
                    <?php
                        $affix = $_SESSION['floor_affix'];
                        $affix_labels = [
                            'diamond' => '🔶 風化無効',
                            'frenzy' => '🩸 攻撃ダイス+1',
                            'greed' => '💰 パス時ドロー+1',
                            'mirage' => '🌀 闘志乱高下',
                        ];
                        $affix_descs = [
                            'diamond' => '敵のシールドがターン終了時に風化（減少）しません。',
                            'frenzy' => '敵のすべての攻撃で、振るダイス（サイコロ）の個数が+1されます。',
                            'greed' => '撃破時の懸賞金が増加し、さらにパス時のドロー枚数が+1枚されます。',
                            'mirage' => '毎ターン終了時に、プレイヤーの闘志がランダムに乱高下します。',
                        ];
                        $affix_label = isset($affix_labels[$affix]) ? $affix_labels[$affix] : '';
                        $affix_desc = isset($affix_descs[$affix]) ? $affix_descs[$affix] : '';
                    ?>
                    <?php if ($affix_label !== ''): ?>
                        <span class="buff-tag" style="border-color:#e0455f; color:#ffb3c0; cursor:help;" title="<?= htmlspecialchars($affix_desc, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($affix_label, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (isset($_SESSION['floor_mutation'])): ?>
                    <span class="buff-tag" style="border-color:var(--accent); color:var(--accent); cursor:help;" title="<?= htmlspecialchars($_SESSION['floor_mutation']['desc'], ENT_QUOTES, 'UTF-8') ?>">🌍 <?= htmlspecialchars($_SESSION['floor_mutation']['name'], ENT_QUOTES, 'UTF-8') ?></span>
                <?php endif; ?>
            </div>
            <form method="post" style="display:inline;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="retreat">
                <button type="submit" class="reset-btn" style="color:#ffb3c0; border-color:#8c2e2e;" onclick="return confirm('戦闘から逃走して拠点に戻りますか？\n（ペナルティはありませんが、この戦闘の途中経過は破棄されます）');">🏃 拠点へ撤退する</button>
            </form>
        </div>
        <div class="next-action-badge" style="cursor:help;" title="敵が次のターンに行う予定の行動です。「nDm+x」は、m面ダイスをn回振り、その合計値に+xした値になることを示します。">
            次の敵の行動予告
            <div class="dice-formula"><?= htmlspecialchars($next_action_preview, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
    </div>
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
        </div>
    </div>
</div>

<!-- ターン詳細チャット表示用モーダル -->
<div id="chatModal" class="rule-modal-overlay" style="display:none;">
    <div class="rule-modal-card" style="max-width:500px;">
        <div class="rule-modal-header">
            <h2 id="chatModalTitle">💬 ターン詳細</h2>
            <button type="button" class="rule-modal-close" id="closeChatBtn">&times;</button>
        </div>
        <div class="chat-modal-body" id="chatModalBody">
            <!-- JSで選択したターンのチャット内容を注入する -->
        </div>
    </div>
</div>

<!-- ログ・エラーエリア -->
<div class="panel log-panel">
<?php if ($error): ?>
    <div class="error-box">⚠️ <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
    <div class="log-area">
    <?php if (count($log) === 0): ?>
        <div class="log-entry"><div class="log-line">戦闘開始！手札から行動を選択してください。</div></div>
    <?php endif; ?>
    <?php foreach ($log as $entry): ?>
        <div class="log-entry">
            <div class="log-title">Turn <?= (int)$entry['turn'] ?> - <?= htmlspecialchars($entry['title'], ENT_QUOTES, 'UTF-8') ?></div>

            <?php if (!empty($entry['summary'])): $s = $entry['summary']; ?>
                <div class="log-summary">
                    <div class="sum-row">👤 あなた: HP <?= format_diff($s['p_hp']) ?> / 🛡️ <?= format_diff($s['p_sh']) ?> / 🔥 <?= format_diff($s['p_cd']) ?></div>
                    <div class="sum-row">👿 敵ボス: HP <?= format_diff($s['e_hp']) ?> / 🛡️ <?= format_diff($s['e_sh']) ?></div>
                </div>
            <?php endif; ?>

            <button type="button" class="btn-chat-trigger" data-turn="<?= (int)$entry['turn'] ?>">💬 ターン詳細をチャットで見る</button>

            <!-- モーダルへ流し込む隠しチャットデータ。起動ボタンの直後に置き、JSからnextElementSiblingで取得する。 -->
            <div class="chat-data-html" style="display:none;">
                <?php
                    $current_phase = 'player';
                    foreach ($entry['lines'] as $line):
                        $is_system = (
                            strpos($line, '🎲シールド風化') === 0
                            || strpos($line, '🛡️自動装甲') === 0
                            || strpos($line, '🎲闘志減衰') === 0
                            || strpos($line, '🎲呪い浄化') === 0
                            || strpos($line, '🔥闘気高揚') === 0
                            || strpos($line, '🔒闘志固定') === 0
                            || strpos($line, 'ターン終了') === 0
                            || strpos($line, '環境変異') === 0
                            || strpos($line, '特性') === 0
                            || strpos($line, '🔶金剛の加護') === 0
                            || strpos($line, '🌀幻惑の乱気流') === 0
                            || strpos($line, '手札が上限') === 0
                        );

                        if ($is_system) {
                            $row_phase = 'system';
                        } elseif (strpos($line, '🪞') === 0) {
                            // 鏡面反射はプレイヤー側の反撃として右寄せする。
                            $current_phase = 'player';
                            $row_phase = 'player';
                        } elseif (
                            strpos($line, '敵の行動：') === 0
                            || strpos($line, '強敵出現') === 0
                            || strpos($line, '敵は') === 0
                            || strpos($line, '敵の攻撃ダイス') === 0
                            || strpos($line, '☠️') === 0
                        ) {
                            $current_phase = 'enemy';
                            $row_phase = 'enemy';
                        } else {
                            // 「敵の行動：」以降の攻撃結果は敵側、それ以前のカード処理はプレイヤー側として扱う。
                            $row_phase = $current_phase;
                        }

                        $speaker_name = $row_phase === 'player' ? '👤 あなた' : '👿 敵ボス';
                ?>
                    <div class="chat-row <?= $row_phase ?>">
                        <div class="chat-bubble">
                            <?php if ($row_phase !== 'system'): ?>
                                <div class="chat-speaker"><?= $speaker_name ?></div>
                            <?php endif; ?>
                            <?= htmlspecialchars($line, ENT_QUOTES, 'UTF-8') ?>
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
    <div class="bar-outer<?= get_anim_class($stat_diff['p_hp'] ?? 0) ?>">
        <div class="bar-inner bar-hp-player" style="--prev-width: <?= $prev_hp_pct ?>%; --current-width: <?= $hp_pct ?>%;"></div>
        <div class="bar-text"><?= $player['hp'] ?> / <?= $player['max_hp'] ?></div>
    </div>
    <div class="player-stats">
        <div class="stat-chip<?= get_anim_class($stat_diff['p_sh'] ?? 0) ?>">🛡️ シールド: <?= $player['shield'] ?></div>
        <div class="stat-chip<?= get_anim_class($stat_diff['p_cd'] ?? 0) ?>">🔥 闘志: <?= $player['condition'] >= 0 ? '+' . $player['condition'] : $player['condition'] ?></div>
    </div>
    <div class="buff-tags">
        <?php if ($player['mirror_reflect_turns'] > 0): ?>
            <span class="buff-tag" style="cursor:help;" title="ダイヤのQ（奥義）効果：敵から受けたダメージをシールドで防いだ分だけ、敵に跳ね返して反撃します。">🪞 鏡面反射 (残り<?= $player['mirror_reflect_turns'] ?>T / x<?= $player['mirror_reflect_mult'] ?>)</span>
        <?php endif; ?>
        <?php if ($player['condition_lock_turns'] > 0): ?>
            <span class="buff-tag" style="cursor:help;" title="クラブのQ（奥義）効果：毎ターン終了時の闘志の自然減衰（0への収束）を無効化します。敵の攻撃による闘志減少は防げません。">🔒 闘志固定 (残り<?= $player['condition_lock_turns'] ?>T)</span>
        <?php endif; ?>
    </div>
<?php if ($game_over === 'lose'): ?>
    <div class="gameover-box">
        <div class="gameover-title lose">GAME OVER</div>
        <p>あなたは<?= htmlspecialchars($enemy_name, ENT_QUOTES, 'UTF-8') ?>（<?= $floor ?>F）の前に力尽きた…</p>
        <p>敗北してしまった…拠点でステータスを強化して再挑戦しよう。</p>
        <a href="mypage.php" class="restart-btn" style="display:inline-block; text-decoration:none; text-align:center;">🏰 拠点へ戻る</a>
    </div>
<?php elseif ($game_over === 'win'): ?>
    <div class="gameover-box">
        <div class="gameover-title win">ENEMY DEFEATED!</div>
        <p style="color:var(--accent);">撃破！ リザルト画面へ移行しています...</p>
        <input type="hidden" id="winRedirect" value="result.php">
    </div>
<?php else: ?>
    <form method="post">
        <?= csrf_field() ?>
        <?php if ($max_cleared >= 5): ?>
            <div class="hand-controls" style="margin-bottom:8px; display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                <button type="button" class="btn-ctrl" onclick="sortHand()">並び替え</button>
                <button type="button" class="btn-ctrl" onclick="selectAllBySuit('SPADE')">♠ 全選択</button>
                <button type="button" class="btn-ctrl" onclick="selectAllBySuit('DIAMOND')">♦ 全選択</button>
                <button type="button" class="btn-ctrl" onclick="selectAllBySuit('HEART')">♥ 全選択</button>
                <button type="button" class="btn-ctrl" onclick="selectAllBySuit('CLUB')">♣ 全選択</button>
            </div>
        <?php endif; ?>
        <div class="hand-area" id="handArea">
        <?php foreach ($hand as $idx => $card): ?>
            <?php
                $colorClass = suit_color_class($card['suit']);
                $symbol = suit_symbol($card['suit']);
                $label = card_label($card['rank']);
                $tooltip = card_tooltip_text($card);
                $drawClass = !empty($card['is_new']) ? ' card-anim-draw' : '';
                $_SESSION['hand'][$idx]['is_new'] = false;
            ?>
            <label class="card-label <?= $colorClass ?><?= $drawClass ?>" data-suit="<?= htmlspecialchars($card['suit'], ENT_QUOTES, 'UTF-8') ?>" data-rank="<?= (int)$card['rank'] ?>" title="<?= htmlspecialchars($tooltip, ENT_QUOTES, 'UTF-8') ?>">
                <input type="checkbox" name="cards[]" value="<?= (int)$idx ?>">
                <span class="card-face">
                    <span class="card-corner"><span class="rank"><?= $label ?></span><span class="suit"><?= $symbol ?></span></span>
                    <?php if ($card['suit'] !== 'JOKER'): ?>
                        <span class="card-suit-big"><?= $symbol ?></span>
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
<script>
// 5F制覇特典：手札のDOM並べ替え。チェックボックスvalueは元の手札インデックスを維持する。
window.sortHand = function() {
    const container = document.getElementById('handArea');
    if (!container) return;
    const cards = Array.from(container.querySelectorAll('.card-label'));
    const suitOrder = { SPADE: 1, DIAMOND: 2, HEART: 3, CLUB: 4, JOKER: 5 };

    cards.sort((a, b) => {
        const suitA = suitOrder[a.dataset.suit] || 9;
        const suitB = suitOrder[b.dataset.suit] || 9;
        if (suitA !== suitB) return suitA - suitB;
        return parseInt(a.dataset.rank, 10) - parseInt(b.dataset.rank, 10);
    });

    cards.forEach((card, index) => {
        card.style.animation = 'none';
        void card.offsetHeight;
        card.style.animation = `card-draw 0.3s ease-out forwards ${index * 0.03}s`;
        container.appendChild(card);
    });
};

window.selectAllBySuit = function(targetSuit) {
    const container = document.getElementById('handArea');
    if (!container) return;
    container.querySelectorAll('.card-label').forEach(card => {
        const checkbox = card.querySelector('input[type="checkbox"]');
        if (checkbox) {
            checkbox.checked = (card.dataset.suit === targetSuit || card.dataset.suit === 'JOKER');
        }
    });
};

document.addEventListener('DOMContentLoaded', () => {
    let winRedirectTimer = null;
    const scheduleWinRedirect = () => {
        const winRedirect = document.getElementById('winRedirect');
        if (!winRedirect || winRedirectTimer !== null) return;
        winRedirectTimer = window.setTimeout(() => {
            window.location.href = winRedirect.value;
        }, 1500);
    };

    // 通常のPRG表示やブラウザ再読込で勝利待機画面が出た場合にも遅延遷移する。
    scheduleWinRedirect();

    // 画面全体の送信イベントをキャプチャ（DOM差し替え後も有効にするため document にバインド）
    document.addEventListener('submit', async (e) => {
        const form = e.target;
        if (!form.closest('.wrap')) return;

        const submitter = e.submitter;
        e.preventDefault(); // 通常の画面遷移・リロードを抑止

        const formData = new FormData(form);
        if (submitter && submitter.name) {
            formData.append(submitter.name, submitter.value);
        }

        // 二重クリック防止（ボタン無効化）
        const actionBtns = form.querySelectorAll('button, input[type="submit"]');
        actionBtns.forEach(btn => btn.disabled = true);

        // パスは下方向、通常プレイは上方向へカードが消える演出を付けてから通信する。
        const isPass = submitter && submitter.value === 'pass';
        const isPlay = submitter && submitter.value === 'play';
        if (isPass || isPlay) {
            const checkedInputs = form.querySelectorAll('input[name="cards[]"]:checked');
            checkedInputs.forEach(input => {
                const label = input.closest('.card-label');
                if (label) {
                    if (isPass) label.classList.add('card-anim-pass');
                    if (isPlay) label.classList.add('card-anim-play');
                }
            });
            // プレイ時もパス時も0.3秒待機してからFetchを送信する。
            await new Promise(resolve => setTimeout(resolve, 300));
        }

        try {
            const res = await fetch(window.location.href, {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });

            if (!res.ok) throw new Error('通信エラーが発生しました');

            // PHP側でresult.php / mypage.phpへリダイレクトした場合は、ブラウザのURLごと遷移させる。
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
                // HPバー減少と撃破表示を1.5秒見せた後、専用リザルト画面へ遷移する。
                scheduleWinRedirect();
            }
        } catch (err) {
            console.error('通信失敗:', err);
            // 通信障害時はフォールバックとして通常送信
            if (submitter && submitter.name && !form.querySelector(`input[type="hidden"][name="${submitter.name}"]`)) {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = submitter.name;
                hidden.value = submitter.value;
                form.appendChild(hidden);
            }
            form.submit();
        }
    });

    // ルール・カード効果モーダルの開閉制御（DOM差し替え後も動作するイベント委譲）
    document.addEventListener('click', (e) => {
        if (e.target.closest('#openRuleBtn')) {
            const m = document.getElementById('ruleModal');
            if (m) m.style.display = 'flex';
        }
        if (e.target.closest('#closeRuleBtn') || e.target.id === 'ruleModal') {
            const m = document.getElementById('ruleModal');
            if (m) m.style.display = 'none';
        }

        const chatTrigger = e.target.closest('.btn-chat-trigger');
        if (chatTrigger) {
            const turn = chatTrigger.getAttribute('data-turn');
            const chatData = chatTrigger.nextElementSibling;
            const chatTitle = document.getElementById('chatModalTitle');
            const chatBody = document.getElementById('chatModalBody');
            const chatModal = document.getElementById('chatModal');

            if (chatData && chatData.classList.contains('chat-data-html') && chatTitle && chatBody && chatModal) {
                chatTitle.innerText = `💬 Turn ${turn} の詳細`;
                chatBody.innerHTML = chatData.innerHTML;
                chatModal.style.display = 'flex';
                chatBody.scrollTop = 0;
            }
        }
        if (e.target.closest('#closeChatBtn') || e.target.id === 'chatModal') {
            const m = document.getElementById('chatModal');
            if (m) m.style.display = 'none';
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const ruleModal = document.getElementById('ruleModal');
            const chatModal = document.getElementById('chatModal');
            if (ruleModal) ruleModal.style.display = 'none';
            if (chatModal) chatModal.style.display = 'none';
        }
    });
});
</script>
</body>
</html>
