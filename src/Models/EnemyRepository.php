<?php
declare(strict_types=1);

namespace App\Models;

use App\Config\Database;
use PDO;

/**
 * enemies / enemy_actions マスタデータの取得を担うリポジトリ。
 */
final class EnemyRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * 指定階層の敵マスタおよび行動ローテーション一覧を取得する。
     *
     * @return array{name: string, max_hp: int, base_shield: int, reward_gold: int, actions: array<int, array<string, mixed>>}
     */
    public function findByFloorWithActions(int $floorLevel): array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, max_hp, base_shield, reward_gold FROM enemies WHERE floor_level = ?');
        $stmt->execute([$floorLevel]);
        $enemyRow = $stmt->fetch();

        if (!$enemyRow) {
            // マスタ未投入時のフォールバック
            return [
                'name'        => '迷宮のガーディアン',
                'max_hp'      => 120,
                'base_shield' => 0,
                'reward_gold' => 150,
                'actions'     => [
                    ['action_name' => '⚔️ 通常攻撃', 'action_type' => 'attack', 'dice_num' => 2, 'dice_sides' => 6, 'fixed_val' => 2, 'shield_gain' => 0, 'condition_debuff' => 0, 'preview_text' => '⚔️ 通常攻撃：2D6+2 (4〜14)'],
                    ['action_name' => '🛡️ 硬化＆小突撃', 'action_type' => 'shield_attack', 'dice_num' => 1, 'dice_sides' => 8, 'fixed_val' => 2, 'shield_gain' => 15, 'condition_debuff' => 0, 'preview_text' => '🛡️ 硬化＆小突撃：1D8+2 (3〜10)'],
                    ['action_name' => '☠️ 衰弱の呪い', 'action_type' => 'debuff_attack', 'dice_num' => 1, 'dice_sides' => 6, 'fixed_val' => 2, 'shield_gain' => 0, 'condition_debuff' => 6, 'preview_text' => '☠️ 衰弱の呪い：闘志-6 ＆ 1D6+2 (3〜8)'],
                    ['action_name' => '⚠️ 力溜め', 'action_type' => 'charge', 'dice_num' => 0, 'dice_sides' => 0, 'fixed_val' => 0, 'shield_gain' => 0, 'condition_debuff' => 0, 'preview_text' => '⚠️ 力溜め中…（次は 💥必殺：破滅の一撃！）'],
                    ['action_name' => '💥 必殺：破滅の一撃', 'action_type' => 'special_attack', 'dice_num' => 3, 'dice_sides' => 8, 'fixed_val' => 6, 'shield_gain' => 0, 'condition_debuff' => 0, 'preview_text' => '💥 必殺：破滅の一撃：3D8+6 (9〜30)'],
                ],
            ];
        }

        $stmt2 = $this->pdo->prepare(
            'SELECT action_name, action_type, dice_num, dice_sides, fixed_val, shield_gain, condition_debuff, preview_text FROM enemy_actions WHERE enemy_id = ? ORDER BY step_order ASC'
        );
        $stmt2->execute([(int)$enemyRow['id']]);
        $actions = $stmt2->fetchAll();

        return [
            'name'        => (string)$enemyRow['name'],
            'max_hp'      => (int)$enemyRow['max_hp'],
            'base_shield' => (int)$enemyRow['base_shield'],
            'reward_gold' => (int)$enemyRow['reward_gold'],
            'actions'     => $actions,
        ];
    }
}
