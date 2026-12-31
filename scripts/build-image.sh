#!/usr/bin/env bash
# Builds the IntraWatch image from a clean export of one commit into a local OCI archive. Nothing is pushed.
#   scripts/build-image.sh [--version X.Y.Z] [--ref <git-ref>] [--platforms linux/amd64,linux/arm64] [--out build]
#                          [--load-platform linux/amd64] [--image intrawatch] [--builder NAME]
# --ref (default HEAD) is exported with `git archive` to a directory outside the repository and built from there,
# so uncommitted, untracked and ignored files (local tool state such as .claude/ or .playwright-mcp/) can never
# reach the image. The image carries the commit as org.opencontainers.image.revision and the commit time as
# org.opencontainers.image.created. BuildKit adds an SPDX SBOM and max-mode SLSA provenance to the archive; both
# are also written next to it, with a build manifest (<archive>.build.json) of every input and output digest.
# --load-platform additionally loads the archive into the local Docker engine as <image>:<version>-<arch> and
# audits the files in /app. --builder selects the buildx builder (default: creates intrawatch-builder).
# Finally scripts/verify-image-archive.sh checks the archive's digest chain against the build manifest.
# The SBOM and provenance are unsigned: they record what was built, they do not prove who built it.
set -euo pipefail

cd "$(dirname "$0")/.."

VERSION="1.4.2"
REF="HEAD"
PLATFORMS="linux/amd64,linux/arm64"
OUT="build"
LOAD_PLATFORM=""
IMAGE="intrawatch"
BUILDER="intrawatch-builder"
BUILD_TIMEOUT="${BUILD_TIMEOUT:-3600}"

usage() {
  sed -n '2,13p' "$0" | sed 's/^# \{0,1\}//'
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --version) VERSION="${2:?--version needs a value}"; shift 2 ;;
    --ref) REF="${2:?--ref needs a value}"; shift 2 ;;
    --platforms) PLATFORMS="${2:?--platforms needs a value}"; shift 2 ;;
    --out) OUT="${2:?--out needs a value}"; shift 2 ;;
    --load-platform) LOAD_PLATFORM="${2:?--load-platform needs a value}"; shift 2 ;;
    --image) IMAGE="${2:?--image needs a value}"; shift 2 ;;
    --builder) BUILDER="${2:?--builder needs a value}"; shift 2 ;;
    -h | --help) usage; exit 0 ;;
    *) echo "unknown option: $1" >&2; usage >&2; exit 2 ;;
  esac
done

PLATFORM_RE='^linux/[a-z0-9]+(/v[0-9]+)?(,linux/[a-z0-9]+(/v[0-9]+)?)*$'
[[ "$PLATFORMS" =~ $PLATFORM_RE ]] || { echo "invalid --platforms: $PLATFORMS" >&2; exit 2; }
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+([-+][0-9A-Za-z.-]+)?$ ]] || { echo "invalid version: $VERSION" >&2; exit 2; }
[[ "$IMAGE" =~ ^[a-z0-9][a-z0-9._/-]*$ ]] || { echo "invalid --image: $IMAGE" >&2; exit 2; }
if [[ -n "$LOAD_PLATFORM" && ",${PLATFORMS}," != *",${LOAD_PLATFORM},"* ]]; then
  echo "--load-platform ${LOAD_PLATFORM} is not part of --platforms ${PLATFORMS}" >&2
  exit 2
fi

