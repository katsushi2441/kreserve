<?php
/**
 * kreserve — AI の窓口（MCP・読むだけ・2026-12-05）。
 *
 * POST kreserve_api.php  JSON {cmd, args, agent}  ヘッダー X-KRES-Token: KRES_API_TOKEN
 * 手元の PC の kreserve_mcp.php（ブリッジ）が呼ぶ。設定に KRES_API_TOKEN が無い・空なら閉じている（404）。
 *
 * AI が読めるもの: メニュー・営業時間、日ごとの予約、今後の予約、名前・電話での検索、空いている枠、月の集計。
 * 渡さないもの: お客様のメールアドレス、キャンセル用の URL（トークン）。
 * できないこと: 予約の追加・キャンセル・復活（台帳を書き換える口が無い）。
 * 呼び出しは kres_data/api_log.json に残る（新しい2000件）。PHP 5.6〜8.x。
 */
require_once __DIR__ . '/kreserve_config.php';
require_once __DIR__ . '/kreserve_lib.php';

function kres_api_out($code, $data) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function kres_api_row($b) {
    $sv = kres_service($b['service']);
    return array('id' => $b['id'], 'date' => $b['date'], 'time' => $b['time'],
        'end' => date('H:i', strtotime($b['date'] . ' ' . $b['time']) + (int)$b['minutes'] * 60),
        'menu' => $sv ? $sv['name'] : $b['service'], 'name' => $b['name'], 'phone' => $b['phone'],
        'note' => $b['note'], 'status' => $b['status'] === 'confirmed' ? '予約中' : 'キャンセル');
}

