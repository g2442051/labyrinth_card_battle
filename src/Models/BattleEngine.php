<?php
declare(strict_types=1);

namespace App\Models;

/**
 * 戦闘セッション状態・カードプレイ処理・ダイス判定・敵行動AI・ターン経過処理を統括するドメインエンジン。
 */
final class BattleEngine
{
    public static function handLimit(): int
    {
        return isset($_SESSION['hand_limit']) ? (int)$_SESSION['hand_limit'] : 7;
    }

    /**
     * セッションの戦闘状態を再初期化すべきかどうかを判定する。
     */
    public static function needsInit(int $currentDbFloor): bool
    {
        $sessionOutdated = isset($_SESSION['player']) && (
            !array_key_exists('mirror_reflect_mult', $_SESSION['player'])
            || !isset($_SESSION['enemy_actions'])
            || !array_key_exists('level_shield', $_SESSION['player'])
            || !array_key_exists('level_condition', $_SESSION['player'])
            || !isset($_SESSION['hand_limit'])
            || !array_key_exists('mirror_reflect_turns', $_SESSION['player'])
            || !array_key_exists('condition_lock_turns', $_SESSION['player'])
        );

        return !isset($_SESSION['player'])
            || $sessionOutdated
            || (isset($_SESSION['game_over']) && $_SESSION['game_over'] !== null)
            || (isset($_SESSION['floor']) && (int)$_SESSION['floor'] !== $currentDbFloor);
    }

    /**
     * 拠点の強化状態と現在階層の敵マスタから新しい戦闘セッションを構築する。
     *
     * @param array<string, mixed> $progress
     * @param array{name: string, max_hp: int, base_shield: int, reward_gold: int, actions: array<int, array<string, mixed>>} $enemyData
     */
    public static function initGame(array $progress, int $floor, array $enemyData): void
    {
        $derived = StatusCalculator::deriveStats($progress);
        $maxHp = $derived['max_hp'];
        $initShield = $derived['init_shield'];
        $initCondition = $derived['init_condition'];
        $handLimit = $derived['hand_limit'];

        $_SESSION['hand_limit'] = $handLimit;

        $deck = CardCatalog::buildFullDeck();
        shuffle($deck);
        $discard = [];
        $hand = CardCatalog::drawCards($deck, $discard, $handLimit);

        $_SESSION['deck'] = $deck;
        $_SESSION['discard'] = $discard;
        $_SESSION['hand'] = $hand;
        $_SESSION['player'] = [
            'hp'                   => $maxHp,
            'max_hp'               => $maxHp,
            'shield'               => $initShield,
            'condition'            => $initCondition,
            'condition_lock'       => 0,
            'mirror_reflect_turns' => 0,
            'mirror_reflect_mult'  => 0,
            'condition_lock_turns' => 0,
            'level_shield'         => $derived['level_shield'],
            'level_condition'      => $derived['level_condition'],
        ];
        $_SESSION['enemy'] = [
            'hp'     => (int)$enemyData['max_hp'],
            'max_hp' => (int)$enemyData['max_hp'],
            'shield' => (int)$enemyData['base_shield'],
            'step'   => 0,
        ];
        $_SESSION['enemy_name'] = $enemyData['name'];
        $_SESSION['enemy_reward_gold'] = (int)$enemyData['reward_gold'];
        $_SESSION['enemy_actions'] = $enemyData['actions'];
        $_SESSION['floor'] = $floor;
        unset($_SESSION['victory_result']);
        $_SESSION['log'] = [];

        if ($floor === 6) {
            self::applyEndlessFloorModifiers();
        } else {
            unset($_SESSION['floor_affix'], $_SESSION['floor_mutation'], $_SESSION['floor_mutation_key']);
        }

        $_SESSION['error'] = null;
        $_SESSION['game_over'] = null;
        $_SESSION['turn'] = 1;
    }

