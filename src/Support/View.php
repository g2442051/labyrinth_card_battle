<?php
declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Viewテンプレート描画クラス（レイアウト合成・パーシャル読み込み対応）。
 */
final class View
{
    private static function viewsBaseDir(): string
    {
        return dirname(__DIR__, 2) . '/views';
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function render(string $template, array $data = [], ?string $layout = 'layouts/main'): void
    {
        $content = self::capture($template, $data);

        if ($layout === null) {
            echo $content;
            return;
        }

        $layoutData = $data;
        $layoutData['content'] = $content;
        echo self::capture($layout, $layoutData);
    }

    /**
     * View内から共通部品（ルールモーダル等）を描画する。
     *
     * @param array<string, mixed> $data
     */
    public static function partial(string $partial, array $data = []): void
    {
        echo self::capture('partials/' . $partial, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function capture(string $relativePath, array $data): string
    {
        $file = self::viewsBaseDir() . '/' . ltrim($relativePath, '/') . '.php';
        if (!is_file($file)) {
            throw new RuntimeException("View template not found: {$relativePath}");
        }

        extract($data, EXTR_SKIP);
        ob_start();
        require $file;
        return (string)ob_get_clean();
    }
}
