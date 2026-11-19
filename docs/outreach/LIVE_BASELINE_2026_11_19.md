# Live outreach baseline — 2026-11-19

Observed through the authenticated owner UI. No campaign settings changed and no prospect messages sent during this review. These are application-reported counts, not independently verified delivery or paid-conversion data.

## Baseline

- Growth: 3,815 eligible companies, 262 excluded; 680 contacted across channels (371 email, 452 WhatsApp, with overlap).
- 34 report opens; 15 replied/interested (2.2% of recorded contacts); 3 registered (0.4%). Registration is not payment.
- 419 pending first-send approval; 1,113 queued messages; today's email allowance exhausted at 80/80.
- Overview's last-24-hour email widget: 192 sent, 81 failures; latest shown error Hostinger SMTP 451 rate limit. This includes a different scope from the growth-only daily counter; do not combine them.
- Google Maps / Places integration was shown failing. Cached copy nevertheless asserted absence of Google listings. A failed lookup must not be presented as proof of absence.
- Cached WhatsApp messages still advertised a three-day trial while a current customer row displayed a fourteen-day trial. Render current configuration and invalidate stale copy.
- The UI still showed numeric 'subscription probability' estimates. PR #117 has not been deployed.
- Three recent-customer rows showed incomplete website setup; do not treat signup alone as successful activation.

## Existing cohort comparison

| Cohort | Recorded contacts | Report opens | Replies | Registrations |
| --- | ---: | ---: | ---: | ---: |
| Google + working site + 100–499 reviews | 89 | 6 | 4 | 1 |
| TripAdvisor linked to website | 5 | 0 | 0 | 0 |
| No website | 25 | 2 | 0 | 0 |

These are historical, nonrandomized cohorts with mixed channels and incomplete send confirmation. They cannot establish a winning message or justify a 90% response prediction.

## Controlled pilot specification — not launched

1. Deploy and validate the new confirmation and invoice-backed measurement before evaluating new outreach.
2. Review 60 previously uncontacted actual tour operators in one country and language, with a working website and a verifiable page-level observation. Exclude opted-out, paused, already contacted, ambiguous and unsuitable businesses. No bulk approval of all 419 records.
3. Use one channel, same offer and comparable sending window. Randomly assign 30 eligible companies to each arm and persist the assignment before sending. Existing odd/even IDs are not a substitute for randomization. Current PR's style comparison is directional only.
4. Arm A requests permission to send the finding. Arm B asks whether reviewing that finding is a priority. Both use the same verified observation, honest sender identity and one question. Neither promises rankings, bookings or a response rate.
5. Do not increase provider caps or switch identities to work around throttling. Resolve the rate-limit cause and preserve system/customer email capacity before launch.
6. Record confirmed send, delivery/bounce when available, human reply, positive interest, activated account, and positive paid invoice separately. Automated replies and opt-outs are not positive interest. Review replies before any follow-up; existing email replies require staff entry.
7. Evaluate at seven days after each send; describe counts and uncertainty. Thirty per arm is a pilot, not statistical proof. Expand only after quality and delivery are verified.
8. Keep activation follow-up separate: offer help completing the specific missing setup step. Do not add registered users back into cold outreach.

## Arabic draft variants

Replace the bracketed observation only after verification; never send unresolved placeholders.

A: أهلاً فريق [الشركة]، أنا [المرسل] من Tourfecto. أثناء مراجعة الصفحات المتاحة من موقعكم لاحظت [ملاحظة واحدة مؤكدة]. تحبوا أبعت لكم ملخص النقطة عشان تتأكدوا منها؟

B: أهلاً فريق [الشركة]، أنا [المرسل] من Tourfecto. أثناء مراجعة الصفحات المتاحة من موقعكم لاحظت [نفس الملاحظة المؤكدة]. مراجعة النقطة دي أولوية عندكم حالياً؟

## Release status

PR #117 remains draft. Original GitHub checks were failed and their job log was unavailable (BlobNotFound); failed jobs were re-requested during this review. Do not claim full-suite success, deployment, launch or improved conversions until verified.
