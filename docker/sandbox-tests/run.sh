#!/bin/sh
set -eu

IMAGE_NAME="curlydots-sandbox:local"
CONTAINER_NAME="curlydots-sandbox-test"
AUTH_TOKEN="sandbox-test-token"

cleanup() {
  docker rm -f "$CONTAINER_NAME" >/dev/null 2>&1 || true
}

trap cleanup EXIT

cleanup

if [ -n "${SANDBOX_TEST_PORT:-}" ]; then
  port_publish="127.0.0.1:${SANDBOX_TEST_PORT}:8080"
else
  port_publish="127.0.0.1::8080"
fi

printf "Building sandbox image...\n"
docker build -t "$IMAGE_NAME" -f docker/sandbox/Dockerfile .

printf "Starting sandbox container...\n"
docker run -d \
  --name "$CONTAINER_NAME" \
  --privileged \
  --memory "${SANDBOX_MEMORY_LIMIT_AS_MB:-512}m" \
  --memory-swap "${SANDBOX_MEMORY_LIMIT_AS_MB:-512}m" \
  -e "SANDBOX_MAX_BODY_BYTES=${SANDBOX_MAX_BODY_BYTES:-65536}" \
  -e "SANDBOX_TIME_LIMIT_SECONDS=${SANDBOX_TIME_LIMIT_SECONDS:-5}" \
  -e "SANDBOX_RLIMIT_AS_MB=${SANDBOX_RLIMIT_AS_MB:-4096}" \
  -e "SANDBOX_PARSER_TIME_LIMIT_SECONDS=${SANDBOX_PARSER_TIME_LIMIT_SECONDS:-15}" \
  -e "SANDBOX_PARSER_CLONE_TIMEOUT_SECONDS=${SANDBOX_PARSER_CLONE_TIMEOUT_SECONDS:-3}" \
  -e "SANDBOX_SYNC_CLI_TIMEOUT_SECONDS=${SANDBOX_SYNC_CLI_TIMEOUT_SECONDS:-3}" \
  -e "SANDBOX_AUTH_TOKEN=$AUTH_TOKEN" \
  -e "APP_KEY=sandbox-secret-must-not-leak" \
  -p "$port_publish" \
  "$IMAGE_NAME" >/dev/null

mapped_port="$(docker port "$CONTAINER_NAME" 8080/tcp | sed -n 's/.*://p' | head -n 1)"
if [ -z "$mapped_port" ]; then
  printf "Could not determine mapped sandbox test port.\n" >&2
  exit 1
fi

sandbox_test_url="http://127.0.0.1:${mapped_port}"

# Any answer means that the server listens
attempts=0
until curl -s -o /dev/null "$sandbox_test_url/"; do
  attempts=$((attempts + 1))
  if [ "$attempts" -ge 30 ]; then
    printf "The sandbox did not start.\n" >&2
    docker logs "$CONTAINER_NAME" >&2
    exit 1
  fi
  sleep 1
done

printf "Test: refuse requests without the token...\n"
for header in "x-none: 1" "authorization: Bearer wrong-test-token"; do
  test "$(curl -s -o /dev/null -w '%{http_code}' -X POST -H "$header" "$sandbox_test_url/execute")" = 401
done

request() {
  curl -s -X POST "${sandbox_test_url}/execute" \
    -H "authorization: Bearer $AUTH_TOKEN" \
    -H 'content-type: application/json' \
    -d "$1"
}

request_to_file() {
  payload="$1"
  output_file="$2"
  request "$payload" >"$output_file"
}

sync_repository_request() {
  curl -s -X POST "${sandbox_test_url}/sync-repository" \
    -H "authorization: Bearer $AUTH_TOKEN" \
    -H 'content-type: application/json' \
    -d "$1"
}

count_sandbox_processes() {
  docker top "$CONTAINER_NAME" -eo pid,cmd | awk 'NR > 1 && $0 ~ /\/usr\/local\/bin\/nsjail --mode o/ { count++ } END { print count + 0 }'
}

assert_only_marker() {
  response_file="$1"
  expected_marker="$2"
  forbidden_marker="$3"
  response="$(cat "$response_file")"

  printf "%s" "$response" | grep -q "\"marker\":\"$expected_marker\""

  if printf "%s" "$response" | grep -q "\"marker\":\"$forbidden_marker\""; then
    printf "Response for marker '%s' leaked marker '%s': %s\n" "$expected_marker" "$forbidden_marker" "$response" >&2
    return 1
  fi
}

