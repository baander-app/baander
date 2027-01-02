#!/usr/bin/env bash
# Runs a command and keeps descriptor 9, the caller's lock, open until it ends, also when the
# caller is killed meanwhile. The command and what it starts do not get the descriptor, so a
# process that outlives the command does not keep the lock.
set -u
# A handler, unlike an ignored signal, is not inherited: the command gets the group's signal and
# ends in its own time, and this shell waits for it.
trap : INT TERM
"$@" 9>&-
