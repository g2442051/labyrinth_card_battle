# ⚜️ 迷宮のトランプバトル (Labyrinth Card Battle)

🔗 **公開デモURL**: https://labyrinth-card-battle.onrender.com/  
（※ 無料サーバー枠のため、無アクセス状態が続いた後の初回アクセス時は起動に30秒ほどかかる場合があります）

トランプの役作り（スート効果＋絵札ボーナス）と、TRPG風のダイスロールを掛け合わせた**ローグライク型カードバトルRPG Webアプリケーション**です。  
外部フレームワークに依存しない純粋な PHP による **MVC アーキテクチャ**、PostgreSQL（PDO）によるデータ永続化、Vanilla JS（Fetch API）の非同期画面更新を組み合わせて構築されています。

---

## ✨ 主な特徴

- **フレームワーク非依存の軽量 MVC アーキテクチャ**
  - フロントコントローラ（`public/index.php`）によるクリーンURLルーティング、入力検証と遷移制御を担う **Controller層**、DB操作（Repository）とゲーム演算ロジック（`BattleEngine` / `StatusCalculator`）を担う **Model層**、表示専用の **Viewテンプレート層**（`views/` + `public/assets/`）へ明確に責務を分離しています。
- **トランプ × ダイスロールの戦略的バトル**
  - 53枚デッキ（4スート×13枚＋JOKER 1枚）から手札を引き、同じマーク（スート）の複数枚出しや絵札（A / J / Q / K / JOKER）のシナジーを駆使して各階層のボスを攻略します。
  - 敵の行動予告（`2D6+2` などのダイス式表示）や、ターン終了時のダイスロールによるシールド風化（`1D6`）・闘志収束（`1D4`）など、運と戦略が絡み合う駆け引きを楽しめます。
- **ローグライク育成＆エンドレス周回要素**
  - ダンジョンで獲得したゴールドを持ち帰り、拠点で「HP・シールド・闘志・手札上限」を恒久強化できます。1レベル単位の払い戻し（`-1Lv`）や全額返還リセットにより、ボスに合わせた自由なビルド再構成が可能です。
  - 全5階層を制覇すると手札の並び替え・スート別全選択機能が解放されるほか、挑戦のたびにボスの「二つ名」・行動順・「環境変異（フロアルール）」がランダムに変化する **6F エンドレスモード** に挑戦できます。
- **非同期通信（Fetch API）と PRG パターンのハイブリッド構成**
  - `Fetch API` と `DOMParser` を用い、ページ全体をリロードせずに必要箇所（`.wrap`）のみを差し替える独自の Ajax 更新機構を実装しています。通信エラー時や JavaScript 無効環境では従来の PRG（Post-Redirect-Get）パターンへ自動フォールバックし、フォームの二重送信を防ぎます。
- **サーバー主導の演算処理とセキュリティ対策**
  - ダメージ計算・ダイス判定・山札管理をすべてサーバーサイドで処理し、クライアント側からの不正な値改竄を抑止する設計としています。
  - 公開ディレクトリ（`public/`）と内部コード（`src/`, `views/`, `sql/`）の分離、PDO プリペアドステートメントによる SQL インジェクション対策、全POST処理への CSRF トークン検証、`password_hash()` / `password_verify()` によるパスワードハッシュ化、`session_regenerate_id(true)` および `HttpOnly` / `SameSite=Lax` Cookie 設定、エスケープヘルパー `e()` による XSS 対策を実装しています。
- **自己構築（オートマイグレーション）機能付き RDB 設計**
  - 初回 DB アクセス時に `Database` クラスがテーブル未作成を検知し、`sql/init_db.sql` を自動実行して初期マスタデータの投入まで完結させます（Neon の `-pooler` 接続時も初回DDL実行時は自動で Direct Connection へ切り替え）。
  - 外部キー制約（`ON DELETE CASCADE`）による退会時の戦績ログ一括削除や、テーブル結合（`JOIN`）を用いた到達階層・最短クリアターン順のランキング機能（「英雄の殿堂」上位20件）を備えています。

---

## 🃏 ゲームルール

### 基本ルール
- 手札（初期上限7枚）から**同じマーク（スート）のカード**を1枚以上選択して同時にプレイできます（`JOKER` はどのスートとも同時出し可能）。
- 攻撃（♠）・防御（♦）の基本威力は **`カード合計値 + 現在の闘志`** で算出されます。
- 出したいカードがない場合は **「パス＆生贄交換」** を選択でき、選んだ不要カードを捨て札へ送ったうえで **`捨てた枚数 + 2枚`** を山札から引き直せます（シールドは増加しません）。
- ターン終了時に山札から1枚補充されます。山札が尽きた場合は捨て札が自動シャッフルされて山札に戻ります。