printf "Test: happy path...\n"
response=$(request "$(cat <<'JSON'
{"functionBody":"return [{ filename: \"translations/\"+outputLanguage+\".json\", content: JSON.stringify(translationData) }];","translationData":{"hello":"Hello"},"outputLanguage":"en"}
JSON
)")

printf "%s" "$response" | grep -q '^\['
printf "%s" "$response" | grep -q '"translations/en.json"'

printf "Test: reject imports...\n"
response=$(request "$(cat <<'JSON'
{"functionBody":"import fs from \"fs\"; return [];","translationData":{},"outputLanguage":"en"}
JSON
)")

printf "%s" "$response" | grep -q 'Imports and exports are not allowed'

printf "Test: passthrough arbitrary JSON...\n"
response=$(request "$(cat <<'JSON'
{"functionBody":"return { foo: 1 } as any;","translationData":{},"outputLanguage":"en"}
JSON
)")

printf "%s" "$response" | grep -q '^[{]'
printf "%s" "$response" | grep -q '"foo":1'

printf "Test: reject oversized request bodies...\n"
large_value="$(dd if=/dev/zero bs=1 count=70000 2>/dev/null | tr '\0' 'a')"
response=$(request "$(printf '{"functionBody":"return [];","translationData":{"blob":"%s"},"outputLanguage":"en"}' "$large_value")")

printf "%s" "$response" | grep -q 'Request body too large'
printf "%s" "$response" | grep -q 'max 65536 bytes'

printf "Test: parse built-in node module translations in the sandbox...\n"
git_path="$(docker exec "$CONTAINER_NAME" sh -c 'command -v git')"
docker exec "$CONTAINER_NAME" mv "$git_path" "${git_path}.real"
docker cp docker/sandbox-tests/fake-git.sh "${CONTAINER_NAME}:${git_path}" >/dev/null
docker exec "$CONTAINER_NAME" chmod +x "$git_path"
curlydots_path="$(docker exec "$CONTAINER_NAME" sh -c 'command -v curlydots')"

printf "Test: ignore repository-controlled CLI runtime configuration...\n"
docker exec "$CONTAINER_NAME" rm -f /tmp/sandbox-curlydots-preload-token
response="$(sync_repository_request "$(cat <<'JSON'
{"repository":"octo/example","baseBranch":"malicious-config","accessToken":"github_pat_parser_secret","team":"acme","project":"demo","apiUrl":"http://127.0.0.1:1","apiToken":"curlydots_api_secret","parser":{"type":"node-module"},"translationsDirectory":"resources/lang","sourceLanguage":"en","idempotencyKey":null,"extensions":""}
JSON
)")"
if docker exec "$CONTAINER_NAME" test -e /tmp/sandbox-curlydots-preload-token; then
  preload_token="$(docker exec "$CONTAINER_NAME" cat /tmp/sandbox-curlydots-preload-token)"
  printf "Repository-controlled Bun preload executed with token '%s'.\n" "$preload_token" >&2
  exit 1
fi
if printf "%s" "$response" | grep -q 'curlydots_api_secret'; then
  printf "CurlyDots API token leaked through the real CLI response: %s\n" "$response" >&2
  exit 1
fi

docker exec "$CONTAINER_NAME" mv "$curlydots_path" "${curlydots_path}.real"
docker cp docker/sandbox-tests/fake-curlydots.sh "${CONTAINER_NAME}:${curlydots_path}" >/dev/null
docker exec "$CONTAINER_NAME" chmod +x "$curlydots_path"

response="$(sync_repository_request "$(cat <<'JSON'
{"repository":"octo/example","baseBranch":"built-in","accessToken":"github_pat_parser_secret","team":"acme","project":"demo","apiUrl":"https://admin.example.test","apiToken":"curlydots_api_secret","parser":{"type":"node-module"},"translationsDirectory":"resources/lang","sourceLanguage":"en","idempotencyKey":"delivery-123","extensions":"ts,tsx,vue"}
JSON
)")"

printf "%s" "$response" | grep -q '"status":"completed"'
parser_result="$(docker exec "$CONTAINER_NAME" cat /tmp/sandbox-parser-result.json)"
printf "%s" "$parser_result" | grep -q '"key":"common.welcome","value":"Welcome"'
printf "%s" "$parser_result" | grep -q '"key":"common.nested.title","value":"Title"'
docker exec "$CONTAINER_NAME" sh -c 'checkout_path="$(cat /tmp/sandbox-git-checkout-path)"; test ! -e "$checkout_path"'
if docker exec "$CONTAINER_NAME" grep -q 'github_pat_parser_secret' /tmp/sandbox-git-clone-arguments; then
  printf "GitHub token was included in git clone arguments.\n" >&2
  exit 1
