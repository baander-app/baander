#!/bin/sh
# Takes the place of sendmail: reads a message, and writes the files it has open to the file of its first argument.
cat > /dev/null
ls -l "/proc/$$/fd" > "$1"
