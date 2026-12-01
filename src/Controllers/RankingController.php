<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\BattleRecordRepository;
use App\Support\Session;
use App\Support\View;

/**
 * 英雄の殿堂（ランキング画面）を制御するコントローラ。
 */
final class RankingController
{
    public function index(): void
    {
        Session::requireLogin();

        $rankings = (new BattleRecordRepository())->getTopRankings(20);

        View::render('ranking/index', [
            'title'     => '英雄の殿堂（ランキング） - 迷宮のトランプバトル',
            'bodyClass' => 'page-ranking',
            'includeJs' => false,
            'rankings'  => $rankings,
        ]);
    }
}
