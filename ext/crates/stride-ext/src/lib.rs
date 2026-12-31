#![cfg_attr(windows, feature(abi_vectorcall))]

use std::cell::RefCell;

use ext_php_rs::binary::Binary;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::prelude::*;

use ext_php_rs::types::Zval;
use stride_core::{RouteTable, Router as CoreRouter};

mod pool;
mod server;

#[php_class]
#[php(name = "Stride\\Rt\\Router")]
pub struct Router {
    inner: RefCell<Option<CoreRouter>>,
}

impl Default for Router {
    fn default() -> Self {
        Self {
            inner: RefCell::new(None),
        }
    }
}

#[php_impl]
impl Router {
    pub fn __construct() -> Self {
        Self::default()
    }

    pub fn load(&self, routes_json: &str) -> PhpResult<()> {
        let table = RouteTable::parse(routes_json)
            .map_err(|error| PhpException::from_message(error.to_string()))?;
        let router = CoreRouter::new(&table)
            .map_err(|error| PhpException::from_message(error.to_string()))?;
        *self.inner.borrow_mut() = Some(router);

        Ok(())
    }

    #[php(name = "match")]
    pub fn match_route(&self, method: &str, path: &str) -> Option<Vec<(String, Zval)>> {
        let found = self.inner.borrow().as_ref()?.match_route(method, path)?;

        // a Vec of pairs keeps PHP's array order: route first, then params
        let params: Vec<(String, Option<Binary<u8>>)> = found
            .params
            .into_iter()
            .map(|(key, value)| (key, value.map(Binary::new)))
            .collect();

        Some(vec![
            (
                "route".to_string(),
                (found.route as i64).into_zval(false).ok()?,
            ),
            ("params".to_string(), params.into_zval(false).ok()?),
        ])
    }

    pub fn allowed(&self, path: &str) -> Vec<String> {
        self.inner
            .borrow()
            .as_ref()
            .map(|router| {
                router
                    .allowed_methods(path)
                    .into_iter()
                    .map(str::to_string)
                    .collect()
            })
            .unwrap_or_default()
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
        .class::<server::Server>()
        .class::<pool::NativePool>()
}
