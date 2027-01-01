//! `Stride\Rt\Server`: the experimental worker loop binding.
//!
//! `run` never returns until SIGTERM/SIGINT (or a bind failure, which throws).
//! The PHP handler receives one assoc array per request and must return
//! `[status, [[name, value], ...], body]`; anything else becomes a 500 and the
//! worker keeps serving. Handler exceptions are taken out of the executor
//! globals here so one failed request cannot poison the next.

use std::collections::HashMap;
use std::net::TcpListener;
#[cfg(unix)]
use std::os::unix::io::{FromRawFd, IntoRawFd};
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use ext_php_rs::binary::Binary;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendCallable, Zval};
use ext_php_rs::zend::ExecutorGlobals;
use stride_http::server::{
    HandlerResponse, Incoming, Response, StreamStep, StreamingResponse, Timeouts, serve_streaming,
};
use stride_http::{Limits, RequestHead};

#[php_class]
#[php(name = "Stride\\Rt\\Server")]
pub struct Server;

static SHUTDOWN: AtomicBool = AtomicBool::new(false);
const LISTEN_BACKLOG: libc::c_int = 1024;

#[cfg(unix)]
extern "C" fn on_signal(_signal: libc::c_int) {
    SHUTDOWN.store(true, Ordering::Relaxed);
}

#[cfg(unix)]
fn install_signal_handlers() {
    // SAFETY: `on_signal` is a plain extern fn that only stores to an atomic;
    // that is the whole handler contract. Ignore SIGPIPE so a client disconnect
    // mid-write returns EPIPE instead of killing the worker process.
    unsafe {
        libc::signal(libc::SIGPIPE, libc::SIG_IGN);
        libc::signal(libc::SIGTERM, on_signal as *const () as usize);
        libc::signal(libc::SIGINT, on_signal as *const () as usize);
    }
}

struct Config {
    limits: Limits,
    timeouts: Timeouts,
    max_requests: usize,
    max_rss_bytes: u64,
}

fn config_from(options: &HashMap<String, i64>) -> Result<Config, String> {
    let mut limits = Limits::default();
    let mut timeouts = Timeouts::default();
    let mut max_requests = 0usize;
    let mut max_rss_bytes = 0u64;

    for (key, value) in options {
        match key.as_str() {
            "max_header_bytes" => limits.max_header_bytes = bounded(key, *value, 256, 1_048_576)?,
            "max_headers" => limits.max_headers = bounded(key, *value, 1, 10_000)?,
            "max_body_bytes" => limits.max_body_bytes = bounded(key, *value, 0, i64::MAX)?,
            "max_requests" => max_requests = bounded(key, *value, 0, i64::MAX)?,
            "max_rss_bytes" => {
                max_rss_bytes = u64::try_from(bounded(key, *value, 0, i64::MAX)?)
                    .map_err(|_| format!("server option '{key}' is out of range"))?;
            }
            "read_timeout_ms" => {
                timeouts.read = Duration::from_millis(bounded(key, *value, 1, i64::MAX)? as u64)
            }
            "write_timeout_ms" => {
                timeouts.write = Duration::from_millis(bounded(key, *value, 1, i64::MAX)? as u64);
            }
            _ => return Err(format!("unknown server option '{key}'")),
        }
    }

    Ok(Config {
        limits,
        timeouts,
        max_requests,
        max_rss_bytes,
    })
}

fn bounded(name: &str, value: i64, min: i64, max: i64) -> Result<usize, String> {
    if !(min..=max).contains(&value) {
        return Err(format!(
            "server option '{name}' must be between {min} and {max}"
        ));
    }

    usize::try_from(value).map_err(|_| format!("server option '{name}' is out of range"))
}

#[php_impl]
impl Server {
    pub fn run(
        handler: ZendCallable<'_>,
        host: &str,
        port: i64,
        options: HashMap<String, i64>,
    ) -> PhpResult<()> {
        let config = config_from(&options).map_err(PhpException::from_message)?;
        let port = u16::try_from(port).map_err(|_| {
            PhpException::from_message("port must be between 0 and 65535".to_string())
        })?;
        let listener = bind_listener(host, port).map_err(|error| {
            PhpException::from_message(format!("cannot bind {host}:{port}: {error}"))
        })?;

        SHUTDOWN.store(false, Ordering::Relaxed);
        #[cfg(unix)]
        install_signal_handlers();

        serve_listener(listener, &config, &handler);

        Ok(())
    }

    pub fn bind(host: &str, port: i64) -> PhpResult<i64> {
        #[cfg(unix)]
        {
            let port = u16::try_from(port).map_err(|_| {
                PhpException::from_message("port must be between 0 and 65535".to_string())
            })?;
            let listener = bind_listener(host, port).map_err(|error| {
                PhpException::from_message(format!("cannot bind {host}:{port}: {error}"))
            })?;
            let fd = listener.into_raw_fd();
            Ok(i64::from(fd))
        }
        #[cfg(not(unix))]
        {
            let _ = (host, port);
            Err(PhpException::from_message(
                "shared listener bind is only supported on unix".to_string(),
            ))
        }
    }