# Prints the absolute physical path of $1: the nearest existing ancestor resolved with `pwd -P` (symlinks
# followed), plus the part that does not exist yet. Fails when that part contains `..`.
physical_path() {
  local base="$1" rest=""
  [[ "$base" == /* ]] || base="$PWD/$base"
  while [[ "$base" == */ && "$base" != / ]]; do base="${base%/}"; done
  while [[ ! -d "$base" ]]; do
    rest="/${base##*/}${rest}"
    base="$(dirname "$base")"
  done
  [[ "${rest}/" != */../* ]] || return 1
  base="$(cd "$base" && pwd -P)"
  printf '%s\n' "${base%/}${rest}"
}

# The archive must never land in the repository outside build/ (ignored): only build/ and paths outside the
# repository are allowed. Compared case-insensitively, for macOS volumes.
REPO="$(pwd -P)"
OUT_ABS="$(physical_path "$OUT")" || { echo "error: --out must not contain .. below a directory that does not exist yet: $OUT" >&2; exit 2; }
lower() { tr '[:upper:]' '[:lower:]' <<<"$1"; }
out_lc="$(lower "$OUT_ABS")" repo_lc="$(lower "$REPO")"
if [[ "$out_lc" == "$repo_lc" || "$out_lc" == "$repo_lc"/* ]] \
  && [[ "$out_lc" != "$repo_lc/build" && "$out_lc" != "$repo_lc"/build/* ]]; then
  echo "error: --out must be under build/ or outside the repository, got $OUT ($OUT_ABS)" >&2
  exit 2
fi

for tool in jq git tar sha256sum; do
  command -v "$tool" >/dev/null 2>&1 || { echo "error: $tool is required" >&2; exit 1; }
done

COMMIT="$(git rev-parse --verify "${REF}^{commit}")"
TREE="$(git rev-parse "${COMMIT}^{tree}")"
COMMIT_EPOCH="$(git show -s --format=%ct "$COMMIT")"
BUILD_DATE="$(date -u -d "@${COMMIT_EPOCH}" +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || date -u -r "$COMMIT_EPOCH" +%Y-%m-%dT%H:%M:%SZ)"
if [[ "$REF" == HEAD && -n "$(git status --porcelain --untracked-files=no)" ]]; then
  echo "note: the working tree has uncommitted changes; they are NOT part of this build (it uses ${COMMIT})" >&2
fi

# Clean build context: the committed tree of $COMMIT, nothing else.
CONTEXT="$(mktemp -d "${TMPDIR:-/tmp}/intrawatch-build.XXXXXX")"
trap 'rm -rf "$CONTEXT"' EXIT
# tar.umask 0022: git archive defaults to 0002, which would make the exported files group-writable (the Dockerfile
# also strips group/other write from /app, so a checkout under umask 0002 cannot loosen the image either).
git -c tar.umask=0022 archive --format=tar "$COMMIT" | tar -x -C "$CONTEXT"
echo "== context: ${COMMIT} (tree ${TREE}) exported to ${CONTEXT}"

mkdir -p "$OUT"
BASE="${OUT}/intrawatch-${VERSION}"
ARCHIVE="${BASE}.oci.tar"

if ! timeout 60 docker buildx inspect "$BUILDER" >/dev/null 2>&1; then
  [[ "$BUILDER" == intrawatch-builder ]] || { echo "error: buildx builder $BUILDER does not exist" >&2; exit 1; }
  echo "== creating buildx builder ${BUILDER}"
  timeout 120 docker buildx create --name "$BUILDER" --driver docker-container >/dev/null
fi
timeout 300 docker buildx inspect "$BUILDER" --bootstrap >/dev/null

echo "== building ${PLATFORMS} (version ${VERSION}, revision ${COMMIT}) -> ${ARCHIVE}"
started="$(date +%s)"
timeout "$BUILD_TIMEOUT" docker buildx build \
  --builder "$BUILDER" \
  --platform "$PLATFORMS" \
  --file "${CONTEXT}/docker/Dockerfile" \
  --build-arg "APP_VERSION=${VERSION}" \
  --build-arg "VCS_REF=${COMMIT}" \
  --build-arg "BUILD_DATE=${BUILD_DATE}" \
  --build-arg "SOURCE_DATE_EPOCH=${COMMIT_EPOCH}" \
  --sbom=true \
  --provenance=mode=max \
  --metadata-file "${BASE}.buildx-metadata.json" \
  --tag "${IMAGE}:${VERSION}" \
  --output "type=oci,dest=${ARCHIVE},tar=true" \
  "$CONTEXT"
echo "== multi-platform build finished in $(($(date +%s) - started))s"

blob() { tar -xOf "$ARCHIVE" "blobs/${1/:/\/}"; }

# Resolves the archive's top-level image index (BuildKit may wrap it in one more index).
INDEX_DIGEST="$(tar -xOf "$ARCHIVE" index.json | jq -r '.manifests[0].digest')"
if blob "$INDEX_DIGEST" | jq -e '.manifests[0].mediaType == "application/vnd.oci.image.index.v1+json"' >/dev/null 2>&1 \
  && [[ "$(blob "$INDEX_DIGEST" | jq '.manifests | length')" == 1 ]]; then
  INDEX_DIGEST="$(blob "$INDEX_DIGEST" | jq -r '.manifests[0].digest')"
fi
INDEX="$(blob "$INDEX_DIGEST")"

echo "== platforms in ${ARCHIVE} (index ${INDEX_DIGEST})"
found="$(jq -r '.manifests[] | select(.platform.os != "unknown") | "\(.platform.os)/\(.platform.architecture)\(if .platform.variant then "/" + .platform.variant else "" end)"' <<<"$INDEX" | sort -u)"
echo "$found"
missing=""
IFS=',' read -r -a wanted <<<"$PLATFORMS"
for platform in "${wanted[@]}"; do
  grep -qxF "$platform" <<<"$found" || missing+=" ${platform}"
done
if [[ -n "$missing" ]]; then
  echo "error: platform(s) missing from ${ARCHIVE}:${missing}" >&2
  exit 1
fi

# SBOM and provenance of each platform, from its attestation manifest (vnd.docker.reference.digest).
platforms_json="[]"
for digest in $(jq -r '.manifests[] | select(.platform.os != "unknown") | .digest' <<<"$INDEX"); do
  platform="$(jq -r --arg d "$digest" '.manifests[] | select(.digest == $d) | .platform | "\(.os)/\(.architecture)"' <<<"$INDEX")"
  arch="${platform#*/}"
  att="$(jq -r --arg d "$digest" '.manifests[] | select(.annotations["vnd.docker.reference.digest"] == $d) | .digest' <<<"$INDEX")"
  [[ -n "$att" ]] || { echo "error: no attestation manifest for ${platform}" >&2; exit 1; }
  sbom="" prov=""
  while IFS=$'\t' read -r layer type; do
    case "$type" in
      https://spdx.dev/Document*) sbom="${BASE}.${arch}.sbom.spdx.json"; blob "$layer" | jq '.predicate' >"$sbom" ;;
      https://slsa.dev/provenance/*) prov="${BASE}.${arch}.provenance.json"; blob "$layer" | jq '.' >"$prov" ;;
    esac
  done < <(blob "$att" | jq -r '.layers[] | [.digest, .annotations["in-toto.io/predicate-type"]] | @tsv')
  [[ -n "$sbom" && -n "$prov" ]] || { echo "error: SBOM or provenance missing for ${platform}" >&2; exit 1; }
  config="$(blob "$(blob "$digest" | jq -r '.config.digest')")"
  revision="$(jq -r '.config.Labels["org.opencontainers.image.revision"]' <<<"$config")"
  version="$(jq -r '.config.Labels["org.opencontainers.image.version"]' <<<"$config")"
  [[ "$revision" == "$COMMIT" && "$version" == "$VERSION" ]] \
    || { echo "error: ${platform} labels say revision=${revision} version=${version}" >&2; exit 1; }
  echo "   ${platform}: manifest ${digest}, sbom $(jq '.packages | length' "$sbom") packages, provenance $(basename "$prov")"
  platforms_json="$(jq --arg p "$platform" --arg d "$digest" --arg a "$att" --arg s "$(basename "$sbom")" --arg v "$(basename "$prov")" \
    --argjson labels "$(jq '.config.Labels' <<<"$config")" \
    '. + [{platform: $p, manifest_digest: $d, attestation_digest: $a, sbom: $s, provenance: $v, labels: $labels}]' <<<"$platforms_json")"
done

wc -c <"$ARCHIVE" | awk '{ printf "archive size: %.1f MiB\n", $1 / 1048576 }'

# Everything needed to tie a test result to this build: source, inputs and output digests.
jq -n --arg version "$VERSION" --arg ref "$REF" --arg commit "$COMMIT" --arg tree "$TREE" --arg created "$BUILD_DATE" \
  --arg epoch "$COMMIT_EPOCH" --arg builder "$BUILDER" \
  --arg buildkit "$(docker buildx inspect "$BUILDER" 2>/dev/null | awk '/BuildKit version:/ { print $3; exit }')" \
  --arg dockerfile_sha256 "$(sha256sum "${CONTEXT}/docker/Dockerfile" | cut -d' ' -f1)" \
  --arg lock_sha256 "$(sha256sum "${CONTEXT}/composer.lock" | cut -d' ' -f1)" \
  --arg npm_lock_sha256 "$(sha256sum "${CONTEXT}/spa/package-lock.json" | cut -d' ' -f1)" \
  --argjson bases "$(grep -E '^(FROM|# syntax=)' "${CONTEXT}/docker/Dockerfile" | sed -E 's/^# syntax=/FROM /; s/^FROM (--platform=\S+ )?//; s/ AS .*//' | jq -R . | jq -s .)" \
  --arg archive "$(basename "$ARCHIVE")" --arg archive_sha256 "$(sha256sum "$ARCHIVE" | cut -d' ' -f1)" \
  --arg index "$INDEX_DIGEST" --argjson platforms "$platforms_json" \
  '{version: $version, source: {ref: $ref, commit: $commit, tree: $tree, commit_time: $created, source_date_epoch: ($epoch | tonumber)},
    inputs: {base_images: $bases, dockerfile_sha256: $dockerfile_sha256, composer_lock_sha256: $lock_sha256, npm_lock_sha256: $npm_lock_sha256,
      builder: $builder, buildkit: $buildkit},
    output: {archive: $archive, archive_sha256: $archive_sha256, index_digest: $index, platforms: $platforms},
    attestations: {sbom: "BuildKit SPDX (unsigned)", provenance: "SLSA provenance mode=max (unsigned)", signed: false}}' \
  >"${BASE}.build.json"
echo "== build manifest: ${BASE}.build.json"

if [[ -n "$LOAD_PLATFORM" ]]; then
  arch="${LOAD_PLATFORM#*/}"
  tag="${IMAGE}:${VERSION}-${arch//\//-}"
  echo "== loading ${ARCHIVE} as ${tag}"
  loaded="$(timeout "$BUILD_TIMEOUT" docker load -i "$ARCHIVE" | sed -n 's/^Loaded image: //p' | tail -n 1)"
  docker tag "$loaded" "$tag"
  docker image inspect "$tag" --platform "$LOAD_PLATFORM" --format 'image size: {{.Size}} bytes ({{.Os}}/{{.Architecture}})' 2>/dev/null \
    || docker image inspect "$tag" --format 'image size: {{.Size}} bytes ({{.Os}}/{{.Architecture}})'

  # Content audit: no dot entries at the top of /app, and outside vendor/ (whose packages ship their own .github
  # folders and test keys) no tool state, no .env file and no private key.
  echo "== auditing /app in ${tag}"
  # shellcheck disable=SC2086 # AUDIT_DOCKER_ARGS (for example a --name and --label) is split on purpose
  audit="$(timeout 300 docker run --rm ${AUDIT_DOCKER_ARGS:-} --platform "$LOAD_PLATFORM" --network none --entrypoint sh "$tag" -c '
    ls -A /app | grep "^\." | sed "s/^/dot entry: \/app\//"
    find /app -path /app/vendor -prune -o \( -name .git -o -name .claude -o -name .playwright-mcp -o -name .superpowers -o -name .ai -o -name .github \) -prune -print | sed "s/^/tool state: /"
    find /app -path /app/vendor -prune -o -name ".env*" -print | sed "s/^/env file: /"
    grep -rlIE -- "-----BEGIN ([A-Z]+ )?PRIVATE KEY-----" /app --exclude-dir=vendor 2>/dev/null | sed "s/^/private key: /"
    find /app /etc/caddy /etc/supervisor/conf.d /usr/local/etc/php -path /app/bootstrap/cache -prune -o -path /app/storage -prune -o -perm /022 ! -type l -print | sed "s/^/group- or world-writable: /"
    true')"
  if [[ -n "$audit" ]]; then
    echo "$audit" >&2
    echo "error: the image contains files that must not ship" >&2
    exit 1
  fi
  echo "   /app: no dot entries, tool state, .env files, private keys or group/world-writable files"
fi

# The archive, its index, platform manifests, configs and attestations must form the chain the build manifest
# records; with a loaded image, its ID must be the index digest (containerd store) or the config digest.
verify_args=("$ARCHIVE" --manifest "${BASE}.build.json")
[[ -z "$LOAD_PLATFORM" ]] || verify_args+=(--loaded "$tag")
bash scripts/verify-image-archive.sh "${verify_args[@]}"
