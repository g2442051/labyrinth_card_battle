<div id="ruleModal" class="rule-modal-overlay" style="display:none;">
    <div class="rule-modal-card">
        <div class="rule-modal-header">
            <h2>📜 迷宮のトランプバトル 冒険の手引き</h2>
            <button type="button" class="rule-modal-close" id="closeRuleBtn">&times;</button>
        </div>
        <div class="rule-modal-body">
            <div class="rule-sec">
                <h3>■ 基本ルール</h3>
                <p>同じマークのカードをまとめて出せます。威力は<b>「カード合計値 ＋ 闘志」</b>です。</p>
            </div>

            <div class="rule-sec">
                <h3>■ 4つのマーク（スート）</h3>
                <table class="rule-table">
                    <tr><th>マーク</th><th>役割</th><th>効果</th><th>ターン終了時の減衰</th></tr>
                    <tr><td><b>♠ スペード</b></td><td>攻撃</td><td>敵に直接ダメージ（敵シールドで軽減）</td><td>-</td></tr>
                    <tr><td><b>♦ ダイヤ</b></td><td>防御</td><td>シールドを獲得して身を守る</td><td>1D6 ずつ風化</td></tr>
                    <tr><td><b>♥ ハート</b></td><td>回復</td><td>HPを回復（闘志の影響なし）</td><td>-</td></tr>
                    <tr><td><b>♣ クラブ</b></td><td>闘志</td><td>「闘志」を上昇させ、攻撃・防御を底上げ</td><td>1D4 ずつ 0 へ収束</td></tr>
                </table>
            </div>

            <div class="rule-sec">
                <h3>■ 絵札＆特殊カード</h3>
                <table class="rule-table">
                    <tr><th>カード</th><th>名前</th><th>効果</th></tr>
                    <tr><td><b>A</b></td><td>底上げ</td><td><b>小牌を大強化！</b> 2〜6の数字を 12〜8 に底上げ（7以上はそのまま）。</td></tr>
                    <tr><td><b>J</b></td><td>全ドロー</td><td>プレイ枚数と同数を山札から即座にドロー（JOKER併用で+2枚）。</td></tr>
                    <tr><td><b>Q</b></td><td>奥義</td><td>
                        ♠：シールド貫通（無視）<br>
                        ♦：<b>鏡面反射（防いだダメージを敵に反射・3T持続）</b><br>
                        ♥：溢流（最大HPを超えた回復分をシールド化）<br>
                        ♣：<b>闘志固定（闘志の自然減衰を無効化・3T持続）</b>
                    </td></tr>
                    <tr><td><b>K</b></td><td>増幅</td><td>最終ダメージ・回復・シールド量を <b>1.5倍</b>（JOKER併用で <b>2.5倍</b>）。</td></tr>
                    <tr><td><b>JOKER</b></td><td>万能</td><td>単体で15ダメージ。他と出すと全絵札の効果を極大強化！</td></tr>
                </table>
            </div>

            <div class="rule-sec">
                <h3>■ パス＆生贄交換</h3>
                <p>不要なカードを選んで「パス＆生贄交換」を押すと、<b>捨てた枚数分を引き直し ＋ 2枚追加ドロー</b>できます（シールドは増えません）。</p>
            </div>

            <?php if (!empty($showShopRule)): ?>
                <div class="rule-sec">
                    <h3>■ 拠点でのステータス強化</h3>
                    <p>ゴールドを消費してHP・シールド・闘志・手札上限を恒久強化できます。HP強化は1Lvごとに最大HP+15（基礎60）と大幅強化。闘志強化は1Lvごとに初期闘志+3、さらに毎ターン終了時に闘志が上限なしで自動上昇するパッシブ能力（闘気高揚）です。手札上限拡張のみレベルが上がるごとに必要ゴールドが倍増する特別な強化です。「−1Lv」ボタンで1段階ずつ、または「能力リセット」で全額ゴールドを払い戻して再構成できます。</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
