//! Blocking HTTP/1.1 connection loop for the experimental worker.
//!
//! One thread serves one connection at a time (Zend is not thread-safe, so the
//! PHP handler always runs on the thread that called [`serve`]). The loop
//! enforces header/body limits from [`Limits`], read/write timeouts (a slow
//! client is dropped, never waited on forever), keep-alive, `Expect:
//! 100-continue`, and a graceful shutdown flag checked between requests: a
//! response being written always finishes first, so no reply is half-written.

use std::io::{self, Read, Write};
use std::net::{TcpListener, TcpStream};
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant, SystemTime};

use crate::{Limits, ParseError, RequestHead, decode_chunked, parse_head};

const READ_CHUNK: usize = 8192;
const INITIAL_WRITE_BUF: usize = 4096;
const RESPONSE_HEAD_RESERVE: usize = 128;
const ACCEPT_POLL: Duration = Duration::from_millis(2);
const PENDING_SHRINK_THRESHOLD: usize = 65_536;
const PENDING_SHRINK_TO: usize = 8_192;
const RSS_CHECK_INTERVAL: Duration = Duration::from_millis(50);

struct RssMonitor {
    max_bytes: u64,
    last_check: Option<Instant>,
    current: u64,
}

impl RssMonitor {
    fn new(max_bytes: u64) -> Self {
        Self {
            max_bytes,
            last_check: None,
            current: 0,
        }
    }

    /// Checks the current RSS at most once per `RSS_CHECK_INTERVAL`. A zero
    /// limit disables monitoring without touching `/proc`.
    fn exceeded(&mut self, now: Instant) -> bool {
        if self.max_bytes == 0 {
            return false;
        }
        let due = self
            .last_check
            .is_none_or(|last| now.saturating_duration_since(last) >= RSS_CHECK_INTERVAL);
        if due {
            self.last_check = Some(now);
            if let Some(bytes) = current_rss_bytes() {
                self.current = bytes;
            }
        }
        self.current >= self.max_bytes
    }
}

/// Current resident set size in bytes. Linux reads `VmRSS` from
/// `/proc/self/status`; other platforms return `None` (hardware RSS queries
/// need platform-specific APIs and the worker simply keeps running).
pub fn current_rss_bytes() -> Option<u64> {
    #[cfg(target_os = "linux")]
    {
        let status = std::fs::read_to_string("/proc/self/status").ok()?;
        for line in status.lines() {
            let Some(rest) = line.strip_prefix("VmRSS:") else {
                continue;
            };
            let kb = rest.split_whitespace().next()?.parse::<u64>().ok()?;
            return kb.checked_mul(1024);
        }
        None
    }
    #[cfg(not(target_os = "linux"))]
    {
        None
    }
}

struct ConnectionState<'a> {
    limits: &'a Limits,
    timeouts: &'a Timeouts,
    shutdown: &'a AtomicBool,
    max_requests: usize,
    served_requests: usize,
    rss: RssMonitor,
    recycle_requested: bool,
    date_cache: &'a mut DateCache,
    write_buf: &'a mut Vec<u8>,
    read_chunk: &'a mut [u8; READ_CHUNK],
}

struct ResponseMeta<'a> {
    http_10: bool,
    head_only: bool,
    keep_alive: bool,
    date: &'a str,
}

struct DateCache {
    second: u64,
    formatted: String,
}

impl DateCache {
    fn new() -> Self {
        Self {
            second: u64::MAX,
            formatted: String::new(),
        }
    }