    /**
     * 1ターン分のアクション（カードプレイまたはパス）と敵ターン・ターン終了処理を実行し、
     * 勝敗イベント（'win' | 'lose' | null）を返す。
     *
     * @param array<int, mixed> $cardIndices
     * @return 'win'|'lose'|null
     */
    public static function executeTurn(string $action, array $cardIndices): ?string
    {
        if ($_SESSION['game_over'] !== null || ($action !== 'play' && $action !== 'pass')) {
            return null;
        }

        $stateBefore = [
            'p_hp' => (int)$_SESSION['player']['hp'],
            'p_sh' => (int)$_SESSION['player']['shield'],
            'p_cd' => (int)$_SESSION['player']['condition'],
            'e_hp' => (int)$_SESSION['enemy']['hp'],
            'e_sh' => (int)$_SESSION['enemy']['shield'],
        ];

        $buildDiff = static function () use ($stateBefore): array {
            $p = $_SESSION['player'];
            $e = $_SESSION['enemy'];
            return [
                'p_hp' => (int)$p['hp'] - $stateBefore['p_hp'],
                'p_sh' => (int)$p['shield'] - $stateBefore['p_sh'],
                'p_cd' => (int)$p['condition'] - $stateBefore['p_cd'],
                'e_hp' => (int)$e['hp'] - $stateBefore['e_hp'],
                'e_sh' => (int)$e['shield'] - $stateBefore['e_sh'],
            ];
        };

        $turnLines = [];
        $title = '';

        if ($action === 'play') {
            $result = self::processPlayCards($cardIndices);
            if (!$result['ok']) {
                $_SESSION['error'] = $result['error'];
                $_SESSION['stat_diff'] = $buildDiff();
                return null;
            }
            $_SESSION['error'] = null;
            $title = 'あなたのターン';
            $turnLines = array_merge($turnLines, $result['lines']);
        } else {
            $_SESSION['error'] = null;
            $title = 'あなたのターン（パス＆チャージ）';
            $turnLines = array_merge($turnLines, self::processPassAndCharge($cardIndices));
        }

        $outcome = null;

        if ($_SESSION['enemy']['hp'] <= 0) {
            $_SESSION['enemy']['hp'] = 0;
            $_SESSION['game_over'] = 'win';
            $turnLines[] = sprintf('🏆%s を撃破！ %dゴールドを獲得した！', $_SESSION['enemy_name'], (int)$_SESSION['enemy_reward_gold']);
            self::pushLog($title, $turnLines, $buildDiff());
            $outcome = 'win';
        } else {
            $enemyLines = self::processEnemyTurn();
            $turnLines = array_merge($turnLines, $enemyLines);

            if ($_SESSION['enemy']['hp'] <= 0) {
                $_SESSION['enemy']['hp'] = 0;
                $_SESSION['game_over'] = 'win';
                $turnLines[] = sprintf('🪞反射ダメージで %s が自滅した！ 🏆%dゴールドを獲得！', $_SESSION['enemy_name'], (int)$_SESSION['enemy_reward_gold']);
                self::pushLog($title, $turnLines, $buildDiff());
                $outcome = 'win';
            } elseif ($_SESSION['player']['hp'] <= 0) {
                $_SESSION['player']['hp'] = 0;
                $_SESSION['game_over'] = 'lose';
                self::pushLog($title, $turnLines, $buildDiff());
                $outcome = 'lose';
            } else {
                $eotLines = self::endOfTurnUpdate();
                $turnLines = array_merge($turnLines, $eotLines);
                self::pushLog($title, $turnLines, $buildDiff());
                $_SESSION['turn'] += 1;
            }
        }

        $_SESSION['stat_diff'] = $buildDiff();
        return $outcome;
    }

    public static function enemyActionPreview(int $step): string
    {
        $cfg = self::enemyActionConfig($step);
        return $cfg['preview_text'];
    }

