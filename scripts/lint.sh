#!/bin/sh
set -eu
cd "$(dirname "$0")/.."

set -- tests
for dir in src conformance; do
  if [ -d "$dir" ]; then
    set -- "$@" "$dir"
  fi
done
exec vendor/bin/phpstan analyse --level=max --no-progress "$@"
