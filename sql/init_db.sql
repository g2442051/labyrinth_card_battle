-- =========================================================
-- 迷宮のトランプバトル：PostgreSQL（Neon対応）用
-- テーブル作成（DDL）＋初期マスタデータ投入スクリプト
-- =========================================================

-- プレイヤー情報および恒久育成ステータス
CREATE TABLE IF NOT EXISTS users (
    id SERIAL PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    current_floor INTEGER NOT NULL DEFAULT 1,          -- 現在挑戦中の階層 (1〜6)
    max_cleared_floor INTEGER NOT NULL DEFAULT 0,      -- 最高撃破階層
    gold INTEGER NOT NULL DEFAULT 0,                   -- 所持ゴールド
    level_hp INTEGER NOT NULL DEFAULT 0,               -- HP強化レベル (+15/Lv)
    level_shield INTEGER NOT NULL DEFAULT 0,           -- シールド強化レベル (初期+5/Lv, 自動+2/Lv)
    level_condition INTEGER NOT NULL DEFAULT 0,        -- 闘志強化レベル (初期+3/Lv)
    level_hand INTEGER NOT NULL DEFAULT 0,             -- 手札上限拡張レベル (基本7枚 + 1枚/Lv)
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- 敵マスタ
CREATE TABLE IF NOT EXISTS enemies (
    id SERIAL PRIMARY KEY,
    floor_level INTEGER NOT NULL UNIQUE,
    name VARCHAR(50) NOT NULL,
    max_hp INTEGER NOT NULL,
    base_shield INTEGER NOT NULL DEFAULT 0,
    reward_gold INTEGER NOT NULL
);

-- 敵行動ルーチンマスタ (1対多)
CREATE TABLE IF NOT EXISTS enemy_actions (
    id SERIAL PRIMARY KEY,
    enemy_id INTEGER NOT NULL REFERENCES enemies(id) ON DELETE CASCADE,
    step_order INTEGER NOT NULL,
    action_name VARCHAR(50) NOT NULL,
    action_type VARCHAR(20) NOT NULL,     -- 'attack', 'shield_attack', 'debuff_attack', 'charge', 'special_attack'
    dice_num INTEGER NOT NULL DEFAULT 0,
    dice_sides INTEGER NOT NULL DEFAULT 0,
    fixed_val INTEGER NOT NULL DEFAULT 0,
    shield_gain INTEGER NOT NULL DEFAULT 0,
    condition_debuff INTEGER NOT NULL DEFAULT 0,
    preview_text VARCHAR(100) NOT NULL
);

-- 戦績ログテーブル
CREATE TABLE IF NOT EXISTS battle_records (
    id SERIAL PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    floor_reached INTEGER NOT NULL,
    result VARCHAR(10) NOT NULL,          -- 'WIN', 'LOSE', 'RETREAT'
    turns_taken INTEGER NOT NULL,
    cleared_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_battle_records_ranking
    ON battle_records (result, floor_reached DESC, turns_taken ASC, cleared_at ASC);

-- ---------------------------------------------------------
-- 初期マスタデータ投入
-- ---------------------------------------------------------

-- 敵マスタ初期データ（全5階層＋6Fエンドレスボーナスフロア）
INSERT INTO enemies (floor_level, name, max_hp, base_shield, reward_gold) VALUES
(1, '彷徨う泥人形', 60, 0, 80),
(2, '迷宮のガーディアン', 120, 0, 150),
(3, '深淵の魔導竜', 200, 0, 300),
(4, '幽冥の死霊騎士', 280, 0, 500),
(5, '虚無の覇王', 400, 0, 1000),
(6, '輪廻の黄金竜（ボーナス）', 600, 50, 2000)
ON CONFLICT (floor_level) DO UPDATE SET
    name = EXCLUDED.name,
    max_hp = EXCLUDED.max_hp,
    base_shield = EXCLUDED.base_shield,
    reward_gold = EXCLUDED.reward_gold;

-- enemy_actions は再実行時に重複投入されないよう、いったん全削除してから入れ直す
DELETE FROM enemy_actions;

-- 1F 彷徨う泥人形 行動パターン (step 0〜3: 4段階)
INSERT INTO enemy_actions (enemy_id, step_order, action_name, action_type, dice_num, dice_sides, fixed_val, shield_gain, condition_debuff, preview_text) VALUES
((SELECT id FROM enemies WHERE floor_level = 1), 0, '泥投げ', 'attack', 1, 6, 2, 0, 0, '泥投げ：1D6+2 (3〜8)'),
((SELECT id FROM enemies WHERE floor_level = 1), 1, '泥の壁', 'shield_attack', 0, 0, 0, 5, 0, '泥の壁(シールド+5)'),
((SELECT id FROM enemies WHERE floor_level = 1), 2, '泥の粘着', 'debuff_attack', 1, 4, 1, 0, 3, '泥の粘着：闘志-3 ＆ 1D4+1 (2〜5)'),
((SELECT id FROM enemies WHERE floor_level = 1), 3, '💥必殺：泥流の波', 'attack', 2, 6, 2, 0, 0, '💥必殺：泥流の波：2D6+2 (4〜14)');

-- 2F 迷宮のガーディアン 行動パターン (step 0〜4: 5段階)
INSERT INTO enemy_actions (enemy_id, step_order, action_name, action_type, dice_num, dice_sides, fixed_val, shield_gain, condition_debuff, preview_text) VALUES
((SELECT id FROM enemies WHERE floor_level = 2), 0, '薙ぎ払い', 'attack', 2, 6, 2, 0, 0, '⚔️ 薙ぎ払い：2D6+2 (4〜14)'),
((SELECT id FROM enemies WHERE floor_level = 2), 1, '甲冑修復', 'shield_attack', 0, 0, 0, 12, 0, '🛡️ 甲冑修復(シールド+12)'),
((SELECT id FROM enemies WHERE floor_level = 2), 2, '衰弱の呪い', 'debuff_attack', 1, 6, 2, 0, 6, '☠️ 衰弱の呪い：闘志-6 ＆ 1D6+2 (3〜8)'),
((SELECT id FROM enemies WHERE floor_level = 2), 3, '力溜め', 'charge', 0, 0, 0, 0, 0, '⚠️ 力溜め中…（次は 💥必殺：破滅の一撃 最大威力30！）'),
((SELECT id FROM enemies WHERE floor_level = 2), 4, '💥 必殺：破滅の一撃', 'special_attack', 3, 8, 6, 0, 0, '💥 必殺：破滅の一撃：3D8+6 (9〜30)');

-- 3F 深淵の魔導竜 行動パターン (step 0〜4: 5段階)
INSERT INTO enemy_actions (enemy_id, step_order, action_name, action_type, dice_num, dice_sides, fixed_val, shield_gain, condition_debuff, preview_text) VALUES
((SELECT id FROM enemies WHERE floor_level = 3), 0, '龍の鉤爪', 'attack', 2, 6, 4, 0, 0, '龍の鉤爪：2D6+4 (6〜16)'),
((SELECT id FROM enemies WHERE floor_level = 3), 1, '波動障壁', 'shield_attack', 1, 6, 2, 20, 0, '波動障壁(シールド+20) ＆ 波動：1D6+2 (3〜8)'),
((SELECT id FROM enemies WHERE floor_level = 3), 2, '腐食の瘴気', 'debuff_attack', 1, 8, 4, 0, 10, '腐食の瘴気：闘志-10 ＆ 1D8+4 (5〜12)'),
((SELECT id FROM enemies WHERE floor_level = 3), 3, '竜気集束', 'charge', 0, 0, 0, 0, 0, '⚠️ 竜気集束中…（次は 💥必殺：終焉の劫火 最大威力40！）'),
((SELECT id FROM enemies WHERE floor_level = 3), 4, '💥 必殺：終焉の劫火', 'special_attack', 4, 8, 8, 0, 0, '💥 必殺：終焉の劫火：4D8+8 (12〜40)');

-- 4F 幽冥の死霊騎士 行動パターン (step 0〜3: 4段階)
INSERT INTO enemy_actions (enemy_id, step_order, action_name, action_type, dice_num, dice_sides, fixed_val, shield_gain, condition_debuff, preview_text) VALUES
((SELECT id FROM enemies WHERE floor_level = 4), 0, '冥府の斬撃', 'attack', 2, 10, 4, 0, 0, '冥府の斬撃：2D10+4 (6〜24)'),
((SELECT id FROM enemies WHERE floor_level = 4), 1, '冥界の盾＆刺突', 'shield_attack', 1, 8, 2, 30, 0, '冥界の盾(シールド+30) ＆ 刺突：1D8+2 (3〜10)'),
((SELECT id FROM enemies WHERE floor_level = 4), 2, '精気遮断', 'debuff_attack', 1, 6, 4, 0, 15, '精気遮断：闘志-15 ＆ 1D6+4 (5〜10)'),
((SELECT id FROM enemies WHERE floor_level = 4), 3, '💥 必殺：冥府連斬', 'special_attack', 18, 2, 0, 0, 0, '💥 必殺：冥府連斬：18D2 (18〜36)');

-- 5F 虚無の覇王 行動パターン (step 0〜4: 5段階)
INSERT INTO enemy_actions (enemy_id, step_order, action_name, action_type, dice_num, dice_sides, fixed_val, shield_gain, condition_debuff, preview_text) VALUES
((SELECT id FROM enemies WHERE floor_level = 5), 0, '虚無の波動', 'attack', 3, 8, 6, 0, 0, '虚無の波動：3D8+6 (9〜30)'),
((SELECT id FROM enemies WHERE floor_level = 5), 1, '虚無の帳', 'shield_attack', 1, 6, 2, 45, 12, '虚無の帳(シールド+45 ＆ 闘志-12) ＆ 虚突：1D6+2 (3〜8)'),
((SELECT id FROM enemies WHERE floor_level = 5), 2, '時空崩壊', 'attack', 2, 12, 8, 0, 0, '時空崩壊：2D12+8 (10〜32)'),
((SELECT id FROM enemies WHERE floor_level = 5), 3, '特異点収束', 'charge', 0, 0, 0, 0, 0, '⚠️ 特異点収束中…（次は 💥時間軸消滅砲 最大威力60！）'),
((SELECT id FROM enemies WHERE floor_level = 5), 4, '💥 時間軸消滅砲', 'special_attack', 5, 10, 10, 0, 0, '💥 時間軸消滅砲：5D10+10 (15〜60)');

-- 6F 輪廻の黄金竜 行動パターン (step 0〜3: 4段階。エンドレスフロアはランダム要素で上書きされる)
INSERT INTO enemy_actions (enemy_id, step_order, action_name, action_type, dice_num, dice_sides, fixed_val, shield_gain, condition_debuff, preview_text) VALUES
((SELECT id FROM enemies WHERE floor_level = 6), 0, '黄金のブレス', 'attack', 3, 10, 6, 0, 0, '黄金のブレス：3D10+6 (9〜36)'),
((SELECT id FROM enemies WHERE floor_level = 6), 1, '金鱗の防壁', 'shield_attack', 2, 8, 4, 50, 0, '金鱗の防壁(シールド+50) ＆ 尾撃：2D8+4 (6〜20)'),
((SELECT id FROM enemies WHERE floor_level = 6), 2, '富の輝き', 'debuff_attack', 1, 8, 2, 0, 15, '富の輝き：闘志-15 ＆ 1D8+2 (3〜10)'),
((SELECT id FROM enemies WHERE floor_level = 6), 3, '💥 黄金の特異点', 'special_attack', 6, 12, 12, 0, 0, '💥 黄金の特異点：6D12+12 (18〜84)');
