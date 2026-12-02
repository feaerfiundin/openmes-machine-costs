#!/usr/bin/env bash
# Runs this module's tests inside the OpenMES image, against an OpenMES checkout
# whose backend has its dev dependencies installed (composer install).
#
#   ./run-tests.sh /path/to/OpenMes [phpunit filter]
set -euo pipefail
core="${1:?usage: $0 /path/to/OpenMes [filter]}"
filter="${2:-}"
module="$(cd "$(dirname "$0")" && pwd)"
image="${OPENMES_IMAGE:-openmes-app:local}"
[ -f "$core/backend/vendor/bin/phpunit" ] || { echo "composer install first in $core/backend" >&2; exit 1; }
docker run --rm \
    -v "$core":/repo \
    -v "$module":/repo/backend/modules/MachineCosts:ro \
    -w /repo/backend --entrypoint sh "$image" \
    -c "php artisan test modules/MachineCosts/Tests ${filter:+--filter=\"$filter\"}"
