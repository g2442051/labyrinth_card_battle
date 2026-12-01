<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\BattleEngine;
use App\Models\BattleRecordRepository;
use App\Models\CardCatalog;
use App\Models\EnemyRepository;
use App\Models\UserRepository;
use App\Support\Csrf;
use App\Support\Session;
use App\Support\View;

/**
 * ダンジョン戦闘画面および勝利リザルト画面を制御するコントローラ。
 */
final class BattleController
{
    public function play(): void
    {
        $userId = Session::requireLogin();
        $userRepo = new UserRepository();
        $progress = $userRepo->findProgressById($userId);

        if ($progress === null) {
            Session::destroy();
            header('Location: /login');
            exit;
        }

        $currentDbFloor = max(1, (int)$progress['current_floor']);
        $enemyRepo = new EnemyRepository();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        // 明示的な ?init=1 / ?reset=1 のGET時は初期化後すぐにクエリなしURLへリダイレクト
        if ($method === 'GET' && (isset($_GET['init']) || isset($_GET['reset']))) {
            $enemyData = $enemyRepo->findByFloorWithActions($currentDbFloor);
            BattleEngine::initGame($progress, $currentDbFloor, $enemyData);
            header('Location: /battle');
            exit;
        }

        if ($method !== 'POST' && BattleEngine::needsInit($currentDbFloor)) {
            $enemyData = $enemyRepo->findByFloorWithActions($currentDbFloor);
            BattleEngine::initGame($progress, $currentDbFloor, $enemyData);
        }

        $isAjax = $this->isAjaxRequest();

        if ($method === 'POST') {
            Csrf::requireValid();
            $action = (string)($_POST['action'] ?? '');

            if ($action === 'retreat') {
                $retreatFloor = isset($_SESSION['floor']) ? (int)$_SESSION['floor'] : 1;
                $retreatTurn = isset($_SESSION['turn']) ? (int)$_SESSION['turn'] : 1;
                (new BattleRecordRepository())->recordRetreat($userId, $retreatFloor, $retreatTurn);

                Session::clearBattle();
                header('Location: /mypage');
                exit;
            }

            if ($action === 'next_floor') {
                $latestProgress = $userRepo->findProgressById($userId) ?? $progress;
                $nextFloor = max(1, (int)$latestProgress['current_floor']);
                BattleEngine::initGame($latestProgress, $nextFloor, $enemyRepo->findByFloorWithActions($nextFloor));
                if (!$isAjax) {
                    header('Location: /battle');
                    exit;
                }
            }

            if ($action === 'play' || $action === 'pass') {
                $cards = isset($_POST['cards']) && is_array($_POST['cards']) ? $_POST['cards'] : [];
                $outcome = BattleEngine::executeTurn($action, $cards);

                if ($outcome === 'win') {
                    $_SESSION['victory_result'] = (new BattleRecordRepository())->recordVictoryAndAdvance(
                        $userId,
                        (int)$_SESSION['floor'],
                        (int)$_SESSION['enemy_reward_gold'],
                        (int)$_SESSION['turn']
                    );
                } elseif ($outcome === 'lose') {
                    (new BattleRecordRepository())->recordDefeat(
                        $userId,
                        (int)$_SESSION['floor'],
                        (int)$_SESSION['turn']
                    );
                }
            }

            if (!$isAjax) {
                header('Location: /battle');
                exit;
            }
        }

        View::render('battle/play', $this->buildPlayViewData($progress));
    }

    public function result(): void
    {
        Session::requireLogin();

        if (!isset($_SESSION['victory_result'], $_SESSION['floor'], $_SESSION['enemy_name'])) {
            header('Location: /mypage');
            exit;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Csrf::requireValid();
            $action = (string)($_POST['action'] ?? 'mypage');
            Session::clearBattle();

            if ($action === 'continue') {
                header('Location: /battle?init=1');
            } else {
                header('Location: /mypage');
            }
            exit;
        }

        $victory = $_SESSION['victory_result'];
        $floor = (int)$_SESSION['floor'];
        $enemyName = (string)$_SESSION['enemy_name'];
        $turns = isset($victory['turns']) ? (int)$victory['turns'] : (isset($_SESSION['turn']) ? (int)$_SESSION['turn'] : 0);

        View::render('battle/result', [
            'title'       => '戦闘結果 - 迷宮のトランプバトル',
            'bodyClass'   => 'page-result',
            'includeJs'   => false,
            'victory'     => $victory,
            'floor'       => $floor,
            'enemyName'   => $enemyName,
            'turns'       => $turns,
            'isEndless'   => !empty($victory['is_endless']),
            'isFullClear' => !empty($victory['is_full_clear']),
        ]);
    }