    /**
     * ターン詳細チャットモーダル表示用に、ログ行配列を発話者（player / enemy / system）へ分類する。
     *
     * @param string[] $lines
     * @return array<int, array{phase: string, speaker: string, text: string}>
     */
    public static function classifyChatLines(array $lines): array
    {
        $classified = [];
        $currentPhase = 'player';

        foreach ($lines as $line) {
            $isSystem = (
                str_starts_with($line, '🎲シールド風化')
                || str_starts_with($line, '🛡️自動装甲')
                || str_starts_with($line, '🎲闘志減衰')
                || str_starts_with($line, '🎲呪い浄化')
                || str_starts_with($line, '🔥闘気高揚')
                || str_starts_with($line, '🔒闘志固定')
                || str_starts_with($line, 'ターン終了')
                || str_starts_with($line, '環境変異')
                || str_starts_with($line, '特性')
                || str_starts_with($line, '🔶金剛の加護')
                || str_starts_with($line, '🌀幻惑の乱気流')
                || str_starts_with($line, '手札が上限')
            );

            if ($isSystem) {
                $rowPhase = 'system';
            } elseif (str_starts_with($line, '🪞')) {
                $currentPhase = 'player';
                $rowPhase = 'player';
            } elseif (
                str_starts_with($line, '敵の行動：')
                || str_starts_with($line, '強敵出現')
                || str_starts_with($line, '敵は')
                || str_starts_with($line, '敵の攻撃ダイス')
                || str_starts_with($line, '☠️')
            ) {
                $currentPhase = 'enemy';
                $rowPhase = 'enemy';
            } else {
                $rowPhase = $currentPhase;
            }

            $classified[] = [
                'phase'   => $rowPhase,
                'speaker' => $rowPhase === 'player' ? '👤 あなた' : '👿 敵ボス',
                'text'    => $line,
            ];
        }

        return $classified;
    }

    private static function applyEndlessFloorModifiers(): void
    {
        $affixes = [
            'diamond' => ['prefix' => '金剛の', 'hp' => 600, 'shield' => 100, 'gold' => 2200, 'desc' => '敵のシールド風化が無効化されている！'],
            'frenzy'  => ['prefix' => '狂乱の', 'hp' => 450, 'shield' => 0,   'gold' => 2500, 'desc' => '敵の攻撃ダイス数が常時+1個！'],
            'greed'   => ['prefix' => '強欲の', 'hp' => 700, 'shield' => 50,  'gold' => 3500, 'desc' => '超高額賞金首！ パス時のドロー数が+1枚！'],
            'mirage'  => ['prefix' => '幻惑の', 'hp' => 550, 'shield' => 30,  'gold' => 2000, 'desc' => '毎ターン終了時に闘志が激しく乱高下する！'],
        ];
        $affixKey = array_rand($affixes);
        $affix = $affixes[$affixKey];

        $_SESSION['enemy_name'] = $affix['prefix'] . '輪廻竜';
        $_SESSION['enemy']['max_hp'] = $affix['hp'];
        $_SESSION['enemy']['hp'] = $affix['hp'];
        $_SESSION['enemy']['shield'] = $affix['shield'];
        $_SESSION['enemy_reward_gold'] = $affix['gold'];
        $_SESSION['floor_affix'] = $affixKey;

        $mutations = [
            'spade_boost'  => ['name' => '♠ 剣撃の共鳴', 'desc' => '物理攻撃（スペード）の威力 +15%'],
            'shield_boost' => ['name' => '♦ 結晶の加護', 'desc' => 'シールド獲得量（ダイヤ） +25%'],
            'overheal'     => ['name' => '♥ 生命の泉',   'desc' => '超過回復が常時シールドに変換'],
        ];
        $mutKey = array_rand($mutations);
        $_SESSION['floor_mutation'] = $mutations[$mutKey];
        $_SESSION['floor_mutation_key'] = $mutKey;

        // 必殺技（special_attack）以外の行動順序を周回ごとにランダムシャッフルする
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

        $_SESSION['log'][] = [
            'title' => '6F エンドレスフロア突入',
            'lines' => [
                sprintf('強敵出現：%s（HP:%d / 懸賞金:%dG）', $_SESSION['enemy_name'], $affix['hp'], $affix['gold']),
                '特性：' . $affix['desc'],
                '環境変異：' . $mutations[$mutKey]['name'] . '（' . $mutations[$mutKey]['desc'] . '）',
            ],
            'turn'  => 1,
        ];
    }

