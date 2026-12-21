#!/bin/sh
set -eu
cd "$(dirname "$0")/.."

# PHP-CS-Fixer supports syntax through 8.5. Only run it in dry-run mode on 8.6.
for dir in tests src conformance; do
  if [ -d "$dir" ]; then
    vendor/bin/php-cs-fixer fix --dry-run --allow-unsupported-php-version=yes \
      --diff --rules=@PSR12 --using-cache=no "$dir"
  fi
done
