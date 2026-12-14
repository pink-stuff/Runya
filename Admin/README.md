# Runya Admin (sibling of `Runner/`)

Place this `Admin/` folder next to `Runner/`. It uses the same MySQL database (`solrunnerdb`) and the same design tokens as the Runner portal.

1. Edit `includes/db.php` if your DB credentials differ from the Runner's.
2. The admin account and all Admin tables (`admin_log`, `site_setting`, `announcement`, ...) are created by `Runner/solrunnerdb.sql`; there is no separate Admin SQL file. Import that file first (see `Runner/README.md`).
3. Open `Admin/login.php`. Demo login: `admin@runya.ph` / `RunyaAdmin@2026`. **Change it after first sign-in.**

Admin sessions use their own cookie (`runya_admin`), so a Runner login never grants admin access. Access requires `user.role = 'admin'`, checked on every request.

## Dashboard metric definitions (from live tables)
| Card | Source |
|---|---|
| Total revenue | Sum of `amount_due` where registration `status = confirmed` (collected, not gross) |
| Paid registrations | `confirmed` registrations |
| Pending payments | `pending` registrations whose 10-minute bib hold is still active |
| Hosted events | Published events that are upcoming or date TBA |
| Total participants | Distinct runners with a confirmed registration |
| Kit & bib claimed | `race_result.kit_claimed = 1` (only populated once results are recorded) |

The schema has no "failed" or "refunded" payment status yet, so the payment chart shows Paid / Pending / Cancelled. Sidebar items other than Dashboard open a placeholder until built.