# Security policy

Developed and maintained by [IntrAgile Kft.](https://intragile.eu)

## Supported versions

Security fixes are released as patch versions of the latest minor release.
Older minor releases get no fixes: upgrade to the latest patch version (the
upgrade from 1.x needs no other step than the new image, see the
[changelog](CHANGELOG.md)).

| Version | Supported |
| --- | --- |
| 1.4.x (latest patch) | yes |
| older | no |

## Reporting a vulnerability

Please do not open a public issue, discussion or pull request for a
vulnerability. Report it privately through GitHub's private vulnerability
reporting: the **Security** tab of
[intragile/intrawatch](https://github.com/intragile/intrawatch), then
**Report a vulnerability**.

Include what you can of:

- the affected version (`GET /api/v1/ping` or the image tag) and how it is
  deployed (image, database, reverse proxy);
- the steps to reproduce, and what an attacker needs (no account, viewer,
  editor, admin, API token abilities);
- the impact as you see it.

Test only against an instance you run yourself. Do not test against other
people's instances or use other people's data.

We confirm that the report arrived, investigate it, and keep you informed of
the assessment and of the release that fixes it. Fixes are published as a
patch release; its changelog names the advisory, and a GitHub security
advisory with the details follows once the fixed image is available. We
credit reporters who want to be named.

## Hardening an installation

IntraWatch is safe to run with its defaults on a network you control, for a
team that trusts its editors. Before you expose it to the internet or share
one instance between teams, review the following.

### Who may reach internal networks

Checks and notifications are sent from the IntraWatch host. Anyone who may
create monitors or notification channels (Editors and above, and API tokens
with `monitors:write` or `notifications:write`) can therefore make the host
connect to addresses on its own network, and HTTP monitors can read parts of
the responses back (keyword, header and JSON assertions report what they
found). `CHECK_PRIVATE_NETWORKS` decides whether they may reach private and
loopback networks:

- `deny`, the default of a new instance, refuses them for every check type,
  redirect, proxy and notification channel, whoever created the monitor or
  channel, workspace owners and tokens included;
- `allow` trusts everyone with these roles with every network the host
  reaches. An instance upgraded from a release before 1.4.2 keeps `allow`
  until you set the variable, and logs a warning at every start;
  `php artisan intrawatch:network-policy` lists what `deny` would block.

Workspace roles are not a boundary for this: with `WORKSPACE_CREATORS=anyone`
any signed-in user owns a workspace of their own. With `allow`, also run a
separate instance per team or give the people you do not trust the Viewer
role only. With `allow`, the results of internal monitors (messages, matched
values) are visible to every member of the workspace, Viewers and read-only
tokens included. Cloud metadata endpoints are always blocked.

The check guard resolves each host name once and connects to the address it
checked, re-checks every redirect, and recognises IPv4 addresses embedded in
IPv6 (mapped, NAT64, 6to4, SIIT, Teredo), so a blocked network cannot be
reached through another spelling of the address. Through an HTTP or SOCKS5
proxy, `deny` hands the proxy the checked IP address, never the host name, so
the proxy's own DNS (split horizon, rebinding) cannot lead it to a private
address; a name that does not resolve on the IntraWatch host is refused. With
`allow`, the proxy resolves names itself and its egress rules are the
boundary. The address of the proxy itself is checked like any other target.
In every mode, a proxy reaches what its own network reaches: only configure
proxies whose reach you accept.

### Public endpoints

- The status pages, `/up`, push URLs and the websocket endpoint `/app` answer
  without signing in. The websocket key is public by design; only private
  channels, which need a signed-in user with access to the workspace, carry
  monitor data.
- The websocket server accepts at most `REVERB_APP_MAX_CONNECTIONS`
  connections (500) and `REVERB_APP_MAX_CHANNELS_PER_CONNECTION` channels per
  connection (20), and runs with its own PHP heap limit (`REVERB_MEMORY_LIMIT`,
  256M; its process memory runs higher, see the README's websocket server
  memory section). A flood of connections then costs live updates in the admin
  interface, not monitoring. The limit is global: one client can still take
  every slot, so put a reverse proxy with per-client connection limits in
  front of IntraWatch when that matters.
- Behind a reverse proxy, set `TRUSTED_PROXIES` to its address (never `*`) so
  rate limits and the audit log see the real client, and
  `SESSION_SECURE_COOKIE=true` when you serve HTTPS.

### Secrets and backups

- `/data/app.key` encrypts the cookies, the two-factor secrets and the
  secrets of monitors and notification channels. Back it up with the database, and protect both backups
  like the credentials they contain.
- Invitations and password resets are only delivered with working `MAIL_*`
  settings.

### Verifying an image

Release images are built from a clean export of the tagged commit; the
`org.opencontainers.image.revision` label names that commit. From 1.4.2 on
they carry an SBOM and build provenance:

```bash
docker buildx imagetools inspect ghcr.io/intragile/intrawatch:1.4.2 --format '{{json .SBOM}}'
docker buildx imagetools inspect ghcr.io/intragile/intrawatch:1.4.2 --format '{{json .Provenance}}'
```

They are not signed yet, so they describe the build but do not prove who
made it. Compare the digest with the one in the release notes.

Developed and maintained by [IntrAgile Kft.](https://intragile.eu)
