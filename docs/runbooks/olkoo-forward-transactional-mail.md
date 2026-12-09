# Forward transactional mail pilot

Scope: guest checkout account-setup and ordinary completed order confirmations only.
No marketing, past orders, backlog resend, instructor licenses or changes to password recovery.

- Apply the additive outbox migration with both flags unset. Roll back by clearing the enrolled-space list; do not drop the table while its deduplication history is still needed.
- Configure worker/app with the same narrowly scoped mail-client identity, trusted CA file, and private HTTPS relay endpoint used by the reset pilot. The worker role runs the scheduler. Never put credentials in Git or test output.
- After exercising a dedicated test space and recipient, set `KURSA_OLKOO_FORWARD_MAIL_SPACES` to its numeric ID and `KURSA_OLKOO_FORWARD_MAIL_STARTS_AT` to the expected UTC cutoff (e.g. `2026-12-09T08:00:00Z`). Order cutover uses order creation, not later re-processing. Older orders retain their current route; leave a newly created order already accepted by legacy SMTP outside that cutoff.
- Group monitoring by outbox state and tenant only. Accepted denotes durable relay enqueue, not delivery. Check the controlled inbox, relay queue age, expired/rejected rows, and whether SMTP accepted the relay submission. No default or automatic fallback to the native mail transport for already staged messages.
- Setup never replaces a valid reset token. It does not reconstruct or re-send a prior token from database history. If recovery generates a different token before relay enqueue, the old notification is cancelled. Learners can use the normal forgot-password flow in their own space. If relay backlog grows, stop rollout rather than extending token lifetime.
- The encrypted snapshot is removed on terminal outbox state. Keep application keys available while draining; snapshots can't be decrypted after unmanaged key rotation. Keep idempotency tombstones, and restrict scheduler/worker logs and database access.

- Hard-bounced addresses are suppressed before relay submission, including a suppression recorded while a notification is queued. The existing non-email checkout notification routes are unchanged. A suppression row in KURSA cannot cancel a message the relay has already accepted; the pilot must verify bounce ingestion and suppression handling at the relay boundary.
