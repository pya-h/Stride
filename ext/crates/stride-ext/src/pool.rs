use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, mpsc};
use std::thread::{self, JoinHandle};

use ext_php_rs::convert::IntoZval;
use ext_php_rs::prelude::*;
use ext_php_rs::types::Zval;

/// FIPS 180-4 SHA-256 round constants.
const SHA256_K: [u32; 64] = [
    0x428a_2f98,
    0x7137_4491,
    0xb5c0_fbcf,
    0xe9b5_dba5,
    0x3956_c25b,
    0x59f1_11f1,
    0x923f_82a4,
    0xab1c_5ed5,
    0xd807_aa98,
    0x1283_5b01,
    0x2431_85be,
    0x550c_7dc3,
    0x72be_5d74,
    0x80de_b1fe,
    0x9bdc_06a7,
    0xc19b_f174,
    0xe49b_69c1,
    0xefbe_4786,
    0x0fc1_9dc6,
    0x240c_a1cc,
    0x2de9_2c6f,
    0x4a74_84aa,
    0x5cb0_a9dc,
    0x76f9_88da,
    0x983e_5152,
    0xa831_c66d,
    0xb003_27c8,
    0xbf59_7fc7,
    0xc6e0_0bf3,
    0xd5a7_9147,
    0x06ca_6351,
    0x1429_2967,
    0x27b7_0a85,
    0x2e1b_2138,
    0x4d2c_6dfc,
    0x5338_0d13,
    0x650a_7354,
    0x766a_0abb,
    0x81c2_c92e,
    0x9272_2c85,
    0xa2bf_e8a1,
    0xa81a_664b,
    0xc24b_8b70,
    0xc76c_51a3,
    0xd192_e819,
    0xd699_0624,
    0xf40e_3585,
    0x106a_a070,
    0x19a4_c116,
    0x1e37_6c08,
    0x2748_774c,
    0x34b0_bcb5,
    0x391c_0cb3,
    0x4ed8_aa4a,
    0x5b9c_ca4f,
    0x682e_6ff3,
    0x748f_82ee,
    0x78a5_636f,
    0x84c8_7814,
    0x8cc7_0208,
    0x90be_fffa,
    0xa450_6ceb,
    0xbef9_a3f7,
    0xc671_78f2,
];

/// FNV-1a 64-bit offset basis and prime.
const FNV1A_OFFSET: u64 = 0xcbf2_9ce4_8422_2325;
const FNV1A_PRIME: u64 = 0x0100_0000_01b3;

type Job = Box<dyn FnOnce() + Send + 'static>;

/// Pure-Rust OS thread pool that keeps every Zend/PHP call strictly on the
/// calling thread. Workers only ever touch owned Rust bytes.
struct RustThreadPool {
    sender: Option<mpsc::Sender<Job>>,
    threads: Vec<JoinHandle<()>>,
    worker_count: usize,
    closed: AtomicBool,
}

impl RustThreadPool {
    fn new(workers: usize) -> Self {
        let worker_count = workers.max(1);
        let (sender, receiver) = mpsc::channel::<Job>();
        let receiver = Arc::new(Mutex::new(receiver));
        let mut threads = Vec::with_capacity(worker_count);

        for _ in 0..worker_count {
            let rx = Arc::clone(&receiver);
            let handle = thread::spawn(move || {
                loop {
                    let job = match rx.lock() {
                        Ok(guard) => match guard.recv() {
                            Ok(job) => job,
                            Err(_) => break,
                        },
                        Err(_) => break,
                    };
                    job();
                }
            });
            threads.push(handle);
        }

        Self {
            sender: Some(sender),
            threads,
            worker_count,
            closed: AtomicBool::new(false),
        }
    }

    fn execute(&self, job: Job) -> Result<(), String> {
        if self.closed.load(Ordering::Acquire) {
            return Err("native pool has been shut down".to_string());
        }
        let Some(sender) = &self.sender else {
            return Err("native pool has been shut down".to_string());
        };
        sender
            .send(job)
            .map_err(|_| "native pool worker channel closed".to_string())
    }

