use serde_json::Value;
use stride_core::{RouteTable, Router};

const ROUTES: &str = include_str!("../../../../tests/Fixtures/native/routes.json");
const CASES: &str = include_str!("../../../../tests/Fixtures/native/cases.json");

fn table() -> RouteTable {
    RouteTable::parse(ROUTES).expect("fixture routes.json must load")
}

fn expected_params(value: &Value) -> Vec<(String, Option<Vec<u8>>)> {
    value
        .as_object()
        .expect("params must be an object")
        .iter()
        .map(|(key, item)| {
            (
                key.clone(),
                item.as_str().map(|text| text.as_bytes().to_vec()),
            )
        })
        .collect()
}

#[test]
fn matches_the_shared_php_cases() {
    let table = table();
    let router = Router::new(&table).expect("fixture routes must index");
    let cases: Value = serde_json::from_str(CASES).expect("fixture cases must parse");

    for case in cases["cases"].as_array().expect("cases must be a list") {
        let method = case["method"].as_str().expect("method");
        let path = case["path"].as_str().expect("path");
        let status = case["status"].as_u64().expect("status");
        let found = router.match_route(method, path);

        if status == 200 {
            let found = found.unwrap_or_else(|| panic!("{method} {path} should match"));
            let route = table
                .find(found.route)
                .expect("matched route is in the table");
            assert_eq!(
                case["handler"].as_str(),
                route.name.as_deref(),
                "{method} {path}"
            );
            assert_eq!(
                expected_params(&case["params"]),
                found.params,
                "{method} {path}"
            );
        } else {
            assert!(found.is_none(), "{method} {path} should not match");
            let allowed = router.allowed_methods(path);
            if status == 405 {
                assert!(
                    !allowed.is_empty(),
                    "{method} {path} should allow other methods"
                );
            } else {
                assert!(allowed.is_empty(), "{method} {path} should be unknown");
            }
        }
    }
}
