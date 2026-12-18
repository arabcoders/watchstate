#!/usr/bin/env bash
set -euo pipefail

container=$(docker run --detach --pull=never --platform "linux/$ARCH" \
    --health-interval=2s --health-retries=45 "$1")
trap 'docker rm -fv "$container" >/dev/null' EXIT

while (( SECONDS < 90 )); do
    status=$(docker inspect --format '{{.State.Status}} {{.State.Health.Status}}' "$container")
    case "$status" in
        "running healthy") exit 0 ;;
        "running starting") sleep 2 ;;
        *) break ;;
    esac
done

echo "WatchState startup failed: $status" >&2
docker logs "$container" >&2
docker inspect --format '{{json .State.Health}}' "$container" >&2
exit 1
