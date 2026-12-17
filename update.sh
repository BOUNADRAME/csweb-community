#!/usr/bin/env bash
# ============================================================================
# CSWeb Community - update a Docker server to a given version, with rollback
# ============================================================================
#
#   ./update.sh 8.0.21     install release 8.0.21
#   ./update.sh edge       test server: the newest commit of the line
#   ./update.sh            show the installed version and the newest release
#
# Two modes, detected from .env:
#   - published image (COMPOSE_FILE includes docker-compose.ghcr.yml):
#     sets CSWEB_IMAGE_TAG, pulls the image, restarts the csweb container;
#   - build on the server (default): checks out the git tag, rebuilds.
#
# Only the csweb container is recreated. Databases and volumes are never
# touched (no "down", no "-v"). After the restart the page must answer within
# 3 minutes; otherwise the previous version is put back.
# ============================================================================
set -euo pipefail
cd "$(dirname "$0")"

say()  { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m!! \033[0m %s\n' "$*"; }
die()  { printf '\033[1;31mxx \033[0m %s\n' "$*" >&2; exit 1; }

[ -f .env ] || die "No .env file here: run this script from the CSWeb folder."
command -v docker >/dev/null || die "docker is not installed."

env_get() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | tr -d '"' || true; }
env_set() {
    if grep -qE "^$1=" .env; then sed -i.bak -E "s|^$1=.*|$1=$2|" .env; else printf '\n%s=%s\n' "$1" "$2" >> .env; fi
}

current_line="$(cut -d. -f1,2 VERSION 2>/dev/null || true)"
[ -n "$current_line" ] || die "VERSION file not found."
port="$(env_get CSWEB_PORT)"; port="${port:-8080}"
image_mode=false
case "$(env_get COMPOSE_FILE)" in *docker-compose.ghcr.yml*) image_mode=true ;; esac

git fetch --tags --force --quiet origin 2>/dev/null || warn "git fetch failed (network?): using the local tags."
newest="$(git tag -l "v${current_line}.*" --sort=-v:refname | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | head -1 || true)"

if [ $# -eq 0 ]; then
    if $image_mode; then
        say "Installed: image ${CSWEB_IMAGE_TAG:-$(env_get CSWEB_IMAGE_TAG)} (VERSION file: $(cat VERSION))"
    else
        say "Installed: $(git describe --tags --always 2>/dev/null) (VERSION $(cat VERSION))"
    fi
    say "Newest release of the ${current_line} line: ${newest:-none}"
    echo "Usage: ./update.sh <version>   e.g. ./update.sh ${newest#v}"
    exit 0
fi

target="${1#v}"
if [ "$target" = "edge" ]; then
    label="${current_line}-edge (newest commit of ${current_line}.x)"
else
    [[ "$target" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "Version expected, e.g. 8.0.21 (or 'edge')."
    [ "$(echo "$target" | cut -d. -f1,2)" = "$current_line" ] || die "This server is on the ${current_line} line: ${target} belongs to another line (CSPro devices would stop syncing). Change line on purpose, by hand."
    git rev-parse -q --verify "refs/tags/v${target}" >/dev/null || die "Release v${target} not found. Newest: ${newest:-none}."
    label="v${target}"
fi

# What is installed now, to come back to it.
if $image_mode; then
    previous="$(env_get CSWEB_IMAGE_TAG)"; previous="${previous:-$current_line}"
else
    previous="$(git rev-parse HEAD)"
    if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
        git status --short --untracked-files=no
        die "Files of the repository were changed on this server (list above). Save them, then run again."
    fi
fi

apply() {   # $1 = image tag or git ref
    if $image_mode; then
        env_set CSWEB_IMAGE_TAG "$1"
        docker compose pull csweb
        docker compose up -d csweb
    else
        git checkout --quiet "$1"
        docker compose up -d --build csweb
    fi
}

healthy() {
    local i code
    for i in $(seq 1 36); do
        code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:${port}/" || true)"
        case "$code" in 200|301|302) return 0 ;; esac
        sleep 5
    done
    return 1
}

say "Updating to ${label}"
if $image_mode; then
    if [ "$target" = "edge" ]; then apply "${current_line}-edge"; else apply "$target"; fi
else
    if [ "$target" = "edge" ]; then apply "origin/${current_line}.x"; else apply "v${target}"; fi
fi

say "Checking that CSWeb answers on port ${port}…"
if healthy; then
    say "Done: $(cat VERSION) is running."
    docker compose ps csweb
    exit 0
fi

warn "CSWeb does not answer: going back to the previous version (${previous})."
docker compose logs --tail=40 csweb || true
apply "$previous"
if healthy; then
    die "Update failed and was rolled back: the previous version is running again. Send the log above to support."
fi
die "Update failed and the previous version does not answer either: check 'docker compose logs csweb'."
