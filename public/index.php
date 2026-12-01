<?php
declare(strict_types=1);

// PHPビルトインサーバー（php -S localhost:8000 -t public public/index.php）利用時は静的ファイルを直接返す
if (PHP_SAPI === 'cli-server') {
    $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $staticFile = __DIR__ . $reqPath;
    if ($reqPath !== '/' && is_file($staticFile) && strtolower(pathinfo($staticFile, PATHINFO_EXTENSION)) !== 'php') {
        return false;
    }
}

$rawPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = '/' . trim($rawPath, '/');

// Render ヘルスチェックはセッション・DBを介さず即座に応答する
if ($path === '/healthz' || $path === '/healthz.php') {
    http_response_code(200);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'OK';
    exit;
}

require_once __DIR__ . '/../src/bootstrap.php';

use App\Controllers\AuthController;
use App\Controllers\BattleController;
use App\Controllers\MypageController;
use App\Controllers\RankingController;
use App\Support\Session;

switch ($path) {
    case '/':
    case '/index.php':
        header('Location: ' . (Session::userId() !== null ? '/mypage' : '/login'));
        exit;

    case '/login':
    case '/login.php':
        (new AuthController())->login();
        break;

    case '/register':
    case '/register.php':
        (new AuthController())->register();
        break;

    case '/logout':
    case '/logout.php':
        (new AuthController())->logout();
        break;

    case '/mypage':
    case '/mypage.php':
        (new MypageController())->handle();
        break;

    case '/battle':
    case '/battle_seamless.php':
        (new BattleController())->play();
        break;

    case '/result':
    case '/result.php':
        (new BattleController())->result();
        break;

    case '/ranking':
    case '/ranking.php':
        (new RankingController())->index();
        break;

    default:
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo '404 Not Found';
        break;
}