    /**
     * 戦闘画面のViewテンプレートへ渡す描画データを組み立てる。
     *
     * @param array<string, mixed> $progress
     * @return array<string, mixed>
     */
    private function buildPlayViewData(array $progress): array
    {
        $player = $_SESSION['player'];
        $enemy = $_SESSION['enemy'];
        $rawHand = $_SESSION['hand'];
        $statDiff = isset($_SESSION['stat_diff']) && is_array($_SESSION['stat_diff']) ? $_SESSION['stat_diff'] : [];
        unset($_SESSION['stat_diff']);

        // View側でセッションを書き換えずに済むよう、ドロー演出フラグはここで確定・消費する
        $handCards = [];
        foreach ($rawHand as $idx => $card) {
            $suit = (string)$card['suit'];
            $rank = (int)$card['rank'];
            $isNew = !empty($card['is_new']);
            $_SESSION['hand'][$idx]['is_new'] = false;

            $handCards[] = [
                'index'      => (int)$idx,
                'suit'       => $suit,
                'rank'       => $rank,
                'colorClass' => CardCatalog::suitColorClass($suit),
                'symbol'     => CardCatalog::suitSymbol($suit),
                'label'      => CardCatalog::cardLabel($rank),
                'tooltip'    => CardCatalog::cardTooltipText(['suit' => $suit, 'rank' => $rank]),
                'drawClass'  => $isNew ? ' card-anim-draw' : '',
            ];
        }

        // ログ一覧（新しい順）とチャットモーダル用分類データを作成
        $reversedLog = array_reverse($_SESSION['log'] ?? []);
        $logs = [];
        foreach ($reversedLog as $entry) {
            $logs[] = [
                'turn'      => (int)$entry['turn'],
                'title'     => (string)$entry['title'],
                'summary'   => $entry['summary'] ?? null,
                'chatItems' => BattleEngine::classifyChatLines($entry['lines'] ?? []),
            ];
        }

        $hpPct = (int)round(((int)$player['hp'] / max(1, (int)$player['max_hp'])) * 100);
        $enemyHpPct = (int)round(((int)$enemy['hp'] / max(1, (int)$enemy['max_hp'])) * 100);

        $prevPlayerHp = (int)$player['hp'] - (int)($statDiff['p_hp'] ?? 0);
        $prevEnemyHp = (int)$enemy['hp'] - (int)($statDiff['e_hp'] ?? 0);
        $prevHpPct = (int)round((max(0, $prevPlayerHp) / max(1, (int)$player['max_hp'])) * 100);
        $prevEnemyHpPct = (int)round((max(0, $prevEnemyHp) / max(1, (int)$enemy['max_hp'])) * 100);

        $affixKey = isset($_SESSION['floor_affix']) ? (string)$_SESSION['floor_affix'] : null;

        return [
            'title'             => '迷宮のトランプバトル',
            'bodyClass'         => 'page-battle',
            'includeJs'         => true,
            'player'            => $player,
            'enemy'             => $enemy,
            'enemyName'         => (string)$_SESSION['enemy_name'],
            'floor'             => (int)$_SESSION['floor'],
            'maxCleared'        => (int)$progress['max_cleared_floor'],
            'deckCount'         => count($_SESSION['deck'] ?? []),
            'discardCount'      => count($_SESSION['discard'] ?? []),
            'nextActionPreview' => BattleEngine::enemyActionPreview((int)$enemy['step']),
            'hpPct'             => $hpPct,
            'enemyHpPct'        => $enemyHpPct,
            'prevHpPct'         => $prevHpPct,
            'prevEnemyHpPct'    => $prevEnemyHpPct,
            'statDiff'          => $statDiff,
            'affixMeta'         => CardCatalog::affixBadgeMeta($affixKey),
            'floorMutation'     => $_SESSION['floor_mutation'] ?? null,
            'error'             => $_SESSION['error'] ?? null,
            'gameOver'          => $_SESSION['game_over'] ?? null,
            'handCards'         => $handCards,
            'logs'              => $logs,
        ];
    }

    private function isAjaxRequest(): bool
    {
        return !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    }
}
