use std::borrow::Cow;
use std::collections::HashMap;

use thiserror::Error;

use crate::route::{ParamSpec, Route};
use crate::table::RouteTable;

const METHODS: [&str; 5] = ["GET", "POST", "PUT", "PATCH", "DELETE"];
const STACK_SEGMENTS: usize = 16;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct RouteMatch {
    pub route: u32,
    /// In path order, matching the PHP router's params array order.
    pub params: Vec<(String, Option<Vec<u8>>)>,
}

#[derive(Debug, Error)]
pub enum RouterError {
    #[error("route {id} path {path} has an empty segment")]
    EmptySegment { id: u32, path: String },
}

#[derive(Debug, Clone, Copy)]
enum ParamKind {
    Int { min: Option<i64>, max: Option<i64> },
    Uuid,
    Slug,
    Alpha,
    Alnum,
    Any,
}

#[derive(Debug, Clone)]
struct CompiledParam {
    name: String,
    kind: ParamKind,
    optional: bool,
    default: Option<Vec<u8>>,
}

#[derive(Debug, Clone)]
struct CompiledRoute {
    id: u32,
    params: Vec<CompiledParam>,
}

#[derive(Debug, Default)]
struct Node {
    children: HashMap<String, Node>,
    param: Option<Box<Node>>,
    route: Option<usize>,
}

#[derive(Debug, Default)]
struct MethodTable {
    static_routes: HashMap<String, usize>,
    dynamic: Node,
    has_dynamic: bool,
}

pub struct Router {
    routes: Vec<CompiledRoute>,
    methods: [MethodTable; 5],
}

fn method_index(method: &str) -> Option<usize> {
    if method.eq_ignore_ascii_case("GET") {
        Some(0)
    } else if method.eq_ignore_ascii_case("POST") {
        Some(1)
    } else if method.eq_ignore_ascii_case("PUT") {
        Some(2)
    } else if method.eq_ignore_ascii_case("PATCH") {
        Some(3)
    } else if method.eq_ignore_ascii_case("DELETE") {
        Some(4)
    } else {
        None
    }
}

impl Router {
    pub fn new(table: &RouteTable) -> Result<Self, RouterError> {
        let mut routes = Vec::with_capacity(table.routes().len());
        let mut methods: [MethodTable; 5] = Default::default();

        for route in table.routes() {
            let slot = routes.len();
            let compiled = compile_route(route);
            let is_static = compiled.params.is_empty();
            routes.push(compiled);

            let Some(index) = method_index(&route.method) else {
                continue;
            };
            let table = &mut methods[index];
            if is_static {
                table.static_routes.insert(route.path.clone(), slot);
            } else {
                insert(&mut table.dynamic, route, slot)?;
                table.has_dynamic = true;
            }
        }

        Ok(Self { routes, methods })
    }

    pub fn match_route(&self, method: &str, path: &str) -> Option<RouteMatch> {
        if let Some(index) = method_index(method) {
            return self.match_method(index, path);
        }
        if method.eq_ignore_ascii_case("HEAD") {
            return self.match_method(0, path);
        }

        None
    }

    pub fn allowed_methods(&self, path: &str) -> Vec<&'static str> {
        if !is_canonical_path(path) {
            return Vec::new();
        }
        let mut allowed = Vec::new();
        for (index, method) in METHODS.iter().enumerate() {
            if self.has_match(index, path) {
                allowed.push(*method);
                if index == 0 {
                    allowed.push("HEAD");
                }
            }
        }
        allowed.sort_unstable();

