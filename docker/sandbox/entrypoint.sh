#!/bin/sh
set -eu

mkdir -p /tmp/sandbox

exec /usr/local/bin/bun /app/server.ts
