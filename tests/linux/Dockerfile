# Manual Linux check of the test suite; see tests/linux/run.sh.
FROM php:8.4-cli

RUN docker-php-ext-install pcntl sockets pdo_mysql \
    && docker-php-ext-enable opcache \
    && apt-get update && apt-get install -y --no-install-recommends unzip nodejs procps python3 \
    && rm -rf /var/lib/apt/lists/*
# The MySQL packet tests hold several 16 MiB packets, too close to PHP's default 128 MB with the rest of the suite.
RUN echo 'memory_limit = 512M' > /usr/local/etc/php/conf.d/crab-tests.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /engine
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist
COPY . .
RUN useradd --create-home crab && chown -R crab:crab /engine
USER crab

# The suite once as shipped, then with tracing JIT in random order.
CMD ["sh", "-c", "php -v && uname -a; status=0; vendor/bin/phpunit --display-skipped || status=$?; php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M vendor/bin/phpunit --order-by=random --display-skipped || status=$?; exit $status"]
