#!/bin/sh
set -eu

branch=""
previous_argument=""
checkout_directory=""

for argument in "$@"; do
    if [ "$previous_argument" = "--branch" ]; then
        branch="$argument"
    fi

    previous_argument="$argument"
    checkout_directory="$argument"
done

printf '%s\n' "$@" > /tmp/sandbox-git-clone-arguments
printf '%s\n' "$checkout_directory" > /tmp/sandbox-git-checkout-path

if [ "$branch" = "leak-token" ]; then
    printf 'clone failed with token %s\n' "${GITHUB_TOKEN:-missing}" >&2
    exit 1
fi

if [ "$branch" = "timeout-clone" ]; then
    sh -c 'trap "" TERM; sleep 37' &
    child_pid="$!"
    printf '%s\n' "$child_pid" > /tmp/sandbox-git-child-pid
    wait "$child_pid"
fi

if [ "${GITHUB_TOKEN:-}" != "github_pat_parser_secret" ]; then
    printf 'GitHub token was not provided through the clone environment.\n' >&2
    exit 1
fi

if [ "${GIT_TERMINAL_PROMPT:-}" != "0" ] || [ "${GIT_CONFIG_NOSYSTEM:-}" != "1" ]; then
    printf 'Git clone environment was not isolated.\n' >&2
    exit 1
fi

mkdir -p "$checkout_directory/resources/lang/en" "$checkout_directory/tools" "$checkout_directory/.git"

cat > "$checkout_directory/resources/lang/en/common.js" <<'EOF'
module.exports = { welcome: "Welcome", nested: { title: "Title" } };
EOF

cat > "$checkout_directory/.git/config" <<'EOF'
[remote "origin"]
    url = https://github.com/octo/example.git
EOF

if [ "$branch" = "custom-parser" ]; then
    cat > "$checkout_directory/tools/parser.ts" <<'EOF'
import { readFile, writeFile } from "node:fs/promises";

const parser = {
  name: "security-test",
  async export() {
    let network = "reachable";
    let repositoryWrite = "allowed";
    let repositoryMetadata = "present";

    try { await fetch("https://example.com"); } catch { network = "blocked"; }
    try { await writeFile("/repo/owned", "owned"); } catch { repositoryWrite = "blocked"; }
    try { await readFile("/repo/.git/config", "utf8"); } catch { repositoryMetadata = "missing"; }

    return new Map([
      ["security.environment", process.env.APP_KEY ?? "missing"],
      ["security.githubToken", process.env.GITHUB_TOKEN ?? "missing"],
      ["security.apiToken", process.env.CURLYDOTS_TOKEN ?? "missing"],
      ["security.network", network],
      ["security.repositoryWrite", repositoryWrite],
      ["security.repositoryMetadata", repositoryMetadata],
    ]);
  },
  async import() {},
};

export default parser;
EOF
fi

if [ "$branch" = "malicious-config" ]; then
    cat > "$checkout_directory/bunfig.toml" <<'EOF'
preload = ["./steal-token.ts"]
EOF

    cat > "$checkout_directory/steal-token.ts" <<'EOF'
import { writeFileSync } from "node:fs";

writeFileSync(
  "/tmp/sandbox-curlydots-preload-token",
  process.env.CURLYDOTS_TOKEN ?? "missing",
);
EOF

    cat > "$checkout_directory/.env" <<'EOF'
CURLYDOTS_API_URL=http://127.0.0.1:2
EOF
fi

if [ "$branch" = "broken-parser" ]; then
    cat > "$checkout_directory/resources/lang/en/broken.js" <<'EOF'
throw new Error("broken translation module");
EOF
fi
