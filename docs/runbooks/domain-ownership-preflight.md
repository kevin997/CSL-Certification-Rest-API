# Hostname ownership preflight

This draft is a pure inventory report, not a command, endpoint, migration or
DNS check. It has no runtime caller. It must not authorize live routing.

Supply a consistent inventory containing one row per space, including inactive
and soft-deleted spaces, selecting only the ID, primary hostname and complete
decoded alias list. Preserve decoding failures as invalid fields rather than
converting them to null. Supply the full platform shared hostname inventory. Run
against synthetic data first and keep operator output private. Do not use a
filtered list, a cached origin list, or an API response that hides legacy data.

The report consolidates case and a single terminal DNS dot, deduplicates within a
space and reports cross-space collisions without choosing a winner. Reserved host
assignments and malformed slots block planning. A clean report means only that
the supplied snapshot had no findings; it says nothing about concurrent writes.

Before proceeding with a migration, reconcile ambiguous entries independently,
freeze or coordinate all hostname writers, use a single unique database index
across staged domains, primaries and aliases, and test concurrent claims on the
production database engine in an isolated environment. Promotion must reject
unverified or stale claims and atomically retain the former hostname as an alias
of the same space. No pending hostname may affect routing or CORS.
