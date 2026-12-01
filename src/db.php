<?php
/**
 * PostgreSQL（Neon / ローカルPostgreSQL）用のPDO接続・自動初期化モジュール。
 *
 * 接続情報の優先順位：
 * 1. 環境変数 DATABASE_URL（Neon / Render 推奨形式: postgresql://user:pass@host/dbname?sslmode=require）
 * 2. 個別環境変数 DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS / DB_SSLMODE
 * 3. ローカル開発用デフォルト値（docker-compose.yml 対応）
 *
 * 初回アクセス時にテーブル未構築であれば、sql/init_db.sql を1文ずつ順番に適用する。
 */

function read_env_string(string $key): ?string {
    $val = getenv($key);
    if ($val === false && isset($_ENV[$key])) {
        $val = $_ENV[$key];
    }
    if (($val === false || $val === null) && isset($_SERVER[$key])) {
        $val = $_SERVER[$key];
    }
    if (!is_string($val)) {
        return null;
    }
    // Render等の環境変数欄で誤って前後に引用符（"..." や '...'）が付いた場合も吸収する
    $trimmed = trim($val);
    $trimmed = trim($trimmed, "\"'");
    return $trimmed !== '' ? $trimmed : null;
}

/**
 * 接続設定配列を構築する。$preferDirectForMigration が true の場合、
 * Neon の -pooler（PgBouncer Transaction Mode）ホスト名を Direct Connection 用ホスト名へ変換する。
 */
function resolve_pg_config(bool $preferDirectForMigration = false): array {
    $databaseUrl = read_env_string('DATABASE_URL');

    if ($databaseUrl !== null) {
        // 先頭に "psql " が混入していた場合の防御
        if ( stripos($databaseUrl, 'psql ') === 0 ) {
            $databaseUrl = trim(substr($databaseUrl, 5), " \t\n\r\0\x0B\"'");
        }

        $parts = parse_url($databaseUrl);
        if ($parts === false || empty($parts['host']) || empty($parts['path'])) {
            throw new RuntimeException('DATABASE_URL の形式が不正です。');
        }

        $host = $parts['host'];
        if ($preferDirectForMigration && str_contains($host, '-pooler.') && str_ends_with($host, '.neon.tech')) {
            $host = str_replace('-pooler.', '.', $host);
        }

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
        if (!empty($queryParams['options']) && !$preferDirectForMigration) {
            $dsn .= ';options=' . $queryParams['options'];
        }

        return ['dsn' => $dsn, 'user' => $user, 'pass' => $pass, 'host' => $host];
    }

    $host = read_env_string('DB_HOST') ?? '127.0.0.1';
    $port = (int)(read_env_string('DB_PORT') ?? '5432');
    $dbname = read_env_string('DB_NAME') ?? 'card_rpg';
    $user = read_env_string('DB_USER') ?? 'postgres';
    $pass = getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : 'postgres';
    $sslmode = read_env_string('DB_SSLMODE') ?? 'prefer';

    $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $host, $port, $dbname, $sslmode);
    return ['dsn' => $dsn, 'user' => $user, 'pass' => $pass, 'host' => $host];
}

function create_pdo_from_config(array $cfg): PDO {
    return new PDO($cfg['dsn'], $cfg['user'], $cfg['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

/**
 * SQLファイルを文字列リテラルや行コメント（--）を考慮しながらセミコロン単位の個別SQL文配列に分割する。
 * （PostgreSQL / PgBouncer で複文一括 exec を行うと 25P02 で元のエラーが隠れる問題を防ぐ）
 */
function split_sql_statements(string $sql): array {
    $statements = [];
    $buffer = '';
    $inSingleQuote = false;
    $inLineComment = false;
    $len = strlen($sql);

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
                $buffer .= "\n";
            }
            continue;
        }

        if ($inSingleQuote) {
            $buffer .= $ch;
            if ($ch === "'") {
                if ($next === "'") {
                    $buffer .= $next;
                    $i++;
                } else {
                    $inSingleQuote = false;
                }
            }
            continue;
        }

        if ($ch === '-' && $next === '-') {
            $inLineComment = true;
            $i++;
            continue;
        }

        if ($ch === "'") {
            $inSingleQuote = true;
            $buffer .= $ch;
            continue;
        }

        if ($ch === ';') {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }

    return $statements;
}

$appDebug = filter_var(read_env_string('APP_DEBUG') ?? 'false', FILTER_VALIDATE_BOOLEAN);

try {
    $runtimeCfg = resolve_pg_config(false);
    $pdo = create_pdo_from_config($runtimeCfg);
    $GLOBALS['pdo'] = $pdo;

    // 初回アクセス時のみテーブル未作成を検知して自動マイグレーションを実行する
    $usersExists = $pdo->query("SELECT to_regclass('public.users')")->fetchColumn();
    $actionsExists = $pdo->query("SELECT to_regclass('public.enemy_actions')")->fetchColumn();

    if (!$usersExists || !$actionsExists) {
        $sqlFile = dirname(__DIR__) . '/sql/init_db.sql';
        if (!is_file($sqlFile)) {
            throw new RuntimeException('sql/init_db.sql が見つかりません。');
        }
        $initSql = file_get_contents($sqlFile);
        if ($initSql === false) {
            throw new RuntimeException('sql/init_db.sql の読み込みに失敗しました。');
        }

        // Neon の -pooler (PgBouncer Transaction Mode) 経由での DDL 実行トラブルを避けるため、
        // 可能な場合は Direct Connection エンドポイントへ切り替えて1文ずつ実行する。
        $migrationCfg = resolve_pg_config(true);
        $migrationPdo = $pdo;
        if ($migrationCfg['host'] !== $runtimeCfg['host']) {
            try {
                $migrationPdo = create_pdo_from_config($migrationCfg);
            } catch (Throwable $directErr) {
                error_log('[Direct Connection Fallback] ' . $directErr->getMessage());
                $migrationPdo = $pdo;
            }
        }

        $statements = split_sql_statements($initSql);
        $migrationPdo->beginTransaction();
        try {
            foreach ($statements as $idx => $stmtSql) {
                try {
                    $migrationPdo->exec($stmtSql);
                } catch (Throwable $stmtErr) {
                    throw new RuntimeException(
                        sprintf('初期SQL #%d で失敗しました: %s [SQL先頭: %s]', $idx + 1, $stmtErr->getMessage(), mb_substr(preg_replace('/\s+/', ' ', $stmtSql), 0, 80, 'UTF-8')),
                        0,
                        $stmtErr
                    );
                }
            }
            $migrationPdo->commit();
        } catch (Throwable $initErr) {
            try {
                if ($migrationPdo->inTransaction()) {
                    $migrationPdo->rollBack();
                }
            } catch (Throwable $rbErr) {
                error_log('[Rollback Warning] ' . $rbErr->getMessage());
            }
            throw $initErr;
        } finally {
            if ($migrationPdo !== $pdo) {
                $migrationPdo = null;
            }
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