### 4つのスート（マーク）効果

| スート | 役割 | 効果 | ターン終了時の減衰 |
| :--- | :--- | :--- | :--- |
| **♠ スペード** | 物理攻撃 | `合計値 + 闘志` のダメージを敵に与える（敵シールドで軽減） | なし |
| **♦ ダイヤ** | 防御シールド | `合計値 + 闘志` のシールドを獲得する | 敵味方とも `1D6` ずつ風化 |
| **♥ ハート** | HP回復 | `合計値` 分だけHPを回復する（闘志の影響なし） | なし |
| **♣ クラブ** | 闘志上昇 | `合計値` 分だけ「闘志」を上昇させ、攻撃・防御を底上げする | `1D4` ずつ収束（強化Lvに応じた下限保証あり） |

### 絵札ボーナス＆特殊カード

| カード | 名称 | 効果 |
| :--- | :--- | :--- |
| **A** | 底上げ | 同時に出した数牌（2〜10）を `max(数字, 14 - 数字)` に強化（2→12, 3→11, ..., 6→8 / 7以上はそのまま維持） |
| **J** | 全ドロー | プレイ枚数と同数を山札から即座に追加ドロー（`JOKER` 併用でさらに `+2枚`） |
| **Q** | 奥義 | スート別の特殊効果を発動：<br>・**♠ シールド貫通**：敵シールドを無視してHPに直接ダメージ（`JOKER` 併用で敵シールドを完全破壊）<br>・**♦ 鏡面反射**：3ターンの間、シールドで防いだダメージを敵へ反射（`JOKER` 併用で反射ダメージ `1.5倍`）<br>・**♥ 溢流**：最大HPを超えた回復分をそのままシールドに変換<br>・**♣ 闘志固定**：3ターンの間、ターン終了時の闘志自然減衰（`1D4`）を無効化 |
| **K** | 増幅 | 最終ダメージ・シールド獲得量・HP回復量を **`1.5倍`** に増幅（`JOKER` 併用で **`2.5倍`**） |
| **JOKER** | 万能 | 単体出しでは `15 + 闘志` ダメージの通常攻撃。他スートと同時出しでワイルドカードとなり、J・Q・Kの効果を強化 |

### 拠点でのステータス強化

| 強化項目 | 効果 | 必要ゴールド（Lvアップ時） |
| :--- | :--- | :--- |
| **💚 HP強化** | 最大HP `+15 / Lv`（基礎最大HP：`60`） | `50G × 次のLv` |
| **🛡️ シールド強化** | 初期シールド `+5 / Lv` ＋ 毎ターン終了時に自動シールド `+2 / Lv` | `60G × 次のLv` |
| **🔥 闘志強化** | 初期闘志 `+3 / Lv` ＋ 自然減衰下限 `+1 / Lv` ＋ 毎ターン終了時に闘志自動上昇 `+ceil(Lv / 5)` | `80G × 次のLv` |
| **🃏 手札上限拡張** | 手札上限 `+1枚 / Lv`（基礎手札上限：`7枚`） | `150G × 2^現在Lv`（倍増スケール） |

### ダンジョン階層構成
- **1F**：彷徨う泥人形
- **2F**：迷宮のガーディアン
- **3F**：深淵の魔導竜
- **4F**：幽冥の死霊騎士
- **5F（最深部）**：虚無の覇王（※撃破で手札ソート・スート一括選択機能および 6F 解放）
- **6F（エンドレス）**：輪廻の黄金竜（※挑戦ごとに「金剛／狂乱／強欲／幻惑」の二つ名、「♠剣撃の共鳴／♦結晶の加護／♥生命の泉」の環境変異、および通常行動順序がランダム抽選）

---

## 🏗️ アーキテクチャ・画面遷移

### MVC 構造図

```mermaid
flowchart LR
    Browser["ブラウザ（Fetch / 通常送信）"]
    Router["public/index.php（ルーティング）"]
    Controller["src/Controllers/*（入力検証・遷移・Ajax分岐）"]
    Domain["src/Models/BattleEngine, StatusCalculator, CardCatalog"]
    Repo["src/Models/*Repository（PDO・SQL実行）"]
    View["views/* + public/assets/*（HTML・CSS・JS）"]
    DB[("PostgreSQL / Neon")]

    Browser --> Router --> Controller
    Controller --> Domain
    Controller --> Repo --> DB
    Controller --> View --> Browser
```

