use std::collections::BTreeMap;

use serde::Deserialize;
use serde_json::Value;

/// One route parameter as emitted in `routes.json` schema 2.
#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct ParamSpec {
    #[serde(rename = "type")]
    pub kind: String,
    #[serde(default)]
    pub optional: bool,
    #[serde(default)]
    pub has_default: bool,
    #[serde(default)]
    pub default: Option<Value>,
    #[serde(default)]
    pub min: Option<i64>,
    #[serde(default)]
    pub max: Option<i64>,
}

impl ParamSpec {
    /// The value the PHP router binds when an optional parameter is absent.
    ///
    /// Bytes, not text: PHP strings are byte arrays and a percent-decoded segment
    /// is not required to be valid UTF-8.
    pub fn default_value(&self) -> Option<Vec<u8>> {
        if !self.has_default {
            return None;
        }

        match self.default.as_ref()? {
            Value::String(text) => Some(text.clone().into_bytes()),
            Value::Number(number) => Some(number.to_string().into_bytes()),
            Value::Bool(flag) => Some(if *flag { b"1".to_vec() } else { Vec::new() }),
            other => Some(other.to_string().into_bytes()),
        }
    }
}

#[derive(Debug, Clone, Deserialize)]
pub struct Route {
    pub id: u32,
    pub method: String,
    pub path: String,
    #[serde(default)]
    pub params: BTreeMap<String, ParamSpec>,
    #[serde(default)]
    pub name: Option<String>,
}