    /**
     * @return array{name: string, dice: array{0: int, 1: int, 2: int}|null, shield_gain: int, condition_debuff: int, skip: bool, preview_text: string}
     */
    private static function enemyActionConfig(int $step): array
    {
        $actions = $_SESSION['enemy_actions'];
        $count = count($actions);
        $row = $actions[$step % $count];

        $isCharge = ($row['action_type'] === 'charge');
        return [
            'name'             => (string)$row['action_name'],
            'dice'             => $isCharge ? null : [(int)$row['dice_num'], (int)$row['dice_sides'], (int)$row['fixed_val']],
            'shield_gain'      => (int)$row['shield_gain'],
            'condition_debuff' => (int)$row['condition_debuff'],
            'skip'             => $isCharge,
            'preview_text'     => (string)$row['preview_text'],
        ];
    }

    /**
     * @return array{rolls: int[], total: int, num: int, sides: int, bonus: int}
     */
    private static function rollDice(int $num, int $sides, int $bonus = 0): array
    {
        $rolls = [];
        for ($i = 0; $i < $num; $i++) {
            $rolls[] = random_int(1, $sides);
        }
        return [
            'rolls' => $rolls,
            'total' => array_sum($rolls) + $bonus,
            'num'   => $num,
            'sides' => $sides,
            'bonus' => $bonus,
        ];
    }

    /**
     * @param array{rolls: int[], total: int, bonus: int} $roll
     */
    private static function formatDiceResult(array $roll): string
    {
        return sprintf('出目[%s]+%d = %d', implode(', ', $roll['rolls']), $roll['bonus'], $roll['total']);
    }

    /**
     * @param array<string, mixed> $defender
     * @return array{0: int, 1: int}
     */
    private static function applyDamage(array &$defender, int $dmg): array
    {
        $absorbed = min((int)$defender['shield'], $dmg);
        $defender['shield'] -= $absorbed;
        $hpDmg = $dmg - $absorbed;
        $defender['hp'] -= $hpDmg;
        return [$absorbed, $hpDmg];
    }

    /**
     * @param array<int, array<string, mixed>> $hand
     * @param int[] $indices
     * @param array<int, array<string, mixed>> $selected
     */
    private static function discardSelected(array $hand, array $indices, array $selected): void
    {
        foreach ($indices as $idx) {
            unset($hand[$idx]);
        }
        $_SESSION['hand'] = array_values($hand);
        $_SESSION['discard'] = array_merge($_SESSION['discard'], $selected);
    }

