#!/bin/sh
set -eu

repository_directory=""
previous_argument=""

printf '%s\n' "$@" > /tmp/sandbox-curlydots-arguments

for argument in "$@"; do
    if [ "$previous_argument" = "--repo" ]; then
        repository_directory="$argument"
    fi

    previous_argument="$argument"
done

if [ "${CURLYDOTS_TOKEN:-}" != "curlydots_api_secret" ]; then
    printf 'CurlyDots API token was not provided to the trusted CLI.\n' >&2
    exit 1
fi

if [ -n "${GITHUB_TOKEN:-}" ] || [ -n "${APP_KEY:-}" ]; then
    printf 'Trusted CLI inherited a forbidden sandbox credential.\n' >&2
    exit 1
fi

if [ "$(id -u)" != "10002" ]; then
    printf 'Trusted CLI did not run as the dedicated CLI user.\n' >&2
    exit 1
fi

if [ "$PWD" != "${HOME:-}" ] \
    || [ "$PWD" != "${XDG_CONFIG_HOME:-}" ] \
    || [ "$PWD" != "${XDG_DATA_HOME:-}" ] \
    || [ "$PWD" != "${XDG_RUNTIME_DIR:-}" ]; then
    printf 'Trusted CLI runtime directories are not isolated.\n' >&2
    exit 1
fi

case "$PWD" in
    */cli-runtime) ;;
    *)
        printf 'Trusted CLI did not start in its private runtime directory.\n' >&2
        exit 1
        ;;
esac

if [ -z "$repository_directory" ] || [ ! -d "$repository_directory" ] || [ -e "$repository_directory/.git" ]; then
    printf 'Trusted CLI did not receive the sanitized repository checkout.\n' >&2
    exit 1
fi

if [ "$PWD" = "$repository_directory" ] || [ -w "$repository_directory" ]; then
    printf 'Trusted CLI repository checkout is not isolated from its runtime.\n' >&2
    exit 1
fi

if [ ! -f "${CURLYDOTS_SANDBOX_PARSER_RESULT_PATH:-}" ]; then
    printf 'Trusted CLI did not receive the sandbox parser result.\n' >&2
    exit 1
fi

rm -f /tmp/sandbox-parser-result.json
cp "$CURLYDOTS_SANDBOX_PARSER_RESULT_PATH" /tmp/sandbox-parser-result.json
