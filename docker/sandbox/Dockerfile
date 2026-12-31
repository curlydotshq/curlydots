FROM debian:bookworm AS nsjail-builder

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        git \
        make \
        g++ \
        pkg-config \
        libprotobuf-dev \
        protobuf-compiler \
        libnl-3-dev \
        libnl-route-3-dev \
        libseccomp-dev \
        libcap-dev \
        flex \
        bison \
        python3 \
    && rm -rf /var/lib/apt/lists/*

RUN git clone --depth 1 --branch 3.6 https://github.com/google/nsjail.git /tmp/nsjail \
    && make -C /tmp/nsjail \
    && install -m 0755 /tmp/nsjail/nsjail /usr/local/bin/nsjail

FROM oven/bun:1.3.9-debian AS bun-runtime

FROM node:22-bookworm-slim AS curlydots-cli

ARG CURLYDOTS_CLI_VERSION=0.1.26

RUN test -n "${CURLYDOTS_CLI_VERSION}" \
    && npm install -g "@curlydots/cli@${CURLYDOTS_CLI_VERSION}" \
    && install -m 0755 "$(npm root -g)/@curlydots/cli/bin/curlydots.exe" /opt/curlydots \
    && /opt/curlydots --version \
    && /opt/curlydots translations sync --help

FROM debian:bookworm-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        git \
        tini \
        libprotobuf32 \
        libnl-3-200 \
        libnl-route-3-200 \
        libseccomp2 \
        libcap2 \
    && rm -rf /var/lib/apt/lists/*

COPY --from=nsjail-builder /usr/local/bin/nsjail /usr/local/bin/nsjail
COPY --from=bun-runtime /usr/local/bin/bun /usr/local/bin/bun
COPY --from=curlydots-cli /opt/curlydots /usr/local/bin/curlydots

RUN test -x /usr/bin/setpriv \
    && useradd -u 10001 -m -s /usr/sbin/nologin sandbox \
    && useradd -u 10002 -m -s /usr/sbin/nologin cli-runtime

WORKDIR /app

COPY docker/sandbox/*.ts /app/
COPY docker/sandbox/entrypoint.sh /app/entrypoint.sh
COPY resources/curlydots-cli/sandbox-result-parser.ts /app/sandbox-result-parser.ts

RUN chmod +x /app/entrypoint.sh

EXPOSE 8080

ENV BUN_GC_INTERVAL=20

CMD ["/usr/bin/tini", "--", "/app/entrypoint.sh"]
