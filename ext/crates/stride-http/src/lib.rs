//! HTTP/1.1 request head parsing and framing for the experimental worker.
//!
//! Only what a request needs before dispatch: the request line, headers, keep-alive
//! decision and body length. Chunked bodies are rejected until the worker supports them.

pub mod server;

use httparse::{EMPTY_HEADER, Request};
use thiserror::Error;

const MAX_HEADERS: usize = 100;
const MAX_HEADER_BYTES: usize = 16 * 1024;
const MAX_BODY_BYTES: usize = 1_048_576;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Limits {
    pub max_header_bytes: usize,
    pub max_headers: usize,
    pub max_body_bytes: usize,
}

impl Default for Limits {
    fn default() -> Self {
        Self {
            max_header_bytes: MAX_HEADER_BYTES,
            max_headers: MAX_HEADERS,
            max_body_bytes: MAX_BODY_BYTES,
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct RequestHead {
    pub method: String,
    pub target: String,
    pub http_10: bool,
    /// Names are lowercased; values keep their bytes (HTTP allows obs-text).
    pub headers: Vec<(String, Vec<u8>)>,
    pub keep_alive: bool,
    pub content_length: usize,
}

impl RequestHead {
    pub fn header(&self, name: &str) -> Option<&[u8]> {
        self.headers
            .iter()
            .find(|(key, _)| key.eq_ignore_ascii_case(name))
            .map(|(_, value)| value.as_slice())
    }

    pub fn expects_continue(&self) -> bool {
        if self.http_10 {
            return false;
        }
        self.header("expect")
            .is_some_and(|value| value.trim_ascii().eq_ignore_ascii_case(b"100-continue"))
    }

    pub fn has_unsupported_expect(&self) -> bool {
        if self.http_10 {
            return false;
        }
        self.headers.iter().any(|(name, value)| {
            name == "expect" && {
                let trimmed = value.trim_ascii();
                !trimmed.is_empty() && !trimmed.eq_ignore_ascii_case(b"100-continue")
            }
        })
    }
}

#[derive(Debug, Error, PartialEq, Eq)]
pub enum ParseError {
    #[error("invalid request: {0}")]
    Invalid(&'static str),
    #[error("the request head exceeds {0} bytes")]
    HeaderTooLarge(usize),
    #[error("the request has more than {0} headers")]
    TooManyHeaders(usize),
    #[error("the request body exceeds {0} bytes")]
    BodyTooLarge(usize),
    #[error("chunked bodies are not supported yet")]
    ChunkedBody,
}

/// Parses one request head. `Ok(None)` means the buffer does not hold a full head yet.
///
/// The returned offset is where the body starts.
pub fn parse_head(
    buffer: &[u8],
    limits: &Limits,
) -> Result<Option<(RequestHead, usize)>, ParseError> {
    let mut stack_headers = [EMPTY_HEADER; MAX_HEADERS];
    let mut heap_headers;
    let header_slots = if limits.max_headers <= MAX_HEADERS {
        &mut stack_headers[..limits.max_headers]
    } else {
        heap_headers = vec![EMPTY_HEADER; limits.max_headers];
        heap_headers.as_mut_slice()
    };
    let mut request = Request::new(header_slots);

    let status = match request.parse(buffer) {
        Ok(status) => status,
        Err(httparse::Error::TooManyHeaders) => {
            return Err(ParseError::TooManyHeaders(limits.max_headers));
        }
        Err(error) => return Err(invalid(error, limits)),
    };

    let consumed = match status {
        httparse::Status::Complete(consumed) => consumed,
        httparse::Status::Partial => {
            if buffer.len() >= limits.max_header_bytes {
                return Err(ParseError::HeaderTooLarge(limits.max_header_bytes));
            }

            return Ok(None);
        }
    };

    if consumed > limits.max_header_bytes {
        return Err(ParseError::HeaderTooLarge(limits.max_header_bytes));
    }

    let method = request
        .method
        .ok_or(ParseError::Invalid("missing method"))?;
    let target = request
        .path
        .ok_or(ParseError::Invalid("missing request target"))?;
    let version = request
        .version
        .ok_or(ParseError::Invalid("missing HTTP version"))?;

    let http_10 = version == 0;
    let mut parsed = Vec::with_capacity(request.headers.len());
    for header in request.headers {
        parsed.push((header.name.to_ascii_lowercase(), header.value.to_vec()));
    }

    // validate Host before framing errors so malformed HTTP/1.1 requests get 400
    let mut host_count = 0usize;
    let mut first_host: Option<&[u8]> = None;
    for (name, value) in &parsed {
        if name == "host" {
            host_count += 1;
            if first_host.is_none() {
                first_host = Some(value.as_slice());
            }
        }
    }
    if host_count > 1 {
        return Err(ParseError::Invalid("multiple Host headers"));
    }
    if !http_10 && host_count == 0 {
        return Err(ParseError::Invalid("HTTP/1.1 requires a Host header"));
    }
    if let Some(host) = first_host
        && host.trim_ascii().is_empty()
    {
        return Err(ParseError::Invalid("empty Host header"));
    }

    let head = RequestHead {
        method: method.to_string(),
        target: target.to_string(),
        http_10,
        keep_alive: keep_alive(http_10, &parsed),
        content_length: body_length(&parsed, limits)?,
        headers: parsed,
    };

    Ok(Some((head, consumed)))
}

fn invalid(error: httparse::Error, limits: &Limits) -> ParseError {
    match error {
        httparse::Error::Version => ParseError::Invalid("unsupported HTTP version"),
        httparse::Error::Token => ParseError::Invalid("invalid token"),
        httparse::Error::NewLine => ParseError::Invalid("invalid line ending"),
        httparse::Error::Status => ParseError::Invalid("invalid status"),
        httparse::Error::HeaderName => ParseError::Invalid("invalid header name"),
        httparse::Error::HeaderValue => ParseError::Invalid("invalid header value"),
        httparse::Error::TooManyHeaders => ParseError::TooManyHeaders(limits.max_headers),
    }
}

fn keep_alive(http_10: bool, headers: &[(String, Vec<u8>)]) -> bool {
    let mut saw_close = false;
    let mut saw_keep_alive = false;
    for (name, value) in headers {
        if name != "connection" {
            continue;
        }
        for token in value.split(|byte| *byte == b',') {
            let token = token.trim_ascii();
            if token.eq_ignore_ascii_case(b"close") {
                saw_close = true;
            } else if token.eq_ignore_ascii_case(b"keep-alive") {
                saw_keep_alive = true;
            }
        }
    }

    if saw_close {
        false
    } else if saw_keep_alive {
        true
    } else {
        !http_10
    }
}

fn body_length(headers: &[(String, Vec<u8>)], limits: &Limits) -> Result<usize, ParseError> {
    let mut declared: Option<usize> = None;
    let mut saw_transfer_encoding = false;
    let mut saw_chunked = false;

    for (name, value) in headers {
        match name.as_str() {
            "content-length" => {
                let text = std::str::from_utf8(value)
                    .map_err(|_| ParseError::Invalid("invalid Content-Length"))?;
                let text = text.trim();
                if text.is_empty() || !text.bytes().all(|byte| byte.is_ascii_digit()) {
                    return Err(ParseError::Invalid("invalid Content-Length"));
                }
                let length: usize = text
                    .parse()
                    .map_err(|_| ParseError::Invalid("invalid Content-Length"))?;
                if declared.is_some_and(|previous| previous != length) {
                    return Err(ParseError::Invalid("conflicting Content-Length headers"));
                }
                declared = Some(length);
            }
            "transfer-encoding" => {
                saw_transfer_encoding = true;
                if value.split(|byte| *byte == b',').any(|token| {
                    let token = token.split(|byte| *byte == b';').next().unwrap_or(token);
                    token.trim_ascii().eq_ignore_ascii_case(b"chunked")
                }) {
                    saw_chunked = true;
                }
            }
            _ => {}
        }
    }

    if saw_transfer_encoding {
        if declared.is_some() {
            return Err(ParseError::Invalid(
                "Content-Length and Transfer-Encoding together",
            ));
        }
        if saw_chunked {
            return Err(ParseError::ChunkedBody);
        }

        return Err(ParseError::Invalid("unsupported Transfer-Encoding"));
    }

    let length = declared.unwrap_or(0);
    if length > limits.max_body_bytes {
        return Err(ParseError::BodyTooLarge(limits.max_body_bytes));
    }

    Ok(length)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn parse(raw: &str) -> Result<Option<(RequestHead, usize)>, ParseError> {
        parse_head(raw.as_bytes(), &Limits::default())
    }

    fn head(raw: &str) -> RequestHead {
        parse(raw).expect("valid head").expect("complete head").0
    }

    #[test]
    fn parses_a_get_with_its_target_and_headers() {
        let head = head(
            "GET /users?q=ada HTTP/1.1\r\nHost: example.test\r\nAccept: application/json\r\n\r\n",
        );

        assert_eq!("GET", head.method);
        assert_eq!("/users?q=ada", head.target);
        assert!(!head.http_10);
        assert_eq!(Some(b"example.test".as_slice()), head.header("host"));
        assert_eq!(Some(b"application/json".as_slice()), head.header("accept"));
        assert_eq!(0, head.content_length);
        assert!(head.keep_alive);
    }

    #[test]
    fn lowercases_header_names_and_keeps_obs_text_bytes() {
        let parsed = parse_head(
            b"GET / HTTP/1.1\r\nHost: x\r\nX-Odd: caf\xC3\xA9\r\n\r\n",
            &Limits::default(),
        )
        .expect("valid head")
        .expect("complete head")
        .0;

        assert_eq!(Some("café".as_bytes()), parsed.header("x-odd"));
    }

    #[test]
    fn returns_none_until_the_head_is_complete() {
        assert_eq!(Ok(None), parse("GET / HTTP/1.1\r\nHost: x\r\n"));
        assert!(
            parse("GET / HTTP/1.1\r\nHost: x\r\n\r\n")
                .expect("head")
                .is_some()
        );
    }

    #[test]
    fn reports_the_body_offset() {
        let raw = "POST /a HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\n\r\nbody";
        let (head, offset) = parse(raw).expect("head").expect("complete");

        assert_eq!(4, head.content_length);
        assert_eq!(raw.len() - 4, offset);
    }

    #[test]
    fn http_10_closes_unless_keep_alive_is_asked() {
        assert!(!head("GET / HTTP/1.0\r\n\r\n").keep_alive);
        assert!(head("GET / HTTP/1.0\r\nConnection: keep-alive\r\n\r\n").keep_alive);
        assert!(!head("GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n").keep_alive);
    }

    #[test]
    fn http_11_requires_host() {
        assert_eq!(
            Err(ParseError::Invalid("HTTP/1.1 requires a Host header")),
            parse("GET / HTTP/1.1\r\n\r\n").map(|value| value.map(|(head, _)| head))
        );
        assert!(parse("GET / HTTP/1.0\r\n\r\n").is_ok());
    }

    #[test]
    fn accepts_repeated_identical_content_length() {
        let head =
            head("POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\nContent-Length: 3\r\n\r\nabc");

        assert_eq!(3, head.content_length);
    }

    #[test]
    fn rejects_conflicting_content_length() {
        assert_eq!(
            Err(ParseError::Invalid("conflicting Content-Length headers")),
            parse("POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\nContent-Length: 4\r\n\r\n"),
        );
    }

    #[test]
    fn rejects_chunked_and_smuggled_framing() {
        assert_eq!(
            Err(ParseError::ChunkedBody),
            parse("POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n"),
        );
        assert_eq!(
            Err(ParseError::Invalid(
                "Content-Length and Transfer-Encoding together"
            )),
            parse(
                "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nTransfer-Encoding: chunked\r\n\r\n"
            ),
        );
    }

    #[test]
    fn enforces_the_declared_limits() {
        let limits = Limits {
            max_body_bytes: 2,
            ..Limits::default()
        };
        assert_eq!(
            Err(ParseError::BodyTooLarge(2)),
            parse_head(
                b"POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\n\r\n",
                &limits
            ),
        );

        let small = Limits {
            max_header_bytes: 16,
            ..Limits::default()
        };
        assert_eq!(
            Err(ParseError::HeaderTooLarge(16)),
            parse_head(b"GET / HTTP/1.1\r\nHost: example.test\r\n", &small),
        );

        let few = Limits {
            max_headers: 1,
            ..Limits::default()
        };
        assert_eq!(
            Err(ParseError::TooManyHeaders(1)),
            parse_head(b"GET / HTTP/1.1\r\nHost: x\r\nAccept: json\r\n\r\n", &few),
        );
    }

    #[test]
    fn rejects_a_bad_request_line() {
        assert!(matches!(parse("NOPE\r\n\r\n"), Err(ParseError::Invalid(_))));
        assert!(matches!(
            parse("GET / HTTP/9.9\r\n\r\n"),
            Err(ParseError::Invalid(_))
        ));
    }

    #[test]
    fn complete_heads_still_obey_the_header_limit() {
        let limits = Limits {
            max_header_bytes: 16,
            ..Limits::default()
        };

        assert_eq!(
            Err(ParseError::HeaderTooLarge(16)),
            parse_head(b"GET / HTTP/1.1\r\nHost: example.test\r\n\r\n", &limits),
        );
    }

    #[test]
    fn rejects_any_transfer_encoding() {
        assert_eq!(
            Err(ParseError::Invalid("unsupported Transfer-Encoding")),
            parse("POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: gzip\r\n\r\n"),
        );
        assert_eq!(
            Err(ParseError::ChunkedBody),
            parse("POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked;foo=bar\r\n\r\n"),
        );
        assert_eq!(
            Err(ParseError::Invalid(
                "Content-Length and Transfer-Encoding together"
            )),
            parse(
                "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\nTransfer-Encoding: gzip\r\n\r\nabc"
            ),
        );
    }

    #[test]
    fn rejects_non_digit_content_length_and_duplicate_host() {
        assert_eq!(
            Err(ParseError::Invalid("invalid Content-Length")),
            parse("POST / HTTP/1.1\r\nHost: x\r\nContent-Length: +3\r\n\r\nabc"),
        );
        assert_eq!(
            Err(ParseError::Invalid("multiple Host headers")),
            parse("GET / HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n"),
        );
        assert_eq!(
            Err(ParseError::Invalid("empty Host header")),
            parse("GET / HTTP/1.1\r\nHost:\r\n\r\n"),
        );
    }

    #[test]
    fn header_lookup_is_case_insensitive() {
        let parsed = head("GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");

        assert_eq!(Some(b"example.test".as_slice()), parsed.header("HOST"));
        assert_eq!(Some(b"example.test".as_slice()), parsed.header("Host"));
    }

    #[test]
    fn detects_expect_continue() {
        let parsed =
            head("POST / HTTP/1.1\r\nHost: x\r\nExpect: 100-continue\r\nContent-Length: 1\r\n\r\n");

        assert!(parsed.expects_continue());
        assert!(!parsed.has_unsupported_expect());
        assert!(!head("GET / HTTP/1.1\r\nHost: x\r\n\r\n").expects_continue());
        assert!(
            !head("POST / HTTP/1.0\r\nExpect: 100-continue\r\nContent-Length: 1\r\n\r\n")
                .expects_continue()
        );
        assert!(
            head("POST / HTTP/1.1\r\nHost: x\r\nExpect: unknown\r\nContent-Length: 1\r\n\r\n")
                .has_unsupported_expect()
        );
    }

    #[test]
    fn connection_close_wins_and_te_cl_order_is_independent() {
        assert!(
            !head("GET / HTTP/1.1\r\nHost: x\r\nConnection: close, keep-alive\r\n\r\n").keep_alive
        );
        assert_eq!(
            Err(ParseError::Invalid(
                "Content-Length and Transfer-Encoding together"
            )),
            parse(
                "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nContent-Length: 1\r\n\r\n"
            ),
        );
        assert_eq!(
            Err(ParseError::Invalid("HTTP/1.1 requires a Host header")),
            parse("POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n"),
        );
    }

    #[test]
    fn arbitrary_bytes_never_panic_the_parser() {
        // deterministic fuzz-lite: `cargo-fuzz` proper needs a nightly
        // toolchain, so until then random and mutated inputs must at least
        // prove the parser always returns a result instead of panicking.
        fn next(state: &mut u64) -> u64 {
            *state ^= *state << 13;
            *state ^= *state >> 7;
            *state ^= *state << 17;
            *state
        }

        const ALPHABET: &[u8] = b"GETPOS /HTTP1.1\r\nHost:Content-Length:0123456789\x00\xff\t";
        let valid = b"POST /a?b=c HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\n\r\nabc";
        let mut state = 0x853c_49e6_748f_ea9b_u64;

        for _ in 0..20_000 {
            let mut input: Vec<u8> = if next(&mut state).is_multiple_of(2) {
                let len = (next(&mut state) % 96) as usize;
                (0..len)
                    .map(|_| ALPHABET[(next(&mut state) as usize) % ALPHABET.len()])
                    .collect()
            } else {
                let mut mutated = valid.to_vec();
                for _ in 0..(next(&mut state) % 8) {
                    let index = (next(&mut state) as usize) % mutated.len();
                    mutated[index] = next(&mut state) as u8;
                }
                mutated
            };

            // every result (parsed, incomplete, rejected) is acceptable;
            // a panic here fails the test
            let _ = parse_head(&input, &Limits::default());
            let _ = parse_head(
                &input,
                &Limits {
                    max_header_bytes: 8,
                    max_headers: 2,
                    max_body_bytes: 4,
                },
            );
            input.clear();
        }
    }
}