    /**
     * @param array<int, mixed> $indices
     * @return array{ok: bool, error: string|null, lines: string[]}
     */
    private static function processPlayCards(array $indices): array
    {
        $hand = $_SESSION['hand'];

        if (count($indices) === 0) {
            return ['ok' => false, 'error' => 'カードを1枚以上選択してください。', 'lines' => []];
        }

        $uniqueIndices = array_values(array_unique(array_map('intval', $indices)));
        $selected = [];
        foreach ($uniqueIndices as $idx) {
            if (!isset($hand[$idx])) {
                return ['ok' => false, 'error' => '不正なカードが選択されています。', 'lines' => []];
            }
            $selected[] = $hand[$idx];
        }

        $nonJokerSuits = [];
        foreach ($selected as $c) {
            if ($c['suit'] !== 'JOKER' && !in_array($c['suit'], $nonJokerSuits, true)) {
                $nonJokerSuits[] = (string)$c['suit'];
            }
        }
        if (count($nonJokerSuits) > 1) {
            return ['ok' => false, 'error' => '異なるスート（マーク）のカードを同時に出すことはできません（JOKERを除く）。', 'lines' => []];
        }

        // JOKER単体プレイ：15ダメージの通常攻撃
        if (count($nonJokerSuits) === 0) {
            $enemy = &$_SESSION['enemy'];
            $player = &$_SESSION['player'];
            $lines = [];
            $lines[] = sprintf('★JOKER を %d 枚プレイ（単体効果：通常攻撃）', count($selected));

            $rawDmg = (15 * count($selected)) + (int)$player['condition'];
            $final = max(0, $rawDmg);

            [$absorbed, $hpDmg] = self::applyDamage($enemy, $final);
            $lines[] = sprintf('⚔️JOKER攻撃！ 敵に %d ダメージ（シールド %d 吸収 / 本体 %d）', $final, $absorbed, $hpDmg);
            self::discardSelected($hand, $uniqueIndices, $selected);
            return ['ok' => true, 'error' => null, 'lines' => $lines];
        }

        $effectiveSuit = $nonJokerSuits[0];

        $hasAce = false;
        $hasJack = false;
        $hasQueen = false;
        $hasKing = false;
        $hasJoker = false;
        foreach ($selected as $c) {
            if ((int)$c['rank'] === 1) $hasAce = true;
            if ((int)$c['rank'] === 11) $hasJack = true;
            if ((int)$c['rank'] === 12) $hasQueen = true;
            if ((int)$c['rank'] === 13) $hasKing = true;
            if ($c['suit'] === 'JOKER') $hasJoker = true;
        }

        $baseTotal = 0;
        $revApplied = false;
        foreach ($selected as $c) {
            $rank = (int)$c['rank'];
            if ($hasAce && $rank >= 2 && $rank <= 10) {
                $boosted = max($rank, 14 - $rank);
                if ($boosted > $rank) {
                    $revApplied = true;
                }
                $baseTotal += $boosted;
            } else {
                $baseTotal += $rank;
            }
        }

        $kingMult = $hasJoker ? 2.5 : 1.5;

        $player = &$_SESSION['player'];
        $enemy = &$_SESSION['enemy'];
        $lines = [];

        $bonusNames = [];
        if ($hasKing) $bonusNames[] = ($hasJoker ? 'K+JOKER【超増幅 x2.5】' : 'K【増幅 x1.5】');
        if ($hasQueen) $bonusNames[] = 'Q【' . CardCatalog::queenEffectName($effectiveSuit) . '】';
        if ($hasJack) $bonusNames[] = ($hasJoker ? 'J+JOKER【超全ドロー】' : 'J【即時全ドロー】');

        $lines[] = sprintf(
            '%s を %d 枚プレイ（%s / 合計値:%d）',
            implode(' ', array_map(static fn($c) => CardCatalog::suitSymbol((string)$c['suit']) . CardCatalog::cardLabel((int)$c['rank']), $selected)),
            count($selected),
            CardCatalog::suitJpName($effectiveSuit),
            $baseTotal
        );
        if (count($bonusNames) > 0) {
            $lines[] = '✨ 絵札ボーナス発動：' . implode(' / ', $bonusNames);
        }
        if ($revApplied) {
            $lines[] = '✨ 絵札ボーナス発動：A【底上げ】（小さい数字が強化！ 2→12, 3→11, 4→10, 5→9, 6→8 / 7以上はそのまま）';
        }

        switch ($effectiveSuit) {
            case 'SPADE':
                $raw = max(0, $baseTotal + (int)$player['condition']);
                $final = $hasKing ? (int)floor($raw * $kingMult) : $raw;
                if (($_SESSION['floor_mutation_key'] ?? '') === 'spade_boost') {
                    $final = (int)ceil($final * 1.15);
                }
                if ($hasQueen) {
                    if ($hasJoker) {
                        $enemy['shield'] = 0;
                        $lines[] = '敵のシールドを完全破壊！';
                    }
                    $enemy['hp'] -= $final;
                    $lines[] = sprintf('⚔️貫通攻撃！ 敵に %d ダメージ（シールド無視）', $final);
                } else {
                    [$absorbed, $hpDmg] = self::applyDamage($enemy, $final);
                    $lines[] = sprintf('⚔️攻撃！ 敵に %d ダメージ（シールド %d 吸収 / 本体 %d）', $final, $absorbed, $hpDmg);
                }
                break;

            case 'DIAMOND':
                $raw = max(0, $baseTotal + (int)$player['condition']);
                $final = $hasKing ? (int)floor($raw * $kingMult) : $raw;
                if (($_SESSION['floor_mutation_key'] ?? '') === 'shield_boost') {
                    $final = (int)ceil($final * 1.25);
                }
                $player['shield'] += $final;
                $lines[] = sprintf('🛡️シールド +%d を獲得！（現在シールド:%d）', $final, $player['shield']);
                if ($hasQueen) {
                    $player['mirror_reflect_turns'] = 3;
                    $player['mirror_reflect_mult'] = $hasJoker ? 1.5 : 1.0;
                    $lines[] = '🪞鏡面反射が3ターン持続！ シールドで防いだダメージを敵に反射する！';
                }
                break;

            case 'HEART':
                $raw = $baseTotal;
                $final = $hasKing ? (int)floor($raw * $kingMult) : $raw;
                $before = (int)$player['hp'];
                $cappedHp = max(0, min((int)$player['max_hp'], $before + $final));
                $healedCapped = $cappedHp - $before;
                $overheal = $final - $healedCapped;
                $player['hp'] = $cappedHp;
                $lines[] = sprintf('💚HPを %d 回復！（現在HP:%d/%d）', $healedCapped, $player['hp'], $player['max_hp']);
                $isOverhealMutation = (($_SESSION['floor_mutation_key'] ?? '') === 'overheal');
                if (($hasQueen || $isOverhealMutation) && $overheal > 0) {
                    $player['shield'] += $overheal;
                    $lines[] = sprintf('🌊溢流！ 超過回復分 %d をシールドに変換！（現在シールド:%d）', $overheal, $player['shield']);
                }
                break;

            case 'CLUB':
                $raw = $baseTotal;
                $final = $hasKing ? (int)floor($raw * $kingMult) : $raw;
                $player['condition'] += $final;
                $lines[] = sprintf('🔥闘志が %+d 変動！（現在闘志:%+d）', $final, $player['condition']);
                if ($hasQueen) {
                    $player['condition_lock_turns'] = 3;
                    $lines[] = '🔒闘志固定が3ターン持続！ 闘志の自然減衰を無効化する！';
                }
                break;
        }

        self::discardSelected($hand, $uniqueIndices, $selected);

        if ($hasJack) {
            $deck = $_SESSION['deck'];
            $discard = $_SESSION['discard'];
            $drawCount = count($selected) + ($hasJoker ? 2 : 0);
            $drawn = CardCatalog::drawCards($deck, $discard, $drawCount);
            $_SESSION['deck'] = $deck;
            $_SESSION['discard'] = $discard;
            $_SESSION['hand'] = array_merge($_SESSION['hand'], $drawn);
            if (count($_SESSION['hand']) > self::handLimit()) {
                $_SESSION['hand'] = array_slice($_SESSION['hand'], 0, self::handLimit());
            }
            $lines[] = sprintf('📦即時全ドロー！ 山札から %d 枚追加ドロー！', count($drawn));
        }

        return ['ok' => true, 'error' => null, 'lines' => $lines];
    }

