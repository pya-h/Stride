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
#[cfg(unix)]
use std::os::fd::{AsRawFd, RawFd};
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant, SystemTime};

use crate::{Limits, ParseError, RequestHead, decode_chunked, parse_head};

const READ_CHUNK: usize = 8192;
const INITIAL_WRITE_BUF: usize = 4096;
const RESPONSE_HEAD_RESERVE: usize = 128;
#[cfg(not(unix))]
const ACCEPT_POLL: Duration = Duration::from_millis(2);
const PENDING_SHRINK_THRESHOLD: usize = 65_536;
const PENDING_SHRINK_TO: usize = 8_192;
const RSS_CHECK_INTERVAL: Duration = Duration::from_millis(50);
const POLL_MAX_TIMEOUT_MS: i32 = 50;
const READ_BUDGET_PER_EVENT: usize = 65_536;
const STREAM_PUMPS_PER_ADVANCE: usize = 16;
#[cfg(unix)]
const DRAIN_IDLE_TIMEOUT: Duration = Duration::from_secs(2);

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

#[cfg(not(unix))]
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

/// What a streaming response producer yields on each pull.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum StreamStep {
    Chunk(Vec<u8>),
    End,
    Failed,
}

/// A response whose body is produced incrementally on the worker thread.
pub struct StreamingResponse {
    pub status: u16,
    pub headers: Vec<(String, String)>,
    pub next: Box<dyn FnMut() -> StreamStep>,
}

/// Result of invoking the request handler: either a fully buffered response or
/// a lazy streaming response.
pub enum HandlerResponse {
    Buffered(Response),
    Stream(StreamingResponse),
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
    serve_streaming(
        listener,
        limits,
        timeouts,
        shutdown,
        max_requests,
        max_rss_bytes,
        |incoming| HandlerResponse::Buffered(handler(incoming)),
    );
}

/// Like [`serve_with_recycle_limits`], but the handler may also return a lazy
/// streaming response whose chunks are written directly to the socket with
/// chunked transfer framing (or close-delimited framing for HTTP/1.0).
pub fn serve_streaming<F>(
    listener: TcpListener,
    limits: &Limits,
    timeouts: &Timeouts,
    shutdown: &AtomicBool,
    max_requests: usize,
    max_rss_bytes: u64,
    handler: F,
) where
    F: FnMut(&Incoming<'_>) -> HandlerResponse,
{
    #[cfg(unix)]
    {
        serve_multiplexed(
            listener,
            limits,
            timeouts,
            shutdown,
            max_requests,
            max_rss_bytes,
            handler,
        );
    }
    #[cfg(not(unix))]
    {
        let mut handler = handler;
        serve_blocking(
            listener,
            limits,
            timeouts,
            shutdown,
            max_requests,
            max_rss_bytes,
            move |incoming| match handler(incoming) {
                HandlerResponse::Buffered(response) => response,
                HandlerResponse::Stream(mut stream) => {
                    let mut body = Vec::new();
                    loop {
                        match (stream.next)() {
                            StreamStep::Chunk(chunk) => body.extend_from_slice(&chunk),
                            StreamStep::End | StreamStep::Failed => break,
                        }
                    }
                    Response {
                        status: stream.status,
                        headers: stream.headers,
                        body,
                    }
                }
            },
        );
    }
}

#[cfg(unix)]
struct PendingHead {
    head: RequestHead,
    head_len: usize,
}

#[cfg(unix)]
struct ActiveStream {
    next: Box<dyn FnMut() -> StreamStep>,
    http_10: bool,
    keep_alive: bool,
}

#[cfg(unix)]
struct Connection {
    socket: TcpStream,
    remote_addr: std::net::SocketAddr,
    pending: Vec<u8>,
    out: Vec<u8>,
    out_pos: usize,
    head: Option<PendingHead>,
    interim_sent: bool,
    response_queued: bool,
    closing_after_write: bool,
    close_after_stream: bool,
    force_close: bool,
    eof: bool,
    closed: bool,
    read_deadline: Instant,
    write_deadline: Option<Instant>,
    stream: Option<ActiveStream>,
}

#[cfg(unix)]
impl Connection {
    fn new(
        stream: TcpStream,
        remote_addr: std::net::SocketAddr,
        now: Instant,
        timeouts: &Timeouts,
    ) -> Self {
        Self {
            socket: stream,
            remote_addr,
            pending: Vec::with_capacity(READ_CHUNK),
            out: Vec::with_capacity(INITIAL_WRITE_BUF),
            out_pos: 0,
            head: None,
            interim_sent: false,
            response_queued: false,
            closing_after_write: false,
            close_after_stream: false,
            force_close: false,
            eof: false,
            closed: false,
            read_deadline: now + timeouts.read,
            write_deadline: None,
            stream: None,
        }
    }

    fn can_read(&self) -> bool {
        !self.closed && !self.eof && !self.response_queued
    }

    fn has_output(&self) -> bool {
        self.out_pos < self.out.len()
    }
}

#[cfg(unix)]
struct Multiplexer<'a, F> {
    limits: Limits,
    timeouts: Timeouts,
    shutdown: &'a AtomicBool,
    handler: F,
    date_cache: DateCache,
    scratch: Vec<u8>,
    served_requests: usize,
    max_requests: usize,
    rss: RssMonitor,
    draining: bool,
    drain_deadline: Option<Instant>,
    recycle_requested: bool,
}

