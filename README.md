# CurlyDots

CurlyDots translates the texts of your software with AI and keeps them up to date. Upload your source strings with the [CLI](https://github.com/Sopamo/curlydots-cli), review the translations in the app, and deliver them through a CDN or as GitHub pull requests.

Self-hosting is available. The hosted version runs at [curlydots.com](https://curlydots.com), and the [documentation](https://docs.curlydots.com) covers both.

## Self-hosting

You need a server with Docker Compose 2.24 or newer, OpenSSL, about 4 GB of memory, 10 GB of disk space, and an API key from OpenAI, Anthropic or Google.

```bash
cd selfhost
./init.sh                      # creates .env with fresh secrets
nano .env                      # set APP_URL and a provider key
docker compose up -d --build
```

The first build takes several minutes. Then open `APP_URL` and create your account before others can reach the address: the first visitor can always sign up.

- **Open it to others:** put a reverse proxy with TLS, such as Caddy or Traefik, in front of `BIND` and set `APP_URL` to its `https://` address. The proxy must send `X-Forwarded-For` and `X-Forwarded-Proto`, and only the proxy should be able to reach `BIND`.
- **Accounts:** after the first account, only people you invite to a team can sign up. `REGISTRATION=open` lets everyone in. Every account can start translations with your AI provider key, so set a spending limit at the provider.
- **CLI:** in `~/.curlydots/config.json`, set `frontendUrl` to `APP_URL` and `apiEndpoint` to `APP_URL` followed by `/api`. The CLI creates the file on its first run. It asks npm for new versions unless you set `CURLYDOTS_NO_UPDATE_CHECK=1`.
- **Published translations:** your apps load them from `APP_URL/cdn/projects/<project ID>/<language>.json`, where the hosted version uses `locales-cdn.curlydots.com`.
- **Email:** invitations and password resets are only written to the log until you set the `MAIL_` values.
- **Sandbox:** it runs your projects' transformer and parser code. Its container is privileged because `nsjail` needs to create namespaces. Only give access to people you trust, or run it on a separate machine.
- **Update:** `git pull && docker compose up -d --build`. The database is migrated automatically.
- **Back up:** `selfhost/.env` and the database: `docker compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump --no-tablespaces -ucurlydots curlydots' > backup.sql`

Billing belongs to the hosted version and is switched off.

## Issues, not pull requests

Please [open an issue](../../issues) for bugs, questions and ideas. We do not accept pull requests or other code contributions.

Report security problems privately, as described in [SECURITY.md](SECURITY.md).

# Development

`compose.yaml` in the root is for development only: it mounts the source code and uses default passwords. Copy `.env.example` to `.env`, then run `docker compose up -d` and start the frontend with `npm run dev` in `frontend/`. External services are mocked unless you set `EXTERNAL_SERVICES_MODE=live`. To use a Cloudflare tunnel, set `CLOUDFLARE_TOKEN` and `COMPOSE_PROFILES=tunnel`.

## Regenerating ide helpers

```bash
php artisan ide-helper:generate
php artisan ide-helper:models -M
```

## Term extraction

Before translating, CurlyDots looks up existing translations that share terms with the source text. `LocalTermExtractor` finds those terms inside PHP, without network requests or AI. It needs the PHP extension `intl`:

- Function words such as "the" are left out by word list in English, German, French, Spanish, Italian, Dutch and Portuguese. This also drops "US", "IT" and "May", because they look like function words.
- Only plurals are reduced to their base form: in English, and for safe endings in German, French, Spanish and Portuguese. It misses related forms such as "published" and "publish" or German "Projekte" and "Projekt". It skips a doubtful match, because a wrong one shows the model another term's translation.
- Other languages keep their plain words. Chinese, Japanese and Thai are split into words.

An optional Rust program in `nlp/` adds a second pass for source languages without a word list. It leaves out their function words and matches inflected forms, so they can get generated glossary terms too. The self-hosted images already contain it. Otherwise build it with `cd nlp && cargo build --release --locked` and set this on the web app **and on every queue worker**, including the AI worker:

```bash
LEMMATIZATION_RUST_LANGUAGES=* # or a list such as cs,pl
```

When you change the rules or the word list, raise `LocalTermExtractor::VERSION`. Otherwise projects keep using their cached terms, without a time limit while they add new texts.

## Running tests

```bash
# Laravel. The glossary tests need the term extractors, and some tests need Redis.
(cd nlp && cargo build --release --locked) && sh nlp/setup-quill.sh
docker compose exec app php artisan type:generate
docker compose exec app php artisan test

# Frontend
cd frontend && npm test
```

## Sandbox runner (Bun + nsjail)

A separate container runs the TypeScript output transformers and parser files of your projects inside `nsjail`, using Bun. The Laravel app calls its small HTTP API.

### Build the image

```bash
docker build -t curlydots-sandbox:local -f docker/sandbox/Dockerfile .
```

### Run the runner

```bash
docker run --rm --privileged -p 127.0.0.1:8080:8080 -e SANDBOX_AUTH_TOKEN=<token> curlydots-sandbox:local
```

Every caller can run code in the runner, so never make it reachable without `SANDBOX_AUTH_TOKEN`. Set the same token in the app. Without a token, the runner accepts all requests.

Or, from this repository via Docker Compose:

```bash
docker compose up -d --build sandbox
```

### Execute a function

```bash
curl -v -X POST http://127.0.0.1:8080/execute \
  -H "authorization: Bearer <token>" \
  -H "content-type: application/json" \
  -d "{
    \"functionBody\": \"return [{ filename: 'translations/' + outputLanguage + '.json', content: JSON.stringify(translationData) }];\",
    \"translationData\": {\"hello\": \"Hello\"},
    \"outputLanguage\": \"en\"
  }"
```

Expected response:

```json
[
  {
    "filename": "translations/en.json",
    "content": "{\"hello\":\"Hello\"}"
  }
]
```

### Runner constraints

- Per-request `nsjail` sandbox (no network, read-only system paths).
- Wall-clock time limit: 5 seconds.
- CPU time limit: 2 seconds.
- Container memory limit: 512 MB in development, 1 GB when self-hosting.
- Virtual address-space limit: 4096 MB. The container limit above caps the memory that is really used.
- File size limit: 1 MB.
- No imports/exports allowed in the function body.
- Output is returned exactly as JSON from the function result.

The runner needs extra Linux capabilities to create namespaces (the simplest local option is `--privileged`). In production, prefer a tighter capability set that still allows `nsjail` to create mount/pid/net namespaces.

### Sandbox tests

```bash
./docker/sandbox-tests/run.sh
```

This script builds the image, runs it locally, checks core behaviors, and verifies concurrent requests run in separate sandbox processes without payload cross-talk.

The same sandbox test script runs in CI so Docker/nsjail regressions are caught before the settings form can accept a transformer that fails at runtime.

## License

[Functional Source License 1.1, Apache 2.0 future license](LICENSE.md) (FSL-1.1-ALv2). You may run, change and share CurlyDots for any purpose except offering it, or something substantially similar, to others as a commercial product or service. Each version becomes available under Apache 2.0 two years after its release.

The glossary model that `nlp/setup-quill.sh` downloads (Quill Morph Lite) has its own licenses: CC BY-SA 4.0 for the model and Apache 2.0 for its code.
