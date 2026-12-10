# Teaching channels: first pilot

This is a review-only binding primitive, not a live messaging integration. It must not be registered as a route before the tenant authorization and provider handlers are implemented.

- A training-space owner connects a dedicated WhatsApp teaching account or Telegram bot. An instructor receives course or cohort permissions, not credentials. Never route teaching traffic through the platform sender or a commerce fallback.
- Start from an authenticated Study Room session. Issue an opaque, single-use, ten-minute binding claim. Telegram supplies the responding peer after Start; WhatsApp proves inbox ownership using a one-time challenge. Validate the signature, connection and proof on the server, then require an affirmative opt-in in the authenticated Study Room before consuming the claim. An unsolicited inbound message never constitutes opt-in.
- The production claim store needs a primary key on token hash; composite tenant/connection integrity; encrypted provider peer; expiration cleanup; and a transaction that consumes the claim and writes the channel preference atomically. Disconnect, stop and account deletion must invalidate pending claims, stop queued delivery and purge provider peer data according to policy.
- Delivery checks the same space, active enrollment, assigned course, opt-in and quiet hours at send time. De-duplicate incoming updates per connection and outgoing reminders per event/learner/connection. Do not include grades, assessments or payment details. The Study Room remains authoritative.
- Pilot the same learner and instructor in two spaces. Disconnect only one space; verify no crossed delivery, no duplicate reminder and that the other space still works. No real recipients are needed for the first test.

## Provider identity gates

- Treat both signed WAHA `@lid` and `@c.us` identifiers as opaque messaging peers. Do not infer a phone number from a LID. Validate a typed phone number separately with a controlled challenge if the UI advertises phone-number verification. Rehearse with a dedicated handset against the exact pinned GOWS image before release.
- For Telegram, identify the bot via `getMe`, reserve the verified bot ID uniquely in KURSA, and check `getWebhookInfo` before any setup changes. Refuse cross-space reuse. The eventual disconnect route must verify ownership and safely detach the provider webhook before removing the reservation; do not clear another application's existing webhook.