    pub fn run_with_fd(
        fd: i64,
        handler: ZendCallable<'_>,
        options: HashMap<String, i64>,
    ) -> PhpResult<()> {
        let config = config_from(&options).map_err(PhpException::from_message)?;
        #[cfg(unix)]
        {
            let raw = i32::try_from(fd).map_err(|_| {
                PhpException::from_message("listener fd is out of range".to_string())
            })?;
            // SAFETY: `Server::bind` returned this listener fd and fork inherits
            // the open file description into each worker process.
            let listener = unsafe { TcpListener::from_raw_fd(raw) };
            SHUTDOWN.store(false, Ordering::Relaxed);
            install_signal_handlers();
            serve_listener(listener, &config, &handler);
            Ok(())
        }
        #[cfg(not(unix))]
        {
            let _ = (fd, handler, config);
            Err(PhpException::from_message(
                "shared listener run is only supported on unix".to_string(),
            ))
        }
    }
}

fn serve_listener(listener: TcpListener, config: &Config, handler: &ZendCallable<'_>) {
    serve_streaming(
        listener,
        &config.limits,
        &config.timeouts,
        &SHUTDOWN,
        config.max_requests,
        config.max_rss_bytes,
        |incoming| call_handler(handler, incoming),
    );
}

fn call_handler(handler: &ZendCallable<'_>, incoming: &Incoming<'_>) -> HandlerResponse {
    let Some(request) = request_zval(incoming.head, incoming.body, incoming.remote_addr) else {
        return HandlerResponse::Buffered(Response::error(500));
    };

    match handler.try_call(vec![&request]) {
        Ok(returned) => parse_response(&returned)
            .unwrap_or_else(|| HandlerResponse::Buffered(Response::error(500))),
        Err(_) => {
            // `try_call` reports the exception but leaves it pending in the
            // executor globals; take it out or it poisons every later request.
            let _ = ExecutorGlobals::take_exception();
            HandlerResponse::Buffered(Response::error(500))
        }
    }
}

fn zval<T: IntoZval>(value: T) -> Option<Zval> {
    value.into_zval(false).ok()
}

fn request_zval(
    head: &RequestHead,
    body: &[u8],
    remote_addr: std::net::SocketAddr,
) -> Option<Zval> {
    let (path, query_string) = match head.target.split_once('?') {
        Some((path, query)) => (path, query),
        None => (head.target.as_str(), ""),
    };

    let mut headers: Vec<(String, Vec<u8>)> = Vec::with_capacity(head.headers.len());
    let mut header_index: HashMap<&str, usize> = HashMap::with_capacity(head.headers.len());
    for (name, value) in &head.headers {
        if let Some(&idx) = header_index.get(name.as_str()) {
            let existing = &mut headers[idx].1;
            if name == "cookie" {
                existing.extend_from_slice(b"; ");
            } else {
                existing.extend_from_slice(b", ");
            }
            existing.extend_from_slice(value);
        } else {
            header_index.insert(name.as_str(), headers.len());
            headers.push((name.clone(), value.clone()));
        }
    }
    let headers: Vec<(String, Binary<u8>)> = headers
        .into_iter()
        .map(|(name, value)| (name, Binary::new(value)))
        .collect();

    let entries: Vec<(String, Zval)> = vec![
        ("method".to_string(), zval(head.method.clone())?),
        ("target".to_string(), zval(head.target.clone())?),
        ("path".to_string(), zval(path.to_string())?),
        ("query_string".to_string(), zval(query_string.to_string())?),
        (
            "version".to_string(),
            zval(if head.http_10 { "1.0" } else { "1.1" })?,
        ),
        ("headers".to_string(), zval(headers)?),
        ("body".to_string(), zval(Binary::new(body.to_vec()))?),
        (
            "remote_addr".to_string(),
            zval(remote_addr.ip().to_string())?,
        ),
    ];

    zval(entries)
}

fn parse_response(returned: &Zval) -> Option<HandlerResponse> {
    let table = returned.array()?;
    let status = u16::try_from(table.get(0_i64)?.long()?).ok()?;

    let header_table = table.get(1_i64)?.array()?;
    let mut headers = Vec::with_capacity(header_table.len());
    for (_key, pair) in header_table.iter() {
        let pair = pair.array()?;
        headers.push((
            pair.get(0_i64)?.str()?.to_string(),
            pair.get(1_i64)?.str()?.to_string(),
        ));
    }

    if let Some(next) = table.get(3_i64)
        && !next.is_null()
    {
        let next = ZendCallable::new_owned(next.shallow_clone()).ok()?;
        return Some(HandlerResponse::Stream(StreamingResponse {
            status,
            headers,
            next: Box::new(move || match next.try_call(Vec::new()) {
                Ok(value) => {
                    if let Some(text) = value.string() {
                        StreamStep::Chunk(text.into_bytes())
                    } else if value.is_null() {
                        StreamStep::End
                    } else if value.bool() == Some(false) {
                        StreamStep::Failed
                    } else {
                        StreamStep::End
                    }
                }
                Err(_) => {
                    let _ = ExecutorGlobals::take_exception();
                    StreamStep::Failed
                }
            }),
        }));
    }

    Some(HandlerResponse::Buffered(Response {
        status,
        headers,
        body: table.get(2_i64)?.binary::<u8>()?,
    }))
}

