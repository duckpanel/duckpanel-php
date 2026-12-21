#!/bin/sh
set -eu
cd "$(dirname "$0")/.."

DUCKPANEL_CONTRACT=${DUCKPANEL_CONTRACT:-$(./scripts/contract.sh)}
export DUCKPANEL_CONTRACT
set -- --do-not-cache-result
if [ "$(uname -s)" = Darwin ]; then
  set -- "$@" --fail-on-skipped
fi
exec vendor/bin/phpunit "$@" tests
