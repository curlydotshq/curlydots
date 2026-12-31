#!/bin/sh
# Laravel Cloud builds on Linux. Keep the compiler and Cargo cache out of the release.
set -eu
cd "$(dirname "$0")"
arch=$(uname -m)
case "$arch" in
    aarch64) checksum=62688ed6e38d7331725d3d7d6029811188350be85d74f07f6edf22929a8a9125 ;;
    x86_64) checksum=dd881cd289f588cae10e098b675fe77e2dc66cba7246a2ef2381f33a0f363c13 ;;
    *) echo "Unsupported build architecture $arch" >&2; exit 1 ;;
esac
build=$(mktemp -d)
trap 'rm -rf "$build"' EXIT
export CARGO_HOME="$build/cargo" RUSTUP_HOME="$build/rustup" CARGO_TARGET_DIR="$build/target"
export PATH="$CARGO_HOME/bin:$PATH"
curl -fsSL --retry 3 "https://static.rust-lang.org/rustup/archive/1.29.4/$arch-unknown-linux-gnu/rustup-init" -o "$build/rustup-init"
printf '%s  %s\n' "$checksum" "$build/rustup-init" | sha256sum -c -
chmod 700 "$build/rustup-init"
"$build/rustup-init" -y --no-modify-path --profile minimal --default-toolchain 1.99.0
cargo build --locked --release -j 2
mkdir -p target/release
install -m 755 "$CARGO_TARGET_DIR/release/curlydots-terms" target/release/
php -r '
    require "../vendor/autoload.php";
    $p = new Symfony\Component\Process\Process(["target/release/curlydots-terms", "pl"], null, [], "[\"projekt\",\"projekty\",\"dla\"]", 5);
    $p->mustRun();
    if (json_decode($p->getOutput(), true) !== ["projekt", "projekt", null]) exit(1);
    echo "Native glossary check passed.\n";
'