#[cfg(unix)]
fn read_connection(conn: &mut Connection, chunk: &mut [u8; READ_CHUNK]) {
    let mut budget = READ_BUDGET_PER_EVENT;
    while budget > 0 && conn.can_read() {
        let limit = budget.min(READ_CHUNK);
        match conn.socket.read(&mut chunk[..limit]) {
            Ok(0) => {
                conn.eof = true;
                break;
            }
            Ok(read) => {
                conn.pending.extend_from_slice(&chunk[..read]);
                budget = budget.saturating_sub(read);
            }
            Err(error) if error.kind() == io::ErrorKind::Interrupted => continue,
            Err(error) if error.kind() == io::ErrorKind::WouldBlock => break,
            Err(_) => {
                conn.closed = true;
                break;
            }
        }
    }
}

#[cfg(unix)]
fn flush_connection(conn: &mut Connection, timeouts: &Timeouts, now: Instant) -> bool {
    while conn.has_output() {
        match conn.socket.write(&conn.out[conn.out_pos..]) {
            Ok(0) => return true,
            Ok(written) => {
                conn.out_pos += written;
                if !conn.has_output() {
                    conn.out.clear();
                    conn.out_pos = 0;
                    conn.write_deadline = None;
                } else {
                    conn.write_deadline = Some(now + timeouts.write);
                }
            }
            Err(error) if error.kind() == io::ErrorKind::Interrupted => continue,
            Err(error) if error.kind() == io::ErrorKind::WouldBlock => {
                if conn.write_deadline.is_none() {
                    conn.write_deadline = Some(now + timeouts.write);
                }
                return false;
            }
            Err(_) => return true,
        }
    }
    false
}

