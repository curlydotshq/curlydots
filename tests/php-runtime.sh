#!/bin/sh
set -eu

image=${1:?Pass the locally built backend image}
container="curlydots-php-runtime-$$"

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        docker logs "$container" >&2 || true
    fi
    docker rm -f "$container" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker run -d --name "$container" --network none \
    -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
    -e CACHE_STORE=array -e SESSION_DRIVER=array "$image"

docker exec "$container" php -r '
    if (PHP_VERSION !== "8.5.13" || PHP_SAPI !== "cli" || ! PHP_ZTS) {
        throw new RuntimeException("Unexpected CLI runtime: ".PHP_VERSION." ".PHP_SAPI);
    }
    foreach (["pdo_mysql", "redis", "bcmath", "intl", "zip", "Zend OPcache", "pcntl", "gd", "sockets"] as $extension) {
        if (! extension_loaded($extension)) {
            throw new RuntimeException("Missing extension: ".$extension);
        }
    }
    echo "PHP CLI ".PHP_VERSION." (ZTS) and extensions OK\n";
'
docker exec "$container" php artisan queue:work --help --no-interaction >/dev/null

docker exec -i "$container" php <<'PHP'
<?php

function fetch(string $url): string
{
    $context = stream_context_create(['http' => ['timeout' => 1]]);
    for ($attempt = 0; $attempt < 60; $attempt++) {
        $response = @file_get_contents($url, false, $context);
        if ($response !== false) {
            return $response;
        }
        usleep(250000);
    }
    throw new RuntimeException('No successful HTTP response from '.$url);
}

fetch('http://127.0.0.1:8000/up');
echo "Laravel Octane /up OK\n";
PHP

docker exec -i "$container" sh -ec 'mkdir /tmp/php-runtime-probe; cat > /tmp/php-runtime-probe/index.php' <<'PHP'
<?php

echo PHP_VERSION, ' ', PHP_SAPI;
PHP

docker exec -i "$container" sh -ec 'cat > /tmp/Caddyfile.php-runtime' <<'CADDY'
{
    admin off
    frankenphp
}
http://127.0.0.1:8081 {
    root * /tmp/php-runtime-probe
    php_server
}
CADDY
docker exec -d "$container" frankenphp run --config /tmp/Caddyfile.php-runtime --adapter caddyfile
docker exec "$container" php -r '
    for ($attempt = 0; $attempt < 60; $attempt++) {
        $response = @file_get_contents("http://127.0.0.1:8081");
        if ($response !== false) {
            if ($response !== "8.5.13 frankenphp") {
                throw new RuntimeException("Unexpected embedded PHP runtime: ".$response);
            }
            echo "Embedded PHP ".$response." OK\n";
            exit;
        }
        usleep(250000);
    }
    throw new RuntimeException("FrankenPHP did not serve the PHP probe");
'
