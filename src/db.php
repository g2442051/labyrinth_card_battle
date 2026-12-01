<?php
/**
 * PostgreSQL（Neon / ローカルPostgreSQL）用のPDO接続・自動初期化モジュール。
 *
 * 接続情報の優先順位：
 * 1. 環境変数 DATABASE_URL（Neon / Render 推奨形式: postgresql://user:pass@host/dbname?sslmode=require）
 * 2. 個別環境変数 DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS / DB_SSLMODE
 * 3. ローカル開発用デフォルト値（docker-compose.yml 対応）
 *
 * 初回アクセス時に users テーブルが未作成であれば、sql/init_db.sql をトランザクション内で自動適用する。
 */

function build_pg_pdo(): PDO {
    $databaseUrl = getenv('DATABASE_URL');

    if ($databaseUrl !== false && trim($databaseUrl) !== '') {
        $parts = parse_url(trim($databaseUrl));
        if ($parts === false || empty($parts['host']) || empty($parts['path'])) {
            throw new RuntimeException('DATABASE_URL の形式が不正です。');
        }

        $host = $parts['host'];
        $port = isset($parts['port']) ? (int)$parts['port'] : 5432;
        $dbname = ltrim($parts['path'], '/');
        $user = isset($parts['user']) ? rawurldecode($parts['user']) : '';
        $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';

        $queryParams = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $queryParams);
        }
        $sslmode = !empty($queryParams['sslmode']) ? (string)$queryParams['sslmode'] : 'require';

        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $host, $port, $dbname, $sslmode);
        if (!empty($queryParams['options'])) {
            $dsn .= ';options=' . $queryParams['options'];
        }
    } else {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = (int)(getenv('DB_PORT') ?: 5432);
        $dbname = getenv('DB_NAME') ?: 'card_rpg';
        $user = getenv('DB_USER') ?: 'postgres';
        $pass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : 'postgres';
        $sslmode = getenv('DB_SSLMODE') ?: 'prefer';

        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $host, $port, $dbname, $sslmode);
    }

    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

$appDebug = filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN);

try {
    $pdo = build_pg_pdo();
    $GLOBALS['pdo'] = $pdo;

    // 初回アクセス時のみテーブル未作成を検知して自動マイグレーションを実行する
    $tableExists = $pdo->query("SELECT to_regclass('public.users')")->fetchColumn();
    if ($tableExists === null || $tableExists === false) {
        $sqlFile = dirname(__DIR__) . '/sql/init_db.sql';
        if (!is_file($sqlFile)) {
            throw new RuntimeException('sql/init_db.sql が見つかりません。');
        }
        $initSql = file_get_contents($sqlFile);
        if ($initSql === false) {
            throw new RuntimeException('sql/init_db.sql の読み込みに失敗しました。');
        }

        $pdo->beginTransaction();
        try {
            // 複数リクエストが同時に初回アクセスした場合の競合を防ぐトランザクションロック
            $pdo->exec('SELECT pg_advisory_xact_lock(20261201)');
            $recheck = $pdo->query("SELECT to_regclass('public.users')")->fetchColumn();
            if ($recheck === null || $recheck === false) {
                $pdo->exec($initSql);
            }
            $pdo->commit();
        } catch (Throwable $initErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $initErr;
        }
    }
} catch (Throwable $e) {
    error_log('[Database Error] ' . $e->getMessage());
    http_response_code(500);
    if ($appDebug) {
        die('データベースエラー（APP_DEBUG有効）: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
    }
    die('ただいまデータベースへの接続に失敗しました。しばらく時間をおいて再度お試しください。');
}