        allowed
    }

    pub fn version(&self) -> &'static str {
        env!("CARGO_PKG_VERSION")
    }

    fn has_match(&self, method_idx: usize, path: &str) -> bool {
        let table = &self.methods[method_idx];
        if table.static_routes.contains_key(path) {
            return true;
        }
        if !table.has_dynamic {
            return false;
        }
        self.match_dynamic_slot(&table.dynamic, path, |slot, raw| {
            self.params_match(slot, raw).then_some(())
        })
        .is_some()
    }

    fn match_method(&self, method_idx: usize, path: &str) -> Option<RouteMatch> {
        if !is_canonical_path(path) {
            return None;
        }
        let table = &self.methods[method_idx];
        if let Some(&slot) = table.static_routes.get(path) {
            return Some(RouteMatch {
                route: self.routes[slot].id,
                params: Vec::new(),
            });
        }
        if !table.has_dynamic {
            return None;
        }
        self.match_dynamic_slot(&table.dynamic, path, |slot, raw| {
            self.bind_params(slot, raw)
        })
    }

    fn match_dynamic_slot<'p, R>(
        &self,
        root: &Node,
        path: &'p str,
        mut on_match: impl FnMut(usize, &[&'p str]) -> Option<R>,
    ) -> Option<R> {
        if path == "/" {
            if let Some(slot) = root.route {
                return on_match(slot, &[]);
            }
            return None;
        }

        let mut stack_segs = [""; STACK_SEGMENTS];
        let heap_segs: Vec<&'p str>;
        let segments: &[&'p str] = {
            let mut count = 0;
            let mut overflow = false;
            for seg in path[1..].split('/') {
                if count < STACK_SEGMENTS {
                    stack_segs[count] = seg;
                    count += 1;
                } else {
                    overflow = true;
                    break;
                }
            }
            if overflow {
                heap_segs = path[1..].split('/').collect();
                &heap_segs
            } else {
                &stack_segs[..count]
            }
        };

        let mut stack_raw = [""; STACK_SEGMENTS];
        let mut raw = if segments.len() <= STACK_SEGMENTS {
            RawParams::Stack {
                buf: &mut stack_raw,
                len: 0,
            }
        } else {
            RawParams::Heap(Vec::with_capacity(segments.len()))
        };
        match_node(root, segments, 0, &mut raw, &mut on_match)
    }

    fn params_match(&self, slot: usize, raw: &[&str]) -> bool {
        let route = &self.routes[slot];
        let mut index = 0;
        for param in &route.params {
            if index < raw.len() {
                if !matches_kind(raw[index], param.kind) {
                    return false;
                }
                index += 1;
                continue;
            }
            if param.optional {
                continue;
            }
            return false;
        }

        index == raw.len()
    }

    fn bind_params(&self, slot: usize, raw: &[&str]) -> Option<RouteMatch> {
        let route = &self.routes[slot];
        let mut params = Vec::with_capacity(route.params.len());
        let mut index = 0;

        for param in &route.params {
            if index < raw.len() {
                let value = raw[index];
                if !matches_kind(value, param.kind) {
                    return None;
                }
                params.push((param.name.clone(), Some(percent_decode(value).into_owned())));
                index += 1;
                continue;
            }
            if param.optional {
                params.push((param.name.clone(), param.default.clone()));
                continue;
            }
            return None;
        }

        if index != raw.len() {
            return None;
        }

        Some(RouteMatch {
            route: route.id,
            params,
        })
    }
}

enum RawParams<'a, 'p> {
    Stack {
        buf: &'a mut [&'p str; STACK_SEGMENTS],
        len: usize,
    },
    Heap(Vec<&'p str>),
}

impl<'p> RawParams<'_, 'p> {
    fn push(&mut self, value: &'p str) {
        match self {
            Self::Stack { buf, len } => {
                buf[*len] = value;
                *len += 1;
            }
            Self::Heap(values) => values.push(value),
        }
    }

    fn pop(&mut self) {
        match self {
            Self::Stack { len, .. } => *len -= 1,
            Self::Heap(values) => {
                values.pop();
            }
        }
    }

    fn as_slice(&self) -> &[&'p str] {
        match self {
            Self::Stack { buf, len } => &buf[..*len],
            Self::Heap(values) => values.as_slice(),
        }
    }
}

