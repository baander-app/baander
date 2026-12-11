#!/bin/sh
set -eu

# The supervisor reads its role ini alone (Baander\Core\PhpRole::WorkerSupervisor); every
# child it starts reads the default configuration.
exec php -n -c /usr/local/etc/php/roles/worker-supervisor.ini "${APP_HOME:?APP_HOME is required}/bin/worker-supervisor.php" "$@"
