//! Windows 생방송 재생.
//!
//! Windows의 웹뷰(WebView2)로 방송을 틀면 소리가 나기까지 오래 걸리는 컴퓨터가 있다.
//! 그래서 Windows에서는 앱이 직접 방송을 받아(reqwest) MP3를 풀고(symphonia)
//! 스피커로 낸다(rodio). 일반 라디오 프로그램과 같은 방식이다. Mac은 웹뷰로 잘 나와서 그대로 둔다.
//!
//! 화면 쪽에는 "native-live" 이벤트로 상태를 알린다: "playing" | "error" | "ended"

use tauri::AppHandle;

#[cfg(windows)]
mod imp {
    use std::io::Read;
    use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
    use std::sync::{mpsc, Arc, Mutex, OnceLock};
    use std::time::Duration;

    use rodio::buffer::SamplesBuffer;
    use rodio::{OutputStream, Sink};
    use symphonia::core::audio::SampleBuffer;
    use symphonia::core::codecs::DecoderOptions;
    use symphonia::core::formats::FormatOptions;
    use symphonia::core::io::{MediaSourceStream, ReadOnlySource};
    use symphonia::core::meta::MetadataOptions;
    use symphonia::core::probe::Hint;
    use tauri::{AppHandle, Emitter};

    enum Cmd {
        Play(String),
        Stop,
        Volume(f32),
    }

    static TX: OnceLock<Mutex<mpsc::Sender<Cmd>>> = OnceLock::new();
    /// 지금 재생의 번호. 예전 재생이 늦게 보내는 소식은 무시한다.
    static GEN: AtomicU64 = AtomicU64::new(0);

    pub fn setup(app: &AppHandle) {
        let (tx, rx) = mpsc::channel::<Cmd>();
        let _ = TX.set(Mutex::new(tx));
        let app = app.clone();
        // 스피커 출력(OutputStream)은 다른 스레드로 넘길 수 없어서, 전용 스레드 하나가 맡는다.
        std::thread::spawn(move || {
            let mut output: Option<(OutputStream, rodio::OutputStreamHandle)> = None;
            let mut current: Option<(Arc<Sink>, Arc<AtomicBool>)> = None;
            let mut volume = 1.0f32;
            for cmd in rx {
                match cmd {
                    Cmd::Play(url) => {
                        if let Some((sink, stop)) = current.take() {
                            stop.store(true, Ordering::SeqCst);
                            sink.stop();
                        }
                        let gen = GEN.fetch_add(1, Ordering::SeqCst) + 1;
                        if output.is_none() {
                            output = OutputStream::try_default().ok();
                        }
                        let Some((_, handle)) = output.as_ref() else {
                            emit(&app, gen, "error");
                            continue;
                        };
                        let Ok(sink) = Sink::try_new(handle) else {
                            emit(&app, gen, "error");
                            continue;
                        };
                        sink.set_volume(volume);
                        let sink = Arc::new(sink);
                        let stop = Arc::new(AtomicBool::new(false));
                        current = Some((sink.clone(), stop.clone()));
                        let app2 = app.clone();
                        std::thread::spawn(move || {
                            let state = match fetch(&url) {
                                Ok(reader) => match decode_into(reader, &sink, &stop, || emit(&app2, gen, "playing")) {
                                    Ok(()) => "ended",
                                    Err(_) => "error",
                                },
                                Err(_) => "error",
                            };
                            if !stop.load(Ordering::SeqCst) {
                                emit(&app2, gen, state);
                            }
                        });
                    }
                    Cmd::Stop => {
                        GEN.fetch_add(1, Ordering::SeqCst);
                        if let Some((sink, stop)) = current.take() {
                            stop.store(true, Ordering::SeqCst);
                            sink.stop();
                        }
                    }
                    Cmd::Volume(v) => {
                        volume = v.clamp(0.0, 1.0);
                        if let Some((sink, _)) = current.as_ref() {
                            sink.set_volume(volume);
                        }
                    }
                }
            }
        });
    }

