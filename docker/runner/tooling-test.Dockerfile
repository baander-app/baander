ARG CI_IMAGE=baander-ci:local
ARG TOOLING_IMAGE=baander-tooling:local
ARG APP_HOME

FROM ${CI_IMAGE} AS application
FROM ${TOOLING_IMAGE}
ARG APP_HOME
RUN test -n "$APP_HOME"

RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg \
    && rm -rf /var/lib/apt/lists/*

# The website block renderer runs node. Copy the application CI image's binary
# rather than build on the runner stage, which installs python3.
COPY --from=application /usr/bin/node /usr/local/bin/node

COPY --from=application --chown=1000:1000 ${APP_HOME} /app
WORKDIR /app
USER 1000:1000

# PHPUnit runs the whole tooling suite in one process. This image has no
# php.ini, so it gets the 512M memory_limit the CI image sets for every PHP
# process instead of PHP's 128M default.
RUN ! command -v python && ! command -v python3 \
    && php -r 'foreach (["pcntl", "posix"] as $extension) { if (extension_loaded($extension)) { throw new RuntimeException("Unexpected extension: " . $extension); } }' \
    && php -d memory_limit=512M vendor/bin/phpunit --configuration phpunit-tooling.xml.dist \
        --do-not-record-test-run-history --exclude-group registry-python-subject
