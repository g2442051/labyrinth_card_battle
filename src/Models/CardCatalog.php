<?php
declare(strict_types=1);

namespace App\Models;

/**
 * トランプカード・スート表示定義・山札構築・6F二つ名表示メタデータを管理するクラス。
 */
final class CardCatalog
{
    public const SUITS = ['SPADE', 'DIAMOND', 'HEART', 'CLUB'];

    public static function suitSymbol(string $suit): string
    {
        return match ($suit) {
            'SPADE'   => '♠',
            'DIAMOND' => '♦',
            'HEART'   => '♥',
            'CLUB'    => '♣',
            'JOKER'   => '★',
            default   => '?',
        };
    }

    public static function suitColorClass(string $suit): string
    {
        if ($suit === 'HEART' || $suit === 'DIAMOND') {
            return 'red';
        }
        if ($suit === 'JOKER') {
            return 'joker';
        }
        return 'black';
    }

    public static function suitJpName(string $suit): string
    {
        return match ($suit) {
            'SPADE'   => 'スペード（物理攻撃）',
            'DIAMOND' => 'ダイヤ（防御シールド）',
            'HEART'   => 'ハート（HP回復）',
            'CLUB'    => 'クラブ（闘志変動）',
            default   => $suit,
        };
    }

    public static function cardLabel(int $rank): string
    {
        return match ($rank) {
            1       => 'A',
            11      => 'J',
            12      => 'Q',
            13      => 'K',
            15      => 'JOKER',
            default => (string)$rank,
        };
    }

    public static function queenEffectName(string $suit): string
    {
        return match ($suit) {
            'SPADE'   => 'シールド貫通',
            'DIAMOND' => '鏡面反射',
            'HEART'   => '溢流',
            'CLUB'    => '闘志固定',
            default   => '',
        };
    }

    /**
     * @param array{suit: string, rank: int} $card
     */
    public static function cardTooltipText(array $card): string
    {
        $suit = (string)$card['suit'];
        $rank = (int)$card['rank'];

        if ($suit === 'JOKER') {
            return "JOKER：単体では15ダメージの通常攻撃として機能する万能ワイルドカード。\n他のスートと同時に出すと、そのスートの効果を引き継いだ上で\nK【増幅】をx1.5→x2.5に強化／J【即時全ドロー】を+2枚ボーナス／Q効果を強化（♠は敵シールド完全破壊／♦は反射1.5倍、持続は3ターンのまま）する。";
        }

        $base = [
            'SPADE'   => '物理攻撃：同時に出したカードの合計値＋現在の「闘志」の分だけ、敵に直接ダメージを与える（敵シールドで軽減）。',
            'DIAMOND' => '防御シールド：同時に出したカードの合計値＋現在の「闘志」の分だけ、自分にシールドを獲得する（ターン終了時に1D6ダイスで風化しつつ持続）。',
            'HEART'   => 'HP回復：同時に出したカードの合計値の分だけ、自分のHPを回復する（闘志の影響は受けない）。',
            'CLUB'    => '闘志変動：同時に出したカードの合計値の分だけ、自分の「闘志」を上昇させる（闘志はターン終了時に1D4ダイスで0へ収束）。',
        ][$suit] ?? '';

        $bonus = '';
        if ($rank === 1) {
            $bonus = "\n✨A【底上げ】：同時に出した数牌（2〜10）があれば max(rank, 14-rank) で底上げ（2→12, 3→11 ... 6→8 / 7以上はそのまま）。";
        } elseif ($rank === 11) {
            $bonus = "\n✨J【即時全ドロー】：プレイした枚数と同数を即座に追加ドロー（JOKER併用でさらに+2枚）。";
        } elseif ($rank === 12) {
            $bonusBySuit = [
                'SPADE'   => "\n✨Q【シールド貫通】：敵シールドを無視してダメージ（JOKER併用で敵シールドを完全破壊）。",
                'DIAMOND' => "\n✨Q【鏡面反射】：3ターンの間、自分のシールドが防いだダメージをそっくり敵に反射する（JOKER併用で1.5倍）。",
                'HEART'   => "\n✨Q【溢流】：HPが最大値を超えた回復分を、そのままシールドに変換する。",
                'CLUB'    => "\n✨Q【闘志固定】：3ターンの間、闘志のダイス減衰（1D4）を無効化する。",
            ];
            $bonus = $bonusBySuit[$suit] ?? '';
        } elseif ($rank === 13) {
            $bonus = "\n✨K【増幅】：このプレイの最終ダメージ／シールド／回復量を x1.5倍（JOKER併用でx2.5倍）にする。";
        }

        return $base . $bonus;
    }

    /**
     * 53枚（4スート×13枚＋JOKER 1枚）の山札を生成する。
     *
     * @return array<int, array{suit: string, rank: int}>
     */
    public static function buildFullDeck(): array
    {
        $deck = [];
        foreach (self::SUITS as $suit) {
            for ($rank = 1; $rank <= 13; $rank++) {
                $deck[] = ['suit' => $suit, 'rank' => $rank];
            }
        }
        $deck[] = ['suit' => 'JOKER', 'rank' => 15];
        return $deck;
    }

    /**
     * 山札が尽きたら捨て札をシャッフルして循環させつつ指定枚数を引く。
     *
     * @param array<int, array<string, mixed>> $deck
     * @param array<int, array<string, mixed>> $discard
     * @return array<int, array<string, mixed>>
     */
    public static function drawCards(array &$deck, array &$discard, int $count): array
    {
        $drawn = [];
        for ($i = 0; $i < $count; $i++) {
            if (count($deck) === 0) {
                if (count($discard) === 0) {
                    break;
                }
                $deck = $discard;
                $discard = [];
                shuffle($deck);
            }
            $card = array_pop($deck);
            if ($card !== null) {
                $card['is_new'] = true;
                $drawn[] = $card;
            }
        }
        return $drawn;
    }

    /**
     * 6F二つ名バッジの表示ラベル・ツールチップ説明を返す。
     *
     * @return array{label: string, desc: string}|null
     */
    public static function affixBadgeMeta(?string $affixKey): ?array
    {
        if ($affixKey === null || $affixKey === '') {
            return null;
        }
        $meta = [
            'diamond' => ['label' => '🔶 風化無効',     'desc' => '敵のシールドがターン終了時に風化（減少）しません。'],
            'frenzy'  => ['label' => '🩸 攻撃ダイス+1', 'desc' => '敵のすべての攻撃で、振るダイス（サイコロ）の個数が+1されます。'],
            'greed'   => ['label' => '💰 パス時ドロー+1', 'desc' => '撃破時の懸賞金が増加し、さらにパス時のドロー枚数が+1枚されます。'],
            'mirage'  => ['label' => '🌀 闘志乱高下',   'desc' => '毎ターン終了時に、プレイヤーの闘志がランダムに乱高下します。'],
        ];
        return $meta[$affixKey] ?? null;
    }
}
