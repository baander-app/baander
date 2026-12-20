#!/bin/sh
set -eu

exec php "${APP_HOME:?APP_HOME is required}/scripts/compose-controller.php" "$@"
