<?php
/*
 * WOWCCM mini player - test version
 * 테스트 위치: /wowcast/wow_mini_test_v2.php
 */

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

/* 그누보드 공통 환경 로드: sql_query(), sql_fetch_array(), G5_* 등을 사용하기 위해 필요 */
$g5_bootstrap = dirname(dirname(__FILE__)) . "/common.php";
if (file_exists($g5_bootstrap)) {
    include_once($g5_bootstrap);
}

include_once(dirname(__FILE__) . "/status.inc.php");
require_once dirname(__FILE__) . "/../lib/shoutcast_status.lib.php";

$status = wowGetBroadcastStatus();

$is_onair = (isset($status['status']) && $status['status'] == 1);

$icq = "";
if ($is_onair && isset($status['icq']) && $status['icq'] != 'N/A') {
    $icq = trim($status['icq']);
}

$aim = "";
if ($is_onair && isset($status['aim']) && $status['aim'] != 'N/A') {
    $aim = trim($status['aim']);
}

/* 현재 방송 이미지 */
$default_image = "/wowcast/cj/008.gif";
$program_image = $default_image;

if ($icq !== "") {
    $safe_icq = basename($icq);
    $local_image = dirname(__FILE__) . "/dj/" . $safe_icq . ".jpg";

    if (file_exists($local_image)) {
        $program_image = "/wowcast/dj/" . rawurlencode($safe_icq) . ".jpg";
    }
}

/*
 * 프로그램명
 * 기존 서버가 aim 값에 프로그램명을 넣고 있다면 그대로 표시합니다.
 * aim이 비어 있거나 musicrush인 경우 WOWCCM LIVE로 표시합니다.
 */
$program_name = "WOWCCM LIVE";
if ($aim !== "" && strtolower($aim) !== "musicrush") {
    $program_name = $aim;
}

/* 스트림 주소
 * 기존 player_s.php가 121.160.83.6:8003 상태를 읽고 있으므로 우선 동일 서버 사용.
 * 실제 브라우저 재생 주소가 별도라면 아래 한 줄만 기존 플레이어 주소로 바꾸면 됩니다.
 */
$stream_url = "https://live.wowccm.net/live.mp3";


/* mini 사연 등록 AJAX 처리 */
if (isset($_POST['mini_request_action']) && $_POST['mini_request_action'] == 'write') {
    header('Content-Type: application/json; charset=utf-8');

    $mini_name = isset($_POST['wr_name']) ? trim($_POST['wr_name']) : '';
    $mini_content = isset($_POST['wr_content']) ? trim($_POST['wr_content']) : '';

    if ($mini_name == '' || $mini_content == '') {
        echo '{"ok":false,"message":"이름과 내용을 입력해 주세요."}';
        exit;
    }

    /*
     * 기존 wapl_memo 등록 처리 파일을 브라우저가 직접 열지 않도록
     * 서버 내부에서 같은 POST 값을 넘겨 실행한다.
     * write_update 파일이 redirect/exit를 수행할 수 있어 이 방식 대신
     * DB 직접 등록이 필요할 경우 아래 AJAX가 실패하지 않도록 클라이언트에서 감지한다.
     */
    $_POST['w'] = '';
    $_POST['bo_table'] = 'wapl_memo';
    $_POST['wr_subject'] = '1';
    $_POST['wr_name'] = $mini_name;
    $_POST['wr_content'] = $mini_content;
    $_POST['reload_type'] = '';

    // Native Gnuboard insertion, matching the lightweight wapl_memo memo structure.
    if (!function_exists('sql_query')) {
        echo '{"ok":false,"message":"DB 연결 함수를 불러오지 못했습니다."}';
        exit;
    }

    $table = 'g5_write_wapl_memo';
    $name_sql = addslashes($mini_name);
    $content_sql = addslashes($mini_content);
    $now = date('Y-m-d H:i:s');

    // Get next wr_num using Gnuboard's negative numbering convention.
    $row_num = sql_fetch("SELECT MIN(wr_num) AS min_num FROM {$table}");
    $wr_num = isset($row_num['min_num']) ? ((int)$row_num['min_num'] - 1) : -1;

    $ip = isset($_SERVER['REMOTE_ADDR']) ? addslashes($_SERVER['REMOTE_ADDR']) : '';

    $sql = "INSERT INTO {$table}
            SET wr_num = '{$wr_num}',
                wr_reply = '',
                wr_parent = '0',
                wr_is_comment = '0',
                wr_comment = '0',
                wr_comment_reply = '',
                ca_name = '',
                wr_option = '',
                wr_subject = '1',
                wr_content = '{$content_sql}',
                wr_link1 = '',
                wr_link2 = '',
                wr_link1_hit = '0',
                wr_link2_hit = '0',
                wr_hit = '0',
                wr_good = '0',
                wr_nogood = '0',
                mb_id = '',
                wr_password = '',
                wr_name = '{$name_sql}',
                wr_email = '',
                wr_homepage = '',
                wr_datetime = '{$now}',
                wr_file = '0',
                wr_last = '{$now}',
                wr_ip = '{$ip}',
                wr_facebook_user = '',
                wr_twitter_user = ''";

    $ok = sql_query($sql, false);
    if (!$ok) {
        echo '{"ok":false,"message":"등록 중 오류가 발생했습니다."}';
        exit;
    }

    $new_id = function_exists('sql_insert_id') ? sql_insert_id() : 0;
    if ($new_id) {
        sql_query("UPDATE {$table} SET wr_parent = '{$new_id}' WHERE wr_id = '{$new_id}'", false);
    }

    echo '{"ok":true}';
    exit;
}



/* 사연&신청곡 mini 전용 데이터 */
$request_rows = array();
$request_notice_map = array();
if (function_exists('sql_query')) {
    /* 그누보드 공지 글 번호는 게시판 설정의 bo_notice에 저장됩니다. */
    $request_board_table = isset($g5['board_table']) ? $g5['board_table'] : 'g5_board';
    $request_board = sql_fetch("SELECT bo_notice FROM {$request_board_table} WHERE bo_table = 'wapl_memo'");
    if (isset($request_board['bo_notice']) && $request_board['bo_notice'] != '') {
        $request_notice_ids = explode(',', $request_board['bo_notice']);
        foreach ($request_notice_ids as $request_notice_id) {
            $request_notice_id = (int)trim($request_notice_id);
            if ($request_notice_id > 0) $request_notice_map[$request_notice_id] = true;
        }
    }

    $rq = sql_query("SELECT wr_id, wr_name, wr_content, wr_datetime FROM g5_write_wapl_memo WHERE wr_is_comment = 0 ORDER BY wr_num, wr_reply LIMIT 4", false);
    if ($rq) {
        while ($rr = sql_fetch_array($rq)) {
            $rr['is_notice'] = isset($request_notice_map[(int)$rr['wr_id']]);
            $request_rows[] = $rr;
        }
    }
}

/* 미니플레이어 사연 목록만 가볍게 갱신하는 AJAX 응답 */
if (isset($_GET['mini_request_list']) && $_GET['mini_request_list'] == '1') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    if (count($request_rows)) {
        foreach ($request_rows as $rr) {
            echo '<div class="request-item'.(!empty($rr['is_notice']) ? ' request-notice' : '').'">';
            echo '<div class="request-name">'.htmlspecialchars($rr['wr_name'], ENT_QUOTES, 'UTF-8').'</div>';
            echo '<div class="request-content">'.nl2br(htmlspecialchars($rr['wr_content'], ENT_QUOTES, 'UTF-8')).'</div>';
            echo '<div class="request-date"><span class="request-day">'.substr($rr['wr_datetime'], 5, 5).'</span><span class="request-clock">'.substr($rr['wr_datetime'], 11, 5).'</span></div>';
            echo '</div>';
        }
    } else {
        echo '<div class="request-empty">등록된 사연이 없습니다.</div>';
    }
    exit;
}


/* 다시듣기 mini 전용 데이터 */
$recast_rows = array();

function wowMiniCleanAudioUrl($value) {
    return trim(html_entity_decode(strip_tags((string)$value), ENT_QUOTES, 'UTF-8'));
}

function wowMiniIsAudioUrl($value) {
    return preg_match('/\.(mp3|m4a|aac|ogg|oga|wav)(?:$|[?#])/i', (string)$value);
}

if (function_exists('sql_query')) {
    $recast_table = 'g5_write_recast';
    $recast_file_table = isset($g5['board_file_table']) ? $g5['board_file_table'] : 'g5_board_file';

    $rcq = sql_query("SELECT wr_id, wr_1, wr_subject, wr_link1, wr_link2, wr_datetime
                      FROM {$recast_table}
                      WHERE wr_is_comment = 0
                      ORDER BY wr_num, wr_reply
                      LIMIT 5", false);

    if ($rcq) {
        while ($rc = sql_fetch_array($rcq)) {
            $audio_url = '';

            $candidates = array(
                isset($rc['wr_link1']) ? wowMiniCleanAudioUrl($rc['wr_link1']) : '',
                isset($rc['wr_link2']) ? wowMiniCleanAudioUrl($rc['wr_link2']) : ''
            );

            foreach ($candidates as $candidate) {
                if ($candidate != '' && wowMiniIsAudioUrl($candidate)) {
                    $audio_url = $candidate;
                    break;
                }
            }

            if ($audio_url == '') {
                $wr_id_safe = (int)$rc['wr_id'];
                $frq = sql_query("SELECT bf_file, bf_source, bf_type
                                  FROM {$recast_file_table}
                                  WHERE bo_table = 'recast'
                                    AND wr_id = '{$wr_id_safe}'
                                  ORDER BY bf_no", false);
                if ($frq) {
                    while ($fr = sql_fetch_array($frq)) {
                        if (empty($fr['bf_file'])) continue;
                        $source_name = isset($fr['bf_source']) ? $fr['bf_source'] : $fr['bf_file'];
                        $mime_type = isset($fr['bf_type']) ? $fr['bf_type'] : '';

                        if (strpos($mime_type, 'audio/') === 0 || wowMiniIsAudioUrl($source_name)) {
                            $audio_url = '/data/file/recast/' . rawurlencode($fr['bf_file']);
                            break;
                        }
                    }
                }
            }

            /* 예전 글 중 확장자 없는 직접 링크도 listen.php와 동일하게 허용 */
            if ($audio_url == '' && !empty($candidates[0])) {
                $audio_url = $candidates[0];
            }

            $rc['audio_url'] = $audio_url;
            $recast_rows[] = $rc;
        }
    }
}

$current_program = (isset($status["genre"]) && $status["genre"] !== "") ? $status["genre"] : "WOWCCM LIVE";

/* 현재 진행자명: SHOUTcast AIM 값 사용 */
$presenter_name = '';
if ($aim !== '' && strtolower($aim) !== 'musicrush') {
    $presenter_name = $aim;
}

/* 프로그램/진행자 자동 갱신용 AJAX */
if (isset($_GET['mini_program_status']) && $_GET['mini_program_status'] == '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array(
        'program' => $current_program,
        'presenter' => $presenter_name,
        'onair' => $is_onair ? 1 : 0
    ));
    exit;
}
?>

<?php
function wowMiniCaptureInclude($file) {
    if (!file_exists($file)) return '';
    ob_start();
    include($file);
    return ob_get_clean();
}
?>

