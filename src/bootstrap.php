<?php
declare(strict_types=1);

/**
 * アプリケーション共通ブートストラップ
 * - Composer不要の軽量PSR-4オートローダ（App\* -> src/*）
 * - ビュー用エスケープヘルパー関数 e()
 * - セッション初期化
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relativeClass = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relativeClass) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

if (!function_exists('e')) {
    /**
     * HTMLエスケープ出力用ショートハンド
     */
    function e(mixed $value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

\App\Support\Session::start();
