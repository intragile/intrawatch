#!/usr/bin/env bash
# Verifies the digest chain of an OCI archive written by scripts/build-image.sh against its build manifest
# (<archive base>.build.json), without Docker and without a registry:
#   1. the archive's SHA-256 is the one in the build manifest;
#   2. the archive's top-level image index is the build manifest's index_digest;
#   3. every blob on the chain (index, platform manifests, image configs, attestation manifests and their
#      statements) hashes to its own digest;
#   4. the index lists exactly the platform manifests of the build manifest;
#   5. each platform manifest's config descriptor points at a config whose revision and version labels are the
#      build manifest's commit and version;
#   6. each attestation statement (SBOM, provenance) names its platform manifest as its subject.
# With --loaded <image>, also compares a loaded image's ID: Docker's containerd image store reports the index
# digest, the classic store the platform's config digest; anything else fails.
# A registry digest is compared at publish time instead (docs/RELEASE.md).
# Usage: scripts/verify-image-archive.sh <archive.oci.tar> [--manifest <build.json>] [--loaded <image>]
set -euo pipefail

ARCHIVE=""
MANIFEST=""
LOADED=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    --manifest) MANIFEST="${2:?--manifest needs a path}"; shift 2 ;;
    --loaded) LOADED="${2:?--loaded needs an image}"; shift 2 ;;
    -h|--help) sed -n '2,16p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    -*) echo "error: unknown option $1" >&2; exit 2 ;;
    *) [[ -z "$ARCHIVE" ]] || { echo "error: one archive only" >&2; exit 2; }; ARCHIVE="$1"; shift ;;
  esac
done
[[ -n "$ARCHIVE" && -f "$ARCHIVE" ]] || { echo "error: archive not found: ${ARCHIVE:-<none>}" >&2; exit 2; }
[[ -n "$MANIFEST" ]] || MANIFEST="${ARCHIVE%.oci.tar}.build.json"
[[ -f "$MANIFEST" ]] || { echo "error: build manifest not found: $MANIFEST" >&2; exit 2; }
for tool in jq tar sha256sum; do
  command -v "$tool" >/dev/null || { echo "error: $tool is required" >&2; exit 2; }
done

failures=0
ok() { echo "   ok: $*"; }
bad() { echo "   FAIL: $*" >&2; failures=$((failures + 1)); }

blob() { tar -xOf "$ARCHIVE" "blobs/${1/:/\/}"; }
# A blob whose content does not hash to its name fails, and its content is not trusted any further.
checked_blob() {
  local digest="$1" actual
  actual="sha256:$(blob "$digest" | sha256sum | cut -d' ' -f1)"
  if [[ "$actual" != "$digest" ]]; then
    bad "blob ${digest} hashes to ${actual}"
    return 1
  fi
  blob "$digest"
}

echo "== verifying $(basename "$ARCHIVE") against $(basename "$MANIFEST")"

want_sha="$(jq -r '.output.archive_sha256' "$MANIFEST")"
have_sha="$(sha256sum "$ARCHIVE" | cut -d' ' -f1)"
[[ "$have_sha" == "$want_sha" ]] && ok "archive sha256 ${have_sha}" || bad "archive sha256 ${have_sha}, build manifest says ${want_sha}"

# The same unwrapping as build-image.sh: BuildKit may wrap the image index in one more index.
top="$(tar -xOf "$ARCHIVE" index.json | jq -r '.manifests[0].digest')"
index_digest="$top"
if outer="$(checked_blob "$top")" \
  && jq -e '.manifests[0].mediaType == "application/vnd.oci.image.index.v1+json" and (.manifests | length) == 1' >/dev/null <<<"$outer"; then
  index_digest="$(jq -r '.manifests[0].digest' <<<"$outer")"
fi
want_index="$(jq -r '.output.index_digest' "$MANIFEST")"
[[ "$index_digest" == "$want_index" ]] && ok "index ${index_digest}" || bad "index ${index_digest}, build manifest says ${want_index}"
index="$(checked_blob "$index_digest")" || { echo "== FAILED: ${failures} check(s)" >&2; exit 1; }

