#!/usr/bin/env bash
# ============================================================================
# CSWeb Community - standard update of a Docker server, with rollback
# ============================================================================
#
#   ./update.sh 8.0.21     install release 8.0.21
#   ./update.sh edge       test server: the newest commit of the line
#   ./update.sh            show the installed version and the newest release
#
# First time on a server installed before this script existed, from the
# CSWeb folder:
#   git fetch origin && git show origin/8.1.x:update.sh | bash -s 8.1.27
#
# Standard deployment, as with the tags:
#   1. git fetch --tags, then the repository is put on the release tag;
#   2. .env is completed automatically: variables added by the new version
#      (from .env.example) are appended with their default value; existing
#      values are never changed;
#   3. docker compose up -d --build csweb: only the csweb container is rebuilt
#      and recreated; databases and volumes are never touched (no "down", no
#      "-v"). A server that chose the published image (COMPOSE_FILE with
#      docker-compose.ghcr.yml in .env) downloads it instead of building;
#   4. CSWeb must answer within 3 minutes, else the previous version (code and
#      .env) is put back.
# ============================================================================
set -euo pipefail

# Run from the CSWeb folder (also when piped: "… | bash -s 8.0.21").
if [ ! -f VERSION ] || [ ! -f docker-compose.yml ]; then
    cd "$(dirname "$0")"
fi

say()  { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m!! \033[0m %s\n' "$*"; }
die()  { printf '\033[1;31mxx \033[0m %s\n' "$*" >&2; exit 1; }

[ -f VERSION ] && [ -f docker-compose.yml ] || die "Run this from the CSWeb folder (VERSION and docker-compose.yml not found)."
[ -f .env ] || die "No .env file: install CSWeb first (cp .env.example .env, then fill it in)."
command -v docker >/dev/null || die "docker is not installed."
docker info >/dev/null 2>&1 || die "Docker is not running: start it (Docker Desktop, or 'systemctl start docker'), then run again. Nothing was changed."
command -v git >/dev/null || die "git is not installed."

GHCR_FILE=docker-compose.ghcr.yml

env_get() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | tr -d '"' || true; }
env_set() {
    if grep -qE "^$1=" .env; then sed -i -E "s|^$1=.*|$1=$2|" .env; else printf '%s=%s\n' "$1" "$2" >> .env; fi
}

# Appends the variables of .env.example missing from .env, with their default
# value (placeholders such as "change_me" are left empty, with a warning).
sync_env() {
    [ -f .env.example ] || return 0
    local added=0 key val
    while IFS= read -r line; do
        [[ "$line" =~ ^([A-Z][A-Z0-9_]*)=(.*)$ ]] || continue
        key="${BASH_REMATCH[1]}"; val="${BASH_REMATCH[2]}"
        grep -qE "^#? ?${key}=" .env && continue
        if echo "$val" | grep -qiE 'change|your_|xxx|<'; then
            warn ".env: ${key} added empty, set its value (see .env.example)."
            val=""
        fi
        [ $added -eq 0 ] && printf '\n# Added by update.sh (%s)\n' "$(cat VERSION)" >> .env
        printf '%s=%s\n' "$key" "$val" >> .env
        added=$((added + 1))
    done < .env.example
    [ $added -eq 0 ] || say ".env: ${added} new variable(s) added with their default value."
}

start_csweb() {   # $1 = image tag, used only by servers on the published image
    if grep -qE "^COMPOSE_FILE=.*${GHCR_FILE}" .env; then
        env_set CSWEB_IMAGE_TAG "$1"
        if docker compose pull csweb; then
            docker compose up -d csweb
            return
        fi
        warn "The published image could not be downloaded: building it on this server instead."
        COMPOSE_FILE=docker-compose.yml docker compose up -d --build csweb
    else
        docker compose up -d --build csweb
    fi
}

healthy() {
    local i code port
    port="$(env_get CSWEB_PORT)"; port="${port:-8080}"
    for i in $(seq 1 36); do
        code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:${port}/" || true)"
        case "$code" in 200|301|302) return 0 ;; esac
        sleep 5
    done
    return 1
}

line="$(cut -d. -f1,2 VERSION)"
git fetch --tags --force --quiet origin 2>/dev/null || warn "git fetch failed (network?): using the local tags."
newest="$(git tag -l "v${line}.*" --sort=-v:refname | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | head -1 || true)"

if [ $# -eq 0 ]; then
    say "Installed: $(cat VERSION) ($(git describe --tags --always 2>/dev/null))"
    say "Newest release of the ${line} line: ${newest:-none}"
    echo "Usage: ./update.sh <version>   e.g. ./update.sh ${newest#v}"
    exit 0
fi

target="${1#v}"
if [ "$target" = "edge" ]; then
    # Also works in a clone of a single tag (git clone -b v8.0.21 --depth 1).
    git fetch --quiet origin "+refs/heads/${line}.x:refs/remotes/origin/${line}.x" 2>/dev/null \
        || die "Branch ${line}.x could not be fetched (network?)."
    ref="origin/${line}.x"; image_tag="${line}-edge"; label="${line}-edge (newest commit of ${line}.x)"
else
    [[ "$target" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "Version expected, e.g. 8.0.21 (or 'edge')."
    [ "$(echo "$target" | cut -d. -f1,2)" = "$line" ] || die "This server is on the ${line} line: ${target} belongs to another line (CSPro devices would stop syncing). Change line on purpose, by hand."
    git rev-parse -q --verify "refs/tags/v${target}" >/dev/null || die "Release v${target} not found. Newest: ${newest:-none}."
    ref="v${target}"; image_tag="$target"; label="v${target}"
fi

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    git status --short --untracked-files=no
    die "Files of the repository were changed on this server (list above). Save them, then run again."
fi

# Current state, to come back to it.
previous_ref="$(git rev-parse HEAD)"
backup=".env.before-update"
cp .env "$backup"

say "Updating to ${label}"
git checkout --quiet "$ref"
sync_env
# A failed build is rolled back like a version that does not answer.
started=1
start_csweb "$image_tag" || started=0

if [ "$started" = 1 ]; then say "Checking that CSWeb answers…"; fi
if [ "$started" = 1 ] && healthy; then
    say "Done: CSWeb $(cat VERSION) is running (previous .env kept in ${backup})."
    docker compose ps csweb
    exit 0
fi

warn "CSWeb does not answer: going back to the previous version."
docker compose logs --tail=40 csweb || true
git checkout --quiet "$previous_ref"
cp "$backup" .env
start_csweb "$(env_get CSWEB_IMAGE_TAG)"
if healthy; then
    die "Update failed and was rolled back: the previous version is running again. Send the log above to support."
fi
die "Update failed and the previous version does not answer either: check 'docker compose logs csweb'."
