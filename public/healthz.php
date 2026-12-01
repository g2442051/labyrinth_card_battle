<?php
// Render ヘルスチェック用エンドポイント（Neonの自動スリープを妨げないようDB接続は行わない）
http_response_code(200);
header('Content-Type: text/plain; charset=UTF-8');
echo 'OK';
