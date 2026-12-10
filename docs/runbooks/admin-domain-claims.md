# Admin domain claims: staged rollout (draft)

A custom domain becomes the training space's public address only after exact
ownership proof and an atomic update. Provider attachment or the existing
environment-level verification timestamp is not ownership proof for a claim.

This change adds only the DNS challenge value object. It adds no routes,
configuration, database structures, or changes to live routing or CORS.

## Integration gates before advertising the admin capability

1. Introduce a canonical hostname ownership registry with one unique index
   covering pending claims, current primaries, and aliases. Rehearse a
   non-mutating collision report and backfill; never choose between existing
   conflicting owners automatically. Move all hostname writers, including
   onboarding and legacy admin editors, to the same transaction boundary.
2. Stage a custom hostname without publishing it. Pin the server-generated
   DNS challenge to the claim ID, space, canonical hostname, issuance
   generation, and expiration. Never reconstruct proof from client-provided
   values. Treat KURSA-managed subdomains as a separate internally controlled
   operation, not as customer TXT claims.
3. Verify the exact TXT record. Do the DNS lookup outside database locks, then
   conditionally record verified evidence only if the pending claim
   generation and ownership are unchanged. Rotation or expiry invalidates
   old evidence. Provider readiness is a separate prerequisite for changing
   the primary.
4. Promote under an authorization check and one transaction, requiring the
   same verified claim generation and the expected current primary. Preserve
   the former primary as an active alias of the same space. Invalidate routing
   and CORS caches only after commit. Do not advertise the admin capability
   until these checks pass and both clients use the canonical write path.

Test two concurrent claims using the same engine as production (one owner),
a stale ownership result after a restage, an unverified or expired promotion,
and old/new hostname continuity. A pending hostname must not resolve as a
training space, enter CORS, or appear in outbound links.
