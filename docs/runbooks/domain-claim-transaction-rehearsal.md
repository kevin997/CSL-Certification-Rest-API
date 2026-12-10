# Domain claim transaction rehearsal (not a migration)

Companion to [admin #1](https://github.com/kevin997/kursa-systtem-admin/pull/1),
[proof #31](https://github.com/kevin997/CSL-Certification-Rest-API/pull/31)
and [inventory #36](https://github.com/kevin997/CSL-Certification-Rest-API/pull/36).

Run `python3 tests/rehearsals/domain_claim_rehearsal.py -v` with Python 3.11
or later. It uses disposable synthetic SQLite files, two connections for the
claim race, and no network, DNS, environment settings or application boot.
It provides a regression contract rather than a production-ready store.

- One database key reserves a canonical hostname across pending claims,
  primaries and aliases. A pending row never appears in the public projection.
- A proof result can update only a matching pending space, hostname, generation
  and validity interval. The fixture assumes that a trusted verifier obtained
  the exact TXT evidence; it does not probe DNS.
- Promotion compares the expected space revision and primary, checks that proof
  and provider readiness still apply, then preserves the old primary as an
  alias. Any rejection rolls back the entire change.

## Before implementing or enabling the endpoints

The existing CORS host cache reads active environments' primary/alias columns.
The admin liveness override edits the environment timestamp, which is **not**
ownership evidence. Keep both behaviors separate from pending ownership rows.
Route every primary/alias writer, including space creation, migration scripts
and admin edits, through a shared registry before making it authoritative.
Handle inactive and soft-deleted rows explicitly; a fresh claim cannot
silently displace an old binding. Rehearse a collision-free backfill before
switching; update the live projection in the promotion transaction and
invalidate routing/CORS caches after commit.

Confirm the engine/version in the deployment environment and rerun with
independent connections and production-equivalent collation, indexes and locks.
Do not port SQLite's partial unique index or BEGIN IMMEDIATE verbatim.
Prove unauthenticated/unauthorized requests cannot stage, verify or promote;
verify provider readiness matches the same hostname and generation; and
exercise real routing, CORS and outbound-link readers against synthetic
tenants. This rehearsal changes no route, migration, DNS, capabilities or
production state.
