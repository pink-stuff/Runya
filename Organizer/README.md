# Runya Organizer Portal

Event Organizer account + dashboard for Runya, built from `RUNYA_Event_Organizer_Dashboard_Guide.pdf`.
It lives **next to** the Runner site and shares its database, design system, logo and DB credentials.

```
runya_final/
├── Runner/        public runner site (existing)  + 5 small, guarded patches (see "Changes to Runner")
└── Organizer/     this portal
```

## Setup (about 2 minutes)

1. **Database**: nothing extra to run. All Organizer columns and tables (ownership, review workflow, `payment`, `announcement`, `organizer_notification`, `audit_log`, `marathon_organizer`, `schedule_image`, ...) are part of `Runner/solrunnerdb.sql`. Import it once (see `Runner/README.md`).
2. **Serve the parent folder** (`runya_final`), not `Organizer` alone. The portal reads `../Runner` for the DB credentials, `runya.css` and the logo:
   ```bash
   php -S localhost:8000 -t runya_final
   # Organizer: http://localhost:8000/Organizer/login.php      Runner: http://localhost:8000/Runner/
   ```
3. `Runner/uploads/` must be writable (posters, avatars and announcement attachments are saved there so the public site can show them).

### Organizer accounts
No demo organizers are seeded. Create one at `Organizer/register.php` (email confirmation applies). The Admin can then assign events and grant payment permission.

## What was built (maps to the PDF)

| PDF section | Page |
|---|---|
| 1-2 Role, sidebar | `includes/header.php`: every item in the guide, nothing for User Mgmt / Platform / system logs |
| 3, 13 Dashboard | `index.php`: welcome + next-race countdown, 6 KPIs, trends (per-event filter), my events, financial summary, kit and bib progress, recent activity, upcoming, recent registrations, quick actions |
| 4 My Events | `events.php`, `event_form.php` (5 sections, validation, poster upload, categories), `event_view.php`, `event_action.php` |
| 5 Registrations / Participants | `registrations.php` (filters, details modal, CSV), `participants.php` (roster, CSV, print) |
| 6 Financial Overview / Registration Fees | `finance.php`, `finance_action.php`: totals, gross vs net, per-event revenue, records, filters, CSV, permission-gated "Record payment" |
| 7 Kit Claiming | `kits.php`, `ajax/kit.php`: QR/camera/name/bib/ID lookup, atomic claim (no double claims), correction with reason + audit |
| 8 Bib Generation | `bibs.php`, `bib_action.php`, `bib_print.php`: generate, preview, print A4 sheet, regenerate with reason. QR codes drawn offline (`assets/js/vendor/qrcode.js`, MIT) |
| 9 Announcements / Notifications | `announcements.php` (publish, schedule, expire, audience, attachment; shown on the public event page), `notifications.php` |
| 10-11 My Account / Settings | `account.php` (profile, photo upload with square crop), `settings.php` (password + strength meter, last login, sign out other devices) |
| 12 Permissions | enforced server-side (below) |
| 14 Security | below |

## Design sync
`organizer.css` only **extends** `Runner/assets/css/runya.css`; every colour, font, radius and shadow is a Runner token (`--navy`, `--pink`, `--cyan`, Outfit + Plus Jakarta Sans, pill buttons, glow shadows, dashed-circle gradient hero, Material Symbols). Change a token in Runner and the portal follows.

## Security model
* **Every query is scoped on the server** through `scope('m')` (owner OR assigned in `marathon_organizer`). Hiding a menu item is never the control. Tests confirm a foreign event id is refused on view, edit, cancel, registrations, kit lookup/claim, payment, bib generate and print.
* Role + `account_status` + `session_version` are re-checked on **every request**. Suspending an organizer, or changing the password, ends sessions immediately.
* Separate session cookie (`runya_org`), CSRF token on every POST/AJAX, prepared statements everywhere, `password_hash`, login throttle, CSV formula-injection guard, uploads re-validated (type + size + dimensions; avatars are re-encoded).
* Payments live in their own `payment` table (several attempts per registration allowed). Recording a payment needs `user.can_record_payments = 1` (an explicit Admin grant), is checked server-side, validated (amount must equal the fee, unique reference, date not in the future) and audited. Denied attempts are audited too.
* Audit log (`audit_log`) records event changes, payments, bib (re)generation, kit claims and corrections, exports and account changes.
* QR codes carry only `RUNYA:<random 128-bit token>`, never personal data.

## Admin actions
Event approval, payment permission and event assignment are handled in the Admin portal. If you ever need to do them by hand, the SQL is:
```sql
UPDATE marathon SET status='published', review_note=NULL WHERE marathon_id = 8;                       -- approve
UPDATE marathon SET status='needs_revision', review_note='Please add a route map.' WHERE marathon_id = 8; -- request changes
UPDATE user SET can_record_payments = 1 WHERE email = 'organizer@example.com';                         -- let an organizer record payments
INSERT INTO marathon_organizer (marathon_id, user_id) VALUES (3, 12);                                  -- assign an extra organizer to an event
```
`ORG_SIGNUP_STATUS` in `includes/bootstrap.php` controls whether self-registered organizers are active immediately (default).

## Changes to Runner
* `includes/organizer_hooks.php` (new): per-event sizes, `reg_opens`, writes the `payment` row + organizer notifications when a payment is confirmed, announcement lookup. Loaded from `includes/bootstrap.php`.
* `register_payment.php`: one call to `organizer_on_confirmed()` after GCash approves.
* `register_event.php`: offers only the sizes the organizer stocks; honours "registration opens".
* `event_details.php`: shows live announcements.
* **Bug fix in your original code:** `register_event.php` called `ph_mobile()` without including `includes/payment.php`, so submitting the registration form crashed with a fatal error. One `require_once` added.

## Known limits / next steps
* **Email change** is intentionally not offered (needs a mailer to verify the new address); the Settings page says so.
* **Refunds / payouts** are read-only for organizers by design; the Admin side will write `payment.status='refunded'` + `refunded_amount`.
* Camera QR scanning uses the browser `BarcodeDetector` (Chrome/Android). Everywhere else, a USB/Bluetooth scanner types into the same field, or search by name/bib/ID.
* Event ownership, `marathon_organizer` assignment and approval are ready for an Admin UI to drive.