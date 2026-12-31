use std::collections::BTreeSet;

use serde::Deserialize;
use thiserror::Error;

use crate::route::Route;

/// `routes.json` format understood by this build.
pub const SCHEMA_VERSION: u32 = 2;

const METHODS: [&str; 5] = ["GET", "POST", "PUT", "PATCH", "DELETE"];
const TYPES: [&str; 6] = ["int", "uuid", "slug", "alpha", "alnum", "string"];

#[derive(Debug, Error)]
pub enum TableError {
    #[error("invalid routes.json: {0}")]
    Json(#[from] serde_json::Error),
    #[error("unsupported routes.json schema {found}; this build expects {expected}")]
    Schema { found: u32, expected: u32 },
    #[error("duplicate route id {0}")]
    DuplicateId(u32),
    #[error("route {id} has an unsupported method '{method}'")]
    Method { id: u32, method: String },
    #[error("route {id} path must start with '/': {path}")]
    Path { id: u32, path: String },
    #[error("route {id} path has an empty segment: {path}")]
    EmptySegment { id: u32, path: String },
    #[error("route {id} path has a malformed parameter: {path}")]
    MalformedParam { id: u32, path: String },
    #[error("route {id} path has a parameter with an empty name: {path}")]
    EmptyParam { id: u32, path: String },
    #[error("route {id} path repeats parameter '{name}'")]
    DuplicateParam { id: u32, name: String },
    #[error("route {id} path declares parameter '{name}' that the route table does not")]
    MissingParam { id: u32, name: String },
    #[error("route {id} params declare '{name}' but the path does not use it")]
    UnusedParam { id: u32, name: String },
    #[error("route {id} parameter '{name}' is optional but not the final segment")]
    OptionalParam { id: u32, name: String },
    #[error("route {id} parameter '{name}' has an unsupported type '{kind}'")]
    UnknownType { id: u32, name: String, kind: String },
    #[error("route {id} parameter '{name}' has min/max constraints but is not an int")]
    Constraint { id: u32, name: String },
    #[error("route {id} parameter '{name}' has min greater than max")]
    ConstraintRange { id: u32, name: String },
    #[error("route {id} {method} {path} has the same shape as an earlier route")]
    DuplicateShape {
        id: u32,
        method: String,
        path: String,
    },
}

#[derive(Debug, Deserialize)]
struct Document {
    schema: u32,
    routes: Vec<Route>,
}

#[derive(Debug, Clone)]
pub struct RouteTable {
    routes: Vec<Route>,
}

impl RouteTable {
    pub fn parse(json: &str) -> Result<Self, TableError> {
        let document: Document = serde_json::from_str(json)?;
        if document.schema != SCHEMA_VERSION {
            return Err(TableError::Schema {
                found: document.schema,
                expected: SCHEMA_VERSION,
            });
        }

        let mut ids = BTreeSet::new();
        let mut shapes = BTreeSet::new();
        for route in &document.routes {
            if !ids.insert(route.id) {
                return Err(TableError::DuplicateId(route.id));
            }
            if !METHODS.contains(&route.method.as_str()) {
                return Err(TableError::Method {
                    id: route.id,
                    method: route.method.clone(),
                });
            }
            if !route.path.starts_with('/')
                || route.path.contains('\0')
                || route.path.bytes().any(|byte| byte.is_ascii_whitespace())
            {
                return Err(TableError::Path {
                    id: route.id,
                    path: route.path.clone(),
                });
            }
            let has_optional = validate_params(route)?;
            let shape = route_shape(&route.path);
            if !shapes.insert((route.method.clone(), shape.clone())) {
                return Err(TableError::DuplicateShape {
                    id: route.id,
                    method: route.method.clone(),
                    path: route.path.clone(),
                });
            }
            if has_optional {
                let parent = parent_shape(&shape);
                if !shapes.insert((route.method.clone(), parent)) {
                    return Err(TableError::DuplicateShape {
                        id: route.id,
                        method: route.method.clone(),
                        path: route.path.clone(),
                    });
                }
            }
        }

        Ok(Self {
            routes: document.routes,
        })
    }

    pub fn routes(&self) -> &[Route] {
        &self.routes
    }