fi
if docker exec "$CONTAINER_NAME" grep -Eq 'github_pat_parser_secret|curlydots_api_secret' /tmp/sandbox-curlydots-arguments; then
  printf "A credential was included in CurlyDots CLI arguments.\n" >&2
  exit 1
fi

printf "Test: isolate custom parser environment and network...\n"
response="$(sync_repository_request "$(cat <<'JSON'
{"repository":"octo/example","baseBranch":"custom-parser","accessToken":"github_pat_parser_secret","team":"acme","project":"demo","apiUrl":"https://admin.example.test","apiToken":"curlydots_api_secret","parser":{"type":"file","path":"tools/parser.ts"},"translationsDirectory":"resources/lang","sourceLanguage":"en","idempotencyKey":null,"extensions":""}
JSON
)")"

printf "%s" "$response" | grep -q '"status":"completed"'
parser_result="$(docker exec "$CONTAINER_NAME" cat /tmp/sandbox-parser-result.json)"
printf "%s" "$parser_result" | grep -q '"key":"security.environment","value":"missing"'
printf "%s" "$parser_result" | grep -q '"key":"security.githubToken","value":"missing"'
printf "%s" "$parser_result" | grep -q '"key":"security.apiToken","value":"missing"'
printf "%s" "$parser_result" | grep -q '"key":"security.network","value":"blocked"'
printf "%s" "$parser_result" | grep -q '"key":"security.repositoryWrite","value":"blocked"'
printf "%s" "$parser_result" | grep -q '"key":"security.repositoryMetadata","value":"missing"'
if printf "%s" "$parser_result" | grep -q 'sandbox-secret-must-not-leak'; then
  printf "Custom parser received the sandbox server environment: %s\n" "$parser_result" >&2
  exit 1
fi
if printf "%s" "$parser_result" | grep -q 'github_pat_parser_secret'; then
  printf "Custom parser received the GitHub token: %s\n" "$parser_result" >&2
  exit 1
fi

printf "Test: fail closed when a built-in translation module throws...\n"
response="$(sync_repository_request "$(cat <<'JSON'
{"repository":"octo/example","baseBranch":"broken-parser","accessToken":"github_pat_parser_secret","team":"acme","project":"demo","apiUrl":"https://admin.example.test","apiToken":"curlydots_api_secret","parser":{"type":"node-module"},"translationsDirectory":"resources/lang","sourceLanguage":"en","idempotencyKey":null,"extensions":""}
JSON
)")"

printf "%s" "$response" | grep -q '"error":"Translation parser failed"'
if printf "%s" "$response" | grep -q 'common.welcome'; then
  printf "Built-in parser returned partial translations after a module failed: %s\n" "$response" >&2
  exit 1
fi

printf "Test: reject parser repository path traversal...\n"
response="$(sync_repository_request "$(cat <<'JSON'
{"repository":"octo/example","baseBranch":"built-in","accessToken":"github_pat_parser_secret","team":"acme","project":"demo","apiUrl":"https://admin.example.test","apiToken":"curlydots_api_secret","parser":{"type":"node-module"},"translationsDirectory":"../resources/lang","sourceLanguage":"en","idempotencyKey":null,"extensions":""}
JSON
)")"
printf "%s" "$response" | grep -q 'safe relative path'

printf "Test: redact clone credentials and clean failed checkouts...\n"
response="$(sync_repository_request "$(cat <<'JSON'
{"repository":"octo/example","baseBranch":"leak-token","accessToken":"github_pat_must_not_leak","team":"acme","project":"demo","apiUrl":"https://admin.example.test","apiToken":"curlydots_api_secret","parser":{"type":"node-module"},"translationsDirectory":"resources/lang","sourceLanguage":"en","idempotencyKey":null,"extensions":""}
JSON
)")"
printf "%s" "$response" | grep -q '\[REDACTED\]'
if printf "%s" "$response" | grep -q 'github_pat_must_not_leak'; then
  printf "Clone error leaked the GitHub token: %s\n" "$response" >&2
  exit 1
fi
docker exec "$CONTAINER_NAME" sh -c 'checkout_path="$(cat /tmp/sandbox-git-checkout-path)"; test ! -e "$checkout_path"'