#[cfg(unix)]
impl<F> Multiplexer<'_, F>
where
    F: FnMut(&Incoming<'_>) -> HandlerResponse,
{
    fn queue_error(&mut self, conn: &mut Connection, status: u16, now: Instant) {
        let date = self.date_cache.current().to_string();
        let meta = ResponseMeta {
            http_10: false,
            head_only: false,
            keep_alive: false,
            date: &date,
        };
        let _ = write_response_into(
            &mut conn.out,
            &mut self.scratch,
            &meta,
            &Response::error(status),
        );
        conn.head = None;
        conn.pending.clear();
        conn.interim_sent = false;
        conn.response_queued = true;
        conn.closing_after_write = true;
        conn.write_deadline = Some(now + self.timeouts.write);
    }

    fn pump_stream(&mut self, conn: &mut Connection, now: Instant) -> bool {
        let Some(mut stream) = conn.stream.take() else {
            return false;
        };
        for _ in 0..STREAM_PUMPS_PER_ADVANCE {
            match (stream.next)() {
                StreamStep::Chunk(chunk) => {
                    if chunk.is_empty() {
                        continue;
                    }
                    if stream.http_10 {
                        conn.out.extend_from_slice(&chunk);
                    } else {
                        let _ = write!(conn.out, "{:x}\r\n", chunk.len());
                        conn.out.extend_from_slice(&chunk);
                        conn.out.extend_from_slice(b"\r\n");
                    }
                    conn.write_deadline = Some(now + self.timeouts.write);
                    conn.stream = Some(stream);
                    return false;
                }
                StreamStep::End => {
                    if !stream.http_10 {
                        conn.out.extend_from_slice(b"0\r\n\r\n");
                    }
                    let close = !stream.keep_alive || conn.close_after_stream;
                    conn.closing_after_write = close;
                    if conn.has_output() {
                        conn.write_deadline = Some(now + self.timeouts.write);
                    } else if close {
                        conn.closed = true;
                        return true;
                    } else {
                        conn.response_queued = false;
                        conn.read_deadline = now + self.timeouts.read;
                    }
                    return false;
                }
                StreamStep::Failed => {
                    conn.closed = true;
                    return true;
                }
            }
        }
        conn.stream = Some(stream);
        false
    }

    fn advance(&mut self, conn: &mut Connection, now: Instant) -> bool {
        if conn.closed {
            return true;
        }

        if conn.response_queued && conn.stream.is_none() && !conn.has_output() {
            conn.response_queued = false;
            if conn.closing_after_write {
                return true;
            }
            conn.read_deadline = now + self.timeouts.read;
        }

        if conn.has_output() && conn.write_deadline.is_some_and(|deadline| now >= deadline) {
            return true;
        }
        if conn.stream.is_none() && !conn.response_queued && now >= conn.read_deadline {
            return true;
        }
        if self.draining
            && conn.stream.is_none()
            && !conn.response_queued
            && conn.head.is_none()
            && conn.pending.is_empty()
            && self.drain_deadline.is_some_and(|deadline| now >= deadline)
        {
            return true;
        }

        if conn.stream.is_some() && !conn.has_output() {
            if self.pump_stream(conn, now) {
                return true;
            }
            if conn.stream.is_some() || conn.response_queued || conn.has_output() {
                return false;
            }
        }
        if conn.response_queued {
            return false;
        }

        if conn.head.is_none() {
            match parse_head(&conn.pending, &self.limits) {
                Ok(Some((head, head_len))) => {
                    if head.has_unsupported_expect() {
                        self.queue_error(conn, 417, now);
                        return false;
                    }
                    let fixed_total = if head.chunked {
                        None
                    } else {
                        match head_len.checked_add(head.content_length) {
                            Some(total) => Some(total),
                            None => {
                                self.queue_error(conn, 400, now);
                                return false;
                            }
                        }
                    };
                    let expect_continue = head.expects_continue();
                    let need_continue = if head.chunked {
                        matches!(
                            decode_chunked(&conn.pending[head_len..], self.limits.max_body_bytes),
                            Ok(None)
                        )
                    } else {
                        head.content_length > 0
                            && fixed_total.is_some_and(|total| conn.pending.len() < total)
                    };
                    conn.head = Some(PendingHead { head, head_len });
                    if expect_continue && need_continue && !conn.interim_sent {
                        conn.out.extend_from_slice(b"HTTP/1.1 100 Continue\r\n\r\n");
                        conn.interim_sent = true;
                        if conn.write_deadline.is_none() {
                            conn.write_deadline = Some(now + self.timeouts.write);
                        }
                    }
                }
                Ok(None) => {
                    return conn.eof;
                }
                Err(error) => {
                    self.queue_error(conn, status_for(error), now);
                    return false;
                }
            }
        }

        let Some(pending_head) = conn.head.as_ref() else {
            return false;
        };
        let head_len = pending_head.head_len;
        let mut chunked_body: Option<(Vec<u8>, usize)> = None;
        let total = if pending_head.head.chunked {
            match decode_chunked(&conn.pending[head_len..], self.limits.max_body_bytes) {
                Ok(Some((body, consumed))) => {
                    let Some(total) = head_len.checked_add(consumed) else {
                        self.queue_error(conn, 400, now);
                        return false;
                    };
                    chunked_body = Some((body, total));
                    total
                }
                Ok(None) => return conn.eof,
                Err(error) => {
                    self.queue_error(conn, status_for(error), now);
                    return false;
                }
            }
        } else {
            let Some(total) = head_len.checked_add(pending_head.head.content_length) else {
                self.queue_error(conn, 400, now);
                return false;
            };
            if conn.pending.len() < total {
                return conn.eof;
            }
            total
        };

        let Some(pending_head) = conn.head.take() else {
            return false;
        };
        let reply = {
            let body: &[u8] = match &chunked_body {
                Some((body, _)) => body.as_slice(),
                None => &conn.pending[head_len..total],
            };
            let incoming = Incoming {
                head: &pending_head.head,
                body,
                remote_addr: conn.remote_addr,
            };
            (self.handler)(&incoming)
        };

        enum PreparedReply {
            Buffered(Response),
            Stream(StreamingResponse),
        }

        let prepared = match reply {
            HandlerResponse::Buffered(response) => {
                let response = if valid_response(&response) {
                    response
                } else {
                    Response::error(500)
                };
                PreparedReply::Buffered(response)
            }
            HandlerResponse::Stream(stream) => {
                let headers_ok = (200..=599).contains(&stream.status)
                    && stream
                        .headers
                        .iter()
                        .all(|(name, value)| valid_header_name(name) && valid_header_value(value));
                let bodyless =
                    (100..200).contains(&stream.status) || matches!(stream.status, 204 | 205 | 304);
                if !headers_ok {
                    PreparedReply::Buffered(Response::error(500))
                } else if bodyless || pending_head.head.method == "HEAD" {
                    PreparedReply::Buffered(Response {
                        status: stream.status,
                        headers: stream.headers,
                        body: Vec::new(),
                    })
                } else {
                    PreparedReply::Stream(stream)
                }
            }
        };

        let served_next = self.served_requests.saturating_add(1);
        let rss_exceeded = self.rss.exceeded(now);
        let reached_limit =
            (self.max_requests > 0 && served_next >= self.max_requests) || rss_exceeded;
        self.served_requests = served_next;
        if reached_limit && !self.draining {
            self.draining = true;
            self.drain_deadline = Some(now + DRAIN_IDLE_TIMEOUT);
            self.recycle_requested = true;
        }
        let keep_alive = pending_head.head.keep_alive
            && !self.shutdown.load(Ordering::Relaxed)
            && !reached_limit
            && !conn.force_close
            && !self.draining
            && !conn.eof;
        let date = self.date_cache.current().to_string();

        match prepared {
            PreparedReply::Buffered(response) => {
                let meta = ResponseMeta {
                    http_10: pending_head.head.http_10,
                    head_only: pending_head.head.method == "HEAD",
                    keep_alive,
                    date: &date,
                };
                let _ = write_response_into(&mut conn.out, &mut self.scratch, &meta, &response);
                conn.response_queued = true;
                conn.closing_after_write = !keep_alive;
                conn.write_deadline = Some(now + self.timeouts.write);
                conn.read_deadline = now + self.timeouts.read;
            }
            PreparedReply::Stream(stream) => {
                let http_10 = pending_head.head.http_10;
                let stream_keep_alive = keep_alive && !http_10;
                let stream_meta = ResponseMeta {
                    http_10,
                    head_only: false,
                    keep_alive: stream_keep_alive,
                    date: &date,
                };
                let _ = write_stream_head(
                    &mut conn.out,
                    &mut self.scratch,
                    &stream_meta,
                    stream.status,
                    &stream.headers,
                    !http_10,
                );
                conn.stream = Some(ActiveStream {
                    next: stream.next,
                    http_10,
                    keep_alive: stream_keep_alive,
                });
                conn.response_queued = true;
                conn.closing_after_write = !stream_keep_alive;
                conn.write_deadline = Some(now + self.timeouts.write);
                conn.read_deadline = now + self.timeouts.read;
            }
        }

        conn.interim_sent = false;
        if total <= conn.pending.len() {
            let remaining = conn.pending.len() - total;
            if total > 0 {
                conn.pending.drain(..total);
            }
            if conn.pending.capacity() > PENDING_SHRINK_THRESHOLD && remaining < PENDING_SHRINK_TO {
                conn.pending.shrink_to(PENDING_SHRINK_TO);
            }
        } else {
            conn.pending.clear();
        }
        false
    }

    fn poll_timeout_ms(&self, conns: &[Connection], now: Instant) -> i32 {
        let mut timeout = POLL_MAX_TIMEOUT_MS;
        for conn in conns {
            if conn.stream.is_some() && !conn.has_output() {
                return 0;
            }
            if let Some(deadline) = conn.write_deadline {
                timeout = timeout.min(deadline_ms(deadline, now));
            }
            if conn.stream.is_none() && !conn.response_queued {
                timeout = timeout.min(deadline_ms(conn.read_deadline, now));
                if let Some(deadline) = self.drain_deadline
                    && conn.head.is_none()
                    && conn.pending.is_empty()
                {
                    timeout = timeout.min(deadline_ms(deadline, now));
                }
            }
        }
        timeout
    }
}

#[cfg(unix)]
fn deadline_ms(deadline: Instant, now: Instant) -> i32 {
    if deadline <= now {
        return 0;
    }
    let millis = deadline.saturating_duration_since(now).as_millis();
    i32::try_from(millis.min(i32::MAX as u128)).unwrap_or(i32::MAX)
}

#[cfg(unix)]
fn serve_multiplexed<F>(
    listener: TcpListener,
    limits: &Limits,
    timeouts: &Timeouts,
    shutdown: &AtomicBool,
    max_requests: usize,
    max_rss_bytes: u64,
    handler: F,
) where
    F: FnMut(&Incoming<'_>) -> HandlerResponse,
{
    if listener.set_nonblocking(true).is_err() {
        return;
    }
    let listener_fd: RawFd = listener.as_raw_fd();
    let mut event_loop = Multiplexer {
        limits: limits.clone(),
        timeouts: timeouts.clone(),
        shutdown,
        handler,
        date_cache: DateCache::new(),
        scratch: Vec::with_capacity(INITIAL_WRITE_BUF),
        served_requests: 0,
        max_requests,
        rss: RssMonitor::new(max_rss_bytes),
        draining: false,
        drain_deadline: None,
        recycle_requested: false,
    };
    let mut conns: Vec<Connection> = Vec::new();
    let mut read_chunk = [0u8; READ_CHUNK];

    loop {
        let shutting_down = shutdown.load(Ordering::Relaxed);
        if shutting_down {
            event_loop.draining = true;
            for conn in &mut conns {
                conn.force_close = true;
                if conn.stream.is_some() {
                    conn.close_after_stream = true;
                } else if conn.response_queued || conn.has_output() {
                    conn.closing_after_write = true;
                } else {
                    conn.closed = true;
                }
            }
        }
        if conns.is_empty() && (shutting_down || event_loop.draining) {
            break;
        }

        let mut fds: Vec<libc::pollfd> = Vec::with_capacity(conns.len() + 1);
        let mut map: Vec<Option<usize>> = Vec::with_capacity(conns.len() + 1);
        if !shutting_down && !event_loop.draining {
            fds.push(libc::pollfd {
                fd: listener_fd,
                events: libc::POLLIN,
                revents: 0,
            });
            map.push(None);
        }
        for (index, conn) in conns.iter().enumerate() {
            let mut events = 0;
            if conn.can_read() {
                events |= libc::POLLIN;
            }
            if conn.has_output() {
                events |= libc::POLLOUT;
            }
            fds.push(libc::pollfd {
                fd: conn.socket.as_raw_fd(),
                events,
                revents: 0,
            });
            map.push(Some(index));
        }

        let timeout = event_loop.poll_timeout_ms(&conns, Instant::now());
        let result = unsafe { libc::poll(fds.as_mut_ptr(), fds.len() as libc::nfds_t, timeout) };
        if result < 0 {
            let error = io::Error::last_os_error();
            if error.kind() == io::ErrorKind::Interrupted {
                continue;
            }
        }
        let now = Instant::now();

        for (entry, mapped) in fds.iter().zip(map.iter()) {
            match mapped {
                None => {
                    if entry.revents & (libc::POLLIN | libc::POLLERR | libc::POLLHUP) == 0 {
                        continue;
                    }
                    loop {
                        match listener.accept() {
                            Ok((stream, peer)) => {
                                let _ = stream.set_nonblocking(true);
                                let _ = stream.set_nodelay(true);
                                conns.push(Connection::new(stream, peer, now, timeouts));
                            }
                            Err(error) if error.kind() == io::ErrorKind::WouldBlock => break,
                            Err(error) if error.kind() == io::ErrorKind::Interrupted => continue,
                            Err(_) => break,
                        }
                    }
                }
                Some(index) => {
                    let Some(conn) = conns.get_mut(*index) else {
                        continue;
                    };
                    if entry.revents & (libc::POLLERR | libc::POLLNVAL) != 0 {
                        conn.closed = true;
                        continue;
                    }
                    if entry.revents & (libc::POLLIN | libc::POLLHUP) != 0 && conn.can_read() {
                        read_connection(conn, &mut read_chunk);
                    }
                    if entry.revents & libc::POLLOUT != 0
                        && !conn.closed
                        && flush_connection(conn, &event_loop.timeouts, now)
                    {
                        conn.closed = true;
                    }
                }
            }
        }

        let mut index = 0;
        while index < conns.len() {
            let remove = conns[index].closed || event_loop.advance(&mut conns[index], now);
            if remove {
                conns.remove(index);
            } else {
                index += 1;
            }
        }
        if event_loop.draining {
            for conn in &mut conns {
                conn.force_close = true;
                // keep-alive responses already promised on the wire stay
                // reusable for one final request advertised as close
                if shutting_down {
                    if conn.stream.is_some() {
                        conn.close_after_stream = true;
                    } else if conn.response_queued || conn.has_output() {
                        conn.closing_after_write = true;
                    } else {
                        conn.closed = true;
                    }
                }
            }
        }
    }
}

fn write_stream_head(
    writer: &mut impl Write,
    out: &mut Vec<u8>,
    meta: &ResponseMeta<'_>,
    status: u16,
    headers: &[(String, String)],
    chunked: bool,
) -> io::Result<()> {
    let version = if meta.http_10 { "HTTP/1.0" } else { "HTTP/1.1" };
    out.clear();
    write!(out, "{version} {status} {}\r\n", reason_phrase(status))?;
    for (name, value) in headers {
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
    write!(
        out,
        "connection: {}\r\n",
        if meta.keep_alive {
            "keep-alive"
        } else {
            "close"
        }
    )?;
    if chunked {
        out.extend_from_slice(b"transfer-encoding: chunked\r\n");
    }
    out.extend_from_slice(b"\r\n");
    writer.write_all(out)?;
    writer.flush()
}

/// Blocking fallback used on platforms without `poll(2)`.
#[cfg(not(unix))]
fn serve_blocking<F>(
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

#[cfg(not(unix))]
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
#[cfg(not(unix))]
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

    #[test]
    fn slow_connection_does_not_block_another_client() {
        let (port, shutdown, handle) =
            spawn_server(|incoming| response(200, incoming.head.target.as_str()));

        let mut slow = TcpStream::connect(("127.0.0.1", port)).expect("connect slow");
        slow.set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        slow.write_all(b"GET /slow HTTP/1.1\r\nHost:")
            .expect("partial");

        let mut fast = TcpStream::connect(("127.0.0.1", port)).expect("connect fast");
        fast.set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        fast.write_all(b"GET /fast HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
            .expect("fast request");
        let reply = read_response(&mut fast);
        assert!(reply.ends_with("/fast"), "{reply}");

        slow.write_all(b" x\r\nConnection: close\r\n\r\n")
            .expect("finish slow");
        let reply = read_response(&mut slow);
        assert!(reply.ends_with("/slow"), "{reply}");

        shutdown.store(true, Ordering::Relaxed);
        handle.join().expect("server thread");
    }

    #[test]
    fn streams_chunks_incrementally_before_the_producer_finishes() {
        let (release_tx, release_rx) = std::sync::mpsc::channel::<()>();
        let release_rx = Arc::new(std::sync::Mutex::new(release_rx));
        let listener = TcpListener::bind(("127.0.0.1", 0)).expect("bind");
        let port = listener.local_addr().expect("addr").port();
        let shutdown = Arc::new(AtomicBool::new(false));
        let flag = Arc::clone(&shutdown);
        let handle = std::thread::spawn(move || {
            serve_streaming(
                listener,
                &Limits::default(),
                &Timeouts::default(),
                &flag,
                0,
                0,
                |_incoming| {
                    let release_rx = Arc::clone(&release_rx);
                    let mut call = 0usize;
                    HandlerResponse::Stream(StreamingResponse {
                        status: 200,
                        headers: vec![("content-type".to_string(), "text/plain".to_string())],
                        next: Box::new(move || {
                            call += 1;
                            match call {
                                1 => StreamStep::Chunk(b"one".to_vec()),
                                2 => {
                                    if let Ok(rx) = release_rx.lock() {
                                        let _ = rx.recv();
                                    }
                                    StreamStep::Chunk(b"two".to_vec())
                                }
                                _ => StreamStep::End,
                            }
                        }),
                    })
                },
            );
        });

        let mut stream = TcpStream::connect(("127.0.0.1", port)).expect("connect");
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        stream
            .write_all(b"GET /stream HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
            .expect("request");

        let mut seen = Vec::new();
        let mut chunk = [0u8; 512];
        while !String::from_utf8_lossy(&seen).contains("3\r\none\r\n") {
            let read = stream.read(&mut chunk).expect("read first chunk");
            assert!(read > 0, "connection closed before first chunk");
            seen.extend_from_slice(&chunk[..read]);
        }
        let headers = String::from_utf8_lossy(&seen);
        assert!(
            headers.contains("transfer-encoding: chunked\r\n"),
            "{headers}"
        );
        assert!(!headers.to_ascii_lowercase().contains("content-length:"));

        release_tx.send(()).expect("release second chunk");
        loop {
            match stream.read(&mut chunk) {
                Ok(0) => break,
                Ok(read) => seen.extend_from_slice(&chunk[..read]),
                Err(error) => panic!("read rest: {error}"),
            }
        }
        let all = String::from_utf8_lossy(&seen);
        assert!(all.contains("3\r\ntwo\r\n"), "{all}");
        assert!(all.ends_with("0\r\n\r\n"), "{all}");

        shutdown.store(true, Ordering::Relaxed);
        handle.join().expect("server thread");
    }

    #[test]
    fn shutdown_closes_idle_keep_alive_connections_promptly() {
        let (port, shutdown, handle) = spawn_server(|_| response(200, "ok"));
        let mut stream = TcpStream::connect(("127.0.0.1", port)).expect("connect");
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .expect("timeout");
        stream
            .write_all(b"GET /keep HTTP/1.1\r\nHost: x\r\n\r\n")
            .expect("request");
        let reply = read_response(&mut stream);
        assert!(reply.ends_with("ok"), "{reply}");
        assert!(
            reply
                .to_ascii_lowercase()
                .contains("connection: keep-alive\r\n"),
            "{reply}"
        );

        shutdown.store(true, Ordering::Relaxed);
        handle
            .join()
            .expect("server exits while idle connection is open");
    }
}
