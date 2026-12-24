#!/usr/bin/env bash
# Build immutable P06 development/current and supported historical reader ZIPs.
set -euo pipefail
p06_repo="$(cd "$(dirname "$0")/.." && pwd)"
p06_dest="${1:?Usage: ci-promise-qualification-packages.sh <new-directory>}"
if [[ -e "$p06_dest" ]]; then echo 'P06 package destination already exists' >&2; exit 1; fi
mkdir -p "$p06_dest"
p06_head="$(git -C "$p06_repo" rev-parse HEAD)"

build_package() {
  local kind="$1" ref="$2"
  python3 "$p06_repo/scripts/qualification/build-promise-qualification-package.py" "$p06_dest/$kind.zip" --ref "$ref"
  python3 "$p06_repo/scripts/qualification/extract-promise-qualification-package.py" "$p06_dest/$kind.zip" "$p06_dest/$kind.json" "$p06_dest/$kind-extract" --ref "$ref"
}

# Each package is built from its own commit in its own directory, so they build side by side.
p06_jobs=()
( set -e; build_package current "$p06_head" ) & p06_jobs+=("current:$!")
( set -e; build_package previous 543275af6844d649268f9ac02db518420dac9fe6 ) & p06_jobs+=("previous:$!")
( set -e; build_package reader 3b57ffc53b64f485aa9ad30e2d9e5d424afc3468 ) & p06_jobs+=("reader:$!")
p06_failed=0
for p06_job in "${p06_jobs[@]}"; do
  if ! wait "${p06_job#*:}"; then echo "P06 package build failed: ${p06_job%%:*}" >&2; p06_failed=1; fi
done
exit "$p06_failed"