    fn emit(app: &AppHandle, gen: u64, state: &str) {
        if GEN.load(Ordering::SeqCst) == gen {
            let _ = app.emit("native-live", state);
        }
    }

    fn send(cmd: Cmd) {
        if let Some(tx) = TX.get() {
            if let Ok(tx) = tx.lock() {
                let _ = tx.send(cmd);
            }
        }
    }

    pub fn play(url: String) {
        send(Cmd::Play(url));
    }
    pub fn stop() {
        send(Cmd::Stop);
    }
    pub fn volume(v: f32) {
        send(Cmd::Volume(v));
    }

    fn fetch(url: &str) -> Result<reqwest::blocking::Response, String> {
        let res = reqwest::blocking::Client::builder()
            .connect_timeout(Duration::from_secs(15))
            .timeout(None::<Duration>) // 방송은 끝이 없으므로 전체 시간 제한은 두지 않는다
            .user_agent("WOWCCM-Wapl/2")
            .build()
            .map_err(|e| e.to_string())?
            .get(url)
            .send()
            .map_err(|e| e.to_string())?;
        if !res.status().is_success() {
            return Err(res.status().to_string());
        }
        Ok(res)
    }

    /// MP3를 풀어 스피커 줄에 이어 붙인다. 첫 소리를 넣으면 on_start를 한 번 부른다.
    fn decode_into<R: Read + Send + Sync + 'static>(
        reader: R,
        sink: &Sink,
        stop: &AtomicBool,
        on_start: impl FnOnce(),
    ) -> Result<(), String> {
        let mss = MediaSourceStream::new(Box::new(ReadOnlySource::new(reader)), Default::default());
        let mut hint = Hint::new();
        hint.with_extension("mp3");
        let probed = symphonia::default::get_probe()
            .format(&hint, mss, &FormatOptions::default(), &MetadataOptions::default())
            .map_err(|e| e.to_string())?;
        let mut format = probed.format;
        let track = format.default_track().ok_or("no track")?.clone();
        let mut decoder = symphonia::default::get_codecs()
            .make(&track.codec_params, &DecoderOptions::default())
            .map_err(|e| e.to_string())?;
        let mut on_start = Some(on_start);
        while !stop.load(Ordering::SeqCst) {
            let packet = match format.next_packet() {
                Ok(p) => p,
                Err(symphonia::core::errors::Error::IoError(e)) if e.kind() == std::io::ErrorKind::UnexpectedEof => {
                    return Ok(());
                }
                Err(e) => return Err(e.to_string()),
            };
            let decoded = match decoder.decode(&packet) {
                Ok(d) => d,
                // 깨진 프레임 하나는 건너뛴다
                Err(symphonia::core::errors::Error::DecodeError(_)) => continue,
                Err(e) => return Err(e.to_string()),
            };
            let spec = *decoded.spec();
            let mut buf = SampleBuffer::<f32>::new(decoded.capacity() as u64, spec);
            buf.copy_interleaved_ref(decoded);
            sink.append(SamplesBuffer::new(spec.channels.count() as u16, spec.rate, buf.samples().to_vec()));
            if let Some(f) = on_start.take() {
                f();
            }
        }
        Ok(())
    }
}

/// Windows가 아니면 아무것도 하지 않는다 (화면 쪽이 웹뷰로 재생한다).
pub fn setup(_app: &AppHandle) {
    #[cfg(windows)]
    imp::setup(_app);
}

#[tauri::command]
pub fn native_play(url: String) {
    #[cfg(windows)]
    imp::play(url);
    #[cfg(not(windows))]
    let _ = url;
}

#[tauri::command]
pub fn native_stop() {
    #[cfg(windows)]
    imp::stop();
}

#[tauri::command]
pub fn native_volume(volume: f32) {
    #[cfg(windows)]
    imp::volume(volume);
    #[cfg(not(windows))]
    let _ = volume;
}