### 画面遷移図

```mermaid
flowchart TD
    Root["/（エントリポイント）"]
    Login["/login（ログイン画面）"]
    Register["/register（新規アカウント登録画面）"]
    Mypage["/mypage（冒険者の拠点：強化・階層選択・データ管理）"]
    Ranking["/ranking（英雄の殿堂：上位20件ランキング）"]
    Battle["/battle（戦闘画面・ターン詳細チャット）"]
    Result["/result（勝利リザルト画面）"]
    Logout["/logout（ログアウト処理）"]

    Root -->|"未ログイン"| Login
    Root -->|"ログイン済"| Mypage
    Login <-->|"タブ / リンク切替"| Register
    Login -->|"認証成功"| Mypage
    Register -->|"アカウント作成・ログイン"| Mypage
    Mypage -->|"英雄の殿堂"| Ranking
    Ranking -->|"拠点へ戻る"| Mypage
    Mypage -->|"フロア選択して出撃"| Battle
    Battle -->|"敗北 / 撤退"| Mypage
    Battle -->|"ボス撃破"| Result
    Result -->|"次の階層へ進む / 再戦"| Battle
    Result -->|"拠点へ帰還する"| Mypage
    Mypage -->|"ログアウト"| Logout
    Logout --> Login
    Mypage -->|"アカウント削除（退会）"| Login
```

---

## 📁 ディレクトリ構成

```text
.
├── public/                        # Web公開ディレクトリ（Apache DocumentRoot）
│   ├── .htaccess                  # フロントコントローラへのリライトルール
│   ├── index.php                  # フロントコントローラ（ルーティング定義）
│   ├── healthz.php                # ヘルスチェック用エンドポイント（DB非接続）
│   └── assets/
│       ├── css/app.css            # 全画面共通・画面別スタイルシート
│       └── js/app.js              # 非同期DOM更新（.wrap差替）・モーダル・手札操作JS
├── src/                           # アプリケーションロジック（PSR-4: App\*）
│   ├── bootstrap.php              # オートローダ・エスケープ関数 e()・セッション開始
│   ├── Config/
│   │   └── Database.php           # PostgreSQL 遅延PDO接続・初回スキーマ自動構築
│   ├── Controllers/               # 【Controller】リクエスト制御・PRG/Ajax応答
│   │   ├── AuthController.php     # ログイン・新規アカウント登録・ログアウト
│   │   ├── MypageController.php   # 拠点表示・強化・リセット・フロア選択・退会
│   │   ├── BattleController.php   # 戦闘進行・カードプレイ・パス・撤退・勝敗結果
│   │   └── RankingController.php  # ランキング表示
│   ├── Models/                    # 【Model】DBリポジトリ ＆ ゲームドメインロジック
│   │   ├── UserRepository.php     # users テーブルのCRUD・強化更新
│   │   ├── EnemyRepository.php    # enemies / enemy_actions 取得
│   │   ├── BattleRecordRepository.php # battle_records 登録・ランキング集計
│   │   ├── StatusCalculator.php   # 強化Lvからの派生ステータス・コスト・返還額計算
│   │   ├── CardCatalog.php        # カード・スート表示定義・山札構築・6F二つ名情報
│   │   └── BattleEngine.php       # 戦闘状態管理・役判定・ダイス演算・敵AI・6F変異
│   └── Support/
│       ├── Session.php            # セッション管理・認証ガード・戦闘セッション破棄
│       ├── Csrf.php               # CSRFトークン発行・検証
│       └── View.php               # レイアウト合成・パーシャル描画ヘルパー
├── views/                         # 【View】HTML出力専用テンプレート
│   ├── layouts/main.php           # 共通HTML骨格・CSS/JS読み込み
│   ├── partials/rule_modal.php    # 拠点・戦闘共通のルール確認モーダル
│   ├── auth/login.php             # ログイン画面テンプレート
│   ├── auth/register.php          # 新規アカウント登録画面テンプレート
│   ├── mypage/index.php           # 拠点画面テンプレート
│   ├── battle/play.php            # 戦闘画面テンプレート
│   ├── battle/result.php          # 勝利リザルト画面テンプレート
│   └── ranking/index.php          # ランキング画面テンプレート
├── sql/
│   └── init_db.sql                # PostgreSQL用 DDL（4テーブル作成）＆初期敵マスタ投入SQL
├── Dockerfile                     # Renderデプロイ用 PHP 8.3 + Apache コンテナ定義
├── docker-compose.yml             # ローカル開発用（PHP + PostgreSQL 16）
├── render.yaml                    # Render Blueprint 設定ファイル
├── .env.example                   # 環境変数設定サンプル
├── .dockerignore                  # Dockerビルド除外設定
└── .gitignore                     # Git管理除外設定
```

