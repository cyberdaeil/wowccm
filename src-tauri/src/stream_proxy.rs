//! 생방송 중계 (Windows용).
//!
//! Windows의 웹뷰(WebView2)는 방송 서버에 처음 붙을 때 수십 초씩 걸리는 일이 있다.
//! 그래서 앱 안(Rust)에서 방송을 받아 이 컴퓨터 안에서만 쓰는 주소
//! (http://127.0.0.1:포트/live)로 그대로 흘려 준다. 웹뷰의 <audio>는 이 주소를 튼다.
//! 다른 컴퓨터에서는 들어올 수 없고, 정해진 방송 주소 하나만 중계한다.

use std::sync::OnceLock;
use std::time::Duration;

use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

pub const STREAM_URL: &str = "https://live.wowccm.net/live.mp3";

static PORT: OnceLock<u16> = OnceLock::new();

#[cfg_attr(not(windows), allow(dead_code))]
/// 중계를 시작한다. 실패하면 조용히 넘어가고, 화면 쪽은 방송 주소로 바로 접속한다.
pub fn start() {
    let std_listener = match std::net::TcpListener::bind(("127.0.0.1", 0)) {
        Ok(l) => l,
        Err(_) => return,
    };
    let port = match std_listener.local_addr() {
        Ok(a) => a.port(),
        Err(_) => return,
    };
    if std_listener.set_nonblocking(true).is_err() {
        return;
    }
    tauri::async_runtime::spawn(async move {
        let listener = match TcpListener::from_std(std_listener) {
            Ok(l) => l,
            Err(_) => return,
        };
        let _ = PORT.set(port);
        loop {
            if let Ok((sock, _)) = listener.accept().await {
                tauri::async_runtime::spawn(async move {
                    let _ = serve(sock, STREAM_URL).await;
                });
            }
        }
    });
}

/// 화면 쪽에서 쓸 중계 주소. 중계가 준비되지 않았으면 None.
#[tauri::command]
pub fn live_proxy_url() -> Option<String> {
    PORT.get().map(|p| format!("http://127.0.0.1:{p}/live"))
}

fn client() -> &'static reqwest::Client {
    static CLIENT: OnceLock<reqwest::Client> = OnceLock::new();
    CLIENT.get_or_init(|| {
        reqwest::Client::builder()
            // 방송은 끝없이 이어지므로 전체 시간 제한은 두지 않는다. 접속과 끊김만 본다.
            .connect_timeout(Duration::from_secs(15))
            .read_timeout(Duration::from_secs(30))
            .user_agent("WOWCCM-Wapl/2")
            .build()
            .expect("http client")
    })
}

/// 요청의 첫 줄(GET /live?... HTTP/1.1)을 읽어 경로를 돌려준다.
async fn read_request_path(sock: &mut TcpStream) -> Option<String> {
    let mut buf = Vec::with_capacity(1024);
    let mut tmp = [0u8; 1024];
    while !buf.windows(4).any(|w| w == b"\r\n\r\n") {
        if buf.len() > 16 * 1024 {
            return None;
        }
        let n = tokio::time::timeout(Duration::from_secs(10), sock.read(&mut tmp)).await.ok()?.ok()?;
        if n == 0 {
            return None;
        }
        buf.extend_from_slice(&tmp[..n]);
    }
    let text = String::from_utf8_lossy(&buf);
    let line = text.lines().next()?;
    let mut parts = line.split_whitespace();
    if parts.next()? != "GET" {
        return None;
    }
    Some(parts.next()?.to_string())
}

async fn serve(mut sock: TcpStream, upstream: &str) -> std::io::Result<()> {
    let _ = sock.set_nodelay(true);
    let path = match read_request_path(&mut sock).await {
        Some(p) => p,
        None => return Ok(()),
    };
    if path != "/live" && !path.starts_with("/live?") {
        sock.write_all(b"HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n").await?;
        return Ok(());
    }

    let mut res = match client().get(upstream).send().await {
        Ok(r) if r.status().is_success() => r,
        _ => {
            sock.write_all(b"HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\nConnection: close\r\n\r\n").await?;
            return Ok(());
        }
    };
    let content_type = res
        .headers()
        .get(reqwest::header::CONTENT_TYPE)
        .and_then(|v| v.to_str().ok())
        .filter(|v| v.starts_with("audio/") || v.starts_with("application/ogg"))
        .unwrap_or("audio/mpeg")
        .to_string();
    let head = format!(
        "HTTP/1.1 200 OK\r\nContent-Type: {content_type}\r\nCache-Control: no-cache, no-store\r\nAccess-Control-Allow-Origin: *\r\nConnection: close\r\n\r\n"
    );
    sock.write_all(head.as_bytes()).await?;

    // 받는 대로 바로 넘긴다. 듣는 쪽이 끊으면(쓰기 실패) 방송 접속도 함께 끊는다.
    while let Ok(Some(chunk)) = res.chunk().await {
        sock.write_all(&chunk).await?;
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test]
    async fn relays_stream_bytes() {
        // 가짜 방송 서버: 헤더 뒤에 정해진 바이트를 보낸다
        let up = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let up_addr = up.local_addr().unwrap();
        tokio::spawn(async move {
            let (mut s, _) = up.accept().await.unwrap();
            let mut b = [0u8; 2048];
            let _ = s.read(&mut b).await;
            s.write_all(b"HTTP/1.1 200 OK\r\nContent-Type: audio/mpeg\r\nConnection: close\r\n\r\nABCDEFGH").await.unwrap();
        });
        let upstream = format!("http://{up_addr}/live.mp3");

        let proxy = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let p_addr = proxy.local_addr().unwrap();
        tokio::spawn(async move {
            let (s, _) = proxy.accept().await.unwrap();
            let _ = serve(s, Box::leak(upstream.into_boxed_str())).await;
        });

        let mut c = TcpStream::connect(p_addr).await.unwrap();
        c.write_all(b"GET /live?_live=1 HTTP/1.1\r\nHost: x\r\nRange: bytes=0-\r\n\r\n").await.unwrap();
        let mut out = Vec::new();
        c.read_to_end(&mut out).await.unwrap();
        let text = String::from_utf8_lossy(&out);
        assert!(text.starts_with("HTTP/1.1 200 OK"), "{text}");
        assert!(text.contains("Content-Type: audio/mpeg"));
        assert!(text.ends_with("ABCDEFGH"));
    }

    #[tokio::test]
    async fn rejects_other_paths() {
        let proxy = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let p_addr = proxy.local_addr().unwrap();
        tokio::spawn(async move {
            let (s, _) = proxy.accept().await.unwrap();
            let _ = serve(s, "http://127.0.0.1:9/never").await;
        });
        let mut c = TcpStream::connect(p_addr).await.unwrap();
        c.write_all(b"GET /etc/passwd HTTP/1.1\r\n\r\n").await.unwrap();
        let mut out = Vec::new();
        c.read_to_end(&mut out).await.unwrap();
        assert!(String::from_utf8_lossy(&out).starts_with("HTTP/1.1 404"));
    }
}
