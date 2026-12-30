<?php
/**
 * WOWCCM 플레이어 전용: 사연&신청곡 최근 목록
 *
 * 올릴 위치: https://wowccm.net/wowcast/player_requests.php
 * 사용 예:   player_requests.php?limit=7
 * 응답 예:   {"ok":true,"items":[{"id":75942,"name":"원혜영","content":"…","day":"09-29","clock":"15:59"}, …]}
 *            id 는 글 번호(wr_id). 와플의 공감(이모지)을 renew/react.php 와 연결할 때 쓴다. (v2.2.0부터)
 *            예전 와플은 id 를 쓰지 않으므로 그대로 동작한다.
 * 이전 글:   player_requests.php?limit=7&before=75942  → 75942번보다 오래된 글 (v2.3.0의 "이전 글 더 보기")
 *            응답에 "more":true/false 가 붙는다(더 오래된 글이 남았는지). 예전 와플은 쓰지 않는다.
 * 답글·공지: 글마다 "replies":[{"id":…,"content":"…","day":"…","clock":"…"}] (와우씨씨엠 답글, v2.4.0부터)
 *            첫 요청(before 없음)에는 게시판 공지(최대 2개)를 "notices" 로 따로 보낸다.
 *            items 는 예전과 똑같이 두고(예전 와플도 공지가 보이도록), 겹치는 글은 새 와플이 숨긴다.
 *
 * - 기존 wow_mini_test_v2.php 는 건드리지 않고, 앱이 쓸 목록만 따로 만든다.
 * - 그누보드 설정(common.php)을 불러와 사연 게시판에서 최근 글을 읽는다.
 * - 비밀글과 댓글은 보여 주지 않는다.
 */

// ▼ 사연&신청곡 게시판 이름 (게시판 주소의 bo_table= 뒤에 오는 값)
const WOWCCM_REQUEST_BOARD = 'wapl_memo';

const WOWCCM_DEFAULT_LIMIT = 7;
const WOWCCM_MAX_LIMIT = 20;

/** 게시판 글 행들을 앱에 보낼 형태로 바꾼다 (그누보드 없이도 시험할 수 있게 따로 둔다) */
function wowccm_format_requests(array $rows): array
{
    $items = [];
    foreach ($rows as $r) {
        if (strpos((string)($r['wr_option'] ?? ''), 'secret') !== false) continue;
        $content = (string)($r['wr_content'] ?? '');
        $content = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $content);
        $content = preg_replace('#<br\s*/?>#i', "\n", $content);
        $content = html_entity_decode(strip_tags($content), ENT_QUOTES, 'UTF-8');
        $content = trim(preg_replace("/[ \t]+/", ' ', $content));
        $dt = strtotime((string)($r['wr_datetime'] ?? '')) ?: 0;
        $items[] = [
            'id' => (int)($r['wr_id'] ?? 0),
            'name' => trim(html_entity_decode(strip_tags((string)($r['wr_name'] ?? '')), ENT_QUOTES, 'UTF-8')),
            'content' => $content,
            'day' => $dt ? date('m-d', $dt) : '',
            'clock' => $dt ? date('H:i', $dt) : '',
        ];
    }
    return $items;
}

/** 답글(댓글) 행들을 글 번호별로 묶는다. 비밀 답글은 뺀다. 행은 wr_parent, wr_comment, wr_comment_reply 순이어야 한다 */
function wowccm_group_replies(array $rows): array
{
    $by = [];
    foreach ($rows as $r) {
        if (strpos((string)($r['wr_option'] ?? ''), 'secret') !== false) continue;
        $one = wowccm_format_requests([$r]);
        if (!$one) continue;
        unset($one[0]['name']);
        $by[(int)($r['wr_parent'] ?? 0)][] = $one[0];
    }
    return $by;
}

/** 글 목록에 답글을 붙인다 (답글이 없으면 빈 목록) */
function wowccm_attach_replies(array $items, array $by): array
{
    foreach ($items as &$it) {
        $it['replies'] = $by[$it['id']] ?? [];
    }
    unset($it);
    return $items;
}

/** 게시판 설정의 bo_notice("75910,75800") → 글 번호들 (앞에서부터 최대 $max개. 비밀글을 뺄 수 있게 넉넉히) */
function wowccm_notice_ids(string $boNotice, int $max = 10): array
{
    $ids = [];
    foreach (explode(',', $boNotice) as $v) {
        $n = (int)trim($v);
        if ($n > 0 && !in_array($n, $ids, true)) $ids[] = $n;
        if (count($ids) >= $max) break;
    }
    return $ids;
}