    fn shutdown(&mut self) {
        if self.closed.swap(true, Ordering::AcqRel) {
            return;
        }
        self.sender.take();
        for handle in self.threads.drain(..) {
            let _ = handle.join();
        }
    }
}

impl Drop for RustThreadPool {
    fn drop(&mut self) {
        self.shutdown();
    }
}

#[php_class]
#[php(name = "Stride\\Rt\\NativePool")]
pub struct NativePool {
    inner: Mutex<RustThreadPool>,
    worker_count: usize,
}

#[php_impl]
impl NativePool {
    pub fn __construct(workers: Option<i64>) -> PhpResult<Self> {
        let requested = workers.unwrap_or(0);
        if requested < 0 {
            return Err(PhpException::from_message(
                "worker count must be zero or greater",
            ));
        }
        let count = if requested == 0 {
            thread::available_parallelism()
                .map(|n| n.get())
                .unwrap_or(1)
        } else {
            requested as usize
        };

        Ok(Self {
            inner: Mutex::new(RustThreadPool::new(count)),
            worker_count: count,
        })
    }

    pub fn workers(&self) -> i64 {
        self.worker_count as i64
    }

    pub fn capabilities(&self) -> Vec<(String, Zval)> {
        let mut entries = Vec::with_capacity(4);
        if let Ok(value) = "rust-native".into_zval(false) {
            entries.push(("engine".to_string(), value));
        }
        if let Ok(value) = true.into_zval(false) {
            entries.push(("true_threads".to_string(), value));
        }
        if let Ok(value) = false.into_zval(false) {
            entries.push(("zts".to_string(), value));
        }
        if let Ok(value) = (self.worker_count as i64).into_zval(false) {
            entries.push(("max_workers".to_string(), value));
        }
        entries
    }

    /// Hashes a batch of byte strings across pure-Rust OS threads while keeping
    /// all Zval conversion on the calling PHP thread.
    pub fn hash_batch(&self, algorithm: &str, inputs: Vec<String>) -> PhpResult<Vec<String>> {
        let algo = match algorithm.to_ascii_lowercase().as_str() {
            "sha256" => HashAlgorithm::Sha256,
            "fnv1a64" => HashAlgorithm::Fnv1a64,
            other => {
                return Err(PhpException::from_message(format!(
                    "unsupported algorithm '{other}' (expected sha256 or fnv1a64)"
                )));
            }
        };

        if inputs.is_empty() {
            return Ok(Vec::new());
        }

        let total = inputs.len();
        let (tx, rx) = mpsc::channel::<(usize, String)>();
        {
            let pool = self
                .inner
                .lock()
                .map_err(|_| PhpException::from_message("native pool mutex poisoned"))?;
            for (index, item) in inputs.into_iter().enumerate() {
                let tx = tx.clone();
                pool.execute(Box::new(move || {
                    let digest = compute_hash(algo, item.as_bytes());
                    let _ = tx.send((index, digest));
                }))
                .map_err(PhpException::from_message)?;
            }
        }
        drop(tx);

        let mut results = vec![String::new(); total];
        for (index, digest) in rx {
            if let Some(slot) = results.get_mut(index) {
                *slot = digest;
            }
        }

        Ok(results)
    }

    pub fn shutdown(&self) -> PhpResult<()> {
        let mut pool = self
            .inner
            .lock()
            .map_err(|_| PhpException::from_message("native pool mutex poisoned"))?;
        pool.shutdown();
        Ok(())
    }
}

#[derive(Clone, Copy)]
enum HashAlgorithm {
    Sha256,
    Fnv1a64,
}

fn compute_hash(algo: HashAlgorithm, bytes: &[u8]) -> String {
    match algo {
        HashAlgorithm::Sha256 => sha256_hex(bytes),
        HashAlgorithm::Fnv1a64 => format!("{:016x}", fnv1a64(bytes)),
    }
}