    pub fn find(&self, id: u32) -> Option<&Route> {
        self.routes.iter().find(|route| route.id == id)
    }
}

fn validate_params(route: &Route) -> Result<bool, TableError> {
    let declared = path_param_names(route)?;

    let mut seen = BTreeSet::new();
    for (name, _) in &declared {
        if !seen.insert(name.clone()) {
            return Err(TableError::DuplicateParam {
                id: route.id,
                name: name.clone(),
            });
        }
        if !route.params.contains_key(name) {
            return Err(TableError::MissingParam {
                id: route.id,
                name: name.clone(),
            });
        }
    }
    for name in route.params.keys() {
        if !seen.contains(name) {
            return Err(TableError::UnusedParam {
                id: route.id,
                name: name.clone(),
            });
        }
    }

    let segment_count = if route.path == "/" {
        0
    } else {
        route.path[1..].split('/').count()
    };
    let last_segment = segment_count.saturating_sub(1);
    let mut has_optional = false;
    for (name, segment_index) in &declared {
        let Some(spec) = route.params.get(name) else {
            continue;
        };
        if spec.optional {
            if *segment_index != last_segment {
                return Err(TableError::OptionalParam {
                    id: route.id,
                    name: name.clone(),
                });
            }
            has_optional = true;
        }
        if !TYPES.contains(&spec.kind.as_str()) {
            return Err(TableError::UnknownType {
                id: route.id,
                name: name.clone(),
                kind: spec.kind.clone(),
            });
        }
        if (spec.min.is_some() || spec.max.is_some()) && spec.kind != "int" {
            return Err(TableError::Constraint {
                id: route.id,
                name: name.clone(),
            });
        }
        if let (Some(min), Some(max)) = (spec.min, spec.max)
            && min > max
        {
            return Err(TableError::ConstraintRange {
                id: route.id,
                name: name.clone(),
            });
        }
    }

    Ok(has_optional)
}

fn parent_shape(shape: &str) -> String {
    match shape.rsplit_once('/') {
        Some(("", _)) | None => "/".to_string(),
        Some((parent, _)) => parent.to_string(),
    }
}

fn route_shape(path: &str) -> String {
    if path == "/" {
        return "/".to_string();
    }

    let shape: Vec<&str> = path[1..]
        .split('/')
        .map(|segment| {
            if segment.starts_with('{') && segment.ends_with('}') {
                "{}"
            } else {
                segment
            }
        })
        .collect();

    format!("/{}", shape.join("/"))
}

fn path_param_names(route: &Route) -> Result<Vec<(String, usize)>, TableError> {
    let mut names = Vec::new();
    if route.path == "/" {
        return Ok(names);
    }

    for (index, segment) in route.path[1..].split('/').enumerate() {
        if segment.is_empty() {
            return Err(TableError::EmptySegment {
                id: route.id,
                path: route.path.clone(),
            });
        }
        if !segment.starts_with('{') {
            if segment.contains('{') || segment.contains('}') {
                return Err(TableError::MalformedParam {
                    id: route.id,
                    path: route.path.clone(),
                });
            }
            continue;
        }
        let inner = segment
            .strip_prefix('{')
            .and_then(|rest| rest.strip_suffix('}'))
            .ok_or_else(|| TableError::MalformedParam {
                id: route.id,
                path: route.path.clone(),
            })?;
        let name = inner.split([':', '?', '=']).next().unwrap_or("");
        if name.is_empty() {
            return Err(TableError::EmptyParam {
                id: route.id,
                path: route.path.clone(),
            });
        }
        if !is_param_name(name) {
            return Err(TableError::MalformedParam {
                id: route.id,
                path: route.path.clone(),
            });
        }
        names.push((name.to_string(), index));
    }

    Ok(names)
}

fn is_param_name(name: &str) -> bool {
    let mut chars = name.chars();
    let Some(first) = chars.next() else {
        return false;
    };
    if !(first.is_ascii_alphabetic() || first == '_') {
        return false;
    }

    chars.all(|c| c.is_ascii_alphanumeric() || c == '_')
}

#[cfg(test)]
mod tests {
    use super::*;

