#!/usr/bin/env python3
"""Merge single-platform OCI archives written by scripts/build-image.sh into one multi-platform archive.

Every platform keeps its tested manifest, config, layers and attestation byte for byte, so the merged index
lists exactly the platform manifest digests the per-platform smoke tests and scans ran on; nothing is rebuilt.
All inputs must come from the same commit, tree and version. Writes <out>.oci.tar and <out>.build.json (the
first input's build manifest with the merged platforms, index digest and archive hash); verify the result with
scripts/verify-image-archive.sh.

Usage: scripts/merge-image-archives.py --out build/intrawatch-1.0.0 build/amd64/intrawatch-1.0.0.oci.tar \
           build/arm64/intrawatch-1.0.0.oci.tar
"""
import argparse
import hashlib
import io
import json
import sys
import tarfile

INDEX = "application/vnd.oci.image.index.v1+json"


def load(path):
    with tarfile.open(path) as tar:
        files = {m.name.removeprefix("./"): tar.extractfile(m).read() for m in tar.getmembers() if m.isfile()}
    top = json.loads(files["index.json"])
    descriptor = top["manifests"][0]
    index = json.loads(blob(files, descriptor["digest"]))
    # BuildKit may wrap the image index in one more index (as build-image.sh resolves it).
    if len(index.get("manifests", [])) == 1 and index["manifests"][0].get("mediaType") == INDEX:
        descriptor = index["manifests"][0]
        index = json.loads(blob(files, descriptor["digest"]))
    return files, top, index


def blob(files, digest):
    data = files["blobs/" + digest.replace(":", "/")]
    if "sha256:" + hashlib.sha256(data).hexdigest() != digest:
        sys.exit(f"error: blob {digest} does not match its digest")
    return data


def main():
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--out", required=True, help="output path without .oci.tar")
    parser.add_argument("archives", nargs="+")
    args = parser.parse_args()

    manifests = [json.load(open(a.removesuffix(".oci.tar") + ".build.json")) for a in args.archives]
    identity = {(m["version"], m["source"]["commit"], m["source"]["tree"]) for m in manifests}
    if len(identity) != 1:
        sys.exit(f"error: the archives come from different builds: {sorted(identity)}")

    blobs, entries, platforms, seen = {}, [], [], set()
    first_top = None
    for path, manifest in zip(args.archives, manifests):
        files, top, index = load(path)
        first_top = first_top or top
        for name, data in files.items():
            if name.startswith("blobs/"):
                blobs[name] = data
        for entry in index["manifests"]:
            platform = entry.get("platform", {})
            key = (platform.get("os"), platform.get("architecture"), platform.get("variant"), entry["digest"])
            if platform.get("os") != "unknown":
                label = f"{platform['os']}/{platform['architecture']}" + (f"/{platform['variant']}" if platform.get("variant") else "")
                if label in seen:
                    sys.exit(f"error: platform {label} appears in more than one archive")
                seen.add(label)
            if key not in {(e.get("platform", {}).get("os"), e.get("platform", {}).get("architecture"), e.get("platform", {}).get("variant"), e["digest"]) for e in entries}:
                entries.append(entry)
        platforms.extend(manifest["output"]["platforms"])

    merged = json.dumps({"schemaVersion": 2, "mediaType": INDEX, "manifests": entries}, separators=(",", ":")).encode()
    digest = "sha256:" + hashlib.sha256(merged).hexdigest()
    blobs["blobs/" + digest.replace(":", "/")] = merged
    top_descriptor = dict(first_top["manifests"][0], digest=digest, size=len(merged), mediaType=INDEX)
    top = json.dumps({"schemaVersion": 2, "mediaType": INDEX, "manifests": [top_descriptor]}, separators=(",", ":")).encode()

    archive = args.out + ".oci.tar"
    with tarfile.open(archive, "w", format=tarfile.PAX_FORMAT) as tar:
        def add(name, data):
            info = tarfile.TarInfo(name)
            info.size, info.mtime, info.mode = len(data), 0, 0o644
            tar.addfile(info, io.BytesIO(data))
        add("oci-layout", json.dumps({"imageLayoutVersion": "1.0.0"}).encode())
        add("index.json", top)
        for name in sorted(blobs):
            add(name, blobs[name])

    sha = hashlib.sha256(open(archive, "rb").read()).hexdigest()
    out = dict(manifests[0])
    out["output"] = dict(manifests[0]["output"], archive=archive.rsplit("/", 1)[-1], archive_sha256=sha, index_digest=digest,
                         platforms=sorted(platforms, key=lambda p: p["platform"]))
    out["merged_from"] = [{"archive": m["output"]["archive"], "archive_sha256": m["output"]["archive_sha256"],
                           "index_digest": m["output"]["index_digest"]} for m in manifests]
    json.dump(out, open(args.out + ".build.json", "w"), indent=2)
    print(f"{archive}: index {digest}, platforms {', '.join(sorted(p['platform'] for p in platforms))}")


main()
