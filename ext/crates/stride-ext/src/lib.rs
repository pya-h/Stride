#![cfg_attr(windows, feature(abi_vectorcall))]

use std::cell::RefCell;

use ext_php_rs::convert::IntoZval;
use ext_php_rs::prelude::*;

use ext_php_rs::types::Zval;
use stride_core::{RouteTable, Router as CoreRouter};

thread_local! {
    // one router per thread: PHP serves a request on one thread and FPM reuses it
    static ROUTER: RefCell<Option<CoreRouter>> = const { RefCell::new(None) };
}

#[php_class]
#[php(name = "Stride\\Rt\\Router")]
#[derive(Default)]
pub struct Router;

#[php_impl]
impl Router {
    pub fn load(routes_json: &str) -> PhpResult<()> {
        let table = RouteTable::parse(routes_json)
            .map_err(|error| PhpException::from_message(error.to_string()))?;
        let router = CoreRouter::new(&table)
            .map_err(|error| PhpException::from_message(error.to_string()))?;
        ROUTER.with(|slot| *slot.borrow_mut() = Some(router));

        Ok(())
    }

    #[php(name = "match")]
    pub fn match_route(method: &str, path: &str) -> Option<Vec<(String, Zval)>> {
        ROUTER.with(|slot| {
            let found = slot.borrow().as_ref()?.match_route(method, path)?;

            // a Vec of pairs keeps PHP's array order: route first, then params
            Some(vec![
                (
                    "route".to_string(),
                    (found.route as i64).into_zval(false).ok()?,
                ),
                ("params".to_string(), found.params.into_zval(false).ok()?),
            ])
        })
    }

    pub fn allowed(path: &str) -> Vec<String> {
        ROUTER.with(|slot| {
            slot.borrow()
                .as_ref()
                .map(|router| {
                    router
                        .allowed_methods(path)
                        .into_iter()
                        .map(str::to_string)
                        .collect()
                })
                .unwrap_or_default()
        })
    }

    pub fn version() -> &'static str {
        env!("CARGO_PKG_VERSION")
    }
}

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
        .name("stride")
        .version(env!("CARGO_PKG_VERSION"))
        .class::<Router>()
}