// 시험 코드에서 함수만 불러갈 때는 여기서 멈춘다
if (defined('WOWCCM_TEST')) return;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (WOWCCM_REQUEST_BOARD === '' || !preg_match('/^[A-Za-z0-9_]+$/', WOWCCM_REQUEST_BOARD)) {
    echo json_encode(['ok' => false, 'error' => 'board_not_configured']);
    exit;
}

$limit = (int)($_GET['limit'] ?? WOWCCM_DEFAULT_LIMIT);
$limit = max(1, min(WOWCCM_MAX_LIMIT, $limit ?: WOWCCM_DEFAULT_LIMIT));
$before = max(0, (int)($_GET['before'] ?? 0)); // 0이면 최신 글부터

// 그누보드 설정 불러오기 (DB 연결, 테이블 이름 등)
$common = dirname(__DIR__) . '/common.php';
if (!is_file($common)) {
    echo json_encode(['ok' => false, 'error' => 'common_php_not_found']);
    exit;
}
include_once $common;

$prefix = $g5['write_prefix'] ?? ($g4['write_prefix'] ?? 'g5_write_');
$table = $prefix . WOWCCM_REQUEST_BOARD;

$rows = [];
$fetch = $limit * 2 + 1;
$result = sql_query(
    "select wr_id, wr_name, wr_content, wr_datetime, wr_option
       from `{$table}`
      where wr_is_comment = 0" . ($before > 0 ? " and wr_id < {$before}" : "") . "
      order by wr_id desc
      limit {$fetch}",
    false
);
if (!$result) {
    echo json_encode(['ok' => false, 'error' => 'board_query_failed']);
    exit;
}
while ($row = sql_fetch_array($result)) {
    $rows[] = $row;
}

// 비밀글을 걸러 내도 개수가 모자라지 않도록 넉넉히 읽은 뒤 자른다
$all = wowccm_format_requests($rows);
$items = array_slice($all, 0, $limit);
// 더 오래된 글이 남았는지: 보여 줄 글이 남았거나, 읽은 행이 꽉 찼으면(비밀글만 읽혔을 수도) 남은 것으로 본다
$more = count($all) > $limit || count($rows) >= $fetch;

// 공지: 첫 요청에만. 게시판 설정의 공지 글 번호 순서대로, 비밀글·댓글은 빼고 최대 2개
$notices = [];
if ($before === 0) {
    $boardTable = $g5['board_table'] ?? 'g5_board';
    $bo = sql_fetch("select bo_notice from `{$boardTable}` where bo_table = '" . WOWCCM_REQUEST_BOARD . "'", false);
    $nids = wowccm_notice_ids((string)($bo['bo_notice'] ?? ''));
    if ($nids) {
        $nrows = [];
        $nres = sql_query(
            "select wr_id, wr_name, wr_content, wr_datetime, wr_option
               from `{$table}`
              where wr_is_comment = 0 and wr_id in (" . implode(',', $nids) . ")",
            false
        );
        while ($nres && ($row = sql_fetch_array($nres))) {
            $nrows[(int)$row['wr_id']] = $row;
        }
        $ordered = [];
        foreach ($nids as $nid) {
            if (isset($nrows[$nid])) $ordered[] = $nrows[$nid];
        }
        $notices = array_slice(wowccm_format_requests($ordered), 0, 2);
    }
}

// 답글: 보여 줄 글(공지 포함)의 답글을 한 번에 읽는다
$ids = array_values(array_unique(array_merge(array_column($items, 'id'), array_column($notices, 'id'))));
$by = [];
if ($ids) {
    $rres = sql_query(
        "select wr_id, wr_parent, wr_name, wr_content, wr_datetime, wr_option
           from `{$table}`
          where wr_is_comment = 1 and wr_parent in (" . implode(',', array_map('intval', $ids)) . ")
          order by wr_parent, wr_comment, wr_comment_reply",
        false
    );
    $rrows = [];
    while ($rres && ($row = sql_fetch_array($rres))) {
        $rrows[] = $row;
    }
    $by = wowccm_group_replies($rrows);
}

$out = ['ok' => true, 'items' => wowccm_attach_replies($items, $by), 'more' => $more];
if ($before === 0) $out['notices'] = wowccm_attach_replies($notices, $by);
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