#[cfg(unix)]
fn bind_listener(host: &str, port: u16) -> std::io::Result<std::net::TcpListener> {
    use std::net::ToSocketAddrs;
    use std::os::unix::io::FromRawFd;

    let addresses: Vec<std::net::SocketAddr> = (host, port).to_socket_addrs()?.collect();
    if addresses.is_empty() {
        return Err(std::io::Error::new(
            std::io::ErrorKind::AddrNotAvailable,
            "host did not resolve",
        ));
    }

    let mut last_error = None;
    for address in addresses {
        let socket = unsafe { libc::socket(address_ip_family(&address), libc::SOCK_STREAM, 0) };
        if socket < 0 {
            last_error = Some(std::io::Error::last_os_error());
            continue;
        }

        let cloexec = unsafe { libc::fcntl(socket, libc::F_SETFD, libc::FD_CLOEXEC) };
        if cloexec != 0 {
            last_error = Some(std::io::Error::last_os_error());
            unsafe { libc::close(socket) };
            continue;
        }

        let option = |name: libc::c_int, value: libc::c_int| -> std::io::Result<()> {
            let result = unsafe {
                libc::setsockopt(
                    socket,
                    libc::SOL_SOCKET,
                    name,
                    &raw const value as *const libc::c_void,
                    std::mem::size_of::<libc::c_int>() as u32,
                )
            };
            if result != 0 {
                return Err(std::io::Error::last_os_error());
            }
            Ok(())
        };

        let bind_result = option(libc::SO_REUSEADDR, 1)
            .and_then(|()| option(libc::SO_REUSEPORT, 1))
            .and_then(|()| unsafe { bind_and_listen(socket, &address) });

        match bind_result {
            Ok(()) => return Ok(unsafe { std::net::TcpListener::from_raw_fd(socket) }),
            Err(error) => {
                unsafe { libc::close(socket) };
                last_error = Some(error);
            }
        }
    }

    Err(last_error.unwrap_or_else(|| {
        std::io::Error::new(std::io::ErrorKind::AddrNotAvailable, "cannot bind address")
    }))
}

#[cfg(unix)]
fn address_ip_family(address: &std::net::SocketAddr) -> libc::c_int {
    match address {
        std::net::SocketAddr::V4(_) => libc::AF_INET,
        std::net::SocketAddr::V6(_) => libc::AF_INET6,
    }
}

/// # Safety
/// `socket` must be a fresh stream socket; `address` is converted into the
/// matching C `sockaddr` for its family, which outlives the `bind` call.
#[cfg(unix)]
unsafe fn bind_and_listen(
    socket: libc::c_int,
    address: &std::net::SocketAddr,
) -> std::io::Result<()> {
    let result = match address {
        std::net::SocketAddr::V4(v4) => {
            let mut sockaddr: libc::sockaddr_in = unsafe { std::mem::zeroed() };
            sockaddr.sin_family = libc::AF_INET as libc::sa_family_t;
            sockaddr.sin_port = v4.port().to_be();
            sockaddr.sin_addr = libc::in_addr {
                s_addr: u32::from_ne_bytes(v4.ip().octets()),
            };
            unsafe {
                libc::bind(
                    socket,
                    &raw const sockaddr as *const libc::sockaddr,
                    std::mem::size_of::<libc::sockaddr_in>() as u32,
                )
            }
        }
        std::net::SocketAddr::V6(v6) => {
            let mut sockaddr: libc::sockaddr_in6 = unsafe { std::mem::zeroed() };
            sockaddr.sin6_family = libc::AF_INET6 as libc::sa_family_t;
            sockaddr.sin6_port = v6.port().to_be();
            sockaddr.sin6_addr = libc::in6_addr {
                s6_addr: v6.ip().octets(),
            };
            sockaddr.sin6_flowinfo = v6.flowinfo().to_be();
            sockaddr.sin6_scope_id = v6.scope_id();
            unsafe {
                libc::bind(
                    socket,
                    &raw const sockaddr as *const libc::sockaddr,
                    std::mem::size_of::<libc::sockaddr_in6>() as u32,
                )
            }
        }
    };

    if result == 0 && unsafe { libc::listen(socket, LISTEN_BACKLOG) } != 0 {
        return Err(std::io::Error::last_os_error());
    }
    if result != 0 {
        return Err(std::io::Error::last_os_error());
    }

    Ok(())
}

#[cfg(not(unix))]
fn bind_listener(host: &str, port: u16) -> std::io::Result<std::net::TcpListener> {
    // SO_REUSEPORT setup is unix-only; other platforms get a plain bind and
    // `workers > 1` will fail there with address-in-use, as documented.
    std::net::TcpListener::bind((host, port))
}
