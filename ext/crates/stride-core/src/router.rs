use std::collections::{BTreeMap, HashMap};

use thiserror::Error;

use crate::route::{ParamSpec, Route};
use crate::table::RouteTable;

const METHODS: [&str; 5] = ["GET", "POST", "PUT", "PATCH", "DELETE"];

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

#[derive(Debug, Default)]
struct Node {
    children: HashMap<String, Node>,
    param: Option<Box<Node>>,
    route: Option<u32>,
}

pub struct Router {
    routes: BTreeMap<u32, Route>,
    trees: BTreeMap<String, Node>,
}

impl Router {
    pub fn new(table: &RouteTable) -> Result<Self, RouterError> {
        let mut routes = BTreeMap::new();
        let mut trees: BTreeMap<String, Node> = BTreeMap::new();

        for route in table.routes() {
            routes.insert(route.id, route.clone());
            insert(trees.entry(route.method.clone()).or_default(), route)?;
        }

        Ok(Self { routes, trees })
    }

    pub fn match_route(&self, method: &str, path: &str) -> Option<RouteMatch> {
        let method = method.to_ascii_uppercase();
        if let Some(found) = self.match_method(&method, path) {
            return Some(found);
        }
        if method == "HEAD" {
            return self.match_method("GET", path);
        }

        None
    }

    pub fn allowed_methods(&self, path: &str) -> Vec<&'static str> {
        let mut allowed = Vec::new();
        for method in METHODS {
            if self.match_method(method, path).is_some() {
                allowed.push(method);
                if method == "GET" {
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

    fn match_method(&self, method: &str, path: &str) -> Option<RouteMatch> {
        if !is_canonical_path(path) {
            return None;
        }
        let mut node = self.trees.get(method)?;
        let segments: Vec<&str> = if path == "/" {
            Vec::new()
        } else {
            path[1..].split('/').collect()
        };

        let mut index = 0;
        let mut raw: Vec<String> = Vec::new();
        // a static segment is tried first but may dead-end; remember the param branch to retry it
        let mut alternatives: Vec<(&Node, usize, Vec<String>)> = Vec::new();

        loop {
            if index == segments.len()
                && let Some(id) = node.route
                && let Some(found) = self.bind_params(id, &raw)
            {
                return Some(found);
            }

            if index < segments.len() {
                let segment = segments[index];
                if !segment.is_empty() && !segment.contains('\0') {
                    let param = node.param.as_deref();
                    if let Some(child) = node.children.get(segment) {
                        if let Some(param) = param {
                            let mut retry = raw.clone();
                            retry.push(segment.to_string());
                            alternatives.push((param, index + 1, retry));
                        }
                        node = child;
                        index += 1;
                        continue;
                    }
                    if let Some(param) = param {
                        node = param;
                        raw.push(segment.to_string());
                        index += 1;
                        continue;
                    }
                }
            }

            let (next_node, next_index, next_raw) = alternatives.pop()?;
            node = next_node;
            index = next_index;
            raw = next_raw;
        }
    }

    fn bind_params(&self, route_id: u32, raw: &[String]) -> Option<RouteMatch> {
        let route = self.routes.get(&route_id)?;
        let mut params = Vec::new();
        let mut index = 0;

        // Params bind in path order, not map order: the specs map sorts names
        // alphabetically, which would swap values for /{z}/{a} style routes.
        for name in param_names_in_path_order(&route.path) {
            let spec = route.params.get(&name)?;
            if index < raw.len() {
                let value = &raw[index];
                if !matches_spec(value, spec) {
                    return None;
                }
                params.push((name.clone(), Some(percent_decode(value))));
                index += 1;
                continue;
            }
            if spec.optional {
                params.push((name.clone(), spec.default_value()));
                continue;
            }

            return None;
        }

        if index != raw.len() {
            return None;
        }

        Some(RouteMatch {
            route: route_id,
            params,
        })
    }
}

fn param_names_in_path_order(path: &str) -> Vec<String> {
    if path == "/" {
        return Vec::new();
    }

    path[1..]
        .split('/')
        .filter_map(|segment| {
            let inner = segment.strip_prefix('{')?.strip_suffix('}')?;

            Some(
                inner
                    .split([':', '?', '='])
                    .next()
                    .unwrap_or(inner)
                    .to_string(),
            )
        })
        .collect()
}

fn insert(root: &mut Node, route: &Route) -> Result<(), RouterError> {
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
        node.route = Some(route.id);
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
                node.route = Some(route.id);
            }
            node = node.param.get_or_insert_with(Box::default);
        } else {
            node = node.children.entry((*segment).to_string()).or_default();
        }
        if last {
            node.route = Some(route.id);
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

fn matches_spec(value: &str, spec: &ParamSpec) -> bool {
    if value.is_empty() {
        return false;
    }

    match spec.kind.as_str() {
        "int" => match parse_int(value) {
            Some(number) => {
                spec.min.is_none_or(|min| number >= min) && spec.max.is_none_or(|max| number <= max)
            }
            None => false,
        },
        "uuid" => is_uuid(value),
        "slug" => is_slug(value),
        "alpha" => value.chars().all(|c| c.is_ascii_alphabetic()),
        "alnum" => value.chars().all(|c| c.is_ascii_alphanumeric()),
        _ => true,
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
fn percent_decode(value: &str) -> Vec<u8> {
    let bytes = value.as_bytes();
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

    out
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
