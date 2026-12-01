<?php
/**
 * アプリケーション共通ブートストラップ
 * - タイムゾーン設定（Render等のUTCコンテナ上でも日本時間で表示）
 * - リバースプロキシ（Render）配下のHTTPS判定とセキュアなセッション開始
 * - CSRFトークン生成・検証ヘルパー
 */

date_default_timezone_set('Asia/Tokyo');

function is_https_request(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return false;
}

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => is_https_request(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * セッションに紐づくCSRFトークンを取得（未生成なら生成）する。
 */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * フォーム埋め込み用のCSRF hidden inputタグを返す。
 */
function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * POSTされたCSRFトークンが有効か検証する。
 */
function verify_csrf_token(?string $token): bool {
    if (empty($_SESSION['csrf_token']) || !is_string($token) || $token === '') {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * POSTリクエスト時にCSRFトークンを検証し、不正な場合は403で終了する。
 */
function require_valid_csrf(): void {
    $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!verify_csrf_token($token)) {
        http_response_code(403);
        die('不正なリクエスト（セッション期限切れまたはCSRFトークン不一致）です。ページを再読み込みしてやり直してください。');
    }
}
