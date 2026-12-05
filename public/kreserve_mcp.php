<?php
/**
 * kreserve（予約・受付）— MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし・2026-12-05）。
 *
 * サーバーに置いた kreserve_api.php（AI の窓口）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI は読むだけ：メニュー・営業時間・日ごとの予約・今後の予約・名前や電話での検索・空いている枠・月の集計。
 * お客様のメールアドレスとキャンセル用の URL は渡さない。予約の追加・キャンセルもできない。
 * 呼び出しはサーバーの kres_data/api_log.json に残る。
 *
 * サーバー側の準備: kreserve_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('KRES_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kreserve \
 *     -e KRES_URL=https://example.co.jp/yoyaku/kreserve_api.php \
 *     -e KRES_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kreserve_mcp.php
 *
 * AI の名前を記録に残すとき: KRES_AGENT=Claude
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = (getenv('KRES_URL') ? getenv('KRES_URL') : '');
$TOKEN = (getenv('KRES_TOKEN') ? getenv('KRES_TOKEN') : '');
$AGENT = (getenv('KRES_AGENT') ? getenv('KRES_AGENT') : 'AI');

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KRES_URL と KRES_TOKEN を環境変数で渡してください。\n例: claude mcp add kreserve -e KRES_URL=https://example.co.jp/yoyaku/kreserve_api.php -e KRES_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KRES_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kres_bridge_api($cmd, $args)
{
    $ch = curl_init($GLOBALS['URL']);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(array('cmd' => $cmd, 'args' => $args ? $args : new stdClass(), 'agent' => $GLOBALS['AGENT']), JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'X-KRES-Token: ' . $GLOBALS['TOKEN']),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ));
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return array(false, 'サーバーにつながりません: ' . $err); }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return array(false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KRES_URL が kreserve_api.php を指しているか、設定に KRES_API_TOKEN があるかを確かめてください。'); }
    if (empty($j['ok'])) { return array(false, isset($j['error']) ? (string)$j['error'] : 'エラー（HTTP ' . $code . '）'); }
    return array(true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function kres_schema_($props, $req = array()) { return array('type' => 'object', 'properties' => $props ? $props : new stdClass(), 'required' => $req); }
function kres_s($d) { return array('type' => 'string', 'description' => $d); }
$D = kres_s('日付 YYYY-MM-DD（既定は今日）');
$TOOLS = array(
    array('name' => 'rsv_shop', 'description' => '店名・メニュー（キー・名前・所要分・料金）・曜日ごとの営業時間・臨時休業日・枠の刻み・同時に受けられる数。', 'inputSchema' => kres_schema_(array())),
    array('name' => 'rsv_day', 'description' => 'その日の予約（時間・メニュー・お名前・電話・メモ・予約中かキャンセルか）。', 'inputSchema' => kres_schema_(array('date' => $D))),
    array('name' => 'rsv_upcoming', 'description' => '今日から先の予約中の一覧。', 'inputSchema' => kres_schema_(array('days' => array('type' => 'integer', 'description' => '何日先まで（既定7・最大60）')))),
    array('name' => 'rsv_search', 'description' => 'お名前か電話番号で予約を探す（新しい順・50件まで）。', 'inputSchema' => kres_schema_(array('q' => kres_s('名前の一部か電話番号の一部')), array('q'))),
    array('name' => 'rsv_free', 'description' => 'その日に、そのメニューで予約できる開始時刻（空き枠）。電話で聞かれたときの確認に使う。予約は入れない。', 'inputSchema' => kres_schema_(array('date' => $D, 'menu' => kres_s('メニューのキー（rsv_shop の key）')), array('menu'))),
    array('name' => 'rsv_month', 'description' => '月の集計（予約数・キャンセル数・メニュー別の数・メニューの料金の合計）。', 'inputSchema' => kres_schema_(array('month' => kres_s('YYYY-MM（既定は今月）')))),
);
$MAP = array('rsv_shop' => 'shop', 'rsv_day' => 'day', 'rsv_upcoming' => 'upcoming', 'rsv_search' => 'search', 'rsv_free' => 'free', 'rsv_month' => 'month');

function kres_reply($id, $result) { fwrite(STDOUT, json_encode(array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result), JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function kres_reply_err($id, $code, $msg) { fwrite(STDOUT, json_encode(array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => $code, 'message' => $msg)), JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { kres_reply_err(null, -32700, 'Parse error'); continue; }
    $id = isset($m['id']) ? $m['id'] : null;
    $method = isset($m['method']) ? (string)$m['method'] : '';
    if ($id === null) { continue; }
    switch ($method) {
        case 'initialize':
            kres_reply($id, array('protocolVersion' => isset($m['params']['protocolVersion']) ? (string)$m['params']['protocolVersion'] : '2025-06-18', 'capabilities' => array('tools' => new stdClass()),
                'serverInfo' => array('name' => 'kreserve', 'version' => '1.0.0'),
                'instructions' => 'kreserve（店の予約・受付）の予約を読むだけの窓口です。「今日の予約を時間順に」「明日の午後にカットの空きはある？」「山田さんの次の予約は？」といった確認に使います。予約の追加・キャンセルはできず、お客様のメールアドレスとキャンセル用の URL は渡しません。呼び出しはサーバーに記録されます。'));
            break;
        case 'ping': kres_reply($id, array()); break;
        case 'tools/list': kres_reply($id, array('tools' => $TOOLS)); break;
        case 'tools/call':
            $name = isset($m['params']['name']) ? (string)$m['params']['name'] : '';
            $args = isset($m['params']['arguments']) ? (array)$m['params']['arguments'] : array();
            if (!isset($MAP[$name])) { kres_reply($id, array('content' => array(array('type' => 'text', 'text' => 'この道具は使えません: ' . $name)), 'isError' => true)); break; }
            list($ok, $text) = kres_bridge_api($MAP[$name], $args);
            kres_reply($id, array('content' => array(array('type' => 'text', 'text' => $text)), 'isError' => !$ok));
            break;
        default: kres_reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