have_platforms="$(jq -r '[.manifests[] | select(.platform.os != "unknown") | .digest] | sort | join(" ")' <<<"$index")"
want_platforms="$(jq -r '[.output.platforms[].manifest_digest] | sort | join(" ")' "$MANIFEST")"
[[ "$have_platforms" == "$want_platforms" ]] && ok "platform manifests match the build manifest" \
  || bad "platform manifests ${have_platforms:-none}, build manifest says ${want_platforms:-none}"

commit="$(jq -r '.source.commit // .commit' "$MANIFEST")"
version="$(jq -r '.version' "$MANIFEST")"
# platform=config digest lines (macOS ships bash 3.2, which has no associative arrays).
config_of=""
for digest in $(jq -r '.manifests[] | select(.platform.os != "unknown") | .digest' <<<"$index"); do
  platform="$(jq -r --arg d "$digest" '.manifests[] | select(.digest == $d) | .platform | "\(.os)/\(.architecture)\(if .variant then "/" + .variant else "" end)"' <<<"$index")"
  manifest="$(checked_blob "$digest")" || continue
  config_digest="$(jq -r '.config.digest' <<<"$manifest")"
  config_of+="${platform}=${config_digest}"$'\n'
  if config="$(checked_blob "$config_digest")"; then
    revision="$(jq -r '.config.Labels["org.opencontainers.image.revision"] // empty' <<<"$config")"
    label_version="$(jq -r '.config.Labels["org.opencontainers.image.version"] // empty' <<<"$config")"
    [[ "$revision" == "$commit" && "$label_version" == "$version" ]] \
      && ok "${platform}: manifest ${digest} -> config ${config_digest} (revision ${revision}, version ${label_version})" \
      || bad "${platform}: config labels revision ${revision:-none} version ${label_version:-none}, build manifest says ${commit} ${version}"
  fi

  att="$(jq -r --arg d "$digest" '.manifests[] | select(.annotations["vnd.docker.reference.digest"] == $d) | .digest' <<<"$index")"
  if [[ -z "$att" ]]; then
    bad "${platform}: no attestation manifest"
    continue
  fi
  att_manifest="$(checked_blob "$att")" || continue
  while IFS=$'\t' read -r layer type; do
    statement="$(checked_blob "$layer")" || continue
    if jq -e --arg d "${digest#sha256:}" '[.subject[].digest.sha256] | index($d) != null' >/dev/null <<<"$statement"; then
      case "$type" in https://spdx.dev/*) kind=SBOM ;; https://slsa.dev/provenance/*) kind=provenance ;; *) kind="$type" ;; esac
      ok "${platform}: ${kind} attestation names manifest ${digest}"
    else
      bad "${platform}: ${type} attestation does not name manifest ${digest}"
    fi
  done < <(jq -r '.layers[] | [.digest, .annotations["in-toto.io/predicate-type"]] | @tsv' <<<"$att_manifest")
done

if [[ -n "$LOADED" ]]; then
  command -v docker >/dev/null || { echo "error: --loaded needs docker" >&2; exit 2; }
  id="$(timeout 60 docker image inspect "$LOADED" --format '{{.Id}}')"
  arch="$(timeout 60 docker image inspect "$LOADED" --format '{{.Os}}/{{.Architecture}}{{if .Variant}}/{{.Variant}}{{end}}')"
  if [[ "$id" == "$index_digest" ]]; then
    ok "loaded ${LOADED}: image ID is the index digest (containerd image store)"
  elif [[ -n "$arch" && "$id" == "$(sed -n "s#^${arch}=##p" <<<"$config_of" | head -n 1)" ]]; then
    ok "loaded ${LOADED}: image ID is the ${arch} config digest (classic image store)"
  else
    bad "loaded ${LOADED}: image ID ${id} is neither the index digest nor the ${arch} config digest"
  fi
fi

if [[ $failures -gt 0 ]]; then
  echo "== FAILED: ${failures} check(s)" >&2
  exit 1
fi
echo "== digest chain verified"
