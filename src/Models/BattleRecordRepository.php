<?php
declare(strict_types=1);

namespace App\Models;

use App\Config\Database;
use PDO;
use Throwable;

/**
 * battle_records テーブルへの勝敗記録登録・ランキング集計を担うリポジトリ。
 */
final class BattleRecordRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * 勝利時の報酬加算・階層進行・勝利ログ記録をトランザクションで一括反映する。
     *
     * @return array{reward_gold: int, next_floor: int, is_full_clear: bool, is_endless: bool, turns: int}
     */
    public function recordVictoryAndAdvance(int $userId, int $floor, int $rewardGold, int $turnsTaken): array
    {
        $isEndless = ($floor >= 6);
        $isFullClear = ($floor >= 5 && !$isEndless);
        $nextFloor = $isEndless ? 6 : ($floor + 1);

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE users SET gold = gold + ?, current_floor = ?, max_cleared_floor = GREATEST(max_cleared_floor, ?) WHERE id = ?'
            );
            $stmt->execute([$rewardGold, $nextFloor, $floor, $userId]);

            $stmt2 = $this->pdo->prepare(
                'INSERT INTO battle_records (user_id, floor_reached, result, turns_taken) VALUES (?, ?, ?, ?)'
            );
            $stmt2->execute([$userId, $floor, 'WIN', $turnsTaken]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'reward_gold'   => $rewardGold,
            'next_floor'    => $nextFloor,
            'is_full_clear' => $isFullClear,
            'is_endless'    => $isEndless,
            'turns'         => $turnsTaken,
        ];
    }

    public function recordDefeat(int $userId, int $floor, int $turnsTaken): void
    {
        $this->insertRecord($userId, $floor, 'LOSE', $turnsTaken);
    }

    public function recordRetreat(int $userId, int $floor, int $turnsTaken): void
    {
        $this->insertRecord($userId, $floor, 'RETREAT', $turnsTaken);
    }

    /**
     * 勝利記録から高階層・少ターン・早期達成順の上位レコードを取得する。
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTopRankings(int $limit = 20): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT
                u.username,
                b.floor_reached,
                b.turns_taken,
                b.cleared_at
             FROM battle_records b
             JOIN users u ON b.user_id = u.id
             WHERE b.result = 'WIN'
             ORDER BY b.floor_reached DESC, b.turns_taken ASC, b.cleared_at ASC
             LIMIT ?"
        );
        $stmt->execute([$limit]);
        return $stmt->fetchAll();
    }

    private function insertRecord(int $userId, int $floor, string $result, int $turnsTaken): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO battle_records (user_id, floor_reached, result, turns_taken) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $floor, $result, $turnsTaken]);
    }
}
