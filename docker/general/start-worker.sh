#!/bin/sh
set -eu

# The supervisor reads its role ini alone (Baander\Core\PhpRole::WorkerSupervisor).
exec php -n -c /usr/local/etc/php/roles/worker-supervisor.ini "${APP_HOME:?APP_HOME is required}/bin/worker-supervisor.php" "$@"
