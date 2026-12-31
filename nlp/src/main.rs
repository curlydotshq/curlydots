use std::io::{self, Read};
use std::process::ExitCode;

const MAX_BYTES: u64 = 4 * 1024 * 1024;
fn run() -> Option<()> {
    let language = std::env::args().nth(1)?;
    let mut bytes = Vec::new();
    io::stdin()
        .take(MAX_BYTES + 1)
        .read_to_end(&mut bytes)
        .ok()?;
    if bytes.len() as u64 > MAX_BYTES {
        return None;
    }
    let words: Vec<String> = serde_json::from_slice(&bytes).ok()?;
    if words.len() > 100_000 {
        return None;
    }
    let mapped = curlydots_terms::representatives(&language, &words)?;
    serde_json::to_writer(io::stdout().lock(), &mapped).ok()
}
fn main() -> ExitCode {
    if run().is_some() {
        ExitCode::SUCCESS
    } else {
        ExitCode::FAILURE
    }
}
