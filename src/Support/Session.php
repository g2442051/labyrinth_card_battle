<?php
declare(strict_types=1);

namespace App\Support;

/**
 * セッションライフサイクル・認証状態・戦闘セッション破棄を一元管理するクラス。
 */
final class Session
{
    public static function start(): void
    {
        date_default_timezone_set('Asia/Tokyo');

        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'domain'   => '',
                'secure'   => self::isHttpsRequest(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
    }

    public static function userId(): ?int
    {
        return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    }

    public static function requireLogin(): int
    {
        $userId = self::userId();
        if ($userId === null) {
            header('Location: /login');
            exit;
        }
        return $userId;
    }

    public static function login(int $userId): void
    {
        session_regenerate_id(true);
        Csrf::rotate();
        $_SESSION['user_id'] = $userId;
    }

    public static function destroy(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /**
     * ユーザーIDを維持したまま、進行中の戦闘セッション情報のみをすべて破棄する。
     */
    public static function clearBattle(): void
    {
        unset(
            $_SESSION['enemy'],
            $_SESSION['enemy_name'],
            $_SESSION['enemy_reward_gold'],
            $_SESSION['enemy_actions'],
            $_SESSION['player'],
            $_SESSION['deck'],
            $_SESSION['discard'],
            $_SESSION['hand'],
            $_SESSION['hand_limit'],
            $_SESSION['log'],
            $_SESSION['turn'],
            $_SESSION['floor'],
            $_SESSION['game_over'],
            $_SESSION['victory_result'],
            $_SESSION['floor_affix'],
            $_SESSION['floor_mutation'],
            $_SESSION['floor_mutation_key'],
            $_SESSION['error'],
            $_SESSION['stat_diff']
        );
    }

    private static function isHttpsRequest(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }
        return false;
    }
}