<!doctype html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title>WOWCCM mini</title>
<style>
*{box-sizing:border-box}
:root{
    --bg:#f4f4f6;
    --card:#fff;
    --text:#18181b;
    --muted:#77777f;
    --line:#e7e7eb;
    --accent:#e65370;
}
html,body{margin:0;padding:0}
body{
    background:#dedee3;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Noto Sans KR","Malgun Gothic",sans-serif;
    color:var(--text);
}
button,input{font:inherit}
.app{
    width:min(100%,430px);
    min-height:100vh;
    margin:auto;
    background:var(--bg);
    box-shadow:0 0 30px rgba(0,0,0,.12);
}
header{
    height:58px;
    padding:0 20px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    background:#fff;
    border-bottom:1px solid var(--line);
}
.logo{font-size:21px;font-weight:900;letter-spacing:-1px}
.logo span{color:var(--accent)}
.live{
    font-size:11px;font-weight:800;color:#fff;
    background:var(--accent);
    padding:5px 9px;border-radius:20px;
}
.live.off{background:#999}
.hero{padding:24px 22px 18px;text-align:center}
.cover-wrap{
    position:relative;
    width:250px;height:250px;
    margin:auto;
}
.cover{
    width:250px;height:250px;
    object-fit:contain;
    border-radius:22px;
    background:#29292e;
    box-shadow:0 15px 32px rgba(0,0,0,.24);
    display:block;
}
.onair-mark{
    position:absolute;left:12px;top:12px;
    padding:6px 9px;
    border-radius:20px;
    background:rgba(0,0,0,.70);
    color:#fff;
    font-size:10px;
    font-weight:900;
    letter-spacing:.5px;
}
.program{
    margin-top:21px;
    font-size:21px;
    line-height:1.3;
    font-weight:850;
    letter-spacing:-.5px;
}
.station{font-size:12px;color:var(--muted);margin-top:5px}
.song{
    margin:20px 0 8px;
    padding:12px 15px;
    background:#fff;
    border-radius:14px;
    text-align:left;
    box-shadow:0 2px 10px rgba(0,0,0,.025);
}
.song-label{
    font-size:10px;font-weight:900;
    color:var(--accent);letter-spacing:.7px;
    margin-bottom:4px;
}
.song iframe{
    display:block;width:100%;height:28px;
    border:0;overflow:hidden;background:transparent;
}
.controls{
    display:flex;
    justify-content:center;
    align-items:center;
    gap:25px;
    margin:18px 0 14px;
}
.ctrl{
    border:0;background:transparent;
    cursor:pointer;color:#333;
    padding:7px;
}
.ctrl:focus,.tab:focus,.play:focus{outline:none;box-shadow:none}
.reload{font-size:23px}
.play{
    width:66px;height:66px;
    border:0;border-radius:50%;
    background:#18181b;color:#fff;
    font-size:25px;line-height:66px;
    padding:0;cursor:pointer;
}
.volume{
    display:flex;align-items:center;
    gap:10px;padding:0 14px;
}
.volume span{font-size:14px}
.volume input{width:100%;accent-color:#222}
.status{
    min-height:18px;
    margin-top:9px;
    font-size:11px;color:#888;
}
.tabs{
    display:grid;
    grid-template-columns:repeat(3,1fr);
    background:#fff;
    border-top:1px solid var(--line);
    border-bottom:1px solid var(--line);
}
.tab{
    padding:15px 4px;
    border:0;border-bottom:2px solid transparent;
    background:#fff;
    font-weight:750;
    font-size:13px;
    color:#666;
    cursor:pointer;
}
.tab.active{
    color:var(--accent);
    border-bottom-color:var(--accent);
}
.panel{padding:20px 22px 35px}
.panel h2{font-size:18px;margin:0 0 7px}
.panel p{font-size:12px;color:#888;margin:0 0 16px;line-height:1.6}
.coming-card{
    padding:18px 16px;border:1px solid #e3e3e7;border-radius:13px;background:#fff;text-align:left;
}
.coming-card strong{display:block;font-size:14px;margin-bottom:6px}
.coming-card span{display:block;font-size:12px;line-height:1.55;color:#888}
.quick{
    display:block;
    width:100%;
    padding:14px 12px;
    margin-bottom:9px;
    border:1px solid #ddd;
    border-radius:11px;
    background:#fff;
    color:#222;
    font-weight:750;
    text-decoration:none;
    text-align:center;
}
.schedule-frame{
    width:100%;height:430px;border:0;
    background:#fff;border-radius:12px;
}
.request-frame{
    width:100%;
    height:520px;
    border:0;
    background:#fff;
    border-radius:12px;
}
.panel-note{
    font-size:11px;
    color:#999;
    margin-top:9px;
    text-align:center;
}

.native-content{
    width:100%;
    overflow:hidden;
    background:#fff;
    border-radius:12px;
    border:1px solid #e7e7eb;
}
.native-content iframe{max-width:100%}
.schedule-native{
    padding:10px 8px;
    min-height:140px;
}
.schedule-native .title_area{
    width:100% !important;
    height:auto !important;
    max-height:none !important;
    overflow:visible !important;
    background:#fff !important;
}
.schedule-native .title_list{padding-left:0 !important;margin:0 !important}
.schedule-native .title_item{
    padding:8px 4px !important;
    border-bottom:1px solid #eee;
    line-height:1.55 !important;
    font-size:12px;
}
.request-list{padding:4px 12px}
.request-item{
    display:block;padding:12px 2px;border-bottom:1px solid #eee;
    color:#222;text-decoration:none;text-align:left;
}
.request-item:last-child{border-bottom:0}
.request-item strong{display:block;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.request-item span{display:block;font-size:11px;color:#999;margin-top:4px}




.request-write{
  display:flex; gap:7px; align-items:stretch; margin:10px 0 14px;
}
.request-write .name{
  width:76px; flex:0 0 76px;
}
.request-write input[type="text"]{
  box-sizing:border-box; height:40px; border:1px solid #dedee5;
  border-radius:9px; padding:0 10px; background:#fff; font-size:13px; outline:none;
}
.request-write .message{flex:1; min-width:0;}
.request-write input:focus{border-color:#999;}
.request-write button{
  flex:0 0 58px; height:40px; border:0; border-radius:9px;
  background:#222; color:#fff; font-weight:700; cursor:pointer;
}
.request-list{border-top:1px solid #ededf1;}
.request-item{
  display:grid; grid-template-columns:72px 1fr 52px; gap:8px;
  align-items:start; padding:11px 3px; border-bottom:1px solid #ededf1;
  font-size:13px; line-height:1.45;
}
.request-name{font-weight:700; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;}
.request-content{word-break:break-word; color:#333;}
.request-date{text-align:right; color:#999; font-size:11px; white-space:nowrap;}
.request-empty{padding:22px 0;text-align:center;color:#999;font-size:13px;}
.request-note{font-size:11px;color:#999;margin-top:7px;}


.schedule-mini{margin-top:10px;border-top:1px solid #ededf1}
.schedule-mini-item{
    display:grid;
    grid-template-columns:58px 1fr;
    gap:10px;
    padding:13px 3px;
    border-bottom:1px solid #ededf1;
    align-items:start;
}
.schedule-mini-time{
    font-size:12px;
    font-weight:800;
    color:#777;
    padding-top:2px;
    white-space:nowrap;
}
.schedule-mini-info{min-width:0}
.schedule-mini-title{
    font-size:13px;
    font-weight:750;
    line-height:1.45;
    color:#222;
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis;
}

.schedule-mini-lwith{
    display:block !important;
    width:100%;
    margin-top:4px;
    color:var(--accent);
    font-size:11px;
    font-weight:800;
    line-height:1.35;
}

.schedule-mini-sub{
    margin-top:3px;
    font-size:11px;
    line-height:1.4;
    color:#999;
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis;
}
.schedule-mini-item.onair{
    margin:0 -8px;
    padding-left:11px;
    padding-right:11px;
    background:#fff5f7;
    border-radius:10px;
    border-bottom-color:transparent;
}
.schedule-mini-item.onair .schedule-mini-time,
.schedule-mini-item.onair .schedule-mini-title{color:var(--accent)}
.schedule-live-badge{
    display:inline-block;
    margin-left:6px;
    padding:2px 5px;
    border-radius:10px;
    background:var(--accent);
    color:#fff;
    font-size:9px;
    font-weight:900;
    vertical-align:1px;
}
.schedule-empty{padding:24px 0;text-align:center;color:#999;font-size:13px}
.schedule-more{
    display:block;
    margin-top:13px;
    width:100%;
    height:40px;
    line-height:38px;
    border:1px solid #dedee5;
    border-radius:9px;
    background:#fff;
    color:#555;
    text-decoration:none;
    text-align:center;
    font-size:12px;
    font-weight:700;
}


#schedule_mini .schedule-mini-info .schedule-mini-with{
    display:block !important;
    width:100% !important;
    clear:both !important;
    float:none !important;
    margin:4px 0 0 0 !important;
    padding:0 !important;
    color:var(--accent) !important;
    font-size:11px !important;
    font-weight:800 !important;
    line-height:1.35 !important;
    white-space:normal !important;
}
#schedule_mini .schedule-live-badge{
    color:#fff !important;
    background:var(--accent) !important;
}


#schedule_mini .schedule-mini-subline{
    display:block !important;
    clear:both !important;
    float:none !important;
    width:100% !important;
    margin:4px 0 0 0 !important;
    padding:0 !important;
    color:var(--accent) !important;
    font-size:11px !important;
    font-weight:400 !important;
    line-height:1.4 !important;
    white-space:normal !important;
}
#schedule_mini .schedule-live-badge{
    display:inline-block !important;
    margin-left:6px !important;
    color:#fff !important;
    background:var(--accent) !important;
    font-weight:900 !important;
}

@media(min-width:431px){
    body{padding:25px 0}
    .app{min-height:780px;border-radius:20px;overflow:hidden}
}

/* ===== fixed15 : WOWCCM mini / MBC mini-inspired visual refresh ===== */
:root{
    --bg:#f7f7f9;
    --card:#ffffff;
    --text:#1e1e22;
    --muted:#8c8c95;
    --line:#ececf0;
    --accent:#e65370;
    --accent-soft:#fff1f4;
}
html,body{background:#ececf0}
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Noto Sans KR","Malgun Gothic",sans-serif}
.app{
    width:min(100%,430px);
    min-height:100vh;
    background:var(--bg);
    box-shadow:0 8px 40px rgba(0,0,0,.10);
}
header{
    height:52px;
    padding:0 18px;
    border-bottom:0;
    background:#fff;
}
.logo{
    font-size:18px;
    font-weight:900;
    letter-spacing:-.8px;
}
.live{
    padding:4px 8px;
    font-size:10px;
    letter-spacing:.3px;
}
.hero{
    padding:18px 18px 17px;
    background:#fff;
}
.cover-wrap{
    width:100%;
    height:auto;
    margin:0;
    position:relative;
}
.cover{
    width:100%;
    height:230px;
    object-fit:contain;
    border-radius:14px;
    background:#f0f0f2;
    box-shadow:none;
}
.onair-mark{
    left:10px;
    top:10px;
    padding:5px 8px;
    font-size:9px;
    background:rgba(24,24,27,.78);
}
.program{
    margin-top:15px;
    font-size:19px;
    line-height:1.35;
    text-align:left;
    font-weight:800;
    letter-spacing:-.45px;
}
.station{
    margin-top:3px;
    text-align:left;
    font-size:11px;
    color:#999;
}
.song{
    margin:13px 0 0;
    padding:0;
    border-radius:0;
    box-shadow:none;
    background:transparent;
}
.song-label{
    margin-bottom:3px;
    font-size:9px;
    letter-spacing:.6px;
}
.song iframe{height:27px}
.controls{
    position:relative;
    margin:10px 0 7px;
    gap:34px;
}
.ctrl{
    width:42px;
    height:42px;
    padding:0;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:20px;
    color:#555;
}
.play{
    width:58px;
    height:58px;
    line-height:58px;
    font-size:22px;
    background:var(--accent);
    box-shadow:0 6px 16px rgba(230,83,112,.24);
}
.ctrl:focus,.tab:focus,.play:focus,
.ctrl:active,.tab:active,.play:active{
    outline:none !important;
    box-shadow:none;
}
.play:focus,.play:active{
    box-shadow:0 6px 16px rgba(230,83,112,.24);
}
.volume{
    gap:9px;
    padding:0 7px;
}
.volume span{font-size:12px}
.volume input{height:3px;accent-color:var(--accent)}
.status{
    min-height:15px;
    margin-top:6px;
    font-size:10px;
    color:#aaa;
}
.tabs{
    position:sticky;
    top:0;
    z-index:5;
    border-top:1px solid var(--line);
    border-bottom:1px solid var(--line);
    background:#fff;
}
.tab{
    padding:14px 3px 12px;
    font-size:12px;
    font-weight:700;
    color:#999;
    border-bottom:3px solid transparent;
}
.tab.active{
    color:var(--accent);
    border-bottom-color:var(--accent);
}
.panel{
    padding:18px 18px 32px;
    background:var(--bg);
}
.panel h2{
    margin:0 0 4px;
    font-size:16px;
    font-weight:800;
    letter-spacing:-.35px;
}
.panel p{
    margin:0 0 13px;
    font-size:11px;
    line-height:1.5;
    color:#999;
}
.request-write{
    gap:6px;
    margin:9px 0 13px;
}
.request-write .name{
    width:68px;
    flex:0 0 68px;
}
.request-write input[type="text"]{
    height:39px;
    border:1px solid #e3e3e8;
    border-radius:8px;
    padding:0 9px;
    font-size:12px;
}
.request-write input:focus{
    border-color:#c9c9d0;
}
.request-write button{
    flex:0 0 54px;
    height:39px;
    border-radius:8px;
    background:var(--accent);
    font-size:12px;
}
.request-list{
    padding:0;
    border-top:1px solid var(--line);
    background:transparent;
}
.request-item{
    grid-template-columns:62px 1fr 48px;
    gap:7px;
    padding:11px 1px;
    border-bottom:1px solid var(--line);
    font-size:12px;
}
.request-name{font-size:12px}
.request-content{font-size:12px;color:#444}
.request-date{font-size:10px;color:#aaa}
.schedule-mini{
    margin-top:5px;
    border-top:1px solid var(--line);
}
.schedule-mini-item{
    grid-template-columns:52px 1fr;
    gap:9px;
    padding:12px 1px;
    border-bottom:1px solid var(--line);
}
.schedule-mini-time{
    font-size:11px;
    font-weight:700;
    color:#999;
}
.schedule-mini-title{
    font-size:12px;
    font-weight:700;
    color:#333;
}
.schedule-mini-item.onair{
    position:relative;
    margin:0 -8px;
    padding:12px 9px;
    border-radius:9px;
    background:var(--accent-soft);
}
.schedule-mini-item.onair .schedule-mini-time,
.schedule-mini-item.onair .schedule-mini-title{
    color:var(--accent);
}
.schedule-live-badge,
#schedule_mini .schedule-live-badge{
    margin-left:5px !important;
    padding:2px 5px !important;
    border-radius:8px !important;
    font-size:8px !important;
    background:var(--accent) !important;
    color:#fff !important;
}
#schedule_mini .schedule-mini-subline{
    margin-top:3px !important;
    color:var(--accent) !important;
    font-size:10px !important;
    font-weight:400 !important;
}
.schedule-more,.quick{
    height:39px;
    line-height:37px;
    margin-top:13px;
    padding:0;
    border:1px solid #e1e1e6;
    border-radius:8px;
    background:#fff;
    color:#666;
    font-size:11px;
    font-weight:700;
}
.coming-card{
    padding:16px 14px;
    border:1px solid var(--line);
    border-radius:10px;
}
@media(min-width:431px){
    body{padding:18px 0}
    .app{min-height:760px;border-radius:16px;overflow:hidden}
}


/* ===== fixed16 : stronger mini-style / WOWCCM orange ===== */
:root{--accent:#f58220;--accent-deep:#ee6f0b;--accent-soft:#fff4e9;--bg:#f5f5f6;--card:#fff;--text:#202024;--muted:#909097;--line:#e9e9ed}
html,body{background:#e9e9ec}
.app{background:#fff}
header{height:50px;padding:0 17px;background:#fff;border-bottom:1px solid #f0f0f2}
.logo{font-size:17px}.logo span{color:var(--accent)}
.live{background:var(--accent);border-radius:4px;padding:4px 7px}
.hero{padding:0 0 16px;background:#fff}
.cover-wrap{width:100%;overflow:hidden;background:#eee}
.cover{width:100%;height:250px;border-radius:0;object-fit:contain;background:#efeff1}
.onair-mark{top:12px;left:14px;border-radius:4px;padding:5px 7px;background:var(--accent)}
.program{margin:16px 18px 0;font-size:20px;font-weight:850;text-align:left}
.station{margin:3px 18px 0;font-size:11px;text-align:left}
.song{margin:13px 18px 0;padding:10px 12px;border:1px solid #eeeeef;border-radius:7px;background:#fafafa}
.song-label{color:var(--accent);font-size:9px;margin-bottom:2px}
.controls{margin:13px 18px 6px;justify-content:center;gap:30px}
.play{width:60px;height:60px;line-height:60px;border-radius:50%;background:var(--accent);box-shadow:none}
.play:hover{background:var(--accent-deep)}.play:focus,.play:active{box-shadow:none}
.ctrl{width:44px;height:44px;color:#555}
.volume{margin:0 18px;padding:0}.volume input{accent-color:var(--accent)}
.status{margin:6px 18px 0;text-align:center}
.tabs{position:relative;top:auto;border-top:8px solid var(--bg);border-bottom:1px solid var(--line)}
.tab{padding:14px 2px 11px;font-size:12px;color:#8d8d94;border-bottom-width:3px}
.tab.active{color:var(--accent);border-bottom-color:var(--accent)}
.panel{padding:17px 18px 32px;background:#fff}.panel h2{font-size:16px}.panel p{color:#999}
.request-write input[type="text"]{background:#f8f8f9;border-color:#e8e8eb}
.request-write button{background:var(--accent)}.request-write button:hover{background:var(--accent-deep)}
.request-list{border-top-color:#ededf0}.request-item{border-bottom-color:#ededf0}
.schedule-mini{border-top-color:#ededf0}.schedule-mini-item{border-bottom-color:#ededf0}
.schedule-mini-item.onair{background:var(--accent-soft)}
.schedule-mini-item.onair .schedule-mini-time,.schedule-mini-item.onair .schedule-mini-title{color:var(--accent)}
#schedule_mini .schedule-mini-subline{color:var(--accent)!important}
.schedule-live-badge,#schedule_mini .schedule-live-badge{background:var(--accent)!important}
.schedule-more,.quick{color:var(--accent);border-color:#f1c59f;background:#fff}
@media(min-width:431px){body{padding:18px 0}.app{border-radius:12px;overflow:hidden;box-shadow:0 8px 32px rgba(0,0,0,.12)}}


/* ===== fixed17 : official WOWCCM logo orange ===== */
:root{
    --accent:#E95017;
    --accent-deep:#D94310;
    --accent-soft:#FFF0EA;
}


/* ===== fixed18 : refined mini-style header & controls ===== */
header{
    height:58px;
    padding:0 18px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    background:rgba(255,255,255,.97);
    border-bottom:1px solid #ededf0;
}
.logo{
    display:flex;
    align-items:baseline;
    gap:2px;
    font-size:19px;
    font-weight:900;
    letter-spacing:-1px;
    color:#252529;
}
.logo span{color:var(--accent)}
.logo small{
    margin-left:3px;
    font-size:9px !important;
    font-weight:800 !important;
    letter-spacing:.2px;
    color:#aaa !important;
    text-transform:uppercase;
}
.live{
    display:flex;
    align-items:center;
    justify-content:center;
    min-width:54px;
    height:24px;
    padding:0 8px;
    border-radius:12px;
    background:var(--accent);
    color:#fff;
    font-size:9px;
    font-weight:900;
    letter-spacing:.45px;
}
.live.off{background:#aaa}
.cover-wrap{position:relative}
.cover-wrap:after{
    content:"";
    position:absolute;
    left:0;right:0;bottom:0;
    height:42px;
    pointer-events:none;
    background:linear-gradient(to bottom,rgba(255,255,255,0),rgba(255,255,255,.16));
}
.onair-mark{
    z-index:2;
    border-radius:12px;
    padding:5px 9px;
    box-shadow:0 2px 8px rgba(0,0,0,.12);
    letter-spacing:.35px;
}
.program{
    font-size:21px;
    letter-spacing:-.65px;
}
.controls{
    height:72px;
    margin:10px 18px 3px;
    gap:35px;
}
.ctrl.icon-btn{
    width:44px;
    height:44px;
    border:0;
    border-radius:50%;
    background:transparent;
    color:#4b4b50;
    transition:background .15s ease,color .15s ease,transform .15s ease;
}
.ctrl.icon-btn:hover{
    background:#f5f5f6;
    color:var(--accent);
}
.ctrl.icon-btn:active{transform:scale(.94)}
.ctrl.icon-btn svg{
    width:23px;
    height:23px;
    fill:none;
    stroke:currentColor;
    stroke-width:1.8;
    stroke-linecap:round;
    stroke-linejoin:round;
}
.play{
    position:relative;
    display:flex;
    align-items:center;
    justify-content:center;
    width:62px;
    height:62px;
    padding:0;
    border:0;
    border-radius:50%;
    background:var(--accent);
    color:#fff;
    box-shadow:0 7px 18px rgba(233,80,23,.25);
    transition:transform .15s ease,background .15s ease;
}
.play:hover{background:var(--accent-deep)}
.play:active{transform:scale(.96)}
.play:focus,.play:active{box-shadow:0 7px 18px rgba(233,80,23,.25)}
.play-icon{
    display:block;
    width:0;
    height:0;
    margin-left:4px;
    border-top:9px solid transparent;
    border-bottom:9px solid transparent;
    border-left:14px solid #fff;
}
.play.is-playing .play-icon{
    width:14px;
    height:18px;
    margin-left:0;
    border:0;
    background:linear-gradient(to right,#fff 0,#fff 5px,transparent 5px,transparent 9px,#fff 9px,#fff 14px);
}
.volume{
    max-width:270px;
    margin:0 auto;
    gap:9px;
}
.vol-icon{
    width:15px;
    height:15px;
    flex:0 0 15px;
    fill:none;
    stroke:#9a9aa0;
    stroke-width:1.8;
    stroke-linecap:round;
    stroke-linejoin:round;
}
.volume input{
    appearance:none;
    -webkit-appearance:none;
    height:3px;
    border-radius:3px;
    background:#dedee2;
}
.volume input::-webkit-slider-thumb{
    -webkit-appearance:none;
    width:12px;
    height:12px;
    border-radius:50%;
    background:var(--accent);
    border:2px solid #fff;
    box-shadow:0 1px 4px rgba(0,0,0,.18);
}
.volume input::-moz-range-thumb{
    width:10px;
    height:10px;
    border-radius:50%;
    background:var(--accent);
    border:2px solid #fff;
}
.status{
    margin-top:8px;
    font-size:10px;
}
.tabs{
    margin-top:12px;
    border-top:8px solid #f5f5f6;
}


/* ===== fixed19 : compact MBC-mini-like player strip ===== */
.hero{
    padding-bottom:10px;
}
.program{
    margin:11px 18px 0;
    font-size:17px;
    line-height:1.25;
}
.station{
    margin:1px 18px 0;
    font-size:9px;
    line-height:1.25;
}
.song{
    margin:8px 18px 0;
    padding:6px 9px;
    min-height:0;
    border-radius:6px;
}
.song-label{
    margin-bottom:0;
    font-size:8px;
    line-height:1.1;
}
.song iframe{
    height:22px;
}
.controls{
    height:54px;
    margin:5px 18px 0;
    gap:31px;
}
.ctrl.icon-btn{
    width:36px;
    height:36px;
}
.ctrl.icon-btn svg{
    width:20px;
    height:20px;
}
.play{
    width:48px;
    height:48px;
    box-shadow:0 4px 12px rgba(233,80,23,.20);
}
.play:focus,.play:active{
    box-shadow:0 4px 12px rgba(233,80,23,.20);
}
.play-icon{
    border-top-width:7px;
    border-bottom-width:7px;
    border-left-width:11px;
}
.play.is-playing .play-icon{
    width:12px;
    height:15px;
    background:linear-gradient(to right,#fff 0,#fff 4px,transparent 4px,transparent 8px,#fff 8px,#fff 12px);
}
.volume{
    max-width:230px;
    margin:1px auto 0;
    gap:7px;
}
.vol-icon{
    width:13px;
    height:13px;
    flex-basis:13px;
}
.status{
    min-height:12px;
    margin:4px 18px 0;
    font-size:9px;
    line-height:1.2;
}
.tabs{
    margin-top:7px;
}


/* ===== fixed20 : program + song + playback in one compact row ===== */
.mini-player-row{
    display:flex;
    align-items:center;
    gap:10px;
    padding:10px 16px 5px;
}
.mini-player-meta{
    flex:1 1 auto;
    min-width:0;
}
.mini-player-row .program{
    margin:0;
    overflow:hidden;
    white-space:nowrap;
    text-overflow:ellipsis;
    font-size:15px;
    line-height:1.25;
    font-weight:800;
}
.mini-player-row .song{
    margin:2px 0 0;
    padding:0;
    border:0;
    background:transparent;
    display:flex;
    align-items:center;
    gap:6px;
    min-width:0;
}
.mini-player-row .song-label{
    flex:0 0 auto;
    margin:0;
    font-size:7px;
    line-height:1;
    color:var(--accent);
}
.mini-player-row .song iframe{
    flex:1 1 auto;
    min-width:0;
    height:20px;
}
.mini-player-actions{
    flex:0 0 auto;
    display:flex;
    align-items:center;
    gap:6px;
}
.mini-player-actions .ctrl.icon-btn{
    width:30px;
    height:30px;
}
.mini-player-actions .ctrl.icon-btn svg{
    width:17px;
    height:17px;
}
.mini-player-actions .play{
    width:42px;
    height:42px;
    box-shadow:0 3px 10px rgba(233,80,23,.18);
}
.mini-player-actions .play:focus,
.mini-player-actions .play:active{
    box-shadow:0 3px 10px rgba(233,80,23,.18);
}
.mini-player-actions .play-icon{
    border-top-width:6px;
    border-bottom-width:6px;
    border-left-width:10px;
}
.mini-player-actions .play.is-playing .play-icon{
    width:11px;
    height:14px;
    background:linear-gradient(to right,#fff 0,#fff 4px,transparent 4px,transparent 7px,#fff 7px,#fff 11px);
}
.compact-volume{
    max-width:none;
    margin:0 17px;
    padding:1px 0 3px;
    gap:7px;
}
.compact-volume input{
    flex:1 1 auto;
}
.mini-mute{
    flex:0 0 22px;
    width:22px;
    height:22px;
    padding:0;
    border:0;
    background:transparent;
    display:flex;
    align-items:center;
    justify-content:center;
}
.mini-mute .vol-icon{
    width:14px;
    height:14px;
}
.hero .status{
    margin:2px 17px 0;
}
.hero{
    padding-bottom:7px;
}
.tabs{
    margin-top:4px;
}


/* ===== fixed21 : current song above / play left + volume right ===== */
.simple-now-playing{
    padding:9px 17px 2px;
}
.simple-now-playing .song{
    margin:0;
    padding:0;
    border:0;
    background:transparent;
}
.simple-now-playing .song-label{
    margin:0 0 1px;
    font-size:7px;
    line-height:1;
    color:var(--accent);
}
.simple-now-playing .song iframe{
    width:100%;
    height:22px;
}
.simple-control-row{
    display:flex;
    align-items:center;
    gap:12px;
    padding:3px 17px 5px;
}
.simple-control-row .play{
    flex:0 0 42px;
    width:42px;
    height:42px;
    box-shadow:0 3px 10px rgba(233,80,23,.18);
}
.simple-control-row .play:focus,
.simple-control-row .play:active{
    box-shadow:0 3px 10px rgba(233,80,23,.18);
}
.simple-control-row .play-icon{
    border-top-width:6px;
    border-bottom-width:6px;
    border-left-width:10px;
}
.simple-control-row .play.is-playing .play-icon{
    width:11px;
    height:14px;
    background:linear-gradient(to right,#fff 0,#fff 4px,transparent 4px,transparent 7px,#fff 7px,#fff 11px);
}
.simple-volume{
    flex:1 1 auto;
    max-width:none;
    margin:0;
    padding:0;
    gap:7px;
}
.simple-volume input{
    flex:1 1 auto;
}
.simple-volume .mini-mute{
    flex:0 0 22px;
}
.hero .status{
    margin:1px 17px 0;
}
.hero{
    padding-bottom:6px;
}
.tabs{
    margin-top:3px;
}


/* ===== fixed22 : balanced controls + mobile-friendly volume ===== */
.simple-control-row{
    justify-content:center;
    gap:18px;
    padding:4px 17px 6px;
}

/* 재생 버튼을 중앙 쪽으로 조금 이동 */
.simple-control-row .play{
    margin-left:34px;
    flex:0 0 44px;
    width:44px;
    height:44px;
}

/* 볼륨 영역은 지나치게 길지 않게 */
.simple-volume{
    flex:0 1 190px;
    width:190px;
    max-width:190px;
}

/* 실제 터치 영역은 충분히 크게 유지 */
.simple-volume input{
    flex:1 1 auto;
    height:28px;
    margin:0;
    cursor:pointer;
    background:transparent;
}

/* 보이는 트랙은 5px로 키움 */
.simple-volume input::-webkit-slider-runnable-track{
    height:5px;
    border-radius:5px;
    background:#dedee2;
}
.simple-volume input::-moz-range-track{
    height:5px;
    border-radius:5px;
    background:#dedee2;
}

/* 모바일에서 잡기 쉬운 20px 손잡이 */
.simple-volume input::-webkit-slider-thumb{
    -webkit-appearance:none;
    width:20px;
    height:20px;
    margin-top:-7.5px;
    border-radius:50%;
    background:var(--accent);
    border:3px solid #fff;
    box-shadow:0 1px 5px rgba(0,0,0,.22);
}
.simple-volume input::-moz-range-thumb{
    width:16px;
    height:16px;
    border-radius:50%;
    background:var(--accent);
    border:3px solid #fff;
    box-shadow:0 1px 5px rgba(0,0,0,.22);
}
.simple-volume .vol-icon{
    width:16px;
    height:16px;
    flex-basis:16px;
}
.simple-volume .mini-mute{
    width:28px;
    height:32px;
    flex-basis:28px;
}
@media(max-width:360px){
    .simple-control-row{gap:12px}
    .simple-control-row .play{margin-left:18px}
    .simple-volume{flex-basis:170px;width:170px;max-width:170px}
}


/* ===== fixed23 : rebalance play/volume + orange filled range ===== */
.simple-control-row{
    justify-content:center;
    gap:14px;
    padding:4px 14px 6px;
}
.simple-control-row .play{
    margin-left:8px;
    flex:0 0 44px;
    width:44px;
    height:44px;
}
.simple-volume{
    flex:0 1 235px;
    width:235px;
    max-width:235px;
}
.simple-volume input{
    --volume-fill:80%;
    height:30px;
    background:transparent;
}
.simple-volume input::-webkit-slider-runnable-track{
    height:6px;
    border-radius:6px;
    background:linear-gradient(
        to right,
        #F8B79F 0%,
        #F8B79F var(--volume-fill),
        #dedee2 var(--volume-fill),
        #dedee2 100%
    );
}
.simple-volume input::-moz-range-track{
    height:6px;
    border-radius:6px;
    background:#dedee2;
}
.simple-volume input::-moz-range-progress{
    height:6px;
    border-radius:6px;
    background:#F8B79F;
}
.simple-volume input::-webkit-slider-thumb{
    width:20px;
    height:20px;
    margin-top:-7px;
}
.simple-volume .mini-mute{
    flex:0 0 26px;
    width:26px;
}
@media(max-width:360px){
    .simple-control-row{gap:10px;padding-left:10px;padding-right:10px}
    .simple-control-row .play{margin-left:2px}
    .simple-volume{flex:0 1 215px;width:215px;max-width:215px}
}


/* ===== fixed24 : play button slightly left ===== */
.simple-control-row .play{
    margin-left:-4px;
}
@media(max-width:360px){
    .simple-control-row .play{
        margin-left:-6px;
    }
}


/* ===== fixed25 : current program title above current song ===== */
.current-program-name{
    margin:10px 17px 0;
    overflow:hidden;
    white-space:nowrap;
    text-overflow:ellipsis;
    font-size:16px;
    line-height:1.3;
    font-weight:800;
    color:#222;
}
.simple-now-playing{
    padding-top:5px;
}


/* ===== fixed27 : force program title into the visible NOW PLAYING block ===== */
.simple-now-playing .current-program-name{
    display:block !important;
    width:100% !important;
    min-height:24px !important;
    margin:0 0 5px 0 !important;
    padding:0 !important;
    overflow:hidden;
    white-space:nowrap;
    text-overflow:ellipsis;
    text-align:left !important;
    font-size:17px !important;
    line-height:24px !important;
    font-weight:800 !important;
    color:#222 !important;
    visibility:visible !important;
    opacity:1 !important;
}
.simple-now-playing{
    padding:9px 17px 2px !important;
}


/* ===== fixed28 : visible program line + NOW PLAYING inline with song ===== */
.simple-now-playing{
    display:block !important;
    padding:9px 17px 3px !important;
}
.simple-now-playing .current-program-name{
    display:block !important;
    position:relative !important;
    height:auto !important;
    min-height:26px !important;
    margin:0 0 4px 0 !important;
    padding:0 !important;
    font-size:17px !important;
    line-height:26px !important;
    font-weight:800 !important;
    color:#222 !important;
}
.simple-now-playing .song{
    display:flex !important;
    flex-direction:row !important;
    align-items:center !important;
    width:100% !important;
    min-height:24px !important;
    margin:0 !important;
    padding:0 !important;
    gap:8px !important;
}
.simple-now-playing .song-label{
    display:block !important;
    flex:0 0 auto !important;
    margin:0 !important;
    padding:0 !important;
    white-space:nowrap !important;
    font-size:8px !important;
    line-height:22px !important;
    font-weight:700 !important;
    color:var(--accent) !important;
}
.simple-now-playing .song iframe{
    display:block !important;
    flex:1 1 auto !important;
    width:auto !important;
    min-width:0 !important;
    height:22px !important;
    margin:0 !important;
}


/* ===== fixed29 : legacy genre parser + NOW PLAYING/song guaranteed inline ===== */
.simple-now-playing .song{
    display:flex !important;
    flex-wrap:nowrap !important;
    align-items:center !important;
}
.simple-now-playing .song-label{
    flex:0 0 auto !important;
    width:auto !important;
    white-space:nowrap !important;
}
.simple-now-playing .song iframe{
    flex:1 1 0 !important;
    width:1% !important;
    min-width:0 !important;
    height:22px !important;
}


/* ===== fixed31 : keep fixed29 song display intact, enlarge program title only ===== */
.simple-now-playing .current-program-name{
    font-size:20px !important;
    line-height:29px !important;
    min-height:29px !important;
}


/* ===== fixed36 : lighter program title + song title only ===== */
.simple-now-playing .current-program-name{
    font-size:18px !important;
    line-height:27px !important;
    min-height:27px !important;
    font-weight:600 !important;
    margin-bottom:3px !important;
}
.simple-now-playing .song{
    gap:0 !important;
}

/* fixed47 : 진행자명 표시 */
.simple-now-playing .current-presenter-name{
    display:block;
    min-height:18px;
    margin:-1px 0 3px 0;
    overflow:hidden;
    white-space:nowrap;
    text-overflow:ellipsis;
    text-align:left;
    font-size:12px;
    line-height:18px;
    font-weight:500;
    color:#888;
}
.simple-now-playing .current-presenter-name:empty{display:none;}


/* ===== fixed37 : softer song tone / play further left / cleaner request tab ===== */
.simple-control-row .play{
    margin-left:-18px !important;
}

/* 사연&신청곡 하단의 반복 안내 문구 제거 */
#request_panel .request-note,
#request_panel .request-help,
#request_panel .request-footer,
#request_panel .panel-note,
#request_panel .help-text,
#request_panel .guide-text{
    display:none !important;
}


/* ===== fixed38 : global modern font + volume bar left ===== */
html, body,
button, input, textarea, select,
.player, .hero, .tabs, .panel,
.request-write, .request-list,
.schedule-mini, .schedule-mini *{
    font-family:-apple-system,BlinkMacSystemFont,"Apple SD Gothic Neo","Noto Sans KR","Pretendard","Malgun Gothic","맑은 고딕",Arial,sans-serif !important;
}

/* 재생 버튼 위치는 fixed37 그대로, 볼륨 영역만 왼쪽으로 */
.simple-volume{
    position:relative;
    left:-14px;
}


/* ===== fixed39 : volume right + remove tab panel headings/descriptions ===== */
.simple-volume{
    position:relative;
    left:14px !important;
}

/* 탭을 눌렀을 때 반복되는 패널 제목/설명 제거 */
#request_panel .panel-title,
#request_panel .panel-desc,
#chat_panel .panel-title,
#chat_panel .panel-desc,
#schedule_panel .panel-title,
#schedule_panel .panel-desc,
.panel .panel-title,
.panel .panel-desc{
    display:none !important;
}


/* ===== fixed40 : clean tab content headers + larger post text ===== */

/* 탭 안쪽의 반복 제목/설명 영역 전체 제거 */
.panel-head,
.panel-header,
.panel-heading,
.panel-intro,
.panel-title,
.panel-desc,
.request-head,
.request-header,
.chat-head,
.chat-header,
.schedule-head,
.schedule-header,
#request_panel > h1, #request_panel > h2, #request_panel > h3, #request_panel > h4,
#chat_panel > h1, #chat_panel > h2, #chat_panel > h3, #chat_panel > h4,
#schedule_panel > h1, #schedule_panel > h2, #schedule_panel > h3, #schedule_panel > h4{
    display:none !important;
}

/* 사연/신청곡 게시물: MBC mini처럼 한 단계 크게, 읽기 편하게 */
.request-list,
.request-list .item,
.request-list .request-item,
.request-list li,
.request-list .name,
.request-list .content,
.request-list .message,
.request-list .text,
.request-list .date,
.request-list .time{
    font-family:-apple-system,BlinkMacSystemFont,"Apple SD Gothic Neo","Noto Sans KR","Pretendard","Malgun Gothic","맑은 고딕",Arial,sans-serif !important;
}
.request-list .item,
.request-list .request-item,
.request-list li{
    font-size:14px !important;
    line-height:1.5 !important;
}
.request-list .name{
    font-size:13px !important;
    font-weight:600 !important;
}
.request-list .content,
.request-list .message,
.request-list .text{
    font-size:14px !important;
    line-height:1.5 !important;
}
.request-list .date,
.request-list .time{
    font-size:11px !important;
}


/* ===== fixed41 : remove repeated tab content text + truly enlarge request posts ===== */
.request-item{
    font-size:15px !important;
    line-height:1.55 !important;
    padding-top:13px !important;
    padding-bottom:13px !important;
}
.request-name{
    font-size:14px !important;
    line-height:1.5 !important;
    font-weight:600 !important;
}
.request-content{
    font-size:15px !important;
    line-height:1.55 !important;
    color:#444 !important;
}
.request-date{
    font-size:11px !important;
    line-height:1.5 !important;
}


/* ===== fixed42 : more breathing room between song and controls ===== */
.simple-control-row{
    margin-top:10px !important;
}


/* ===== fixed43 : 다시듣기 탭 ===== */
.recast-list{
    border-top:1px solid #ededf0;
}
.recast-item{
    display:grid;
    grid-template-columns:minmax(0,1fr) auto 38px;
    align-items:center;
    gap:10px;
    min-height:58px;
    padding:8px 2px;
    border-bottom:1px solid #ededf0;
}
.recast-meta{min-width:0;}
.recast-program{
    font-size:14px;
    line-height:1.35;
    font-weight:600;
    color:#333;
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis;
}
.recast-date{
    margin-top:3px;
    font-size:12px;
    line-height:1.35;
    color:#999;
    white-space:nowrap;
}
.recast-play{
    width:34px;
    height:34px;
    padding:0;
    border:0;
    border-radius:50%;
    background:#f5f5f6;
    color:#555;
    display:flex;
    align-items:center;
    justify-content:center;
    cursor:pointer;
}
.recast-play:hover,
.recast-play.is-playing{
    background:var(--accent-soft);
    color:var(--accent);
}
.recast-play .recast-icon{
    display:block;
    width:0;
    height:0;
    margin-left:2px;
    border-top:6px solid transparent;
    border-bottom:6px solid transparent;
    border-left:9px solid currentColor;
}
.recast-play.is-playing .recast-icon{
    width:10px;
    height:12px;
    margin-left:0;
    border:0;
    background:linear-gradient(to right,currentColor 0,currentColor 3px,transparent 3px,transparent 7px,currentColor 7px,currentColor 10px);
}
.recast-empty{
    padding:24px 0;
    text-align:center;
    color:#999;
    font-size:13px;
}


/* ===== fixed44 : 운영 안정성/사용성 보강 ===== */
.recast-now{
    display:none;
    margin-top:4px;
    font-size:11px;
    line-height:1.2;
    font-weight:600;
    color:#E95017;
}
.recast-item.is-playing .recast-now{display:block;}
.recast-item.is-playing .recast-program{color:#E95017;}
.recast-all{
    padding-top:12px;
    text-align:right;
}
.recast-all a{
    font-size:12px;
    font-weight:600;
    color:#777;
    text-decoration:none;
}
.recast-all a:hover{color:#E95017;}


/* 프로그램 이미지 영역: 불필요한 회색 상하 여백 최소화 */
.cover-wrap{
    height:auto !important;
    aspect-ratio:227 / 113;
    overflow:hidden !important;
    background:#f3f3f3;
}
.cover-wrap .cover,
.cover{
    width:100% !important;
    height:100% !important;
    object-fit:cover !important;
    display:block !important;
}


/* fixed46 : 현재 진행자 이미지를 mini 전용 dj5.php로 분리 */
.cover-frame{
    display:block !important;
    width:100% !important;
    height:100% !important;
    border:0 !important;
    margin:0 !important;
    padding:0 !important;
    background:#efeff1;
}


/* ===== schedule font size restore ===== */
#schedule_mini .schedule-mini-time{
    font-size:13px !important;
}
#schedule_mini .schedule-mini-title{
    font-size:14px !important;
    line-height:1.5 !important;
}
#schedule_mini .schedule-mini-subline{
    font-size:12px !important;
    line-height:1.45 !important;
}
#schedule_mini .schedule-live-badge{
    font-size:9px !important;
}

/* ===== fixed : three tab content rows same geometry ===== */
/* 사연&신청곡 / 다시듣기 / 방송시간표의 가로폭과 행 높이, 구분선 위치를 동일하게 맞춤 */
.request-list,
.recast-list,
#schedule_mini.schedule-mini{
    width:100% !important;
    margin:10px 0 0 0 !important;
    padding:0 !important;
    box-sizing:border-box !important;
    border-top:1px solid #ededf1 !important;
}
.request-item,
.recast-item,
#schedule_mini .schedule-mini-item{
    width:100% !important;
    min-height:64px !important;
    margin:0 !important;
    padding:10px 3px !important;
    box-sizing:border-box !important;
    border-bottom:1px solid #ededf1 !important;
    border-radius:0 !important;
}
/* 사연은 글 줄 수만큼만 높아지게 하여 한 줄/두 줄 모두 아래 여백을 10px로 통일 */
.request-item{
    min-height:0 !important;
}
.request-item.request-notice{
    background:#f2e7e1 !important;
}
/* 날짜와 시간을 두 줄로 나누어 게시글 영역을 넓게 확보 */
.request-item{
    grid-template-columns:62px minmax(0,1fr) 42px !important;
    align-items:baseline !important;
}
.request-content{
    min-width:0 !important;
}
.request-date{
    display:flex !important;
    flex-direction:column !important;
    align-items:center !important;
    justify-content:center !important;
    gap:0 !important;
    width:42px !important;
    align-self:center !important;
    overflow:hidden !important;
    white-space:nowrap !important;
    text-align:center !important;
    line-height:.88 !important;
    letter-spacing:0 !important;
    font-variant-numeric:tabular-nums;
}
.request-day,
.request-clock{
    display:block;
    width:100%;
    line-height:.88 !important;
    text-align:center;
}
.request-clock{
    margin-top:-1px;
}
/* ON AIR 행도 다른 행과 같은 외곽 크기를 유지 */
#schedule_mini .schedule-mini-item.onair{
    margin:0 !important;
    padding:10px 3px !important;
    min-height:64px !important;
    border-radius:0 !important;
}
/* 사연 글쓰기 영역도 같은 가로 기준선에 맞춤 */
.request-write{
    width:100% !important;
    box-sizing:border-box !important;
    margin:10px 0 14px !important;
}

/* ===== fixed : tab height / separator alignment ===== */
.tabs{
    height:44px !important;
    min-height:44px !important;
    align-items:stretch !important;
    border-bottom:1px solid var(--line) !important;
}
.tab{
    position:relative !important;
    height:43px !important;
    min-height:43px !important;
    padding:0 3px !important;
    display:flex !important;
    align-items:center !important;
    justify-content:center !important;
    border-bottom:0 !important;
    line-height:1 !important;
}
.tab::after{
    content:"";
    position:absolute;
    left:0;
    right:0;
    bottom:-1px;
    height:3px;
    background:transparent;
}
.tab.active::after{
    background:var(--accent);
}
.panel{
    border-top:0 !important;
}

/* ===== fixed : schedule rows adapt to one/two lines ===== */
/* 시간표만: 한 줄 편성은 짧게, WITH/진행자 등 두 번째 줄이 있으면 넓게 */
#schedule_mini .schedule-mini-item.single-line,
#schedule_mini .schedule-mini-item.single-line.onair{
    min-height:48px !important;
    padding:7px 3px !important;
}
#schedule_mini .schedule-mini-item.has-sub,
#schedule_mini .schedule-mini-item.has-sub.onair{
    min-height:64px !important;
    padding:10px 3px !important;
}

/* ===== only fix : single-line schedule row vertical centering ===== */
#schedule_mini .schedule-mini-item.single-line,
#schedule_mini .schedule-mini-item.single-line.onair{
    align-items:center !important;
}
#schedule_mini .schedule-mini-item.single-line .schedule-mini-time,
#schedule_mini .schedule-mini-item.single-line .schedule-mini-title{
    padding-top:0 !important;
    margin-top:0 !important;
    margin-bottom:0 !important;
    line-height:1.4 !important;
}


/* ===== requested : tab label only ===== */
.tabs .tab{
    font-size:14px !important;
}


/* ===== 사연 새 디자인 + 답글·공지·공감·이전 글 (와플 플레이어 v2.4.0과 같은 모양) ===== */
#request_list .wq-item{padding:11px 3px;border-bottom:1px solid #ededf1;font-size:14px;line-height:1.5;text-align:left}
#request_list .wq-head{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:3px}
#request_list .wq-name{min-width:0;font-weight:700;color:#222;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#request_list .wq-date{flex-shrink:0;font-size:11px;color:#77727A;font-variant-numeric:tabular-nums}
#request_list .wq-content{color:#333;white-space:pre-line;word-break:break-word}
#request_list .wq-notice{margin:8px 0;padding:11px 12px;border-bottom:0;border-radius:10px;background:#F8F2EE}
#request_list .wq-badge{display:inline-flex;align-items:center;height:20px;padding:0 7px;border-radius:5px;background:#EF5A24;color:#fff;font-size:11px;font-weight:700}
#request_list .wq-reply{margin:8px 0 0 12px;padding:9px 11px;border-radius:10px;background:#FFF5F0}
#request_list .wq-reply-name{font-weight:700;color:#C9410F}
#request_list .wq-more{display:block;width:100%;height:38px;margin:12px 0 4px;border:1px solid #e4e4e8;border-radius:19px;background:#fff;color:#555;font-size:13px;font-weight:600;cursor:pointer}
#request_list .wq-more:hover{border-color:#E95017;color:#E95017}
#request_list .wq-more:disabled{color:#aaa;cursor:default}
#request_list .wq-end{padding:14px 0 6px;text-align:center;font-size:12px;color:#aaa}
</style>
<link rel="stylesheet" href="/renew/css/react.css">
</head>
<body>
<div class="app">
<header>
    <a class="logo" href="/" aria-label="와우씨씨엠 홈"><img src="/image/main/wowccm_logo.jpg" alt="WOWCCM" style="display:block;height:26px;width:auto"></a>
    <div class="live <?php echo $is_onair ? '' : 'off'; ?>">
        <?php echo $is_onair ? '● LIVE' : 'OFF AIR'; ?>
    </div>
</header>

<section class="hero">
    <div class="cover-wrap">
        <iframe class="cover cover-frame"
                src="/wowcast/dj5.php"
                scrolling="no"
                frameborder="0"
                title="현재 방송 진행자 이미지"></iframe>
        <?php if ($is_onair) { ?>
        <div class="onair-mark">ON AIR</div>
        <?php } ?>
    </div>

    <div class="simple-now-playing">
        <div class="current-program-name" id="currentProgramName"><?php echo htmlspecialchars($current_program, ENT_QUOTES, 'UTF-8'); ?></div>
        <div class="song">
            
            <iframe src="/daeil/music5.php" scrolling="no" frameborder="0" title="현재곡"></iframe>
        </div>
    </div>

    <div class="simple-control-row">
        <button class="play" id="playBtn" type="button" aria-label="재생">
            <span class="play-icon" aria-hidden="true"></span>
        </button>

        <div class="volume simple-volume">
            <svg class="vol-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 5 6.8 9H3v6h3.8L11 19V5Z"/><path d="M15 10a3 3 0 0 1 0 4"/></svg>
            <input id="volume" type="range" min="0" max="100" value="80" aria-label="볼륨">
            <button class="mini-mute" type="button" id="muteBtn" aria-label="음소거">
                <svg class="vol-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 5 6.8 9H3v6h3.8L11 19V5Z"/><path d="M15 9.5a4 4 0 0 1 0 5"/><path d="M17.5 7a7 7 0 0 1 0 10"/></svg>
            </button>
        </div>
    </div>
    <div class="status" id="playStatus">재생 버튼을 눌러 방송을 들어보세요.</div>

    <audio id="radio" preload="none">
        <source src="<?php echo htmlspecialchars($stream_url, ENT_QUOTES, 'UTF-8'); ?>">
    </audio>
    <audio id="recastAudio" preload="none"></audio>
</section>

<nav class="tabs">
    <button class="tab active" type="button" data-panel="request">사연&amp;신청곡</button>
    <button class="tab" type="button" data-panel="recast">다시듣기</button>
    <button class="tab" type="button" data-panel="schedule">방송시간표</button>
</nav>

<main class="panel" id="panel">
    
    <div class="request-write" id="mini_request_write">
        <input class="name" type="text" id="mini_wr_name" maxlength="5" placeholder="이름">
        <input class="message" type="text" id="mini_wr_content" placeholder="사연 또는 신청곡을 입력해 주세요">
        <button type="button" id="mini_request_submit">등록</button>
    </div>
    
    <div class="request-list" id="request_list">
    <?php if (count($request_rows)) { ?>
        <?php foreach ($request_rows as $rr) { ?>
        <div class="request-item<?php echo !empty($rr['is_notice']) ? ' request-notice' : ''; ?>">
            <div class="request-name"><?php echo htmlspecialchars($rr['wr_name'], ENT_QUOTES); ?></div>
            <div class="request-content"><?php echo nl2br(htmlspecialchars($rr['wr_content'], ENT_QUOTES)); ?></div>
            <div class="request-date"><span class="request-day"><?php echo substr($rr['wr_datetime'], 5, 5); ?></span><span class="request-clock"><?php echo substr($rr['wr_datetime'], 11, 5); ?></span></div>
        </div>
        <?php } ?>
    <?php } else { ?>
        <div class="request-empty">등록된 사연이 없습니다.</div>
    <?php } ?>
    </div>
</main>

<template id="requestTemplate">

<div class="request-write" id="mini_request_write">
    <input class="name" type="text" id="mini_wr_name" maxlength="5" placeholder="이름">
    <input class="message" type="text" id="mini_wr_content" placeholder="사연 또는 신청곡을 입력해 주세요">
    <button type="button" id="mini_request_submit">등록</button>
</div>

<div class="request-list" id="request_list">
<?php if (count($request_rows)) { ?>
    <?php foreach ($request_rows as $rr) { ?>
    <div class="request-item<?php echo !empty($rr['is_notice']) ? ' request-notice' : ''; ?>">
        <div class="request-name"><?php echo htmlspecialchars($rr['wr_name'], ENT_QUOTES); ?></div>
        <div class="request-content"><?php echo nl2br(htmlspecialchars($rr['wr_content'], ENT_QUOTES)); ?></div>
        <div class="request-date"><span class="request-day"><?php echo substr($rr['wr_datetime'], 5, 5); ?></span><span class="request-clock"><?php echo substr($rr['wr_datetime'], 11, 5); ?></span></div>
    </div>
    <?php } ?>
<?php } else { ?>
    <div class="request-empty">등록된 사연이 없습니다.</div>
<?php } ?>
</div>
</template>


<template id="recastTemplate">
<div class="recast-list" id="recast_list">
<?php if (count($recast_rows)) { ?>
    <?php foreach ($recast_rows as $rc) { ?>
    <div class="recast-item">
        <div class="recast-meta">
            <div class="recast-program"><?php echo htmlspecialchars($rc['wr_1'] != '' ? $rc['wr_1'] : 'WOWCCM 다시듣기', ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="recast-date"><?php echo htmlspecialchars($rc['wr_subject'], ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="recast-now">재생 중</div>
        </div>
        <span></span>
        <?php if ($rc['audio_url'] != '') { ?>
        <button type="button"
                class="recast-play"
                data-audio="<?php echo htmlspecialchars($rc['audio_url'], ENT_QUOTES, 'UTF-8'); ?>"
                aria-label="다시듣기 재생">
            <span class="recast-icon" aria-hidden="true"></span>
        </button>
        <?php } else { ?>
        <span class="recast-play" style="opacity:.3;cursor:default" title="음원 없음">
            <span class="recast-icon" aria-hidden="true"></span>
        </span>
        <?php } ?>
    </div>
    <?php } ?>
<?php } else { ?>
    <div class="recast-empty">등록된 다시듣기가 없습니다.</div>
<?php } ?>
</div>
<div class="recast-all"><a href="https://wowccm.net/bbs/board.php?bo_table=recast" target="_blank" rel="noopener">전체 다시듣기 ›</a></div>
</template>

<template id="scheduleTemplate">
    
    <div id="schedule_source" style="display:none">
        <?php
        $scheduleFile = dirname(dirname(__FILE__)) . "/broadcasting/now_schedule_ed_ok.php";
        if (file_exists($scheduleFile)) {
            include($scheduleFile);
        }
        ?>
    </div>

    <div class="schedule-mini" id="schedule_mini"></div>

    <a class="schedule-more" href="https://wowccm.net/bbs/board.php?bo_table=schedule_list&mode=l"
       target="_blank" rel="noopener">전체 방송시간표 보기</a>
</template>

</div>

<script>
(function(){
    var radio = document.getElementById('radio');
    var playBtn = document.getElementById('playBtn');
    var volume = document.getElementById('volume');
    var recastAudio = document.getElementById('recastAudio');
    var currentRecastBtn = null;
    var currentRecastUrl = '';

    function updateVolumeFill() {
        if (!volume) return;
        var min = parseFloat(volume.min || 0);
        var max = parseFloat(volume.max || 100);
        var val = parseFloat(volume.value || 0);
        var pct = ((val - min) / (max - min)) * 100;
        volume.style.setProperty('--volume-fill', pct + '%');
    }
    updateVolumeFill();
    volume.addEventListener('input', updateVolumeFill);
    var muteBtn = document.getElementById('muteBtn');
    var statusText = document.getElementById('playStatus');
    var liveStreamUrl = <?php echo json_encode($stream_url); ?>;

    /* 생방송은 일시정지가 아니라 연결을 완전히 끊습니다.
       다시 재생할 때 새 URL로 접속해 항상 현재 라이브 지점에서 시작합니다. */
    function wowClearLiveSource() {
        if (!radio) return;
        try {
            radio.removeAttribute('src');
            var source = radio.querySelector('source');
            if (source) source.removeAttribute('src');
            radio.load();
        } catch (e) {}
    }

    function wowDisconnectLive() {
        if (!radio) return;
        try { radio.pause(); } catch (e) {}
        wowClearLiveSource();
    }

    function wowConnectLive() {
        if (!radio) return null;
        var sep = liveStreamUrl.indexOf('?') === -1 ? '?' : '&';
        radio.src = liveStreamUrl + sep + '_live=' + new Date().getTime();
        try { radio.load(); } catch (e) {}
        return radio.play();
    }

    radio.volume = 0.8;

    function setStopped(){
        playBtn.classList.remove('is-playing');
        playBtn.setAttribute('aria-label','재생');
    }

    function setPlaying(){
        playBtn.classList.add('is-playing');
        playBtn.setAttribute('aria-label','일시정지');
    }

    function stopRecast() {
        if (!recastAudio) return;
        recastAudio.pause();
        recastAudio.removeAttribute('src');
        recastAudio.load();
        if (currentRecastBtn) {
            currentRecastBtn.classList.remove('is-playing');
            if (currentRecastBtn.parentNode) currentRecastBtn.parentNode.classList.remove('is-playing');
            currentRecastBtn.setAttribute('aria-label', '다시듣기 재생');
        }
        currentRecastBtn = null;
        currentRecastUrl = '';
    }

    function syncRecastButtons() {
        var buttons = document.querySelectorAll('.recast-play[data-audio]');
        var matchedBtn = null;

        for (var i = 0; i < buttons.length; i++) {
            buttons[i].classList.remove('is-playing');
            if (buttons[i].parentNode) buttons[i].parentNode.classList.remove('is-playing');
            buttons[i].setAttribute('aria-label', '다시듣기 재생');

            /* 탭을 이동했다 돌아와 새로 만들어진 버튼도
               현재 재생 중인 음원 URL로 다시 찾아 연결합니다. */
            if (currentRecastUrl && buttons[i].getAttribute('data-audio') === currentRecastUrl) {
                matchedBtn = buttons[i];
            }
        }

        if (matchedBtn) {
            currentRecastBtn = matchedBtn;

            if (!recastAudio.paused) {
                matchedBtn.classList.add('is-playing');
                if (matchedBtn.parentNode) matchedBtn.parentNode.classList.add('is-playing');
                matchedBtn.setAttribute('aria-label', '다시듣기 정지');
            }
        }
    }

    document.addEventListener('click', function(e) {
        var btn = e.target.closest ? e.target.closest('.recast-play[data-audio]') : null;
        if (!btn) return;

        var url = btn.getAttribute('data-audio');
        if (!url) return;
        wowResumeOnReturn = false;

        if (currentRecastUrl === url && !recastAudio.paused) {
            recastAudio.pause();
            btn.classList.remove('is-playing');
            if (btn.parentNode) btn.parentNode.classList.remove('is-playing');
            btn.setAttribute('aria-label', '다시듣기 재생');
            currentRecastBtn = btn;
            statusText.textContent = '다시듣기가 일시정지되었습니다.';
            return;
        }

        /* 다시듣기 시작 시 생방송 정지 */
        if (!radio.paused || radio.getAttribute('src')) {
            wowLiveWanted = false;
            wowUserPaused = true;
            wowDisconnectLive();
            setStopped();
        }

        if (currentRecastBtn) {
            currentRecastBtn.classList.remove('is-playing');
            if (currentRecastBtn.parentNode) currentRecastBtn.parentNode.classList.remove('is-playing');
            currentRecastBtn.setAttribute('aria-label', '다시듣기 재생');
        }

        currentRecastBtn = btn;

        /* 같은 방송을 일시정지 후 다시 누른 경우에는 처음부터 다시
           로드하지 않고 멈춘 지점에서 이어서 재생합니다. */
        if (currentRecastUrl !== url || !recastAudio.getAttribute('src')) {
            currentRecastUrl = url;
            recastAudio.src = url;
        }

        recastAudio.volume = Number(volume.value) / 100;
        recastAudio.muted = radio.muted;

        var p = recastAudio.play();
        if (p && typeof p.then === 'function') {
            p.then(function() {
                syncRecastButtons();
                statusText.textContent = '다시듣기를 재생하고 있습니다.';
            }).catch(function() {
                btn.classList.remove('is-playing');
                if (btn.parentNode) btn.parentNode.classList.remove('is-playing');
                currentRecastBtn = null;
                currentRecastUrl = '';
                statusText.textContent = '다시듣기 음원을 재생하지 못했습니다.';
            });
        }
    });

    recastAudio.addEventListener('ended', function() {
        if (currentRecastBtn) {
            currentRecastBtn.classList.remove('is-playing');
            if (currentRecastBtn.parentNode) currentRecastBtn.parentNode.classList.remove('is-playing');
            currentRecastBtn.setAttribute('aria-label', '다시듣기 재생');
        }
        currentRecastBtn = null;
        currentRecastUrl = '';
        statusText.textContent = '다시듣기 재생이 끝났습니다.';
    });

    recastAudio.addEventListener('error', function() {
        if (currentRecastBtn) {
            currentRecastBtn.classList.remove('is-playing');
            if (currentRecastBtn.parentNode) currentRecastBtn.parentNode.classList.remove('is-playing');
            currentRecastBtn.setAttribute('aria-label', '다시듣기 재생');
        }
        currentRecastBtn = null;
        currentRecastUrl = '';
        statusText.textContent = '재생할 수 없는 방송입니다.';
    });

    playBtn.addEventListener('click', function(){
        if (radio.paused) {
            stopRecast();
            wowResumeOnReturn = true;
            wowLiveWanted = true;
            wowUserPaused = false;
            statusText.textContent = '방송 연결 중...';
            var p = wowConnectLive();
            if (p && typeof p.then === 'function') {
                p.then(function(){
                    setPlaying();
                    statusText.textContent = 'WOWCCM 방송을 재생하고 있습니다.';
                }).catch(function(){
                    setStopped();
                    statusText.textContent = '방송 연결에 실패했습니다. 브라우저의 HTTP/HTTPS 차단 여부도 확인해 주세요.';
                });
            }
        } else {
            wowResumeOnReturn = false;
            wowLiveWanted = false;
            wowUserPaused = true;
            wowDisconnectLive();
            setStopped();
            statusText.textContent = '방송이 정지되었습니다.';
        }
    });

    volume.addEventListener('input', function(){
        radio.volume = Number(this.value) / 100;
        recastAudio.volume = Number(this.value) / 100;
        radio.muted = false;
        recastAudio.muted = false;
    });

    muteBtn.addEventListener('click', function(){
        radio.muted = !radio.muted;
        recastAudio.muted = radio.muted;
        muteBtn.textContent = radio.muted ? '×' : '♬';
    });

    radio.addEventListener('playing', setPlaying);
    radio.addEventListener('pause', setStopped);


    function buildMiniSchedule() {
        var source = document.getElementById('schedule_source');
        var target = document.getElementById('schedule_mini');
        if (!source || !target) return;

        var rows = source.querySelectorAll('.title_item');
        var items = [];

        for (var i = 0; i < rows.length && items.length < 5; i++) {
            var text = rows[i].textContent || rows[i].innerText || '';
            text = text.replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '');
            if (!text) continue;

            var tm = text.match(/([0-2]?[0-9]:[0-5][0-9])/);
            var time = tm ? tm[1] : '';
            var title = text;

            if (time) {
                title = title.replace(time, '').replace(/^[\s\-|·:]+|[\s\-|·:]+$/g, '');
            }

            title = title.replace(/방송중/gi, '').replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '');

            /* "┗ ..." 또는 "WITH ..."부터는 통째로 다음 줄로 분리 */
            var sub = '';
            var subMatch = title.match(/\s*(┗\s*.*|(?:Lwith|WITH)\s*[:：-]?\s*.*)$/i);
            if (subMatch && subMatch[1]) {
                sub = subMatch[1].replace(/^\s+|\s+$/g, '');
                title = title.substring(0, subMatch.index).replace(/^\s+|\s+$/g, '');
            }

            var minutes = null;
            if (time) {
                var p = time.split(':');
                minutes = parseInt(p[0], 10) * 60 + parseInt(p[1], 10);
            }

            items.push({
                time: time,
                title: title,
                sub: sub,
                minutes: minutes,
                onair: false
            });
        }

        /*
         * 현재 시각 기준으로 표시된 편성 중 "가장 최근에 시작한 방송" 하나만 ON AIR.
         * 프로그램명 문자열에 의존하지 않아 실제 제목 표기가 달라도 동작합니다.
         */
        var now = new Date();
        var nowMin = now.getHours() * 60 + now.getMinutes();
        var activeIndex = -1;
        var bestStart = -1;

        for (var j = 0; j < items.length; j++) {
            if (items[j].minutes !== null &&
                items[j].minutes <= nowMin &&
                items[j].minutes >= bestStart) {
                bestStart = items[j].minutes;
                activeIndex = j;
            }
        }

        /* 자정 직후이고 목록에 전날 늦은 방송이 함께 있을 경우 */
        if (activeIndex === -1) {
            var latest = -1;
            for (var k = 0; k < items.length; k++) {
                if (items[k].minutes !== null && items[k].minutes > latest) {
                    latest = items[k].minutes;
                    activeIndex = k;
                }
            }
        }

        if (activeIndex >= 0) items[activeIndex].onair = true;

        var html = '';
        for (var x = 0; x < items.length; x++) {
            var item = items[x];
            html += '<div class="schedule-mini-item' + (item.onair ? ' onair' : '') + (item.sub ? ' has-sub' : ' single-line') + '">' +
                    '<div class="schedule-mini-time">' + escapeMiniHtml(item.time || '—') + '</div>' +
                    '<div class="schedule-mini-info">' +
                    '<div class="schedule-mini-title">' + escapeMiniHtml(item.title) +
                    (item.onair ? '<span class="schedule-live-badge">ON AIR</span>' : '') +
                    '</div>' +
                    (item.sub ? '<div class="schedule-mini-subline">' + escapeMiniHtml(item.sub) + '</div>' : '') +
                    '</div></div>';
        }

        if (!html) {
            html = '<div class="schedule-empty">편성 정보를 불러오지 못했습니다.</div>';
        }
        target.innerHTML = html;
    }

    function escapeMiniHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    var panel = document.getElementById('panel');
    document.querySelectorAll('.tab').forEach(function(btn){
        btn.addEventListener('click', function(){
            document.querySelectorAll('.tab').forEach(function(x){
                x.classList.remove('active');
            });
            btn.classList.add('active');

            if (btn.dataset.panel === 'request') {
                panel.innerHTML = document.getElementById('requestTemplate').innerHTML;
                if (window.wowMiniRequestsRedraw) window.wowMiniRequestsRedraw();
            }

            if (btn.dataset.panel === 'recast') {
                panel.innerHTML = document.getElementById('recastTemplate').innerHTML;
                syncRecastButtons();
            }

            if (btn.dataset.panel === 'schedule') {
                panel.innerHTML = document.getElementById('scheduleTemplate').innerHTML;
                buildMiniSchedule();
            }
        });
    });

    /* 프로그램명은 방송 이미지·곡명처럼 페이지 재생을 끊지 않고 자동 갱신 */
    var programInfoRefreshing = false;
    function refreshProgramInfo(hideUntilReady) {
        if (programInfoRefreshing) return;
        programInfoRefreshing = true;
        var programEl = document.getElementById('currentProgramName');
        if (hideUntilReady && programEl) programEl.style.visibility = 'hidden';
        var xhr = new XMLHttpRequest();
        xhr.open('GET', window.location.pathname + '?mini_program_status=1&_=' + new Date().getTime(), true);
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;
            programInfoRefreshing = false;
            if (xhr.status < 200 || xhr.status >= 300) {
                if (hideUntilReady) window.setTimeout(function () { refreshProgramInfo(true); }, 3000);
                return;
            }
            try {
                var data = JSON.parse(xhr.responseText);
                if (programEl && data.program) {
                    programEl.textContent = data.program;
                    programEl.style.visibility = 'visible';
                }
                /* 프로그램명만 화면에 갱신. 진행자명은 미니플레이어에 표시하지 않음 */
                wowUpdateMediaSession();
            } catch (e) {
                if (hideUntilReady) window.setTimeout(function () { refreshProgramInfo(true); }, 3000);
            }
        };
        xhr.send(null);
    }
    refreshProgramInfo(false);
    setInterval(function () { refreshProgramInfo(false); }, 30000);
    document.addEventListener('visibilitychange', function () {
        var programEl = document.getElementById('currentProgramName');
        if (document.hidden) {
            if (programEl) programEl.style.visibility = 'hidden';
        } else {
            refreshProgramInfo(true);
        }
    });
    window.addEventListener('focus', function () { refreshProgramInfo(true); });
    window.addEventListener('pageshow', function () { refreshProgramInfo(true); });
    window.addEventListener('pagehide', function () {
        var programEl = document.getElementById('currentProgramName');
        if (programEl) programEl.style.visibility = 'hidden';
    });

    /* ===== iPhone/iOS: Lock Screen / Control Center Media Session =====
       다른 탭에서는 재생하지 않고, WOWCCM 탭으로 돌아오면
       이전 버퍼가 아닌 현재 실시간 스트림으로 새로 연결합니다. */
    var wowLiveWanted = false;
    var wowUserPaused = false;
    var wowResumeOnReturn = false;
    var wowHiddenAt = document.hidden ? new Date().getTime() : 0;
    var wowTransientRecoverTimer = null;
    var wowTransientRecoverUsed = false;
    var wowLastMediaProgram = '';
    var wowLastMediaSong = '';
    var wowLastMediaArtwork = '';

    function wowAbsoluteUrl(url) {
        if (!url) return '';
        try { return new URL(url, window.location.href).href; } catch (e) { return url; }
    }

    function wowGetSongTitle() {
        var frame = document.querySelector('.simple-now-playing .song iframe');
        if (!frame) return '';
        try {
            var doc = frame.contentDocument || (frame.contentWindow && frame.contentWindow.document);
            if (!doc || !doc.body) return '';
            return String(doc.body.innerText || doc.body.textContent || '').replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '');
        } catch (e) { return ''; }
    }

    function wowGetArtwork() {
        var frame = document.querySelector('.cover-frame');
        if (!frame) return '';
        try {
            var doc = frame.contentDocument || (frame.contentWindow && frame.contentWindow.document);
            if (!doc) return '';
            var img = doc.querySelector('img');
            return img ? wowAbsoluteUrl(img.getAttribute('src') || img.src || '') : '';
        } catch (e) { return ''; }
    }

    function wowUpdateMediaSession() {
        if (!('mediaSession' in navigator) || typeof MediaMetadata === 'undefined') return;
        if ((!radio || radio.paused) && (!recastAudio || recastAudio.paused)) return;

        var programEl = document.getElementById('currentProgramName');
        var program = programEl ? String(programEl.textContent || '').replace(/^\s+|\s+$/g, '') : 'WOWCCM LIVE';
        var song = wowGetSongTitle();
        var artwork = wowGetArtwork();

        if (!program) program = 'WOWCCM LIVE';

        if (program === wowLastMediaProgram &&
            song === wowLastMediaSong && artwork === wowLastMediaArtwork) return;

        var meta = {
            title: program,
            artist: song ? song : 'WOWCCM',
            album: 'WOWCCM'
        };
        if (artwork) {
            meta.artwork = [
                { src: artwork, sizes: '512x512' },
                { src: artwork, sizes: '256x256' }
            ];
        }

        try {
            navigator.mediaSession.metadata = new MediaMetadata(meta);
            wowLastMediaProgram = program;
            wowLastMediaSong = song;
            wowLastMediaArtwork = artwork;
        } catch (e) {}
    }

    /* 잠금 상태에서 알림음 때문에 방송이 끊긴 경우에만 한 번 복구합니다.
       다른 Safari 탭으로 막 이동한 직후의 중단은 다른 미디어 재생으로 보고 복구하지 않습니다. */
    function wowRecoverLockedInterruption() {
        if (wowTransientRecoverUsed || wowTransientRecoverTimer) return;

        wowTransientRecoverTimer = setTimeout(function () {
            wowTransientRecoverTimer = null;
            if (!document.hidden || !radio || !radio.paused || currentRecastUrl) return;

            wowTransientRecoverUsed = true;
            wowLiveWanted = true;
            wowUserPaused = false;

            var p = wowConnectLive();
            if (p && typeof p.then === 'function') {
                p.then(function () {
                    setPlaying();
                    statusText.textContent = 'WOWCCM 방송을 재생하고 있습니다.';
                    wowUpdateMediaSession();

                    /* 5초 이상 안정적으로 재생되면 다음 알림 중단도 다시 복구할 수 있게 합니다. */
                    setTimeout(function () {
                        if (document.hidden && radio && !radio.paused) {
                            wowTransientRecoverUsed = false;
                        }
                    }, 5000);
                }).catch(function () {
                    wowLiveWanted = false;
                    wowUserPaused = true;
                });
            }
        }, 1200);
    }

    radio.addEventListener('playing', function () {
        wowResumeOnReturn = true;
        wowLiveWanted = true;
        wowUserPaused = false;
        wowUpdateMediaSession();
        try { if ('mediaSession' in navigator) navigator.mediaSession.playbackState = 'playing'; } catch (e) {}
    });

    radio.addEventListener('pause', function () {
        var wasPlayingByUser = wowLiveWanted && !wowUserPaused;
        var hiddenLongEnough = document.hidden && wowHiddenAt &&
            ((new Date().getTime() - wowHiddenAt) >= 8000);

        if (wasPlayingByUser) wowResumeOnReturn = true;

        /* 다른 탭·앱의 재생으로 중단된 경우에도 재생 의도를 해제하여
           WOWCCM이 다른 오디오를 다시 빼앗지 않게 합니다. */
        wowLiveWanted = false;
        wowUserPaused = true;
        try { if ('mediaSession' in navigator) navigator.mediaSession.playbackState = 'paused'; } catch (e) {}

        /* 외부 미디어가 재생을 멈춘 경우에도 기존 라이브 버퍼를 즉시 버립니다.
           다음 재생 또는 알림 복구는 항상 현재 실시간 지점에 새로 접속합니다. */
        wowClearLiveSource();

        /* 페이지가 이미 8초 이상 잠금/백그라운드 상태였다면
           탭 전환이 아니라 알림에 의한 일시 중단으로 보고 한 번만 복구합니다. */
        if (wasPlayingByUser && hiddenLongEnough && !currentRecastUrl) {
            wowRecoverLockedInterruption();
        }
    });

    /* 화면 복귀 시 재생은 건드리지 않고, 실제 재생 중일 때만 정보 갱신 */
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            wowHiddenAt = new Date().getTime();
            wowTransientRecoverUsed = false;
        } else {
            wowHiddenAt = 0;
            wowTransientRecoverUsed = false;
            if (wowTransientRecoverTimer) {
                clearTimeout(wowTransientRecoverTimer);
                wowTransientRecoverTimer = null;
            }
            if (wowResumeOnReturn && radio.paused && !currentRecastUrl) {
                wowLiveWanted = true;
                wowUserPaused = false;
                statusText.textContent = '현재 방송으로 다시 연결 중...';
                var resumePromise = wowConnectLive();
                if (resumePromise && typeof resumePromise.then === 'function') {
                    resumePromise.then(function () {
                        setPlaying();
                        statusText.textContent = 'WOWCCM 방송을 재생하고 있습니다.';
                        wowUpdateMediaSession();
                    }).catch(function () {
                        setStopped();
                        statusText.textContent = '재생 버튼을 눌러 방송을 다시 연결해 주세요.';
                    });
                }
            } else if ((!radio.paused) || (!recastAudio.paused)) {
                wowUpdateMediaSession();
            }
        }
    });

    if ('mediaSession' in navigator) {
        try {
            navigator.mediaSession.setActionHandler('play', function () {
                stopRecast();
                wowResumeOnReturn = true;
                wowLiveWanted = true;
                wowUserPaused = false;
                var p = wowConnectLive();
                if (p && typeof p.catch === 'function') p.catch(function () {});
            });
            navigator.mediaSession.setActionHandler('pause', function () {
                wowResumeOnReturn = false;
                wowLiveWanted = false;
                wowUserPaused = true;
                wowDisconnectLive();
                setStopped();
            });
        } catch (e) {}
    }

    /* music5.php / dj5.php의 자체 갱신 결과를 잠금화면 정보에도 반영 */
    wowUpdateMediaSession();
    setInterval(wowUpdateMediaSession, 10000);
})();
</script>



<script type="text/javascript">
(function () {
    var sending = false;
    var refreshing = false;

    function trimValue(v) {
        return String(v || '').replace(/^\s+|\s+$/g, '');
    }

    function submitMiniRequest() {
        if (sending) return false;

        var nameInput = document.getElementById('mini_wr_name');
        var contentInput = document.getElementById('mini_wr_content');
        var btn = document.getElementById('mini_request_submit');

        if (!nameInput || !contentInput || !btn) return false;

        var name = trimValue(nameInput.value);
        var content = trimValue(contentInput.value);

        if (!name || !content) {
            alert('이름과 내용을 입력해 주세요.');
            return false;
        }

        sending = true;
        btn.disabled = true;
        btn.innerHTML = '등록중';

        var xhr = new XMLHttpRequest();
        xhr.open('POST', window.location.pathname, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');

        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;

            var ok = false;
            var message = '';

            try {
                var data = JSON.parse(xhr.responseText);
                ok = data && data.ok;
                message = data && data.message ? data.message : '';
            } catch (err) {
                message = '등록 결과를 확인하지 못했습니다.';
            }

            if (!ok) {
                if (message) alert(message);
                sending = false;
                btn.disabled = false;
                btn.innerHTML = '등록';
                return;
            }

            contentInput.value = '';
            refreshMiniRequests(true);
        };

        xhr.send(
            'mini_request_action=write' +
            '&wr_name=' + encodeURIComponent(name) +
            '&wr_content=' + encodeURIComponent(content)
        );

        return false;
    }

    /*
     * 사연 목록: 와플 플레이어와 같은 player_requests.php(JSON)를 읽어 새 디자인으로 그린다.
     * - 공지(맨 위), 와우씨씨엠 답글, 공감(/renew/js/react.js), 이전 글 더 보기
     * - 바뀐 때만 다시 그리고, 보던 위치·입력 중인 글·더 불러온 이전 글은 그대로 둔다
     * - 글과 답글은 글자로만 넣는다(textContent). 태그가 실행되지 않는다
     * - player_requests.php 를 못 읽으면 예전처럼 ?mini_request_list=1 목록을 쓴다
     */
    var RQ_API = '/wowcast/player_requests.php?limit=7';
    var rqLatest = null, rqOlder = [], rqMore = true, rqLoadingOlder = false, rqSig = '';

    function rqEl(tag, cls, text) {
        var x = document.createElement(tag);
        if (cls) x.className = cls;
        if (text) x.textContent = text;
        return x;
    }
    function rqParse(text) {
        var d = JSON.parse(text);
        if (!d || !d.ok || Object.prototype.toString.call(d.items) !== '[object Array]') throw new Error('bad');
        return d;
    }
    function rqWhen(p) { return [p.day, p.clock].filter(Boolean).join(' '); }

    /* 공지는 맨 위, 나머지는 글 번호로 중복 없이 새 글부터 (최신 목록의 글이 앞서 새 답글이 반영된다) */
    function rqMerged() {
        if (!rqLatest) return { notices: [], posts: [] };
        var notices = (rqLatest.notices || []).slice(0, 2), seen = {}, out = [], i, p;
        for (i = 0; i < notices.length; i++) seen[notices[i].id] = 1;
        var all = rqLatest.items.concat(rqOlder);
        for (i = 0; i < all.length; i++) {
            p = all[i];
            if (!p.id || seen[p.id]) continue;
            seen[p.id] = 1;
            out.push(p);
        }
        out.sort(function (a, b) { return b.id - a.id; });
        return { notices: notices, posts: out };
    }

    function rqReact(box, id) {
        var r = rqEl('div', 'wr-react');
        r.setAttribute('data-wr-react', String(id));
        box.appendChild(r);
    }

    function rqItem(p, notice) {
        var it = rqEl('div', 'wq-item' + (notice ? ' wq-notice' : ''));
        it.setAttribute('data-key', String(p.id));
        var head = rqEl('div', 'wq-head');
        head.appendChild(notice ? rqEl('span', 'wq-badge', '공지') : rqEl('span', 'wq-name', p.name || ''));
        head.appendChild(rqEl('span', 'wq-date', rqWhen(p)));
        it.appendChild(head);
        it.appendChild(rqEl('div', 'wq-content', p.content || ''));
        rqReact(it, p.id);
        var reps = p.replies || [];
        for (var k = 0; k < reps.length; k++) {
            var r = rqEl('div', 'wq-reply'), rh = rqEl('div', 'wq-head');
            rh.appendChild(rqEl('span', 'wq-reply-name', '와우씨씨엠'));
            rh.appendChild(rqEl('span', 'wq-date', rqWhen(reps[k])));
            r.appendChild(rh);
            r.appendChild(rqEl('div', 'wq-content', reps[k].content || ''));
            if (reps[k].id) rqReact(r, reps[k].id);
            it.appendChild(r);
        }
        return it;
    }

    function rqDraw() {
        var list = document.getElementById('request_list');
        if (!list || !rqLatest) return;
        var m = rqMerged();
        // 목록 안쪽까지 내려 읽던 중이면, 보던 글이 그 자리에 있도록 맞춘다
        var anchor = null, lr = list.getBoundingClientRect();
        if (lr.top < 0) {
            var olds = list.querySelectorAll('.wq-item[data-key]');
            for (var a = 0; a < olds.length; a++) {
                var rc = olds[a].getBoundingClientRect();
                if (rc.bottom > 0) { anchor = { key: olds[a].getAttribute('data-key'), top: rc.top }; break; }
            }
        }
        var frag = document.createDocumentFragment(), i;
        for (i = 0; i < m.notices.length; i++) frag.appendChild(rqItem(m.notices[i], true));
        for (i = 0; i < m.posts.length; i++) frag.appendChild(rqItem(m.posts[i], false));
        if (!m.notices.length && !m.posts.length) frag.appendChild(rqEl('div', 'request-empty', '등록된 사연이 없습니다.'));
        if (m.posts.length) {
            if (rqMore) {
                var b = rqEl('button', 'wq-more', rqLoadingOlder ? '불러오는 중…' : '이전 글 더 보기');
                b.type = 'button';
                b.disabled = rqLoadingOlder;
                b.onclick = rqLoadOlder;
                frag.appendChild(b);
            } else {
                frag.appendChild(rqEl('div', 'wq-end', '마지막 글입니다.'));
            }
        }
        list.innerHTML = '';
        list.appendChild(frag);
        if (anchor) {
            var now = list.querySelector('.wq-item[data-key="' + anchor.key + '"]');
            if (now) window.scrollBy(0, now.getBoundingClientRect().top - anchor.top);
        }
        if (window.waplReactScan) window.waplReactScan(); // 새로 그린 글에도 공감 단추
    }
    window.wowMiniRequestsRedraw = rqDraw;

    function rqLoadOlder() {
        if (rqLoadingOlder) return;
        var m = rqMerged(), before = 0, i;
        for (i = 0; i < m.posts.length; i++) if (!before || m.posts[i].id < before) before = m.posts[i].id;
        if (!before) return;
        rqLoadingOlder = true;
        rqDraw();
        var xhr = new XMLHttpRequest();
        xhr.open('GET', RQ_API + '&before=' + before + '&_=' + new Date().getTime(), true);
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;
            rqLoadingOlder = false;
            try {
                var d = rqParse(xhr.responseText), got = [];
                for (var k = 0; k < d.items.length; k++) if (d.items[k].id && d.items[k].id < before) got.push(d.items[k]);
                // 지금 보이는 글도 함께 쌓아, 새 글이 올라와 최신 7개에서 밀려난 글이 빠지지 않게 한다
                rqOlder = m.posts.concat(got);
                rqMore = !!d.more && got.length > 0;
            } catch (err) {
                alert('이전 글을 불러오지 못했습니다. 잠시 후 다시 눌러 주세요.');
            }
            rqDraw();
        };
        xhr.send(null);
    }

    function refreshMiniRequestsOld(done) {
        var xhr = new XMLHttpRequest();
        xhr.open('GET', window.location.pathname + '?mini_request_list=1&_=' + new Date().getTime(), true);
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;
            if (xhr.status >= 200 && xhr.status < 300) {
                var current = document.getElementById('request_list');
                if (current) current.innerHTML = xhr.responseText;
            }
            done();
        };
        xhr.send(null);
    }

    function refreshMiniRequests(afterSubmit) {
        if (refreshing) {
            if (afterSubmit) {
                window.setTimeout(function () {
                    refreshMiniRequests(true);
                }, 150);
            }
            return;
        }
        if (!afterSubmit && (sending || document.hidden)) return;

        refreshing = true;
        var finish = function () {
            refreshing = false;

            if (afterSubmit) {
                sending = false;

                var btn = document.getElementById('mini_request_submit');
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = '등록';
                }
            }
        };
        var xhr = new XMLHttpRequest();
        xhr.open('GET', RQ_API + '&_=' + new Date().getTime(), true);

        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;
            var d = null;
            if (xhr.status >= 200 && xhr.status < 300) {
                try { d = rqParse(xhr.responseText); } catch (err) { d = null; }
            }
            if (!d) { refreshMiniRequestsOld(finish); return; }
            var sig = xhr.responseText;
            var list = document.getElementById('request_list');
            // 바뀐 때만 다시 그린다 (탭을 다녀와 목록이 처음 모양으로 돌아간 경우도 그린다)
            if (sig !== rqSig || (list && !list.querySelector('.wq-item'))) {
                rqSig = sig;
                rqLatest = d;
                rqDraw();
            }
            finish();
        };

        xhr.send(null);
    }

    /* 처음 열었을 때 바로 새 모양으로 */
    refreshMiniRequests(false);

    /* 페이지와 방송 재생은 유지하고 사연 목록만 5초마다 갱신 */
    window.setInterval(function () {
        refreshMiniRequests(false);
    }, 5000);

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) refreshMiniRequests(false);
    });

    // Delegated handlers: works both on first load and after tab template replacement.
    document.addEventListener('click', function (e) {
        var target = e.target || e.srcElement;
        if (target && target.id === 'mini_request_submit') {
            if (e.preventDefault) e.preventDefault();
            submitMiniRequest();
            return false;
        }
    });

    document.addEventListener('keydown', function (e) {
        e = e || window.event;
        var target = e.target || e.srcElement;

        if (target && target.id === 'mini_wr_content' && e.keyCode === 13) {
            if (e.preventDefault) e.preventDefault();
            submitMiniRequest();
            return false;
        }
    });
})();
</script>
<script src="/renew/js/react.js"></script>

</body>
</html>
