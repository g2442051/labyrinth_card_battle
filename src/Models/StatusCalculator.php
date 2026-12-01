<?php
declare(strict_types=1);

namespace App\Models;

/**
 * プレイヤーの強化レベルに応じた派生ステータス・強化コスト・返還額計算を一元管理するドメインクラス。
 * 拠点画面（Mypage）と戦闘画面（Battle）の双方から同一ロジックを参照することで計算式の不整合を防ぐ。
 */
final class StatusCalculator
{
    public const MAX_FLOOR = 6;

    /**
     * @return array<string, array{col: string, label: string}>
     */
    public static function targetSpecs(): array
    {
        return [
            'hp'        => ['col' => 'level_hp',        'label' => 'HP強化'],
            'shield'    => ['col' => 'level_shield',    'label' => 'シールド強化'],
            'condition' => ['col' => 'level_condition', 'label' => '闘志強化'],
            'hand'      => ['col' => 'level_hand',      'label' => '手札上限拡張'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function floorNames(): array
    {
        return [
            1 => '彷徨う泥人形（1F）',
            2 => '迷宮のガーディアン（2F）',
            3 => '深淵の魔導竜（3F）',
            4 => '幽冥の死霊騎士（4F）',
            5 => '虚無の覇王（5F・最深部）',
            6 => '輪廻の黄金竜（6F・エンドレス）',
        ];
    }

    /**
     * DBの強化レベル配列から戦闘・拠点表示用の派生ステータスを算出する。
     *
     * @param array<string, mixed> $user
     * @return array{
     *   level_hp: int,
     *   level_shield: int,
     *   level_condition: int,
     *   level_hand: int,
     *   max_hp: int,
     *   init_shield: int,
     *   auto_shield: int,
     *   init_condition: int,
     *   auto_condition: int,
     *   hand_limit: int
     * }
     */
    public static function deriveStats(array $user): array
    {
        $lvHp = (int)($user['level_hp'] ?? 0);
        $lvShield = (int)($user['level_shield'] ?? 0);
        $lvCondition = (int)($user['level_condition'] ?? 0);
        $lvHand = (int)($user['level_hand'] ?? 0);

        return [
            'level_hp'        => $lvHp,
            'level_shield'    => $lvShield,
            'level_condition' => $lvCondition,
            'level_hand'      => $lvHand,
            'max_hp'          => 60 + ($lvHp * 15),
            'init_shield'     => $lvShield * 5,
            'auto_shield'     => $lvShield * 2,
            'init_condition'  => $lvCondition * 3,
            'auto_condition'  => self::autoConditionGain($lvCondition),
            'hand_limit'      => 7 + $lvHand,
        ];
    }

    /**
     * 毎ターン終了時に自動上昇する闘志量（闘気高揚パッシブ）。
     */
    public static function autoConditionGain(int $levelCondition): int
    {
        return $levelCondition > 0 ? max(1, (int)ceil($levelCondition / 5)) : 0;
    }

    /**
     * 次の1レベルを上げるために必要なゴールド。
     */
    public static function levelUpCost(string $target, int $currentLevel): int
    {
        return match ($target) {
            'hp'        => ($currentLevel + 1) * 50,
            'shield'    => ($currentLevel + 1) * 60,
            'condition' => ($currentLevel + 1) * 80,
            'hand'      => 150 * (2 ** $currentLevel),
            default     => 0,
        };
    }

    /**
     * 現在のレベルから1レベル下げた際に払い戻されるゴールド。
     */
    public static function levelDownRefund(string $target, int $currentLevel): int
    {
        if ($currentLevel <= 0) {
            return 0;
        }
        return match ($target) {
            'hp'        => $currentLevel * 50,
            'shield'    => $currentLevel * 60,
            'condition' => $currentLevel * 80,
            'hand'      => 150 * (2 ** ($currentLevel - 1)),
            default     => 0,
        };
    }

    /**
     * 全強化レベルを0にリセットした際に返還される累計消費ゴールド。
     */
    public static function totalResetRefund(int $lvHp, int $lvShield, int $lvCondition, int $lvHand): int
    {
        $refundHp = ($lvHp * ($lvHp + 1) / 2) * 50;
        $refundShield = ($lvShield * ($lvShield + 1) / 2) * 60;
        $refundCondition = ($lvCondition * ($lvCondition + 1) / 2) * 80;
        $refundHand = $lvHand > 0 ? (150 * ((2 ** $lvHand) - 1)) : 0;

        return (int)($refundHp + $refundShield + $refundCondition + $refundHand);
    }
}
