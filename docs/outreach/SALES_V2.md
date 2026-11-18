# Outreach sales v2

Built-in outreach now opens with one qualified observation and one question. Existing owner-customized email templates are preserved. No campaign is enabled and no message is sent by installation or testing.

## Behavior

- WhatsApp opens reserve a lead for 15 minutes and log `opened`. Only the explicit staff confirmation records `contacted`. The reservation prevents another staff member opening the same prospect during that window.
- Historical contact counts remain intact and are labelled as potentially including opens. New confirmed sends are counted separately; historical delivery cannot be reconstructed from click logs.
- Signups and staff-reported subscriptions are distinct from verified payment. Verified conversion requires a positive paid invoice for the same subscription plan, dated after lead acquisition and after a recorded email send or new confirmed WhatsApp send. Missing billing tables produce an unavailable result rather than zero. These are internal invoice records, not an independent payment-provider reconciliation.
- Interest scores are prioritization points, not purchase probabilities.
- New default email copy uses one observation, then a brief follow-up and a final close (three messages total). It has an unsubscribe link and does not call AI to write an opener. Existing stop rules, approvals, sender caps, and bounce controls remain in force. A staff member still needs to record replies; this change does not add an inbound email reader.
- WhatsApp copy is short by default. Explicit `long` settings produce focused copy; `ab` retains stable odd/even lead assignment. New confirmed-send cohorts store the variant opened by staff. Manual sends without an open are unclassified. Staff edits are not independently captured, so this is a directional comparison, not a randomized causal experiment.
- Cached AI messages are reused only when their version, language, style and relevant company facts match. Old messages remain in storage but are not reused without a matching key.
- Next-step drafts cover a requested report, expressed interest, and account activation help. Staff review and send them; there is no automatic promise of sales or ranking.
- The scheduler runs bounded free website diagnosis when outreach is already enabled. Paid Google lookup remains controlled by `outreach_google_lookup`. Existing saved Google facts are retained when lookup is off.

## Schema

The existing `ensureSchema` / `addColumns` path adds nullable fields to `platform_leads`: `desk_msg_key`, `desk_claim_user`, `desk_claim_at`, `desk_claim_variant`, `desk_variant`, and `desk_first_sent_at`. No records are deleted and no historical sends are relabelled as confirmed. The production DB account must have the ALTER permission already used by this service.

## Validation

- `php tests/outreach_sales_regression_test.php`: isolated SQLite fixtures test message content, cache invalidation, claims/confirmation, paid-invoice attribution and free audit without a paid lookup. SQLite adapts the MySQL interval expression; this does not test MySQL concurrency or query plans.
- `node --test tests/ui/outreach-send-confirmation.test.cjs`: real UI handler tested with mocked browser/API boundaries for normal opening, blocked popups and conflicting claims.
- PHP syntax parsed; JavaScript syntax and whitespace checked.

The author ran the PHP fixture test using PHP 8.3 WebAssembly with mbstring and PDO SQLite. The full application PHPUnit suite, production MySQL, live admin UI, cron configuration, deliverability and actual conversions were not tested in this environment.

## Rollout

Deploy to a staging environment first. Check schema creation, two staff sessions claiming the same test lead, confirmation after sending to an owned test number, available/unavailable billing metrics, and copy previews in Arabic/English/Turkish. Inspect stored template overrides and sender configuration. Do not use external prospects for smoke tests. Compare actual replies and paid invoices in a small authorized cohort before increasing volume.

Rollback the PHP/JS changes together. Added nullable columns may remain. Do not drop audit history or attempt to infer old delivery from WhatsApp-open events.
