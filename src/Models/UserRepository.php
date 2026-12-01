<?php
declare(strict_types=1);

namespace App\Models;

use App\Config\Database;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * users テーブルおよびユーザー単位のリセット・退会処理を担うリポジトリ。
 */
final class UserRepository
{
    private const ALLOWED_LEVEL_COLUMNS = [
        'level_hp',
        'level_shield',
        'level_condition',
        'level_hand',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, password_hash FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function create(string $username, string $passwordHash): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (username, password_hash, current_floor, max_cleared_floor, gold) VALUES (?, ?, 1, 0, 0) RETURNING id'
        );
        $stmt->execute([$username, $passwordHash]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, username, current_floor, max_cleared_floor, gold, level_hp, level_shield, level_condition, level_hand FROM users WHERE id = ?'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findProgressById(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT current_floor, max_cleared_floor, gold, level_hp, level_shield, level_condition, level_hand FROM users WHERE id = ?'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function levelUp(int $userId, string $column, int $cost): bool
    {
        $this->assertAllowedColumn($column);
        $stmt = $this->pdo->prepare(
            "UPDATE users SET gold = gold - ?, {$column} = {$column} + 1 WHERE id = ? AND gold >= ?"
        );
        $stmt->execute([$cost, $userId, $cost]);
        return $stmt->rowCount() > 0;
    }

    public function levelDown(int $userId, string $column, int $refund): bool
    {
        $this->assertAllowedColumn($column);
        $stmt = $this->pdo->prepare(
            "UPDATE users SET gold = gold + ?, {$column} = {$column} - 1 WHERE id = ? AND {$column} >= 1"
        );
        $stmt->execute([$refund, $userId]);
        return $stmt->rowCount() > 0;
    }

    public function resetLevels(int $userId, int $totalRefund): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users SET gold = gold + ?, level_hp = 0, level_shield = 0, level_condition = 0, level_hand = 0 WHERE id = ?'
        );
        $stmt->execute([$totalRefund, $userId]);
    }

    public function updateCurrentFloor(int $userId, int $floor): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET current_floor = ? WHERE id = ?');
        $stmt->execute([$floor, $userId]);
    }

    public function hardReset(int $userId): void
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE users SET current_floor = 1, max_cleared_floor = 0, gold = 0, level_hp = 0, level_shield = 0, level_condition = 0, level_hand = 0 WHERE id = ?'
            );
            $stmt->execute([$userId]);

            $stmt2 = $this->pdo->prepare('DELETE FROM battle_records WHERE user_id = ?');
            $stmt2->execute([$userId]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function deleteAccount(int $userId): void
    {
        // users.id に紐づく battle_records は外部キー ON DELETE CASCADE により自動削除される
        $stmt = $this->pdo->prepare('DELETE FROM users WHERE id = ?');
        $stmt->execute([$userId]);
    }

    private function assertAllowedColumn(string $column): void
    {
        if (!in_array($column, self::ALLOWED_LEVEL_COLUMNS, true)) {
            throw new InvalidArgumentException("Invalid level column: {$column}");
        }
    }
}