    fn document(schema: u32, routes: &str) -> String {
        format!(r#"{{"schema": {schema}, "routes": [{routes}]}}"#)
    }

    fn route(id: u32, method: &str, path: &str, params: &str) -> String {
        format!(r#"{{"id": {id}, "method": "{method}", "path": "{path}", "params": {{{params}}}}}"#)
    }

    #[test]
    fn parses_a_minimal_document() {
        let json = document(
            SCHEMA_VERSION,
            &route(1, "GET", "/users/{id:int}", r#""id": {"type": "int"}"#),
        );
        let table = RouteTable::parse(&json).expect("valid table");

        assert_eq!(1, table.routes().len());
        assert_eq!(Some(1), table.find(1).map(|route| route.id));
        assert!(table.find(2).is_none());
    }

    #[test]
    fn rejects_a_foreign_schema() {
        let error = RouteTable::parse(&document(1, "")).expect_err("schema 1 is outdated");

        assert!(matches!(
            error,
            TableError::Schema {
                found: 1,
                expected: SCHEMA_VERSION
            }
        ));
    }

    #[test]
    fn rejects_duplicate_ids() {
        let json = document(
            SCHEMA_VERSION,
            &(route(1, "GET", "/a", "") + "," + &route(1, "GET", "/b", "")),
        );

        assert!(matches!(
            RouteTable::parse(&json),
            Err(TableError::DuplicateId(1))
        ));
    }

    #[test]
    fn rejects_a_method_the_php_router_cannot_serve() {
        let json = document(SCHEMA_VERSION, &route(1, "TRACE", "/a", ""));

        assert!(matches!(
            RouteTable::parse(&json),
            Err(TableError::Method { id: 1, .. })
        ));
    }

    #[test]
    fn rejects_params_that_disagree_with_the_path() {
        let missing = document(SCHEMA_VERSION, &route(1, "GET", "/users/{id}", ""));
        assert!(matches!(
            RouteTable::parse(&missing),
            Err(TableError::MissingParam { id: 1, .. })
        ));

        let extra = document(
            SCHEMA_VERSION,
            &route(1, "GET", "/users", r#""id": {"type": "int"}"#),
        );
        assert!(matches!(
            RouteTable::parse(&extra),
            Err(TableError::UnusedParam { id: 1, .. })
        ));
    }

    #[test]
    fn rejects_an_optional_param_that_is_not_final() {
        let json = document(
            SCHEMA_VERSION,
            &route(
                1,
                "GET",
                "/a/{x:int?}/{y}",
                r#""x": {"type": "int", "optional": true}, "y": {"type": "string"}"#,
            ),
        );

        assert!(matches!(
            RouteTable::parse(&json),
            Err(TableError::OptionalParam { id: 1, .. })
        ));
    }

    #[test]
    fn rejects_an_optional_param_followed_by_a_static_segment() {
        let json = document(
            SCHEMA_VERSION,
            &route(
                1,
                "GET",
                "/a/{x?}/b",
                r#""x": {"type": "string", "optional": true}"#,
            ),
        );

        assert!(matches!(
            RouteTable::parse(&json),
            Err(TableError::OptionalParam { id: 1, .. })
        ));
    }

    #[test]
    fn rejects_duplicate_method_and_shape() {
        let json = document(
            SCHEMA_VERSION,
            &(route(1, "GET", "/a/{x}", r#""x": {"type": "string"}"#)
                + ","
                + &route(2, "GET", "/a/{y}", r#""y": {"type": "int"}"#)),
        );

        assert!(matches!(
            RouteTable::parse(&json),
            Err(TableError::DuplicateShape { id: 2, .. })
        ));
    }

    #[test]
    fn rejects_unknown_types_and_non_int_constraints() {
        let unknown = document(
            SCHEMA_VERSION,
            &route(1, "GET", "/a/{x}", r#""x": {"type": "date"}"#),
        );
        assert!(matches!(
            RouteTable::parse(&unknown),
            Err(TableError::UnknownType { id: 1, .. })
        ));

        let constraint = document(
            SCHEMA_VERSION,
            &route(1, "GET", "/a/{x}", r#""x": {"type": "slug", "min": 1}"#),
        );
        assert!(matches!(
            RouteTable::parse(&constraint),
            Err(TableError::Constraint { id: 1, .. })
        ));
    }

    #[test]
    fn rejects_empty_non_ascii_stray_brace_bad_range_and_optional_parent_conflict() {
        assert!(matches!(
            RouteTable::parse(&document(SCHEMA_VERSION, &route(1, "GET", "", ""))),
            Err(TableError::Path { id: 1, .. })
        ));
        assert!(matches!(
            RouteTable::parse(&document(SCHEMA_VERSION, &route(1, "GET", "é", ""))),
            Err(TableError::Path { id: 1, .. })
        ));
        assert!(matches!(
            RouteTable::parse(&document(SCHEMA_VERSION, &route(1, "GET", "/a{b", ""))),
            Err(TableError::MalformedParam { id: 1, .. })
        ));
        assert!(matches!(
            RouteTable::parse(&document(
                SCHEMA_VERSION,
                &route(
                    1,
                    "GET",
                    "/a/{x:int}",
                    r#""x": {"type": "int", "min": 10, "max": 2}"#
                )
            )),
            Err(TableError::ConstraintRange { id: 1, .. })
        ));
        let conflict = document(
            SCHEMA_VERSION,
            &(route(1, "GET", "/posts", "")
                + ","
                + &route(
                    2,
                    "GET",
                    "/posts/{page?}",
                    r#""page": {"type": "int", "optional": true}"#,
                )),
        );
        assert!(matches!(
            RouteTable::parse(&conflict),
            Err(TableError::DuplicateShape { id: 2, .. })
        ));
    }
}