fn match_node<'p, R>(
    node: &Node,
    segments: &[&'p str],
    index: usize,
    raw: &mut RawParams<'_, 'p>,
    on_match: &mut impl FnMut(usize, &[&'p str]) -> Option<R>,
) -> Option<R> {
    if index == segments.len() {
        if let Some(slot) = node.route
            && let Some(found) = on_match(slot, raw.as_slice())
        {
            return Some(found);
        }
        return None;
    }

    let segment = segments[index];
    if let Some(child) = node.children.get(segment)
        && let Some(found) = match_node(child, segments, index + 1, raw, on_match)
    {
        return Some(found);
    }
    if let Some(param) = node.param.as_deref() {
        raw.push(segment);
        let result = match_node(param, segments, index + 1, raw, on_match);
        raw.pop();
        return result;
    }

    None
}

fn compile_route(route: &Route) -> CompiledRoute {
    let mut params = Vec::new();
    if route.path != "/" {
        for segment in route.path[1..].split('/') {
            let Some(inner) = segment
                .strip_prefix('{')
                .and_then(|rest| rest.strip_suffix('}'))
            else {
                continue;
            };
            let name = inner.split([':', '?', '=']).next().unwrap_or(inner);
            if let Some(spec) = route.params.get(name) {
                params.push(CompiledParam {
                    name: name.to_string(),
                    kind: compile_kind(spec),
                    optional: spec.optional,
                    default: spec.default_value(),
                });
            }
        }
    }

    CompiledRoute {
        id: route.id,
        params,
    }
}

fn compile_kind(spec: &ParamSpec) -> ParamKind {
    match spec.kind.as_str() {
        "int" => ParamKind::Int {
            min: spec.min,
            max: spec.max,
        },
        "uuid" => ParamKind::Uuid,
        "slug" => ParamKind::Slug,
        "alpha" => ParamKind::Alpha,
        "alnum" => ParamKind::Alnum,
        _ => ParamKind::Any,
    }
}

fn insert(root: &mut Node, route: &Route, slot: usize) -> Result<(), RouterError> {
    let segments: Vec<&str> = if route.path == "/" {
        Vec::new()
    } else {
        route.path[1..].split('/').collect()
    };
    if segments.iter().any(|segment| segment.is_empty()) {
        return Err(RouterError::EmptySegment {
            id: route.id,
            path: route.path.clone(),
        });
    }

    let count = segments.len();
    let mut node = root;
    if count == 0 {
        node.route = Some(slot);
    }

    for (index, segment) in segments.iter().enumerate() {
        let last = index == count - 1;
        if let Some(inner) = segment
            .strip_prefix('{')
            .and_then(|rest| rest.strip_suffix('}'))
        {
            let name = inner.split([':', '?', '=']).next().unwrap_or(inner);
            let optional = route.params.get(name).is_some_and(|spec| spec.optional);
            if optional && last {
                node.route = Some(slot);
            }
            node = node.param.get_or_insert_with(Box::default);
        } else {
            node = node.children.entry((*segment).to_string()).or_default();
        }
        if last {
            node.route = Some(slot);
        }
    }

    Ok(())
}

fn is_canonical_path(path: &str) -> bool {
    if path == "/" {
        return true;
    }
    if !path.starts_with('/') || path.ends_with('/') || path.contains('\0') {
        return false;
    }

    !path[1..].split('/').any(str::is_empty)
}

fn matches_kind(value: &str, kind: ParamKind) -> bool {
    if value.is_empty() {
        return false;
    }

    match kind {
        ParamKind::Int { min, max } => match parse_int(value) {
            Some(number) => min.is_none_or(|m| number >= m) && max.is_none_or(|m| number <= m),
            None => false,
        },
        ParamKind::Uuid => is_uuid(value),
        ParamKind::Slug => is_slug(value),
        ParamKind::Alpha => value.bytes().all(|b| b.is_ascii_alphabetic()),
        ParamKind::Alnum => value.bytes().all(|b| b.is_ascii_alphanumeric()),
        ParamKind::Any => true,
    }
}

/// Parses only values that fit in an `i64`; larger digit strings do not match,
/// rather than clamping to the nearest bound.
fn parse_int(value: &str) -> Option<i64> {
    let digits = value.strip_prefix('-').unwrap_or(value);
    if digits.is_empty() || !digits.bytes().all(|b| b.is_ascii_digit()) {
        return None;
    }

    value.parse().ok()
}

fn is_uuid(value: &str) -> bool {
    let bytes = value.as_bytes();
    bytes.len() == 36
        && bytes.iter().enumerate().all(|(index, byte)| {
            if [8, 13, 18, 23].contains(&index) {
                *byte == b'-'
            } else {
                byte.is_ascii_hexdigit()
            }
        })
}

fn is_slug(value: &str) -> bool {
    let mut previous_dash = true;
    for byte in value.bytes() {
        match byte {
            b'-' => {
                if previous_dash {
                    return false;
                }
                previous_dash = true;
            }
            b'a'..=b'z' | b'0'..=b'9' => previous_dash = false,
            _ => return false,
        }
    }

    !value.is_empty() && !previous_dash
}

/// Same contract as PHP's `rawurldecode`: `%XX` becomes the byte, `+` stays `+`.
fn percent_decode(value: &str) -> Cow<'_, [u8]> {
    let bytes = value.as_bytes();
    if !bytes.contains(&b'%') {
        return Cow::Borrowed(bytes);
    }

    let mut out = Vec::with_capacity(bytes.len());
    let mut index = 0;
    while index < bytes.len() {
        if bytes[index] == b'%'
            && index + 2 < bytes.len()
            && let (Some(high), Some(low)) =
                (hex_value(bytes[index + 1]), hex_value(bytes[index + 2]))
        {
            out.push(high * 16 + low);
            index += 3;
            continue;
        }
        out.push(bytes[index]);
        index += 1;
    }

    Cow::Owned(out)
}

fn hex_value(byte: u8) -> Option<u8> {
    match byte {
        b'0'..=b'9' => Some(byte - b'0'),
        b'a'..=b'f' => Some(byte - b'a' + 10),
        b'A'..=b'F' => Some(byte - b'A' + 10),
        _ => None,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn param(found: &RouteMatch, name: &str) -> Option<Option<Vec<u8>>> {
        found
            .params
            .iter()
            .find(|(key, _)| key == name)
            .map(|(_, value)| value.clone())
    }

    fn router() -> Router {
        let json = r#"{"schema": 2, "routes": [
            {"id": 1, "method": "GET", "path": "/users/me", "params": {}},
            {"id": 2, "method": "GET", "path": "/users/{id:int}", "params": {"id": {"type": "int"}}},
            {"id": 3, "method": "POST", "path": "/users", "params": {}},
            {"id": 4, "method": "GET", "path": "/posts/{page:int=1}", "params": {"page": {"type": "int", "optional": true, "hasDefault": true, "default": 1}}}
        ]}"#;
        let table = RouteTable::parse(json).expect("table");

        Router::new(&table).expect("router")
    }

    #[test]
    fn static_segments_win_over_params() {
        assert_eq!(
            1,
            router()
                .match_route("GET", "/users/me")
                .expect("match")
                .route
        );
    }

    #[test]
    fn typed_params_are_validated() {
        assert_eq!(
            2,
            router()
                .match_route("GET", "/users/7")
                .expect("match")
                .route
        );
        assert!(router().match_route("GET", "/users/nope").is_none());
    }

    #[test]
    fn optional_params_fill_their_default() {
        let router = router();
        let absent = router.match_route("GET", "/posts").expect("match");
        assert_eq!(Some(Some(b"1".to_vec())), param(&absent, "page"));
        let present = router.match_route("GET", "/posts/4").expect("match");
        assert_eq!(Some(Some(b"4".to_vec())), param(&present, "page"));
    }

    #[test]
    fn head_falls_back_to_get() {
        let router = router();
        assert_eq!(
            1,
            router
                .match_route("HEAD", "/users/me")
                .expect("match")
                .route
        );
        assert!(router.match_route("HEAD", "/missing").is_none());
    }

    #[test]
    fn allowed_methods_match_the_php_router() {
        let router = router();
        assert_eq!(vec!["GET", "HEAD"], router.allowed_methods("/users/me"));
        assert_eq!(vec!["GET", "HEAD"], router.allowed_methods("/users/7"));
        assert_eq!(vec!["POST"], router.allowed_methods("/users"));
        assert_eq!(vec!["GET", "HEAD"], router.allowed_methods("/posts"));
        assert!(router.allowed_methods("/missing").is_empty());
    }

    #[test]
    fn paths_are_strict_about_empty_segments() {
        let router = router();
        assert!(router.match_route("GET", "/users/").is_none());
        assert!(router.match_route("GET", "/users//me").is_none());
    }

    #[test]
    fn params_bind_in_path_order_not_alphabetical_order() {
        let json = r#"{"schema": 2, "routes": [
            {"id": 1, "method": "GET", "path": "/a/{z}/{a}", "params": {"z": {"type": "string"}, "a": {"type": "string"}}}
        ]}"#;
        let table = RouteTable::parse(json).expect("table");
        let router = Router::new(&table).expect("router");
        let found = router.match_route("GET", "/a/first/second").expect("match");

        assert_eq!(Some(Some(b"first".to_vec())), param(&found, "z"));
        assert_eq!(Some(Some(b"second".to_vec())), param(&found, "a"));
    }

    #[test]
    fn int_params_reject_values_outside_i64() {
        let router = router();

        assert!(
            router
                .match_route("GET", "/users/99999999999999999999")
                .is_none()
        );
        assert_eq!(
            2,
            router
                .match_route("GET", "/users/9223372036854775807")
                .expect("match")
                .route
        );
    }

    #[test]
    fn percent_decoded_params_keep_non_utf8_bytes() {
        let json = r#"{"schema": 2, "routes": [
            {"id": 1, "method": "GET", "path": "/a/{y}", "params": {"y": {"type": "string"}}}
        ]}"#;
        let table = RouteTable::parse(json).expect("table");
        let router = Router::new(&table).expect("router");
        let found = router.match_route("GET", "/a/%FF").expect("match");

        assert_eq!(Some(Some(vec![0xFF])), param(&found, "y"));
    }

    #[test]
    fn percent_encoded_params_are_decoded_like_php() {
        let json = r#"{"schema": 2, "routes": [
            {"id": 1, "method": "GET", "path": "/a/{y}/z", "params": {"y": {"type": "string"}}}
        ]}"#;
        let table = RouteTable::parse(json).expect("table");
        let router = Router::new(&table).expect("router");
        let found = router
            .match_route("GET", "/a/hello%20world/z")
            .expect("match");

        assert_eq!(Some(Some(b"hello world".to_vec())), param(&found, "y"));
    }
}
