#!/usr/bin/env bash
#
# Fails when an image holds a critical known vulnerability that has a fix.
#
#   .github/scan-image.sh <image>     the image must already be pulled or built
#
# release.yml runs it on each image it builds, and audit.yml every week on the
# released ones. Trivy is pinned here, once; release.yml says why it is a pinned
# container and never `latest`.

set -euo pipefail

image=${1:?usage: scan-image.sh <image>}
root=$(cd "$(dirname "$0")/.." && pwd -P)

docker run --rm \
    -v /var/run/docker.sock:/var/run/docker.sock \
    -v "$root/.trivyignore.yaml:/trivyignore.yaml:ro" \
    aquasec/trivy:0.73.0 image \
    --ignorefile /trivyignore.yaml \
    --scanners vuln --no-progress \
    --severity CRITICAL --ignore-unfixed --exit-code 1 \
    "$image"