    /**
     * @param array<int, mixed> $indices
     * @return string[]
     */
    private static function processPassAndCharge(array $indices = []): array
    {
        $hand = $_SESSION['hand'];
        $sacrificedCount = 0;
        $sacrificedCards = [];
        $limit = self::handLimit();

        if (count($indices) > 0) {
            $uniqueIndices = array_values(array_unique(array_map('intval', $indices)));
            foreach ($uniqueIndices as $idx) {
                if (isset($hand[$idx])) {
                    $sacrificedCards[] = $hand[$idx];
                    unset($hand[$idx]);
                }
            }
            $_SESSION['hand'] = array_values($hand);
            $_SESSION['discard'] = array_merge($_SESSION['discard'], $sacrificedCards);
            $sacrificedCount = count($sacrificedCards);
        }

        $deck = $_SESSION['deck'];
        $discard = $_SESSION['discard'];

        $baseDraw = 2;
        if (($_SESSION['floor_affix'] ?? '') === 'greed') {
            $baseDraw += 1;
        }
        $totalDraw = $sacrificedCount + $baseDraw;
        $drawn = CardCatalog::drawCards($deck, $discard, $totalDraw);

        $_SESSION['deck'] = $deck;
        $_SESSION['discard'] = $discard;
        $_SESSION['hand'] = array_merge($_SESSION['hand'], $drawn);
        if (count($_SESSION['hand']) > $limit) {
            $_SESSION['hand'] = array_slice($_SESSION['hand'], 0, $limit);
        }

        if ($sacrificedCount > 0) {
            return [sprintf('🔄生贄交換！ 不要な手札 %d 枚を捨て、新たに引き直した！（+%d枚ドロー / 現在手札:%d枚）', $sacrificedCount, $baseDraw, count($_SESSION['hand']))];
        }
        return [sprintf('パス＆ドロー！ 山札から %d 枚ドローした。（現在手札:%d枚）', $baseDraw, count($_SESSION['hand']))];
    }