---

## 🗄️ データベース構成（PostgreSQL）

| テーブル名 | 概要 | 主なカラム・制約 |
| :--- | :--- | :--- |
| `users` | ユーザー認証情報・育成状態 | `id` (SERIAL PK), `username` (UNIQUE), `password_hash`, `current_floor`, `max_cleared_floor`, `gold`, `level_hp`, `level_shield`, `level_condition`, `level_hand`, `created_at` |
| `enemies` | 各階層のボス敵マスタ | `id` (SERIAL PK), `floor_level` (UNIQUE), `name`, `max_hp`, `base_shield`, `reward_gold` |
| `enemy_actions` | 敵の行動ローテーション定義 | `id` (SERIAL PK), `enemy_id` (FK → `enemies.id` ON DELETE CASCADE), `step_order`, `action_name`, `action_type`, `dice_num`, `dice_sides`, `fixed_val`, `shield_gain`, `condition_debuff`, `preview_text` |
| `battle_records` | 戦闘結果の履歴ログ | `id` (SERIAL PK), `user_id` (FK → `users.id` ON DELETE CASCADE), `floor_reached`, `result` (`WIN`/`LOSE`/`RETREAT`), `turns_taken`, `cleared_at` |

---

## ☁️ デプロイ手順（Render ＋ Neon 無料構成）

クレジットカード不要の無料枠同士（**Neon Serverless Postgres** ＋ **Render Web Service**）で公開できます。

### 1. Neon（PostgreSQL）の準備
1. [Neon](https://neon.tech/) にサインアップし、新規プロジェクトを作成します（リージョンは Singapore 等、Render と近い場所を推奨）。
2. ダッシュボードの **Connect** から接続文字列（`DATABASE_URL`）をコピーします。  
   例：`postgresql://neondb_owner:xxxx@ep-xxxx.ap-southeast-1.aws.neon.tech/neondb?sslmode=require`
   ※ テーブル作成・初期データ投入はアプリの初回ログイン時に自動実行されるため、Neon 側での手動 SQL 実行は不要です。

### 2. Render（Webサーバー）の作成
1. [Render](https://render.com/) にサインインし、**New +** → **Web Service**（または **Blueprint**）を選択して GitHub リポジトリを連携します。
2. 以下の設定を選択します（`render.yaml` を使う場合は自動認識されます）：
   - **Language / Runtime**: `Docker`
   - **Region**: Singapore
   - **Instance Type**: `Free`
3. **Environment Variables** に以下を追加します：
   - `DATABASE_URL`: 手順1でコピーした Neon の接続文字列（前後に引用符は付けず `postgresql://` からそのまま入力）
   - `APP_DEBUG`: `false`

---

## 💻 ローカル環境での起動方法

### Docker Compose を使用する場合（推奨）
```bash
docker compose up --build
```
起動後、ブラウザで `http://localhost:8080` にアクセスしてください。

### ローカルの PHP + PostgreSQL を直接使用する場合
`pdo_pgsql` 拡張が有効な PHP 8.1+ 環境で、環境変数 `DATABASE_URL`（または `.env.example` 記載の `DB_HOST` 等）を設定し、フロントコントローラを指定してビルトインサーバーを起動します。

```bash
php -S localhost:8000 -t public public/index.php
```

---

## 🛠️ 使用技術

- **Architecture**: MVC（Front Controller + Controllers / Models / Views）
- **Backend**: PHP 8.3（PDO `pdo_pgsql`、セッション管理、CSRF対策、パスワードハッシュ認証）
- **Database**: PostgreSQL（Neon Serverless Postgres 対応、トランザクション・外部キー連鎖削除）
- **Infrastructure**: Docker（Apache `mod_rewrite` + PHP）、Render、Neon
- **Frontend**: HTML5, CSS3（CSS Variables, Keyframe Animations）, Vanilla JavaScript（Fetch API, DOMParser）