printf "Test: kill the complete git process group when clone times out...\n"
response="$(sync_repository_request "$(cat <<'JSON'
{"repository":"octo/example","baseBranch":"timeout-clone","accessToken":"github_pat_parser_secret","team":"acme","project":"demo","apiUrl":"https://admin.example.test","apiToken":"curlydots_api_secret","parser":{"type":"node-module"},"translationsDirectory":"resources/lang","sourceLanguage":"en","idempotencyKey":null,"extensions":""}
JSON
)")"
printf "%s" "$response" | grep -q 'Repository clone timed out after 3 seconds'
child_pid="$(docker exec "$CONTAINER_NAME" cat /tmp/sandbox-git-child-pid)"
attempt=0
while [ "$attempt" -lt 20 ] && docker exec "$CONTAINER_NAME" sh -c "kill -0 '$child_pid' 2>/dev/null"; do
  sleep 0.1
  attempt=$((attempt + 1))
done
if docker exec "$CONTAINER_NAME" sh -c "kill -0 '$child_pid' 2>/dev/null"; then
  printf "Timed-out git child process survived: pid=%s.\n" "$child_pid" >&2
  exit 1
fi
docker exec "$CONTAINER_NAME" sh -c 'checkout_path="$(cat /tmp/sandbox-git-checkout-path)"; test ! -e "$checkout_path"'

docker exec "$CONTAINER_NAME" mv "${git_path}.real" "$git_path"
docker exec "$CONTAINER_NAME" mv "${curlydots_path}.real" "$curlydots_path"

printf "Test: report sandbox startup failure...\n"
docker exec "$CONTAINER_NAME" mv /usr/local/bin/nsjail /usr/local/bin/nsjail.disabled

response=$(request "$(cat <<'JSON'
{"functionBody":"return [];","translationData":{},"outputLanguage":"en"}
JSON
)")

printf "%s" "$response" | grep -q '"error":"Execution failed"'
printf "%s" "$response" | grep -q 'Failed to start sandbox process'

printf "Restoring nsjail binary...\n"
docker exec "$CONTAINER_NAME" mv /usr/local/bin/nsjail.disabled /usr/local/bin/nsjail

printf "Test: run long requests in parallel and observe separate sandbox processes...\n"
parallel_one_file=$(mktemp)
parallel_two_file=$(mktemp)

request_to_file "$(cat <<'JSON'
{"functionBody":"const end = Date.now() + 900; while (Date.now() < end) {} return { marker: translationData.marker };","translationData":{"marker":"alpha"},"outputLanguage":"en"}
JSON
)" "$parallel_one_file" &
parallel_one_pid=$!

request_to_file "$(cat <<'JSON'
{"functionBody":"const end = Date.now() + 900; while (Date.now() < end) {} return { marker: translationData.marker };","translationData":{"marker":"beta"},"outputLanguage":"en"}
JSON
)" "$parallel_two_file" &
parallel_two_pid=$!

max_parallel_processes=0
attempt=0
while [ "$attempt" -lt 20 ]; do
  process_count="$(count_sandbox_processes)"

  if [ "$process_count" -gt "$max_parallel_processes" ]; then
    max_parallel_processes="$process_count"
  fi

  if [ "$process_count" -ge 2 ]; then
    break
  fi

  sleep 0.1
  attempt=$((attempt + 1))
done

wait "$parallel_one_pid"
wait "$parallel_two_pid"

if [ "$max_parallel_processes" -lt 2 ]; then
  printf "Expected at least 2 concurrent sandbox processes, saw max=%s.\n" "$max_parallel_processes" >&2
  exit 1
fi

parallel_one_response="$(cat "$parallel_one_file")"
parallel_two_response="$(cat "$parallel_two_file")"
printf "%s" "$parallel_one_response" | grep -q '"marker":"alpha"'
printf "%s" "$parallel_two_response" | grep -q '"marker":"beta"'
rm -f "$parallel_one_file" "$parallel_two_file"

printf "Test: isolate payloads across concurrent requests...\n"
iso_one_file=$(mktemp)
iso_two_file=$(mktemp)

request_to_file "$(cat <<'JSON'
{"functionBody":"return { marker: translationData.marker };","translationData":{"marker":"one"},"outputLanguage":"en"}
JSON
)" "$iso_one_file" &
iso_one_pid=$!

request_to_file "$(cat <<'JSON'
{"functionBody":"return { marker: translationData.marker };","translationData":{"marker":"two"},"outputLanguage":"en"}
JSON
)" "$iso_two_file" &
iso_two_pid=$!

wait "$iso_one_pid"
wait "$iso_two_pid"

assert_only_marker "$iso_one_file" "one" "two"
assert_only_marker "$iso_two_file" "two" "one"

rm -f "$iso_one_file" "$iso_two_file"

cleanup

printf "All sandbox tests passed.\n"
