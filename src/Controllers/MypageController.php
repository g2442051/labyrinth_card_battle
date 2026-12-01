<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\StatusCalculator;
use App\Models\UserRepository;
use App\Support\Csrf;
use App\Support\Session;
use App\Support\View;

/**
 * 冒険者の拠点（ステータス強化・払い戻し・フロア選択・初期化・退会）を制御するコントローラ。
 */
final class MypageController
{
    public function handle(): void
    {
        $userId = Session::requireLogin();
        $userRepo = new UserRepository();

        $message = null;
        $error = null;
        $isAjax = $this->isAjaxRequest();

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Csrf::requireValid();

            $action = (string)($_POST['action'] ?? '');
            $user = $userRepo->findById($userId);

            if ($action === 'hard_reset') {
                $userRepo->hardReset($userId);
                Session::clearBattle();
                header('Location: /mypage');
                exit;
            }

            if ($action === 'delete_account') {
                $userRepo->deleteAccount($userId);
                Session::destroy();
                header('Location: /login');
                exit;
            }

            if ($user !== null) {
                [$message, $error] = $this->processPostAction($action, $user, $userId, $userRepo);
            }

            // 通常フォーム送信時はPRGパターンでリダイレクト、Ajax送信時はそのまま最新HTMLを返却
            if (!$isAjax) {
                $qs = [];
                if ($message !== null) $qs['msg'] = $message;
                if ($error !== null) $qs['err'] = $error;
                header('Location: /mypage' . (count($qs) > 0 ? ('?' . http_build_query($qs)) : ''));
                exit;
            }
        }

        if (isset($_GET['msg'])) {
            $message = (string)$_GET['msg'];
        }
        if (isset($_GET['err'])) {
            $error = (string)$_GET['err'];
        }

        $user = $userRepo->findById($userId);
        if ($user === null) {
            Session::destroy();
            header('Location: /login');
            exit;
        }

        $derived = StatusCalculator::deriveStats($user);
        $lvHp = $derived['level_hp'];
        $lvShield = $derived['level_shield'];
        $lvCondition = $derived['level_condition'];
        $lvHand = $derived['level_hand'];

        View::render('mypage/index', [
            'title'       => '拠点 - 迷宮のトランプバトル',
            'bodyClass'   => 'page-mypage',
            'includeJs'   => true,
            'user'        => $user,
            'derived'     => $derived,
            'costs'       => [
                'hp'        => StatusCalculator::levelUpCost('hp', $lvHp),
                'shield'    => StatusCalculator::levelUpCost('shield', $lvShield),
                'condition' => StatusCalculator::levelUpCost('condition', $lvCondition),
                'hand'      => StatusCalculator::levelUpCost('hand', $lvHand),
            ],
            'refunds'     => [
                'hp'        => StatusCalculator::levelDownRefund('hp', $lvHp),
                'shield'    => StatusCalculator::levelDownRefund('shield', $lvShield),
                'condition' => StatusCalculator::levelDownRefund('condition', $lvCondition),
                'hand'      => StatusCalculator::levelDownRefund('hand', $lvHand),
            ],
            'floorNames'  => StatusCalculator::floorNames(),
            'maxFloor'    => StatusCalculator::MAX_FLOOR,
            'message'     => $message,
            'error'       => $error,
        ]);
    }

    /**
     * @param array<string, mixed> $user
     * @return array{0: string|null, 1: string|null}
     */
    private function processPostAction(string $action, array $user, int $userId, UserRepository $userRepo): array
    {
        $specs = StatusCalculator::targetSpecs();

        if ($action === 'level_up') {
            $target = (string)($_POST['target'] ?? '');
            if (!isset($specs[$target])) {
                return [null, '不正な強化対象です。'];
            }
            $col = $specs[$target]['col'];
            $currentLv = (int)$user[$col];
            $cost = StatusCalculator::levelUpCost($target, $currentLv);

            if ((int)$user['gold'] < $cost || !$userRepo->levelUp($userId, $col, $cost)) {
                return [null, sprintf('ゴールドが不足しています（必要:%dG / 所持:%dG）。', $cost, (int)$user['gold'])];
            }
            return ['強化が完了しました！', null];
        }

        if ($action === 'level_down') {
            $target = (string)($_POST['target'] ?? '');
            if (!isset($specs[$target])) {
                return [null, '不正な強化対象です。'];
            }
            $col = $specs[$target]['col'];
            $currentLv = (int)$user[$col];
            if ($currentLv <= 0) {
                return [null, 'これ以上レベルを下げられません。'];
            }
            $refund = StatusCalculator::levelDownRefund($target, $currentLv);
            if (!$userRepo->levelDown($userId, $col, $refund)) {
                return [null, 'これ以上レベルを下げられません。'];
            }
            return [sprintf('%sを1レベル下げ、%dGが返還されました。', $specs[$target]['label'], $refund), null];
        }

        if ($action === 'select_floor') {
            $targetFloor = (int)($_POST['target_floor'] ?? 0);
            $maxSelectable = min(StatusCalculator::MAX_FLOOR, (int)$user['max_cleared_floor'] + 1);
            if ($targetFloor < 1 || $targetFloor > $maxSelectable) {
                return [null, '選択した階層にはまだ挑戦できません。'];
            }
            $userRepo->updateCurrentFloor($userId, $targetFloor);
            header('Location: /battle?init=1');
            exit;
        }

        if ($action === 'reset_levels') {
            $lvHp = (int)$user['level_hp'];
            $lvSd = (int)$user['level_shield'];
            $lvCd = (int)$user['level_condition'];
            $lvHand = (int)$user['level_hand'];

            if ($lvHp === 0 && $lvSd === 0 && $lvCd === 0 && $lvHand === 0) {
                return [null, '強化されているステータスがありません。'];
            }

            $totalRefund = StatusCalculator::totalResetRefund($lvHp, $lvSd, $lvCd, $lvHand);
            $userRepo->resetLevels($userId, $totalRefund);
            return [sprintf('ステータスを初期化し、消費した %d G が全額返還されました！', $totalRefund), null];
        }

        return [null, null];
    }

    private function isAjaxRequest(): bool
    {
        return !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    }
}
