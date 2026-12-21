#!/bin/sh
set -eu
cd "$(dirname "$0")/.."

contract=${DUCKPANEL_CONTRACT:-$(./scripts/contract.sh)}
exec node "$contract/dist/cli.js" --adapter "php conformance/adapter.php"
