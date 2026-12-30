//! 사연&신청곡 공감(이모지). 홈페이지 와플게시판과 같은 저장 서버(renew/react.php)를 써서 숫자가 합쳐진다.
//!
//! - 서버는 쿠키 wapl_react(소문자 16진수 32자)로 같은 사람을 구분한다.
//!   처음 한 번 무작위 값을 만들어 앱 데이터 폴더에 저장하고, 읽기·저장 모두 이 값을 보낸다.
//!   (앱을 껐다 켜도 같은 사람으로 처리되도록)
//! - 화면(웹뷰)에서 직접 부르면 CORS에 막히므로 여기서 대신 요청한다. 주소는 react.php 하나만 쓴다.

use std::collections::hash_map::RandomState;
use std::hash::{BuildHasher, Hasher};
use std::path::PathBuf;
use std::sync::{Mutex, OnceLock};
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use tauri::{AppHandle, Manager};

const REACT_URL: &str = "https://wowccm.net/renew/react.php";
const TOKEN_FILE: &str = "wapl_react.txt";
/// 한 번에 읽을 수 있는 글 수 (서버 제한)
const MAX_IDS: usize = 200;

fn client() -> &'static reqwest::Client {
    static CLIENT: OnceLock<reqwest::Client> = OnceLock::new();
    CLIENT.get_or_init(|| {
        reqwest::Client::builder()
            .timeout(Duration::from_secs(10))
            // 쿠키는 직접 붙인다 (서버가 다른 값을 내려 줘도 저장된 값만 쓴다)
            .cookie_store(false)
            .user_agent("WOWCCM-Wapl/2")
            .build()
            .expect("http client")
    })
}

fn valid_token(t: &str) -> bool {
    t.len() == 32 && t.bytes().all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))
}

/// 운영체제가 섞어 주는 값(RandomState)과 시각으로 128비트 무작위 값을 만든다.
fn new_token() -> String {
    let nanos = SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_nanos()).unwrap_or(0);
    let mut parts = [0u64; 2];
    for (i, p) in parts.iter_mut().enumerate() {
        let mut h = RandomState::new().build_hasher();
        h.write_u128(nanos);
        h.write_usize(i);
        h.write_u32(std::process::id());
        *p = h.finish();
    }
    format!("{:016x}{:016x}", parts[0], parts[1])
}

fn token_path(app: &AppHandle) -> Option<PathBuf> {
    app.path().app_data_dir().ok().map(|d| d.join(TOKEN_FILE))
}

/// 저장된 값을 읽고, 없거나 깨졌으면 새로 만들어 저장한다.
fn token(app: &AppHandle) -> String {
    static CACHE: OnceLock<Mutex<Option<String>>> = OnceLock::new();
    let cache = CACHE.get_or_init(|| Mutex::new(None));
    let mut guard = cache.lock().unwrap_or_else(|e| e.into_inner());
    if let Some(t) = guard.as_ref() {
        return t.clone();
    }
    let path = token_path(app);
    let saved = path
        .as_ref()
        .and_then(|p| std::fs::read_to_string(p).ok())
        .map(|s| s.trim().to_string())
        .filter(|s| valid_token(s));
    let t = match saved {
        Some(t) => t,
        None => {
            let t = new_token();
            if let Some(p) = path.as_ref() {
                if let Some(dir) = p.parent() {
                    let _ = std::fs::create_dir_all(dir);
                }
                let _ = std::fs::write(p, &t);
            }
            t
        }
    };
    *guard = Some(t.clone());
    t
}

/// 글 번호 목록을 "75942,75941" 꼴로. 숫자만, 중복 없이, 최대 200개
fn ids_query(ids: &[u64]) -> Result<String, String> {
    let mut seen = Vec::new();
    for &id in ids {
        if id > 0 && !seen.contains(&id) {
            seen.push(id);
        }
    }
    if seen.is_empty() {
        return Err("글 번호가 없습니다".into());
    }
    seen.truncate(MAX_IDS);
    Ok(seen.iter().map(|i| i.to_string()).collect::<Vec<_>>().join(","))
}

/// 서버 응답은 성공·실패 모두 JSON({"ok":…})이므로 상태 번호와 상관없이 본문을 넘긴다.
async fn body_of(res: reqwest::Response) -> Result<String, String> {
    let status = res.status();
    let text = res.text().await.map_err(|e| e.to_string())?;
    if text.trim_start().starts_with('{') {
        Ok(text)
    } else {
        Err(format!("서버 응답 오류 ({status})"))
    }
}

/// 공감 숫자 읽기: GET react.php?ids=…
#[tauri::command]
pub async fn react_get(app: AppHandle, ids: Vec<u64>) -> Result<String, String> {
    let q = ids_query(&ids)?;
    let stamp = SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_millis()).unwrap_or(0);
    let res = client()
        .get(format!("{REACT_URL}?ids={q}&_={stamp}"))
        .header("Cookie", format!("wapl_react={}", token(&app)))
        .send()
        .await
        .map_err(|e| e.to_string())?;
    body_of(res).await
}

/// 공감 저장: POST id=글번호&e=1~6 (0이면 취소)
#[tauri::command]
pub async fn react_post(app: AppHandle, id: u64, e: u8) -> Result<String, String> {
    if id == 0 || e > 6 {
        return Err("잘못된 공감입니다".into());
    }
    let res = client()
        .post(REACT_URL)
        .header("Cookie", format!("wapl_react={}", token(&app)))
        .header("X-Wapl-React", "1")
        .form(&[("id", id.to_string()), ("e", e.to_string())])
        .send()
        .await
        .map_err(|e| e.to_string())?;
    body_of(res).await
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn token_is_32_lower_hex_and_random() {
        let a = new_token();
        let b = new_token();
        assert!(valid_token(&a), "{a}");
        assert!(valid_token(&b), "{b}");
        assert_ne!(a, b);
    }

    #[test]
    fn rejects_bad_tokens() {
        assert!(!valid_token("ABCDEF0123456789abcdef0123456789")); // 대문자
        assert!(!valid_token("abc"));
        assert!(!valid_token("g0000000000000000000000000000000"));
    }

    #[test]
    fn ids_are_numbers_deduped_and_capped() {
        assert_eq!(ids_query(&[75942, 75941, 75942, 0]).unwrap(), "75942,75941");
        assert!(ids_query(&[0]).is_err());
        let many: Vec<u64> = (1..=300).collect();
        assert_eq!(ids_query(&many).unwrap().split(',').count(), 200);
    }
}
