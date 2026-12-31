# Release checklist

Developed and maintained by [IntrAgile Kft.](https://intragile.eu)

How IntraWatch 1.0.0 is verified and published. Part 1 is automatable and
changes nothing outside the working copy and the local Docker engine. Part 2
publishes and therefore needs the owner. Part 3 verifies the published image.

Run every command from the repository root. Replace `1.0.0` for later releases.

## 1. Pre-flight (automatable)

1. **Versions are bumped.** The changelog has a dated heading for the release
   and the build passes the same version as `APP_VERSION`.

   ```bash
   grep -n '^## \[1.0.0\]' CHANGELOG.md        # expect: ## [1.0.0] - <date>, not "unreleased"
   grep -n 'ARG APP_VERSION' docker/Dockerfile  # expect: ARG APP_VERSION=dev (the build passes the release version)
   ```

   `CHANGELOG.hu.md` gets the version too (Dávid reviews the translation), and
   `php artisan changelog:check --locale=hu` is green.

   ```bash
   php artisan changelog:check --locale=hu   # expect: Changelog check passed. (exit 0)
   ```

   The in-app manual (`resources/manual`) is valid in both languages, and Dávid
   has approved the Hungarian chapters (the English ones follow them).

   ```bash
   php artisan manual:check   # expect: Manual OK (exit 0)
   ```

2. **Three-database suite** (SQLite, MySQL 8.4, PostgreSQL 16 and 17). Run
   it on a clean export of the release commit (`git archive`), not in a
   working copy with local changes.

   ```bash
   php artisan test                                                   # SQLite
   DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=intrawatch \
     DB_USERNAME=root DB_PASSWORD=secret php artisan test             # MySQL
   DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=postgres \
     DB_USERNAME=postgres DB_PASSWORD=secret php artisan test         # PostgreSQL
   ```

   Expect `Tests: ... passed` and no failures on each.

3. **Static analysis**, also without a local `.env` (CI has none).

   ```bash
   composer analyse          # expect: [OK] No errors
   ```

4. **Code style.**

   ```bash
   vendor/bin/pint --test    # expect: PASS, no files listed
   ```

5. **Admin interface.**

   ```bash
   (cd spa && npm ci && npm run verify)   # lint, type check, unit tests, API schema check, production build; expect exit 0
   ```

6. **OpenAPI has not drifted.** Regenerate against a throwaway database and
   compare with the committed document.

   ```bash
   touch /tmp/openapi-check.sqlite
   DB_CONNECTION=sqlite DB_DATABASE=/tmp/openapi-check.sqlite APP_ENV=testing php artisan migrate --force
   DB_CONNECTION=sqlite DB_DATABASE=/tmp/openapi-check.sqlite APP_NAME=intrawatch APP_VERSION=dev APP_ENV=testing \
     php artisan scramble:export --path=/tmp/openapi-check.json
   diff docs/openapi.json /tmp/openapi-check.json && echo "no drift"   # expect: no drift
   php artisan test --filter=OpenApiTest                               # expect: passed
   ```

7. **Image smoke test**, plain (SQLite) and with PostgreSQL. Use a free port.

   ```bash
   SMOKE_IMAGE=intrawatch:smoke-rel SMOKE_PORT=33300 timeout 1800 bash tests/docker/smoke.sh
   SMOKE_IMAGE=intrawatch:smoke-rel SMOKE_PORT=33300 timeout 1800 bash tests/docker/smoke.sh --pgsql
   ```

   Expect `SMOKE OK` at the end of each run.

8. **End-to-end tests** in a browser against a freshly built image. Do not run
   them while a smoke test uses the same port.

   ```bash
   timeout 900 bash spa/e2e/run.sh   # expect exit 0
   ```

9. **Release build from the commit, and per-platform smoke.** The build
   exports the release commit with `git archive` and builds that, so nothing
   uncommitted reaches the image; it writes `build/intrawatch-1.0.0.oci.tar`
   with an SBOM and provenance per platform, the extracted
   `*.sbom.spdx.json` / `*.provenance.json` and `intrawatch-1.0.0.build.json`
   (commit, tree, base image digests, lock hashes, index and manifest
   digests). It never pushes. On an arm64 host `linux/amd64` runs under QEMU
   emulation and takes much longer (allow up to an hour; check the build output
   every few minutes).

   ```bash
   scripts/build-image.sh --version 1.0.0 --ref v1.0.0 --load-platform linux/amd64
   # expect: platforms linux/amd64 and linux/arm64, "SBOM ... provenance" per platform,
   # then an image intrawatch:1.0.0-amd64 and "/app: no dot entries, tool state, .env files or private keys"
   # the build ends with "== digest chain verified" (scripts/verify-image-archive.sh)
   jq -r '.output.index_digest' build/intrawatch-1.0.0.build.json   # the digest every later step refers to
   SMOKE_PLATFORM=linux/amd64 SMOKE_SKIP_BUILD=1 SMOKE_KEEP_IMAGE=1 SMOKE_IMAGE=intrawatch:1.0.0-amd64 SMOKE_PORT=33300 \
     timeout 3600 bash tests/docker/smoke.sh --quick                    # expect: SMOKE OK (quick)
   ```

   The digests are of different objects, and each step compares like with
   like: the archive's SHA-256 identifies the file; the **index digest**
   identifies the multi-platform image and is what the registry reports after
   publishing; each **platform manifest digest** identifies one platform's
   image, and smoke and scan results belong to it; the **config digest**
   identifies that image's configuration. After `docker load`, the image ID is
   the index digest with Docker's containerd image store and the platform's
   config digest with the classic store; it is never compared with anything
   else. To check an archive again later:
   `scripts/verify-image-archive.sh build/intrawatch-1.0.0.oci.tar [--loaded intrawatch:1.0.0-amd64]`.
   The SBOM and provenance are unsigned.

   Without QEMU, build each platform natively on its own host from the same
   tag (`--platforms linux/amd64` on an amd64 host, `--platforms linux/arm64`
   on an arm64 host such as an Apple Silicon Mac), test each archive there,
   then merge the tested archives without rebuilding. The merge refuses
   archives of different commits and keeps every platform manifest byte for
   byte, so the index lists exactly the manifests that were tested; it gets a
   new index digest, which is the one to publish:

   ```bash
   scripts/merge-image-archives.py --out build/intrawatch-1.0.0 \
     build/amd64/intrawatch-1.0.0.oci.tar build/arm64/intrawatch-1.0.0.oci.tar
   scripts/verify-image-archive.sh build/intrawatch-1.0.0.oci.tar   # expect: "== digest chain verified"
   ```

   Run the full smoke test (step 7), the end-to-end tests (step 8) and the
   upgrade test on this loaded image (`SMOKE_SKIP_BUILD=1`, `E2E_SKIP_BUILD=1`),
   not on a separate build, and the quick smoke test on every other platform
   of the archive (`SMOKE_PLATFORM=linux/arm64`). Record in the release notes
   which platforms ran natively and which under emulation.

   Check that the image stays small:

   ```bash
   docker run --rm --entrypoint du intrawatch:1.0.0-amd64 -sh /app
   # expect: well under 150M
   ```

10. **Benchmarks re-run if the engine or status-page code changed** since the
    figures in [BENCHMARKS.md](BENCHMARKS.md) were taken (check with
    `git diff <benchmark-commit>..HEAD --stat -- app/Monitoring app/Status`). Follow
    the commands in that document and update its numbers; skip this step when
    neither area changed.

11. **No attribution strings** in the tree or the commit messages.

    ```bash
    git log --format=%B HEAD | grep -inE 'co-authored-by|generated with|claude|anthropic' \
      | grep -viE 'co-authored-by: (dependabot\[bot\]|Komjáti Dávid) <' || echo clean
    # expect: clean (the whole history that ships, not just a branch range). Squash-merged
    # Dependabot PRs carry dependabot and owner co-author trailers; those are not attribution.
    git grep -inE 'co-authored-by|generated with|anthropic' -- . ':!CHANGELOG.md' ':!docs/RELEASE.md' ':!resources/psl/' || echo clean   # expect: clean (the bundled Public Suffix List names Anthropic as a registrant)
    ```

12. **Security gates.**

    ```bash
    composer audit --no-dev --locked --format=json      # expect: no advisories
    (cd spa && npm audit --omit=dev --audit-level=high) # expect: exit 0
    trivy image --scanners vuln,secret --severity HIGH,CRITICAL intrawatch:1.0.0-amd64
    # expect: no fixable HIGH/CRITICAL that the previous release did not have; note the rest in the release notes
    ```

    The websocket limits hold on the release image: run the maintainers'
    websocket flood check (kept outside this repository) against the loaded
    image on an internal Docker network, and expect the Reverb process to stay
    below 100 MB, no Reverb restart, and checks to continue.

13. **Every Markdown file carries the header and footer line** (under the H1 and
    as the last line).

    ```bash
    line='Developed and maintained by [IntrAgile Kft.](https://intragile.eu)'
    # resources/manual is in-app content checked by manual:check, not repository documentation.
    for f in $(git ls-files '*.md' ':(exclude)resources/manual'); do
      [[ "$(sed -n 3p "$f")" == "$line" && "$(grep -v '^$' "$f" | tail -n 1)" == "$line" ]] || echo "missing: $f"
    done   # expect: no output
    ```

## 2. Publishing (each step requires explicit owner approval)

Nothing below is run by a script or by an assistant on its own. Each step is
irreversible or visible to others, so the owner approves it individually.

1. Create the GitHub repository `intragile/intrawatch` (public, MIT). Requires explicit owner approval.
2. Push `main` to it. Requires explicit owner approval.

   ```bash
   git remote add origin git@github.com:intragile/intrawatch.git
   git push -u origin main
   ```

3. Tag the release. Requires explicit owner approval.

   ```bash
   git tag -a v1.0.0 -m "IntraWatch 1.0.0"
   git push origin v1.0.0
   ```

4. Publish **the archive that was tested** (step 9) to
   `ghcr.io/intragile/intrawatch` and copy it to Docker Hub, with the tags
   `1.0.0`, `1.0`, `1` and `latest`. Do not rebuild: a rebuild produces a
   different digest from the one the tests ran on. Requires explicit owner
   approval.

   ```bash
   DIGEST="$(jq -r '.output.index_digest' build/intrawatch-1.0.0.build.json)"
   skopeo copy --all --preserve-digests oci-archive:build/intrawatch-1.0.0.oci.tar \
     docker://ghcr.io/intragile/intrawatch:1.0.0
   for t in 1.0 1 latest; do docker buildx imagetools create --tag ghcr.io/intragile/intrawatch:$t ghcr.io/intragile/intrawatch:1.0.0; done
   for t in 1.0.0 1.0 1 latest; do docker buildx imagetools create --tag intragile/intrawatch:$t ghcr.io/intragile/intrawatch:1.0.0; done
   for r in ghcr.io/intragile/intrawatch intragile/intrawatch; do
     docker buildx imagetools inspect "$r:1.0.0" --format '{{json .Manifest}}' | jq -r .digest   # expect: $DIGEST, twice
   done
   ```

   The Docker Hub repository name and namespace must exist and match; confirm
   them before the first push. Put `$DIGEST` and the PHP and FrankenPHP
   versions in the release notes.

5. Publish the GitHub release for `v1.0.0` with the `## [1.0.0]` section of
   [CHANGELOG.md](../CHANGELOG.md) as its notes. Requires explicit owner approval.

   ```bash
   gh release create v1.0.0 --title "IntraWatch 1.0.0" --notes-file <(sed -n '/^## \[1.0.0\]/,/^## \[/p' CHANGELOG.md | sed '$d')
   ```

## 3. Post-release checks

1. **Pull and run on a clean host** (no local images, no volume).

   ```bash
   docker run -d --name intrawatch --restart unless-stopped -p 3000:3000 \
     -v intrawatch-data:/data ghcr.io/intragile/intrawatch:1.0.0
   curl -fsS http://localhost:3000/up        # expect: HTTP 200
   docker image inspect ghcr.io/intragile/intrawatch:1.0.0 --format '{{.Architecture}}'
   ```

   Repeat on one `amd64` and one `arm64` host, and check that `latest`, `1.0`
   and `1` resolve to the same digest as `1.0.0`
   (`docker buildx imagetools inspect ghcr.io/intragile/intrawatch:latest`).

2. **Five-minute check: first monitor and status page.** From a clean volume,
   within five minutes: open `http://localhost:3000/`, complete the setup
   wizard, create an HTTP monitor, wait for it to turn up, create a published
   status page with that monitor as a component and open `/status/<slug>`. This
   is the first success criterion of the design (section 8).

3. Update the README quick start once the registry image exists: reword the
   "not published yet" note and the local-build fallback. This is a plain local
   edit and needs no approval; pushing the resulting commit follows the push
   approval of part 2.

4. Confirm that the GitHub release, the tag, both registries and the README
   quick start agree on the version.

Developed and maintained by [IntrAgile Kft.](https://intragile.eu)
