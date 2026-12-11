//! Diagnostic: per track and embed strength, the detector's pilot z per chunk on the clean marked
//! signal and the SNR. Usage: cargo run --release --example strength_diag -- a.wav b.wav ...
use wmark::{audio, earmark};

fn main() -> anyhow::Result<()> {
    let bits = earmark::bits_from_hex("0123456789abcdef01234567").unwrap();
    for path in std::env::args().skip(1) {
        let src = audio::decode(std::path::Path::new(&path))?;
        let mono = audio::resample(&src.mono(), src.sample_rate, earmark::SR as u32)?;
        let name = std::path::Path::new(&path).file_stem().unwrap().to_string_lossy().to_string();
        for strength in [1.0f32, 1.5, 2.0] {
            let plan = earmark::embed::plan(&mono, &bits, strength);
            let marked = earmark::embed::apply(&plan, &mono, earmark::SR as u32);
            let (sig, err) = mono.iter().zip(&marked).fold((0f64, 0f64), |(s, e), (&a, &b)| (s + (a as f64).powi(2), e + ((a - b) as f64).powi(2)));
            let d = earmark::detect::detect(&marked);
            let z: Vec<String> = d.segments.iter().map(|s| s.first().map_or("-".into(), |h| format!("{:.1}", h.0))).collect();
            let hit = d.candidates.first() == Some(&bits);
            let ps: Vec<String> = earmark::detect::pilot_strength(&marked).iter().map(|z| format!("{z:.1}")).collect();
            println!("{name:14} strength {strength:.1}  snr {:5.1} dB  rank1 {hit:5}  z {}  known-alignment z {}", 10.0 * (sig / err).log10(), z.join(" "), ps.join(" "));
        }
    }
    Ok(())
}
