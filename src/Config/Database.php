<?php
declare(strict_types=1);

namespace App\Config;

use PDO;
use RuntimeException;
use Throwable;

/**
 * PostgreSQL（Neon / ローカルPostgreSQL）用の遅延PDO接続・自動マイグレーション管理クラス。
 * DB操作が実際に発生した時点で初めて接続を確立するため、不要なNeonの起動を抑止する。
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function getConnection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $appDebug = filter_var(self::readEnv('APP_DEBUG') ?? 'false', FILTER_VALIDATE_BOOLEAN);

        try {
            $runtimeCfg = self::resolveConfig(false);
            $pdo = self::createPdo($runtimeCfg);

            self::ensureSchemaInitialized($pdo, $runtimeCfg);

            self::$pdo = $pdo;
            return self::$pdo;
        } catch (Throwable $e) {
            error_log('[Database Error] ' . $e->getMessage());
            http_response_code(500);
            if ($appDebug) {
                die('データベースエラー（APP_DEBUG有効）: ' . e($e->getMessage()));
            }
            die('ただいまデータベースへの接続に失敗しました。しばらく時間をおいて再度お試しください。');
        }
    }

    private static function readEnv(string $key): ?string
    {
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
        $trimmed = trim($val);
        $trimmed = trim($trimmed, "\"'");
        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return array{dsn: string, user: string, pass: string, host: string}
     */
    private static function resolveConfig(bool $preferDirectForMigration): array
    {
        $databaseUrl = self::readEnv('DATABASE_URL');

        if ($databaseUrl !== null) {
            if (stripos($databaseUrl, 'psql ') === 0) {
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

        $host = self::readEnv('DB_HOST') ?? '127.0.0.1';
        $port = (int)(self::readEnv('DB_PORT') ?? '5432');
        $dbname = self::readEnv('DB_NAME') ?? 'card_rpg';
        $user = self::readEnv('DB_USER') ?? 'postgres';
        $pass = getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : 'postgres';
        $sslmode = self::readEnv('DB_SSLMODE') ?? 'prefer';

        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $host, $port, $dbname, $sslmode);
        return ['dsn' => $dsn, 'user' => $user, 'pass' => $pass, 'host' => $host];
    }

    /**
     * @param array{dsn: string, user: string, pass: string, host: string} $cfg
     */
    private static function createPdo(array $cfg): PDO
    {
        return new PDO($cfg['dsn'], $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    /**
     * @param array{dsn: string, user: string, pass: string, host: string} $runtimeCfg
     */
    private static function ensureSchemaInitialized(PDO $pdo, array $runtimeCfg): void
    {
        $usersExists = $pdo->query("SELECT to_regclass('public.users')")->fetchColumn();
        $actionsExists = $pdo->query("SELECT to_regclass('public.enemy_actions')")->fetchColumn();

        if ($usersExists && $actionsExists) {
            return;
        }

        $sqlFile = dirname(__DIR__, 2) . '/sql/init_db.sql';
        if (!is_file($sqlFile)) {
            throw new RuntimeException('sql/init_db.sql が見つかりません。');
        }
        $initSql = file_get_contents($sqlFile);
        if ($initSql === false) {
            throw new RuntimeException('sql/init_db.sql の読み込みに失敗しました。');
        }

        // Neon の -pooler (PgBouncer Transaction Mode) 経由での DDL 実行トラブルを避けるため、
        // 可能な場合は Direct Connection エンドポイントへ切り替えて1文ずつ実行する。
        $migrationCfg = self::resolveConfig(true);
        $migrationPdo = $pdo;
        if ($migrationCfg['host'] !== $runtimeCfg['host']) {
            try {
                $migrationPdo = self::createPdo($migrationCfg);
            } catch (Throwable $directErr) {
                error_log('[Direct Connection Fallback] ' . $directErr->getMessage());
                $migrationPdo = $pdo;
            }
        }

        $statements = self::splitSqlStatements($initSql);
        $migrationPdo->beginTransaction();
        try {
            foreach ($statements as $idx => $stmtSql) {
                try {
                    $migrationPdo->exec($stmtSql);
                } catch (Throwable $stmtErr) {
                    throw new RuntimeException(
                        sprintf(
                            '初期SQL #%d で失敗しました: %s [SQL先頭: %s]',
                            $idx + 1,
                            $stmtErr->getMessage(),
                            mb_substr((string)preg_replace('/\s+/', ' ', $stmtSql), 0, 80, 'UTF-8')
                        ),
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

    /**
     * @return string[]
     */
    private static function splitSqlStatements(string $sql): array
    {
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
}
