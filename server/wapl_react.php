<?php
/**
 * 와플게시판 이모지 공감
 *
 * 올릴 위치: https://wowccm.net/wowcast/wapl_react.php  (화면 스크립트 wapl_react.js 와 함께)
 *
 *   GET  ?ids=12,13&cid=…           글마다의 공감 수와 내가 누른 것
 *   POST wr_id=12&emoji=pray&cid=…  누르기 (이미 눌렀으면 취소)
 *
 * - 기존 게시글은 읽기만 한다. 공감은 전용 표(g5_wapl_reaction)에 따로 저장하며, 표는 처음 쓸 때 스스로 만든다.
 * - cid 는 브라우저가 스스로 만든 임의의 값이다. 로그인 없이 "내가 누른 것"을 구분한다.
 * - IP 주소는 그대로 저장하지 않고, 알아볼 수 없게 바꾼 값만 저장한다 (연타·도배를 막는 용도).
 */

const WAPL_REACT_BOARD = 'wapl_memo';
const WAPL_REACT_EMOJIS = ['pray', 'heart', 'like', 'laugh', 'cry']; // wapl_react.js 의 목록과 같아야 한다
const WAPL_REACT_MAX_IDS = 100;
const WAPL_REACT_PER_10MIN = 60; // 한 IP 가 10분에 새로 붙일 수 있는 수
const WAPL_REACT_SAME_IP = 10;   // 한 글의 같은 이모지를 한 IP 에서 누를 수 있는 수 (교회·회사 공용 와이파이를 생각해 1이 아니다)

$common = dirname(__DIR__) . '/common.php';

function wapl_react_out(array $body, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body);
    exit;
}

if (!is_file($common)) wapl_react_out(['ok' => false, 'error' => 'common_php_not_found'], 500);
include_once $common;

$prefix = defined('G5_TABLE_PREFIX') ? G5_TABLE_PREFIX : 'g5_';
$table = $prefix . 'wapl_reaction';
$board = ($g5['write_prefix'] ?? ($prefix . 'write_')) . WAPL_REACT_BOARD;

$create = sql_query(
    "create table if not exists `{$table}` (
        wr_id int unsigned not null,
        emoji varchar(10) not null,
        client_id char(32) not null,
        ip_hash char(40) not null,
        created_at datetime not null,
        primary key (wr_id, client_id, emoji),
        key ip_time (ip_hash, created_at)
     ) default charset=utf8",
    false
);
if (!$create) wapl_react_out(['ok' => false, 'error' => 'table_failed'], 500);

/** 글 번호 목록의 공감 상태 */
function wapl_react_state(string $table, array $ids, string $cid): array
{
    $state = [];
    foreach ($ids as $id) $state[$id] = ['counts' => new stdClass(), 'mine' => []];
    if (!$ids) return $state;

    $result = sql_query(
        "select wr_id, emoji, count(*) as cnt, sum(client_id = '{$cid}') as me
           from `{$table}`
          where wr_id in (" . implode(',', $ids) . ")
          group by wr_id, emoji",
        false
    );
    if (!$result) wapl_react_out(['ok' => false, 'error' => 'query_failed'], 500);
    while ($row = sql_fetch_array($result)) {
        $id = (int)$row['wr_id'];
        $emoji = (string)$row['emoji'];
        $state[$id]['counts']->$emoji = (int)$row['cnt'];
        if ((int)$row['me'] > 0) $state[$id]['mine'][] = $emoji;
    }
    return $state;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$input = $method === 'POST' ? $_POST : $_GET;

$cid = (string)($input['cid'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/D', $cid)) wapl_react_out(['ok' => false, 'error' => 'bad_cid'], 400);

if ($method !== 'POST') {
    $ids = [];
    foreach (explode(',', (string)($_GET['ids'] ?? '')) as $v) {
        if ((int)$v > 0) $ids[(int)$v] = (int)$v;
    }
    $ids = array_slice(array_values($ids), 0, WAPL_REACT_MAX_IDS);
    wapl_react_out(['ok' => true, 'items' => (object)wapl_react_state($table, $ids, $cid)]);
}

// 다른 사이트가 방문자 몰래 누르게 하지 못하도록, 우리 스크립트가 붙이는 헤더를 확인한다
if (($_SERVER['HTTP_X_WAPL_REACT'] ?? '') !== '1') wapl_react_out(['ok' => false, 'error' => 'forbidden'], 403);

$id = (int)($_POST['wr_id'] ?? 0);
$emoji = (string)($_POST['emoji'] ?? '');
if ($id <= 0 || !in_array($emoji, WAPL_REACT_EMOJIS, true)) wapl_react_out(['ok' => false, 'error' => 'bad_request'], 400);

$key = "wr_id = {$id} and client_id = '{$cid}' and emoji = '{$emoji}'";
$mine = sql_fetch("select count(*) as cnt from `{$table}` where {$key}");

if ((int)$mine['cnt'] > 0) {
    sql_query("delete from `{$table}` where {$key}", false);
} else {
    $post = sql_fetch("select count(*) as cnt from `{$board}` where wr_id = {$id} and wr_is_comment = 0");
    if ((int)($post['cnt'] ?? 0) === 0) wapl_react_out(['ok' => false, 'error' => 'no_post'], 404);

    $ip = sha1(($_SERVER['REMOTE_ADDR'] ?? '') . '|wapl|' . __DIR__);
    $now = date('Y-m-d H:i:s');
    $since = date('Y-m-d H:i:s', time() - 600);
    $recent = sql_fetch("select count(*) as cnt from `{$table}` where ip_hash = '{$ip}' and created_at > '{$since}'");
    $same = sql_fetch("select count(*) as cnt from `{$table}` where wr_id = {$id} and emoji = '{$emoji}' and ip_hash = '{$ip}'");
    if ((int)$recent['cnt'] >= WAPL_REACT_PER_10MIN || (int)$same['cnt'] >= WAPL_REACT_SAME_IP) {
        wapl_react_out(['ok' => false, 'error' => 'too_many'], 429);
    }
    sql_query("insert ignore into `{$table}` (wr_id, emoji, client_id, ip_hash, created_at)
               values ({$id}, '{$emoji}', '{$cid}', '{$ip}', '{$now}')", false);
}

$state = wapl_react_state($table, [$id], $cid);
wapl_react_out(['ok' => true, 'item' => $state[$id]]);
