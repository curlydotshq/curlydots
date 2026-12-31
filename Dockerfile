FROM dunglas/frankenphp:php8.5.12-bookworm

# Install PHP extensions needed for Laravel
RUN install-php-extensions \
    pdo_mysql \
    redis \
    bcmath \
    intl \
    zip \
    opcache \
    pcntl \
    gd \
    sockets

# Install Node.js for frontend build and chokidar for Octane file watching
RUN curl -fsSL https://deb.nodesource.com/setup_22.x | bash - \
    && apt-get install -y nodejs unzip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* \
    && npm install -g chokidar \
    && npx playwright install-deps \
    && npx playwright install

RUN apt-get update \
    && apt-get install -y git \
    && rm -rf /var/lib/apt/lists/* \
    && php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');" \
    && php composer-setup.php --install-dir=/usr/local/bin --filename=composer \
    && php -r "unlink('composer-setup.php');"

# Set working directory
WORKDIR /app

ENV XDG_CONFIG_HOME=/tmp/.config
ENV XDG_DATA_HOME=/tmp/.local/share
ENV XDG_RUNTIME_DIR=/tmp

# Copy custom Caddyfile (used by Octane)
COPY Caddyfile /etc/caddy/Caddyfile

# Default user
USER root

# Default command: run Octane with FrankenPHP in worker mode (add --watch for dev)
CMD ["php", "artisan", "octane:frankenphp", "--host=0.0.0.0", "--port=80", "--watch"]