    fn current(&mut self) -> &str {
        let now = SystemTime::now();
        let secs = now
            .duration_since(SystemTime::UNIX_EPOCH)
            .map_or(0, |elapsed| elapsed.as_secs());
        if secs != self.second {
            self.second = secs;
            self.formatted = http_date(now);
        }

        &self.formatted
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Timeouts {
    pub read: Duration,
    pub write: Duration,
}

impl Default for Timeouts {
    fn default() -> Self {
        Self {
            read: Duration::from_secs(30),
            write: Duration::from_secs(30),
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Response {
    pub status: u16,
    pub headers: Vec<(String, String)>,
    pub body: Vec<u8>,
}

impl Response {
    pub fn error(status: u16) -> Self {
        Self {
            status,
            headers: vec![(
                "content-type".to_string(),
                "text/plain; charset=utf-8".to_string(),
            )],
            body: format!("{} {}\n", status, reason_phrase(status)).into_bytes(),
        }
    }
}

/// One dispatched request: the parsed head, the body bytes that followed it,
/// and the peer address. Borrowed for the duration of the handler call.
pub struct Incoming<'a> {
    pub head: &'a RequestHead,
    pub body: &'a [u8],
    pub remote_addr: std::net::SocketAddr,
}

/// Runs the accept loop until `shutdown` is set. Each accepted connection is
/// served to completion (or timeout) before the next accept, which is what
/// keeps the PHP handler on one thread.
pub fn serve<F>(
    listener: TcpListener,
    limits: &Limits,
    timeouts: &Timeouts,
    shutdown: &AtomicBool,
    handler: F,
) where
    F: FnMut(&Incoming<'_>) -> Response,
{
    serve_with_max_requests(listener, limits, timeouts, shutdown, 0, handler);
}

/// Runs the accept loop until `shutdown` is set or `max_requests` requests have
/// been served (`0` means unlimited).
pub fn serve_with_max_requests<F>(
    listener: TcpListener,
    limits: &Limits,
    timeouts: &Timeouts,
    shutdown: &AtomicBool,
    max_requests: usize,
    handler: F,
) where
    F: FnMut(&Incoming<'_>) -> Response,
{
    serve_with_recycle_limits(
        listener,
        limits,
        timeouts,
        shutdown,
        max_requests,
        0,
        handler,
    );
}

/// Like [`serve_with_max_requests`], but also stops gracefully after a
/// completed response once the process RSS reaches `max_rss_bytes` (`0`
/// disables the check). The worker returns cleanly so a supervisor can fork a
/// fresh process; no response is interrupted.
pub fn serve_with_recycle_limits<F>(
    listener: TcpListener,
    limits: &Limits,
    timeouts: &Timeouts,
    shutdown: &AtomicBool,
    max_requests: usize,
    max_rss_bytes: u64,
    mut handler: F,
) where
    F: FnMut(&Incoming<'_>) -> Response,
{
    if listener.set_nonblocking(true).is_err() {
        return;
    }

    let mut date_cache = DateCache::new();
    let mut write_buf = Vec::with_capacity(INITIAL_WRITE_BUF);
    let mut read_chunk = [0u8; READ_CHUNK];
    let mut state = ConnectionState {
        limits,
        timeouts,
        shutdown,
        max_requests,
        served_requests: 0,
        rss: RssMonitor::new(max_rss_bytes),
        recycle_requested: false,
        date_cache: &mut date_cache,
        write_buf: &mut write_buf,
        read_chunk: &mut read_chunk,
    };

    while !state.shutdown.load(Ordering::Relaxed)
        && !state.recycle_requested
        && (state.max_requests == 0 || state.served_requests < state.max_requests)
    {
        match listener.accept() {
            Ok((stream, peer)) => serve_connection(stream, peer, &mut state, &mut handler),
            Err(error) if error.kind() == io::ErrorKind::WouldBlock => {
                std::thread::sleep(ACCEPT_POLL);
            }
            Err(_) => std::thread::sleep(ACCEPT_POLL),
        }
    }
}

fn serve_connection<F>(
    mut stream: TcpStream,
    remote_addr: std::net::SocketAddr,
    state: &mut ConnectionState<'_>,
    handler: &mut F,
) where
    F: FnMut(&Incoming<'_>) -> Response,
{
    let _ = stream.set_nonblocking(false);
    let _ = stream.set_read_timeout(Some(state.timeouts.read));
    let _ = stream.set_write_timeout(Some(state.timeouts.write));
    let _ = stream.set_nodelay(true);

    let mut pending: Vec<u8> = Vec::with_capacity(READ_CHUNK);
    'connection: loop {
        let deadline = Instant::now() + state.timeouts.read;
        let (head, head_len) = loop {
            match parse_head(&pending, state.limits) {
                Ok(Some(parsed)) => break parsed,
                Ok(None) => {
                    if !fill(&mut stream, &mut pending, state.read_chunk, deadline) {
                        return;
                    }
                }
                Err(error) => {
                    let meta = ResponseMeta {
                        http_10: false,
                        head_only: false,
                        keep_alive: false,
                        date: state.date_cache.current(),
                    };
                    let _ = write_response_into(
                        &mut stream,
                        state.write_buf,
                        &meta,
                        &Response::error(status_for(error)),
                    );
                    return;
                }
            }
        };

        if head.has_unsupported_expect() {
            let meta = ResponseMeta {
                http_10: head.http_10,
                head_only: false,
                keep_alive: false,
                date: state.date_cache.current(),
            };
            let _ = write_response_into(&mut stream, state.write_buf, &meta, &Response::error(417));
            return;
        }

        let (decoded_chunked, total) = if head.chunked {
            if head.expects_continue()
                && (stream.write_all(b"HTTP/1.1 100 Continue\r\n\r\n").is_err()
                    || stream.flush().is_err())
            {
                return;
            }
            loop {
                match decode_chunked(&pending[head_len..], state.limits.max_body_bytes) {
                    Ok(Some((body, consumed))) => match head_len.checked_add(consumed) {
                        Some(end) => break (Some(body), end),
                        None => {
                            let meta = ResponseMeta {
                                http_10: head.http_10,
                                head_only: false,
                                keep_alive: false,
                                date: state.date_cache.current(),
                            };
                            let _ = write_response_into(
                                &mut stream,
                                state.write_buf,
                                &meta,
                                &Response::error(400),
                            );
                            return;
                        }
                    },
                    Ok(None) => {
                        if !fill(&mut stream, &mut pending, state.read_chunk, deadline) {
                            return;
                        }
                    }
                    Err(error) => {
                        let meta = ResponseMeta {
                            http_10: head.http_10,
                            head_only: false,
                            keep_alive: false,
                            date: state.date_cache.current(),
                        };
                        let _ = write_response_into(
                            &mut stream,
                            state.write_buf,
                            &meta,
                            &Response::error(status_for(error)),
                        );
                        return;
                    }
                }
            }
        } else {
            let Some(total) = head_len.checked_add(head.content_length) else {
                let meta = ResponseMeta {
                    http_10: head.http_10,
                    head_only: false,
                    keep_alive: false,
                    date: state.date_cache.current(),
                };
                let _ =
                    write_response_into(&mut stream, state.write_buf, &meta, &Response::error(400));
                return;
            };

            if head.expects_continue()
                && head.content_length > 0
                && pending.len() < total
                && (stream.write_all(b"HTTP/1.1 100 Continue\r\n\r\n").is_err()
                    || stream.flush().is_err())
            {
                return;
            }

            while pending.len() < total {
                if !fill(&mut stream, &mut pending, state.read_chunk, deadline) {
                    return;
                }
            }

            (None, total)
        };

        let body_slice = decoded_chunked
            .as_deref()
            .unwrap_or(&pending[head_len..total]);
        let response = handler(&Incoming {
            head: &head,
            body: body_slice,
            remote_addr,
        });
        let response = if valid_response(&response) {
            response
        } else {
            Response::error(500)
        };

        state.served_requests = state.served_requests.saturating_add(1);
        let rss_exceeded = state.rss.exceeded(Instant::now());
        if rss_exceeded {
            state.recycle_requested = true;
        }
        let reached_limit =
            (state.max_requests > 0 && state.served_requests >= state.max_requests) || rss_exceeded;
        let keep_alive =
            head.keep_alive && !state.shutdown.load(Ordering::Relaxed) && !reached_limit;
        let meta = ResponseMeta {
            http_10: head.http_10,
            head_only: head.method == "HEAD",
            keep_alive,
            date: state.date_cache.current(),
        };
        if write_response_into(&mut stream, state.write_buf, &meta, &response).is_err() {
            return;
        }
        if pending.len() == total {
            pending.clear();
        } else {
            pending.drain(..total);
        }
        if pending.capacity() > PENDING_SHRINK_THRESHOLD && pending.len() < PENDING_SHRINK_TO {
            pending.shrink_to(PENDING_SHRINK_TO);
        }
        if !keep_alive {
            break 'connection;
        }
    }
}

/// Returns `false` when the connection should be dropped: EOF, timeout, or
/// any read error. Dropping (rather than answering `408`) is the documented
/// experimental behaviour for slow or vanished clients.
fn fill(
    stream: &mut TcpStream,
    pending: &mut Vec<u8>,
    chunk: &mut [u8; READ_CHUNK],
    deadline: Instant,
) -> bool {
    loop {
        let Some(remaining) = deadline.checked_duration_since(Instant::now()) else {
            return false;
        };
        if remaining.is_zero() {
            return false;
        }
        let _ = stream.set_read_timeout(Some(remaining));
        match stream.read(chunk) {
            Ok(0) => return false,
            Ok(read) => {
                pending.extend_from_slice(&chunk[..read]);
                return true;
            }
            Err(error) if error.kind() == io::ErrorKind::Interrupted => continue,
            Err(_) => return false,
        }
    }
}

fn status_for(error: ParseError) -> u16 {
    match error {
        ParseError::Invalid(_) => 400,
        ParseError::HeaderTooLarge(_) | ParseError::TooManyHeaders(_) => 431,
        ParseError::BodyTooLarge(_) => 413,
        ParseError::ChunkedBody => 501,
    }
}

fn valid_response(response: &Response) -> bool {
    (200..=599).contains(&response.status)
        && response
            .headers
            .iter()
            .all(|(name, value)| valid_header_name(name) && valid_header_value(value))
}

fn valid_header_name(name: &str) -> bool {
    !name.is_empty()
        && name.bytes().all(|byte| {
            matches!(byte,
                b'!' | b'#' | b'$' | b'%' | b'&' | b'\'' | b'*' | b'+' | b'-' | b'.' | b'^' | b'_' | b'`' | b'|' | b'~'
                | b'0'..=b'9' | b'A'..=b'Z' | b'a'..=b'z')
        })
}

fn valid_header_value(value: &str) -> bool {
    value
        .bytes()
        .all(|byte| byte == b'\t' || (0x20..0x7f).contains(&byte) || byte >= 0x80)
}

/// Serializes one response. Handler-supplied `Content-Length`/`Connection`/
/// `Date` headers are dropped and replaced: framing belongs to the loop,
/// never to the handler, which is what keeps a buggy handler from smuggling
/// a second response onto a keep-alive connection.
pub fn write_response<W: Write>(
    writer: &mut W,
    http_10: bool,
    head_only: bool,
    keep_alive: bool,
    date: &str,
    response: &Response,
) -> io::Result<()> {
    let mut out = Vec::with_capacity(RESPONSE_HEAD_RESERVE + response.body.len());
    let meta = ResponseMeta {
        http_10,
        head_only,
        keep_alive,
        date,
    };
    write_response_into(writer, &mut out, &meta, response)
}

fn write_response_into<W: Write>(
    writer: &mut W,
    out: &mut Vec<u8>,
    meta: &ResponseMeta<'_>,
    response: &Response,
) -> io::Result<()> {
    let version = if meta.http_10 { "HTTP/1.0" } else { "HTTP/1.1" };
    // one buffer, one write: a write per line would multiply syscall and
    // packet overhead on every response
    out.clear();
    out.reserve(RESPONSE_HEAD_RESERVE + response.body.len());
    write!(
        out,
        "{version} {} {}\r\n",
        response.status,
        reason_phrase(response.status)
    )?;
    for (name, value) in &response.headers {
        if name.eq_ignore_ascii_case("content-length")
            || name.eq_ignore_ascii_case("transfer-encoding")
            || name.eq_ignore_ascii_case("connection")
            || name.eq_ignore_ascii_case("date")
        {
            continue;
        }
        write!(out, "{name}: {value}\r\n")?;
    }
    write!(out, "date: {}\r\n", meta.date)?;
    // 1xx, 204, 205 and 304 responses must not carry a body (RFC 9110);
    // 205 Reset Content explicitly carries Content-Length: 0.
    let omit_content_length =
        (100..200).contains(&response.status) || response.status == 204 || response.status == 304;
    let bodyless = omit_content_length || response.status == 205;
    if response.status == 205 {
        write!(out, "content-length: 0\r\n")?;
    } else if !omit_content_length {
        // A HEAD reply has no body bytes, so its Content-Length must describe
        // the GET representation (the PHP side suppresses the body but keeps
        // the length). Without a known length, omit the header rather than
        // send 0.
        if meta.head_only {
            let known = response
                .headers
                .iter()
                .rev()
                .find(|(name, _)| name.eq_ignore_ascii_case("content-length"))
                .map(|(_, value)| value.as_str())
                .filter(|value| !value.is_empty() && value.bytes().all(|b| b.is_ascii_digit()));
            match known {
                Some(length) => write!(out, "content-length: {length}\r\n")?,
                None if !response.body.is_empty() => {
                    write!(out, "content-length: {}\r\n", response.body.len())?;
                }
                None => {}
            }
        } else {
            write!(out, "content-length: {}\r\n", response.body.len())?;
        }
    }
    write!(
        out,
        "connection: {}\r\n\r\n",
        if meta.keep_alive {
            "keep-alive"
        } else {
            "close"
        }
    )?;
    if !meta.head_only && !bodyless {
        out.extend_from_slice(&response.body);
    }
    writer.write_all(out)?;
    writer.flush()
}

/// Formats an HTTP `Date` value (`Wed, 01 Jan 2026 00:00:00 GMT`) without a
/// date crate: days-to-civil conversion after Howard Hinnant's algorithm.
pub fn http_date(now: SystemTime) -> String {
    const WEEKDAYS: [&str; 7] = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
    const MONTHS: [&str; 12] = [
        "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec",
    ];

    let seconds = now
        .duration_since(SystemTime::UNIX_EPOCH)
        .map_or(0, |elapsed| elapsed.as_secs() as i64);
    let days = seconds.div_euclid(86_400);
    let within_day = seconds.rem_euclid(86_400);

    let shifted = days + 719_468;
    let era = shifted.div_euclid(146_097);
    let day_of_era = shifted.rem_euclid(146_097);
    let year_of_era =
        (day_of_era - day_of_era / 1460 + day_of_era / 36_524 - day_of_era / 146_096) / 365;
    let day_of_year = day_of_era - (365 * year_of_era + year_of_era / 4 - year_of_era / 100);
    let month_prime = (5 * day_of_year + 2) / 153;
    let day = day_of_year - (153 * month_prime + 2) / 5 + 1;
    let month = if month_prime < 10 {
        month_prime + 3
    } else {
        month_prime - 9
    };
    let year = year_of_era + era * 400 + i64::from(month <= 2);

    format!(
        "{}, {:02} {} {} {:02}:{:02}:{:02} GMT",
        WEEKDAYS[(days + 4).rem_euclid(7) as usize],
        day,
        MONTHS[(month - 1) as usize],
        year,
        within_day / 3600,
        (within_day % 3600) / 60,
        within_day % 60,
    )
}

pub fn reason_phrase(status: u16) -> &'static str {
    match status {
        100 => "Continue",
        101 => "Switching Protocols",
        200 => "OK",
        201 => "Created",
        202 => "Accepted",
        204 => "No Content",
        205 => "Reset Content",
        301 => "Moved Permanently",
        302 => "Found",
        304 => "Not Modified",
        400 => "Bad Request",
        401 => "Unauthorized",
        403 => "Forbidden",
        404 => "Not Found",
        405 => "Method Not Allowed",
        408 => "Request Timeout",
        409 => "Conflict",
        413 => "Payload Too Large",
        417 => "Expectation Failed",
        422 => "Unprocessable Content",
        431 => "Request Header Fields Too Large",
        500 => "Internal Server Error",
        501 => "Not Implemented",
        502 => "Bad Gateway",
        503 => "Service Unavailable",
        _ => "Unknown Status",
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::net::TcpListener;
    use std::sync::Arc;

    const DATE: &str = "Wed, 01 Jan 2026 00:00:00 GMT";

    fn response(status: u16, body: &str) -> Response {
        Response {
            status,
            headers: vec![("x-test".to_string(), "yes".to_string())],
            body: body.as_bytes().to_vec(),
        }
    }

    #[test]
    fn formats_http_dates() {
        let epoch = SystemTime::UNIX_EPOCH;
        assert_eq!("Thu, 01 Jan 1970 00:00:00 GMT", http_date(epoch));
        // 2025-01-01 00:00:00 UTC was a Wednesday
        let new_year_2025 = epoch + Duration::from_secs(1_735_689_600);
        assert_eq!("Wed, 01 Jan 2025 00:00:00 GMT", http_date(new_year_2025));
        // 2024-02-29 12:34:56 UTC was a Thursday (leap day)
        let leap_day = epoch + Duration::from_secs(1_709_210_096);
        assert_eq!("Thu, 29 Feb 2024 12:34:56 GMT", http_date(leap_day));
    }

    #[test]
    fn serializes_status_line_headers_and_body() {
        let mut out = Vec::new();
        write_response(&mut out, false, false, true, DATE, &response(201, "made")).expect("write");

        assert_eq!(
            b"HTTP/1.1 201 Created\r\nx-test: yes\r\ndate: Wed, 01 Jan 2026 00:00:00 GMT\r\ncontent-length: 4\r\nconnection: keep-alive\r\n\r\nmade".as_slice(),
            out.as_slice()
        );
    }

    #[test]
    fn handler_framing_headers_are_replaced_not_duplicated() {
        let mut value = response(200, "ok");
        value
            .headers
            .push(("Content-Length".to_string(), "999".to_string()));
        value
            .headers
            .push(("Connection".to_string(), "banana".to_string()));
        let mut out = Vec::new();
        write_response(&mut out, false, false, false, DATE, &value).expect("write");
        let text = String::from_utf8(out).expect("utf8");

        assert_eq!(
            1,
            text.to_ascii_lowercase().matches("content-length:").count()
        );
        assert!(text.contains("content-length: 2\r\n"));
        assert!(text.contains("connection: close\r\n"));
        assert!(!text.contains("banana"));
    }

    #[test]
    fn head_responses_keep_the_length_but_drop_the_body() {
        let mut out = Vec::new();
        write_response(&mut out, true, true, false, DATE, &response(200, "hidden")).expect("write");

        assert!(out.starts_with(b"HTTP/1.0 200 OK\r\n"));
        assert!(out.ends_with(b"\r\n\r\n"));
        assert!(
            String::from_utf8(out)
                .expect("utf8")
                .contains("content-length: 6\r\n")
        );
    }

    #[test]
    fn head_responses_keep_a_handler_content_length_without_a_body() {
        let mut value = response(200, "");
        value
            .headers
            .push(("Content-Length".to_string(), "42".to_string()));
        let mut out = Vec::new();
        write_response(&mut out, false, true, true, DATE, &value).expect("write");
        let text = String::from_utf8(out).expect("utf8");

        assert_eq!(
            1,
            text.to_ascii_lowercase().matches("content-length:").count()
        );
        assert!(text.contains("content-length: 42\r\n"));
        assert!(text.ends_with("\r\n\r\n"));
    }

    #[test]
    fn bodyless_statuses_omit_content_length_and_drop_the_body() {
        for status in [204, 304] {
            let value = Response {
                status,
                headers: vec![],
                body: b"must not be sent".to_vec(),
            };
            let mut out = Vec::new();
            write_response(&mut out, false, false, true, DATE, &value).expect("write");
            let text = String::from_utf8(out).expect("utf8");

            assert!(
                !text.to_ascii_lowercase().contains("content-length:"),
                "status {status}"
            );
            assert!(!text.contains("must not be sent"), "status {status}");
            assert!(text.ends_with("\r\n\r\n"), "status {status}");
        }
    }

    #[test]
    fn head_responses_without_a_known_length_omit_content_length() {
        let mut out = Vec::new();
        write_response(&mut out, false, true, true, DATE, &response(200, "")).expect("write");
        let text = String::from_utf8(out).expect("utf8");

        assert!(!text.to_ascii_lowercase().contains("content-length:"));
    }

    /// Reads exactly one response (headers plus Content-Length body).
    fn read_response(stream: &mut TcpStream) -> String {
        let mut buf = Vec::new();
        let mut chunk = [0u8; 4096];
        loop {
            let read = stream.read(&mut chunk).expect("read response");
            assert!(read > 0, "connection closed mid-response");
            buf.extend_from_slice(&chunk[..read]);
            let text = String::from_utf8_lossy(&buf);
            if let Some(end) = text.find("\r\n\r\n") {
                let lowered = text[..end].to_ascii_lowercase();
                let length: usize = lowered
                    .lines()
                    .find_map(|line| line.strip_prefix("content-length: "))
                    .map(|value| value.trim().parse().expect("length"))
                    .unwrap_or(0);
                if buf.len() >= end + 4 + length {
                    return String::from_utf8(buf).expect("utf8 response");
                }
            }
        }
    }

    fn spawn_server<F>(handler: F) -> (u16, Arc<AtomicBool>, std::thread::JoinHandle<()>)
    where
        F: FnMut(&Incoming<'_>) -> Response + Send + 'static,
    {
        let listener = TcpListener::bind("127.0.0.1:0").expect("bind");
        let port = listener.local_addr().expect("addr").port();
        let shutdown = Arc::new(AtomicBool::new(false));
        let flag = Arc::clone(&shutdown);
        let handle = std::thread::spawn(move || {
            serve(
                listener,
                &Limits::default(),
                &Timeouts::default(),
                &flag,
                handler,
            );
        });

        (port, shutdown, handle)
    }

    #[test]
    fn serves_keep_alive_requests_on_one_connection() {
        let (port, shutdown, handle) = spawn_server(|incoming| Response {
            status: 201,
            headers: vec![("x-method".to_string(), incoming.head.method.clone())],
            body: format!(
                "{}:{}",
                incoming.head.target,
                String::from_utf8_lossy(incoming.body)
            )
            .into_bytes(),
        });

        let mut stream = TcpStream::connect(("127.0.0.1", port)).expect("connect");
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");

        stream
            .write_all(b"POST /echo?n=1 HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\n\r\nbody")
            .expect("write first");
        let first = read_response(&mut stream);
        assert!(first.starts_with("HTTP/1.1 201 Created\r\n"), "{first}");
        assert!(first.contains("x-method: POST\r\n"), "{first}");
        assert!(first.ends_with("/echo?n=1:body"), "{first}");

        stream
            .write_all(b"GET /again HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
            .expect("write second");
        let second = read_response(&mut stream);
        assert!(second.ends_with("/again:"), "{second}");

        shutdown.store(true, Ordering::Relaxed);
        handle.join().expect("server thread");
    }

    #[test]
    fn answers_expect_continue_before_reading_the_body() {
        let (port, shutdown, handle) =
            spawn_server(|incoming| response(200, &String::from_utf8_lossy(incoming.body)));

        let mut stream = TcpStream::connect(("127.0.0.1", port)).expect("connect");
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        stream
            .write_all(
                b"POST / HTTP/1.1\r\nHost: x\r\nExpect: 100-continue\r\nContent-Length: 2\r\n\r\n",
            )
            .expect("write head");

        let mut interim = [0u8; 25];
        stream.read_exact(&mut interim).expect("read interim");
        assert_eq!(b"HTTP/1.1 100 Continue\r\n\r\n", &interim);

        stream.write_all(b"ok").expect("write body");
        assert!(read_response(&mut stream).ends_with("ok"));

        drop(stream);
        shutdown.store(true, Ordering::Relaxed);
        handle.join().expect("server thread");
    }

    #[test]
    fn bad_requests_get_a_400_and_an_invalid_handler_reply_a_500() {
        let (port, shutdown, handle) = spawn_server(|_incoming| Response {
            status: 200,
            headers: vec![("x-bad".to_string(), "one\r\ninjected: yes".to_string())],
            body: Vec::new(),
        });

        let mut stream = TcpStream::connect(("127.0.0.1", port)).expect("connect");
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        stream.write_all(b"NOPE\r\n\r\n").expect("write garbage");
        let bad = read_response(&mut stream);
        assert!(bad.starts_with("HTTP/1.1 400 Bad Request\r\n"), "{bad}");
        drop(stream);

        let mut stream = TcpStream::connect(("127.0.0.1", port)).expect("connect");
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        stream
            .write_all(b"GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
            .expect("write request");
        let failed = read_response(&mut stream);
        assert!(
            failed.starts_with("HTTP/1.1 500 Internal Server Error\r\n"),
            "{failed}"
        );

        shutdown.store(true, Ordering::Relaxed);
        handle.join().expect("server thread");
    }

    #[test]
    fn strips_transfer_encoding_rejects_1xx_and_frames_205() {
        assert!(!valid_response(&response(100, "")));
        assert!(valid_response(&response(205, "")));

        let mut value = response(205, "ignored");
        value
            .headers
            .push(("Transfer-Encoding".to_string(), "chunked".to_string()));
        let mut out = Vec::new();
        write_response(&mut out, false, false, true, DATE, &value).expect("write");
        let text = String::from_utf8(out).expect("utf8");
        assert!(text.starts_with("HTTP/1.1 205 Reset Content\r\n"));
        assert!(!text.to_ascii_lowercase().contains("transfer-encoding:"));
        assert!(text.contains("content-length: 0\r\n"));
        assert!(!text.contains("ignored"));
    }

    #[test]
    fn unknown_expect_gets_417() {
        let (port, shutdown, handle) = spawn_server(|_incoming| response(200, "ok"));
        let mut stream = TcpStream::connect(("127.0.0.1", port)).expect("connect");
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        stream
            .write_all(b"POST / HTTP/1.1\r\nHost: x\r\nExpect: bogus\r\nContent-Length: 1\r\n\r\n")
            .expect("write");
        let reply = read_response(&mut stream);
        assert!(
            reply.starts_with("HTTP/1.1 417 Expectation Failed\r\n"),
            "{reply}"
        );

        shutdown.store(true, Ordering::Relaxed);
        handle.join().expect("server thread");
    }

    #[test]
    fn decodes_chunked_post_over_keep_alive() {
        let (port, shutdown, handle) = spawn_server(|incoming| {
            let text = std::str::from_utf8(incoming.body).unwrap_or("");
            response(200, text)
        });
        let mut stream = TcpStream::connect(("127.0.0.1", port)).expect("connect");
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        stream
            .write_all(
                b"POST /echo HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n6\r\n world\r\n0\r\n\r\n",
            )
            .expect("write first");

        let first = read_response(&mut stream);
        assert!(first.ends_with("\r\n\r\nhello world"), "{first}");
        stream
            .write_all(b"GET /next HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
            .expect("write second");
        let second = read_response(&mut stream);
        assert!(second.starts_with("HTTP/1.1 200 OK\r\n"), "{second}");

        shutdown.store(true, Ordering::Relaxed);
        handle.join().expect("server thread");
    }

    #[test]
    fn serve_with_max_requests_exits_after_finishing_response() {
        let listener = TcpListener::bind(("127.0.0.1", 0)).expect("bind");
        let port = listener.local_addr().expect("addr").port();
        let shutdown = Arc::new(AtomicBool::new(false));
        let flag = Arc::clone(&shutdown);
        let handle = std::thread::spawn(move || {
            serve_with_max_requests(
                listener,
                &Limits::default(),
                &Timeouts::default(),
                &flag,
                2,
                |_| response(200, "ok"),
            );
        });

        let mut stream = TcpStream::connect(("127.0.0.1", port)).expect("connect");
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        stream
            .write_all(b"GET /1 HTTP/1.1\r\nHost: x\r\n\r\n")
            .expect("write 1");
        let r1 = read_response(&mut stream);
        assert!(r1.starts_with("HTTP/1.1 200 OK\r\n"), "{r1}");

        stream
            .write_all(b"GET /2 HTTP/1.1\r\nHost: x\r\n\r\n")
            .expect("write 2");
        let r2 = read_response(&mut stream);
        assert!(r2.starts_with("HTTP/1.1 200 OK\r\n"), "{r2}");
        assert!(
            r2.to_ascii_lowercase().contains("connection: close\r\n"),
            "{r2}"
        );

        handle
            .join()
            .expect("server exits cleanly after 2 requests");
    }

    #[test]
    fn current_rss_is_reported_on_linux_and_rss_limit_recycles_after_response() {
        if cfg!(target_os = "linux") {
            assert!(current_rss_bytes().is_some_and(|bytes| bytes > 0));
        }

        let listener = TcpListener::bind(("127.0.0.1", 0)).expect("bind");
        let port = listener.local_addr().expect("addr").port();
        let shutdown = Arc::new(AtomicBool::new(false));
        let flag = Arc::clone(&shutdown);
        let handle = std::thread::spawn(move || {
            serve_with_recycle_limits(
                listener,
                &Limits::default(),
                &Timeouts::default(),
                &flag,
                0,
                1,
                |_| response(200, "ok"),
            );
        });

        let mut stream = TcpStream::connect(("127.0.0.1", port)).expect("connect");
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        stream
            .write_all(b"GET /1 HTTP/1.1\r\nHost: x\r\n\r\n")
            .expect("write 1");
        let reply = read_response(&mut stream);
        assert!(reply.starts_with("HTTP/1.1 200 OK\r\n"), "{reply}");
        assert!(reply.ends_with("ok"), "{reply}");
        assert!(
            reply.to_ascii_lowercase().contains("connection: close\r\n"),
            "{reply}"
        );

        handle
            .join()
            .expect("server exits cleanly after exceeding the RSS limit");
    }
}
