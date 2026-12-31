#!/bin/sh
# Unmodified lazylabo Quill Morph Lite. Keep the upstream attribution and
# CC BY-SA 4.0 model / Apache 2.0 code licenses beside the local files.
set -eu
cd "$(dirname "$0")"
revision=9dd4f02f5807db84d3cdeec7caa4434ab4cc910e
url="https://huggingface.co/lazylabo/quill-morph-lite/resolve/$revision"
mkdir -p target/quill/onnx
cd target/quill
verify() {
    if command -v sha256sum >/dev/null; then sha256sum -c -; else shasum -a 256 -c -; fi
}
while read -r checksum file; do
    if ! printf '%s  %s\n' "$checksum" "$file" | verify >/dev/null 2>&1; then
        curl -fsSL --retry 3 "$url/$file" -o "$file.part"
        printf '%s  %s\n' "$checksum" "$file.part" | verify
        mv "$file.part" "$file"
    fi
done < ../../quill.sha256

# Ship a relocatable interpreter on Cloud. Its build and serving directories can differ.
if [ "$(uname -s)" = Linux ]; then
    arch=$(uname -m)
    case "$arch" in
        aarch64) checksum=8c02faed8eca1fba99194a9ee56c4795ff78d894bb28559cc2898257d7a88fef ;;
        x86_64) checksum=5ef099434875a9c9178db4c6d058b829f9b0619aaf9258ee38dec848acc216b9 ;;
        *) echo "Unsupported build architecture $arch" >&2; exit 1 ;;
    esac
    build=$(mktemp -d)
    trap 'rm -rf "$build"' EXIT
    export UV_CACHE_DIR="$build/cache"
    curl -fsSL --retry 3 "https://github.com/astral-sh/uv/releases/download/0.14.0/uv-$arch-unknown-linux-gnu.tar.gz" -o "$build/uv.tar.gz"
    printf '%s  %s\n' "$checksum" "$build/uv.tar.gz" | verify
    tar -xzf "$build/uv.tar.gz" -C "$build" --strip-components=1
    export PATH="$build:$PATH"
    uv python install --no-bin --install-dir python 3.12.16
    ln -sfn python/cpython-3.12.16-linux-"$arch"-gnu runtime
else
    uv venv --allow-existing --python 3.12 runtime
fi
uv pip install --only-binary :all: --python runtime/bin/python3 --target packages \
    numpy==2.6.0 onnxruntime==1.32.0 sentencepiece==0.2.3 safetensors==0.8.0 \
    flatbuffers==26.12.11 packaging==26.4 protobuf==7.37.1
printf '["The projects"]' | env -i OPENBLAS_NUM_THREADS=1 runtime/bin/python3 -IB ../../quill.py en | grep -w project