    /**
     * @return string[]
     */
    private static function processEnemyTurn(): array
    {
        $player = &$_SESSION['player'];
        $enemy = &$_SESSION['enemy'];
        $lines = [];

        $actionCount = count($_SESSION['enemy_actions']);
        $step = (int)$enemy['step'] % $actionCount;
        $cfg = self::enemyActionConfig($step);
        $lines[] = sprintf('敵の行動：%s', $cfg['name']);

        if ($cfg['shield_gain'] > 0) {
            $enemy['shield'] += $cfg['shield_gain'];
            $lines[] = sprintf('敵はシールド+%d を獲得！（現在敵シールド:%d）', $cfg['shield_gain'], $enemy['shield']);
        }
        if ($cfg['condition_debuff'] > 0) {
            $player['condition'] -= $cfg['condition_debuff'];
            $lines[] = sprintf('☠️衰弱の呪い！ プレイヤーの闘志が -%d（現在闘志:%+d）', $cfg['condition_debuff'], $player['condition']);
        }

        if ($cfg['skip'] || $cfg['dice'] === null) {
            $lines[] = '敵は力を溜めている…何も起こらなかった。';
            $enemy['step'] = ($enemy['step'] + 1) % $actionCount;
            return $lines;
        }

        [$n, $s, $b] = $cfg['dice'];
        if (($_SESSION['floor_affix'] ?? '') === 'frenzy') {
            $n += 1;
        }
        $roll = self::rollDice($n, $s, $b);
        $lines[] = sprintf('敵の攻撃ダイス：%s', self::formatDiceResult($roll));
        [$absorbed, $hpDmg] = self::applyDamage($player, $roll['total']);
        $lines[] = sprintf('%s！ プレイヤーに %d ダメージ（シールド %d 吸収 / 本体 %d）', $cfg['name'], $roll['total'], $absorbed, $hpDmg);

        if ((int)$player['mirror_reflect_turns'] > 0 && $absorbed > 0) {
            $reflect = (int)floor($absorbed * (float)$player['mirror_reflect_mult']);
            $enemy['hp'] -= $reflect;
            $lines[] = sprintf('🪞ダイヤQ【鏡面反射】！ シールドで防いだ %d ダメージを敵に反射した！（敵に %d ダメージ / 残り%dターン）', $absorbed, $reflect, $player['mirror_reflect_turns']);
        }

        $enemy['step'] = ($enemy['step'] + 1) % $actionCount;
        return $lines;
    }

