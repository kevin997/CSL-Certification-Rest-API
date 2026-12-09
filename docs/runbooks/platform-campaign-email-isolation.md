# Platform campaign email isolation

Keep the existing marketing flag off during the transactional-mail cutover. Platform campaign delivery requires `MARKETING_CAMPAIGN_MAILER` naming a configured, non-default mailer. This change provisions no mailer, credentials, sender, SMTP route or infrastructure and does not activate sending. Independently verify that the selected mailer actually uses separate infrastructure and budget. Before enabling it, migrate the database and replace old campaign workers/jobs without replaying previously queued campaigns. This command does not control other retention or digest email send paths.

Each delivery job rechecks opt-in and verified ownership before claiming its campaign/user pair. The database primary key prevents queue replay and concurrent workers from attempting the same delivery twice. A claim is an attempt, not confirmation of mailbox delivery. A failed or interrupted delivery after claim must be reconciled using provider evidence; do not bulk-delete claims to force retries.

The next milestone is a separately deployed marketing relay with source-scoped suppression, bounce/complaint ingestion and a signed one-click unsubscribe POST. Those safeguards and verified sender separation are not provided by this patch.

`kursa:send-email-campaign --dry-run --limit=1` estimates a capped audience without queueing jobs or updating campaign state. A live invocation with `--limit` is refused. Do not run the uncapped command as a canary against a real pending campaign.