fn fnv1a64(bytes: &[u8]) -> u64 {
    let mut hash = FNV1A_OFFSET;
    for &byte in bytes {
        hash ^= u64::from(byte);
        hash = hash.wrapping_mul(FNV1A_PRIME);
    }
    hash
}

fn sha256_hex(data: &[u8]) -> String {
    let mut h: [u32; 8] = [
        0x6a09_e667,
        0xbb67_ae85,
        0x3c6e_f372,
        0xa54f_f53a,
        0x510e_527f,
        0x9b05_688c,
        0x1f83_d9ab,
        0x5be0_cd19,
    ];

    let bit_len = (data.len() as u64).wrapping_mul(8);
    let mut padded = Vec::with_capacity(data.len() + 72);
    padded.extend_from_slice(data);
    padded.push(0x80);
    while padded.len() % 64 != 56 {
        padded.push(0);
    }
    padded.extend_from_slice(&bit_len.to_be_bytes());

    let mut w = [0u32; 64];
    for chunk in padded.chunks_exact(64) {
        for (i, word) in chunk.chunks_exact(4).enumerate() {
            w[i] = u32::from_be_bytes([word[0], word[1], word[2], word[3]]);
        }
        for i in 16..64 {
            let s0 = w[i - 15].rotate_right(7) ^ w[i - 15].rotate_right(18) ^ (w[i - 15] >> 3);
            let s1 = w[i - 2].rotate_right(17) ^ w[i - 2].rotate_right(19) ^ (w[i - 2] >> 10);
            w[i] = w[i - 16]
                .wrapping_add(s0)
                .wrapping_add(w[i - 7])
                .wrapping_add(s1);
        }

        let [mut a, mut b, mut c, mut d, mut e, mut f, mut g, mut hh] = h;
        for i in 0..64 {
            let s1 = e.rotate_right(6) ^ e.rotate_right(11) ^ e.rotate_right(25);
            let ch = (e & f) ^ ((!e) & g);
            let temp1 = hh
                .wrapping_add(s1)
                .wrapping_add(ch)
                .wrapping_add(SHA256_K[i])
                .wrapping_add(w[i]);
            let s0 = a.rotate_right(2) ^ a.rotate_right(13) ^ a.rotate_right(22);
            let maj = (a & b) ^ (a & c) ^ (b & c);
            let temp2 = s0.wrapping_add(maj);

            hh = g;
            g = f;
            f = e;
            e = d.wrapping_add(temp1);
            d = c;
            c = b;
            b = a;
            a = temp1.wrapping_add(temp2);
        }

        h[0] = h[0].wrapping_add(a);
        h[1] = h[1].wrapping_add(b);
        h[2] = h[2].wrapping_add(c);
        h[3] = h[3].wrapping_add(d);
        h[4] = h[4].wrapping_add(e);
        h[5] = h[5].wrapping_add(f);
        h[6] = h[6].wrapping_add(g);
        h[7] = h[7].wrapping_add(hh);
    }

    let mut out = String::with_capacity(64);
    for word in h {
        use std::fmt::Write;
        let _ = write!(&mut out, "{word:08x}");
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn sha256_matches_fips_vector() {
        assert_eq!(
            sha256_hex(b"abc"),
            "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad"
        );
    }

    #[test]
    fn fnv1a64_matches_known_vector() {
        assert_eq!(fnv1a64(b""), FNV1A_OFFSET);
        assert_eq!(fnv1a64(b"foobar"), 0x8594_4171_f739_67e8);
    }

    #[test]
    fn pool_executes_jobs_and_shuts_down() {
        let mut pool = RustThreadPool::new(4);
        let (tx, rx) = mpsc::channel();
        for i in 0..16usize {
            let tx = tx.clone();
            pool.execute(Box::new(move || {
                let _ = tx.send(i * i);
            }))
            .expect("job submission should succeed");
        }
        drop(tx);
        let mut results: Vec<usize> = rx.into_iter().collect();
        results.sort_unstable();
        assert_eq!(results.len(), 16);
        assert_eq!(results[15], 225);
        pool.shutdown();
        assert!(pool.execute(Box::new(|| {})).is_err());
    }
}