    /**
     * @return string[]
     */
    private static function endOfTurnUpdate(): array
    {
        $player = &$_SESSION['player'];
        $enemy = &$_SESSION['enemy'];
        $lines = [];

        if ((int)$player['shield'] > 0) {
            $decay = random_int(1, 6);
            $before = (int)$player['shield'];
            $player['shield'] = max(0, $before - $decay);
            $lines[] = sprintf('🎲シールド風化[1D6:%d]：プレイヤーのシールドが %d → %d に減少。', $decay, $before, $player['shield']);
        }

        $isDiamondAffix = (($_SESSION['floor_affix'] ?? '') === 'diamond');
        if ($isDiamondAffix && (int)$enemy['shield'] > 0) {
            $lines[] = '🔶金剛の加護！ 敵のシールドは風化を無効化している。';
        } elseif ((int)$enemy['shield'] > 0) {
            $decay = random_int(1, 6);
            $before = (int)$enemy['shield'];
            $enemy['shield'] = max(0, $before - $decay);
            $lines[] = sprintf('🎲シールド風化[1D6:%d]：敵のシールドが %d → %d に減少。', $decay, $before, $enemy['shield']);
        }

        $levelShield = (int)($player['level_shield'] ?? 0);
        if ($levelShield > 0) {
            $autoShield = $levelShield * 2;
            $player['shield'] += $autoShield;
            $lines[] = sprintf('🛡️自動装甲パッシブ！ シールド強化Lv.%d の効果でシールド+%d（現在シールド:%d）', $levelShield, $autoShield, $player['shield']);
        }

        $conditionFloor = (int)($player['level_condition'] ?? 0);

        if ((int)$player['condition_lock_turns'] > 0) {
            $lines[] = sprintf('🔒闘志固定（残り%dターン）：闘志の自然減衰を無効化。', $player['condition_lock_turns']);
            $player['condition_lock_turns']--;
        } else {
            if ((int)$player['condition'] > $conditionFloor) {
                $decay = random_int(1, 4);
                $before = (int)$player['condition'];
                $player['condition'] = max($conditionFloor, $before - $decay);
                $lines[] = sprintf('🎲闘志減衰[1D4:%d]：闘志が %+d → %+d に落ち着いた。', $decay, $before, $player['condition']);
            } elseif ((int)$player['condition'] < $conditionFloor) {
                $recover = random_int(1, 4);
                $before = (int)$player['condition'];
                $player['condition'] = min($conditionFloor, $before + $recover);
                $lines[] = sprintf('🎲呪い浄化[1D4:%d]：闘志が %+d → %+d に回復した。', $recover, $before, $player['condition']);
            }
        }

        $gain = StatusCalculator::autoConditionGain($conditionFloor);
        if ($gain > 0) {
            $player['condition'] += $gain;
            $lines[] = sprintf('🔥闘気高揚パッシブ！ 闘志強化Lv.%d の効果で闘志が +%d 上昇！（現在闘志:%+d）', $conditionFloor, $gain, $player['condition']);
        }

        if ((int)$player['mirror_reflect_turns'] > 0) {
            $player['mirror_reflect_turns']--;
            if ((int)$player['mirror_reflect_turns'] === 0) {
                $player['mirror_reflect_mult'] = 0;
            }
        }

        if (($_SESSION['floor_affix'] ?? '') === 'mirage') {
            $swing = random_int(-6, 6);
            $player['condition'] += $swing;
            $lines[] = sprintf('🌀幻惑の乱気流！ 闘志が %+d 変動した。（現在闘志:%+d）', $swing, $player['condition']);
        }

        $deck = $_SESSION['deck'];
        $discard = $_SESSION['discard'];
        $drawn = CardCatalog::drawCards($deck, $discard, 1);
        $_SESSION['deck'] = $deck;
        $_SESSION['discard'] = $discard;
        if (count($drawn) > 0 && count($_SESSION['hand']) < self::handLimit()) {
            $_SESSION['hand'] = array_merge($_SESSION['hand'], $drawn);
            $lines[] = 'ターン終了：山札から1枚補充した。';
        } elseif (count($drawn) > 0) {
            $_SESSION['discard'][] = $drawn[0];
            $lines[] = '手札が上限のため補充カードはそのまま捨て札に送られた。';
        }

        return $lines;
    }

    /**
     * @param string[] $lines
     * @param array<string, int>|null $summary
     */
    private static function pushLog(string $title, array $lines, ?array $summary = null): void
    {
        $_SESSION['log'][] = [
            'title'   => $title,
            'lines'   => $lines,
            'turn'    => $_SESSION['turn'],
            'summary' => $summary,
        ];
    }
}
