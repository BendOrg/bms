#!/usr/bin/env bash
# Packs the release archive from the checked-out tree (#240, #249). The deploy workflow
# runs it after `composer install --no-dev` and `npm run build`, and the test workflow
# runs it the same way to boot the result (scripts/test-release-build.sh).
#
# Usage: scripts/pack-release.sh <out-dir> <release-token>
# Writes <out-dir>/release.tar.gz, release.sha256 and release.list. The token goes into
# public/release.txt, which the smoke test reads to see that the new release is served.
set -euo pipefail

if [ $# -ne 2 ]; then
  echo "usage: $0 <out-dir> <release-token>" >&2
  exit 2
fi
out=$1
token=$2
if ! [[ "$token" =~ ^[A-Za-z0-9._-]+$ ]]; then
  echo "bad release token: $token" >&2
  exit 2
fi

cd "$(dirname "$0")/.."
mkdir -p "$out"
out=$(cd "$out" && pwd -P)
case "$out/" in
  "$(pwd -P)/"*) echo "the out-dir must be outside the tree that is packed" >&2; exit 2 ;;
esac

stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
mkdir -p "$stage/public" "$stage/scripts"
printf '%s\n' "$token" >"$stage/public/release.txt"
# Of the scripts only the cron job goes to the server.
cp scripts/cron-deploy.sh "$stage/scripts/cron-deploy.sh"

# GNU tar. Patterns starting with ./ match from the top, and their * also matches /
# (except in ./*.md, which is the top folder only, so vendor/ keeps its notices),
# so ./modules/*/tests and ./modules/*.md reach into every module; .git*,
# node_modules and .DS_Store match at any depth. Kept: vendor/ (no dev), public/build
# and the package caches in bootstrap/cache. Left out: everything only the developers, the
# tests, the front-end build or GitHub use.
# The two staged files are appended afterwards, because the exclusions would also drop them.
rm -f "$out/release.tar" "$out/release.tar.gz"
tar --create --file "$out/release.tar" \
  --exclude='.git*' \
  --exclude='node_modules' \
  --exclude='.DS_Store' \
  --exclude='./.env' \
  --exclude='./.env.*' \
  --exclude='./.editorconfig' \
  --exclude='./.npmrc' \
  --exclude='./storage' \
  --exclude='./deploy-queue' \
  --exclude='./tests' \
  --exclude='./docs' \
  --exclude='./For Carsten' \
  --exclude='./.worktrees' \
  --exclude='./.superpowers' \
  --no-wildcards-match-slash --exclude='./*.md' --wildcards-match-slash \
  --exclude='./modules/*.md' \
  --exclude='./modules/*/tests' \
  --exclude='./modules/*/database/factories' \
  --exclude='./compose.yaml' \
  --exclude='./phpunit.xml' \
  --exclude='./phpstan.neon' \
  --exclude='./phpstan-baseline.neon' \
  --exclude='./pint.json' \
  --exclude='./package.json' \
  --exclude='./package-lock.json' \
  --exclude='./tsconfig.json' \
  --exclude='./vite.config.ts' \
  --exclude='./vitest.config.ts' \
  --exclude='./eslint.config.ts' \
  --exclude='./.prettierrc.json' \
  --exclude='./resources/ts' \
  --exclude='./resources/css' \
  --exclude='./public/hot' \
  --exclude='./public/release.txt' \
  --exclude='./scripts/*' \
  .
tar --append --file "$out/release.tar" -C "$stage" ./public/release.txt ./scripts/cron-deploy.sh
gzip -n "$out/release.tar"

(cd "$out" && sha256sum release.tar.gz | cut -d' ' -f1 >release.sha256)
tar --list --gzip --file "$out/release.tar.gz" >"$out/release.list"

for f in ./artisan ./vendor/autoload.php ./public/index.php ./public/build/manifest.json ./public/release.txt ./scripts/cron-deploy.sh; do
  grep -qxF "$f" "$out/release.list" || { echo "::error::$f is missing from the release archive"; exit 1; }
done
# Anything that must never reach a server, at the top or inside a module.
if grep -nE '^\./(\.env|storage/|tests/|docs/|For Carsten/|resources/ts/|scripts/.*(smoke|test|setup|start|dev-env|deploy-marker|pack-release))|^\./modules/[^/]+/(tests|database/factories)/|^\./[^/]+\.md$|^\./(compose\.yaml|phpunit\.xml|package(-lock)?\.json)$' "$out/release.list"; then
  echo "::error::the release archive contains files that must not be deployed (listed above)"
  exit 1
fi
if [ "$(grep -c '^\./scripts/cron-deploy\.sh$' "$out/release.list")" -ne 1 ]; then
  echo "::error::scripts/cron-deploy.sh is in the release archive more than once"
  exit 1
fi

echo "release.tar.gz: $(wc -c <"$out/release.tar.gz") bytes, $(grep -vc '/$' "$out/release.list") entries (files and links), sha256 $(cat "$out/release.sha256")"