function kres_api_log($cmd, $agent) {
    if (!is_dir(KRES_DATA_DIR)) { return; }
    $f = KRES_DATA_DIR . '/api_log.json';
    $fp = @fopen($f, 'c+b');
    if (!$fp) { return; }
    flock($fp, LOCK_EX);
    $log = json_decode(stream_get_contents($fp), true);
    if (!is_array($log)) { $log = array(); }
    $log[] = array('at' => date('Y-m-d H:i:s'), 'cmd' => $cmd, 'agent' => $agent, 'ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');
    if (count($log) > 2000) { $log = array_slice($log, -2000); }
    rewind($fp); ftruncate($fp, 0);
    fwrite($fp, json_encode($log, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fflush($fp); flock($fp, LOCK_UN); fclose($fp);
}

$token = defined('KRES_API_TOKEN') ? (string)KRES_API_TOKEN : '';
if (strlen($token) < 32) { http_response_code(404); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { kres_api_out(405, array('ok' => false, 'error' => 'POST で呼んでください')); }
$given = isset($_SERVER['HTTP_X_KRES_TOKEN']) ? (string)$_SERVER['HTTP_X_KRES_TOKEN'] : '';
if ($given === '' || !hash_equals($token, $given)) { usleep(300000); kres_api_out(401, array('ok' => false, 'error' => '合言葉が違います')); }
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) { kres_api_out(400, array('ok' => false, 'error' => 'JSON で送ってください')); }
$cmd = isset($in['cmd']) ? (string)$in['cmd'] : '';
$a = (isset($in['args']) && is_array($in['args'])) ? $in['args'] : array();
$agent = isset($in['agent']) ? mb_substr(preg_replace('/[^\p{L}\p{N} ._-]/u', '', (string)$in['agent']), 0, 30, 'UTF-8') : 'AI';
$isdate = function ($d) { return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && date('Y-m-d', strtotime($d . ' 12:00:00')) === $d; };
$all = kres_load();
usort($all, function ($x, $y) { return strcmp($x['date'] . $x['time'], $y['date'] . $y['time']); });
$res = null;
switch ($cmd) {
    case 'shop':
        $wd = array('日', '月', '火', '水', '木', '金', '土'); $hours = array();
        foreach (kres_hours() as $w => $h) { $hours[$wd[(int)$w]] = is_array($h) ? $h[0] . '〜' . $h[1] : '定休'; }
        $menu = array();
        foreach (kres_services() as $k => $s) { $menu[] = array('key' => $k, 'name' => $s['name'], 'minutes' => (int)$s['minutes'], 'price' => isset($s['price']) ? (int)$s['price'] : null); }
        $res = array('shop' => KRES_SHOP_NAME, 'today' => date('Y-m-d'), 'menu' => $menu, 'hours' => $hours, 'closed_days' => kres_closed_days(),
            'slot_minutes' => KRES_SLOT_MINUTES, 'capacity' => KRES_CAPACITY, 'days_ahead' => KRES_DAYS_AHEAD);
        break;
    case 'day':
        $d = (isset($a['date']) && $isdate($a['date'])) ? $a['date'] : date('Y-m-d');
        $res = array('date' => $d, 'hours' => kres_day_hours($d), 'bookings' => array());
        foreach ($all as $b) { if ($b['date'] === $d) { $res['bookings'][] = kres_api_row($b); } }
        break;
    case 'upcoming':
        $days = max(1, min(60, isset($a['days']) ? (int)$a['days'] : 7));
        $from = date('Y-m-d'); $to = date('Y-m-d', time() + $days * 86400); $res = array();
        foreach ($all as $b) { if ($b['status'] === 'confirmed' && $b['date'] >= $from && $b['date'] <= $to) { $res[] = kres_api_row($b); } }
        break;
    case 'search':
        $q = isset($a['q']) ? trim((string)$a['q']) : '';
        if ($q === '') { kres_api_out(400, array('ok' => false, 'error' => '探す言葉（名前か電話番号）を入れてください')); }
        $qd = preg_replace('/\D/', '', $q); $res = array();
        foreach ($all as $b) {
            if (mb_stripos($b['name'], $q, 0, 'UTF-8') !== false || ($qd !== '' && strlen($qd) >= 3 && strpos(preg_replace('/\D/', '', $b['phone']), $qd) !== false)) { $res[] = kres_api_row($b); }
        }
        $res = array_slice(array_reverse($res), 0, 50);
        break;
    case 'free':
        $d = (isset($a['date']) && $isdate($a['date'])) ? $a['date'] : date('Y-m-d');
        $key = isset($a['menu']) ? (string)$a['menu'] : '';
        $sv = kres_service($key);
        if (!$sv) { $ks = array_keys(kres_services()); kres_api_out(400, array('ok' => false, 'error' => 'menu にはメニューのキーを入れてください: ' . implode(', ', $ks))); }
        $free = array();
        foreach (kres_slots($d, (int)$sv['minutes'], $all) as $hm => $ok) { if ($ok) { $free[] = $hm; } }
        $res = array('date' => $d, 'menu' => $sv['name'], 'minutes' => (int)$sv['minutes'], 'open' => kres_day_hours($d) ? true : false, 'free' => $free);
        break;
    case 'month':
        $m = (isset($a['month']) && preg_match('/^\d{4}-\d{2}$/', $a['month'])) ? $a['month'] : date('Y-m');
        $n = 0; $c = 0; $by = array(); $sales = 0;
        foreach ($all as $b) {
            if (substr($b['date'], 0, 7) !== $m) { continue; }
            if ($b['status'] !== 'confirmed') { $c++; continue; }
            $n++; $sv = kres_service($b['service']); $nm = $sv ? $sv['name'] : $b['service'];
            $by[$nm] = isset($by[$nm]) ? $by[$nm] + 1 : 1;
            if ($sv && isset($sv['price'])) { $sales += (int)$sv['price']; }
        }
        arsort($by);
        $res = array('month' => $m, 'bookings' => $n, 'cancelled' => $c, 'by_menu' => $by, 'menu_price_total' => $sales);
        break;
    default:
        kres_api_out(400, array('ok' => false, 'error' => 'その操作はありません: ' . $cmd));
}
kres_api_log($cmd, $agent !== '' ? $agent : 'AI');
kres_api_out(200, array('ok' => true, 'result' => $res));
