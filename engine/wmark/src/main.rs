//! wmark embed <input> <output.wav|flac> <payload-hex24>
//! wmark preview <input> <output.mp3>      (cargo feature `preview`, on by default)
//! wmark pcm <input> <output.pcm>         (mono 16-bit samples for the tagging service)
//! wmark detect <input>      (tempo/pitch changes are searched for; --speed is accepted and ignored)
//!
//! WMARK_MAX_MINUTES limits the length embed, detect and preview accept (minutes of 44.1 kHz stereo).
//!
//! Prints one JSON object on stdout. Errors: {"error": "..."} on stdout, exit code 1.

use std::path::Path;
use std::process::ExitCode;

fn usage() -> anyhow::Result<serde_json::Value> {
    anyhow::bail!("usage: wmark embed <input> <output.wav|flac> <payload-hex24> | wmark detect <input> | wmark preview <input> <output.mp3> | wmark pcm <input> <output.pcm>")
}

fn main() -> ExitCode {
    let args: Vec<String> = std::env::args().skip(1).collect();
    if let Some(minutes) = std::env::var("WMARK_MAX_MINUTES").ok().and_then(|m| m.parse().ok()) {
        wmark::audio::limit_minutes(minutes);
    }
    let result = match args.iter().map(String::as_str).collect::<Vec<_>>().as_slice() {
        ["embed", input, output, payload] => wmark::embed(Path::new(input), Path::new(output), payload)
            .and_then(|r| Ok(serde_json::to_value(r)?)),
        ["detect", "--speed", input] | ["detect", input] => wmark::detect(Path::new(input))
            .and_then(|r| Ok(serde_json::to_value(r)?)),
        ["pcm", input, output] => wmark::pcm::write_pcm(Path::new(input), Path::new(output))
            .and_then(|r| Ok(serde_json::to_value(r)?)),
        #[cfg(feature = "preview")]
        ["preview", input, output] => wmark::preview::preview(Path::new(input), Path::new(output))
            .and_then(|r| Ok(serde_json::to_value(r)?)),
        #[cfg(not(feature = "preview"))]
        ["preview", ..] => Err(anyhow::anyhow!("this wmark was built without the `preview` feature")),
        _ => usage(),
    };
    match result {
        Ok(v) => {
            println!("{v}");
            ExitCode::SUCCESS
        }
        Err(e) => {
            println!("{}", serde_json::json!({ "error": format!("{e:#}") }));
            ExitCode::FAILURE
        }
    }
}
