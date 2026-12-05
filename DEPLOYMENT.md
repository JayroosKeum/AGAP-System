# Production deployment checklist

## Required server configuration

1. Serve only the `public/` directory as the web root. Do not expose the project root, `backend/`, `database/`, or `storage/` directly.
2. Use PHP 8.2+ with the PDO MySQL, cURL, mbstring, fileinfo, OpenSSL, and ZIP extensions enabled.
3. Set `APP_ENV=production`, disable `display_errors`, and enable server-side error logging.
4. Configure HTTPS and redirect all HTTP traffic to HTTPS. Mark PHP session cookies `Secure`, `HttpOnly`, and `SameSite=Lax` (or stricter where compatible).
5. Apply `database/schema.sql` for a new installation. For an existing installation, verify a current backup and use the [database guide](database/README.md) to select migrations for the installed schema. Apply the release migrations through `20261130_001_encrypt_workflow_snapshots.sql` before serving the new code. The Azure workflow performs a read-only schema check before deploying the application.
6. Give the web-service account write permission only to the necessary `storage/` subdirectories; keep application source read-only.

## Secrets

Set `DB_*` and `GEMINI_API_KEY` in the hosting platform's secret manager or the Apache/PHP-FPM environment. Use `.env.example` only as a template. Do not put production credentials in Git, JavaScript, or the `system_settings` table.

For Apache, configure the secrets outside the document root, then restart Apache:

```apache
SetEnv GEMINI_API_KEY "replace-with-a-rotated-server-secret"
SetEnv DB_HOST "your-database-host"
SetEnv DB_PORT "3306"
SetEnv DB_NAME "agap_db"
SetEnv DB_USER "agap_app"
SetEnv DB_PASS "replace-with-a-server-secret"
```

Use separate database identities:

- A deployment-only migration account with the minimum DDL and `TRIGGER`
  privileges needed to apply reviewed migrations.
- A runtime `agap_app` account with a strong random password and no `DROP` or
  `TRIGGER` privilege. Do not grant database-wide `DELETE`, `ALTER`, or `INDEX`;
  grant them only to non-core operational tables. Never grant those privileges
  on `complaints`, `cases`, or `audit_trails`.

AGAP refuses normal runtime connections that use `root` or a blank password.
The CLI-only `APP_ENV=test` + `AGAP_ALLOW_INSECURE_TEST_DB=1` exception is for
disposable CI databases and one-time local credential migration only. Apply
`database/migrations/20261205_001_core_record_immutability.sql` before switching
the application to the restricted account.

Apply `database/migrations/20261205_002_database_security_events.sql` as well,
then route normalized rejected-statement events from MySQL/Azure audit logging
through `backend/cli/collect_database_security_events.php`. Run the collector
with the restricted AGAP account; it needs only `INSERT` and `SELECT` access.
The Admin Audit Trail will display these entries under **Database Security**.
See `database/README.md` for the JSONL contract. Do not grant the collector
permission to update or delete security events.

Restrict the Gemini key to the production server where Google supports it, set quota/billing alerts, and rotate any key that has appeared in a local configuration or log.

Gemini must have an enabled project with available API quota. For production workloads, enable billing or use an appropriately provisioned paid project; a valid key alone cannot bypass a provider `429` quota response.

## Gemini readiness check

1. In **Settings → External services**, choose a supported Gemini model and run **Test Gemini API** while signed in as an administrator.
2. Confirm that PHP cURL can make outbound HTTPS requests to `generativelanguage.googleapis.com:443`.
3. Use a test prompt with no resident or complaint data. The application calls Gemini only from the server; users must explicitly consent before case data is sent to an AI feature.

The application prioritizes `GEMINI_API_KEY` from the server environment. The database setting remains only as a legacy fallback.

## Release verification & Azure CI gate

```powershell
php -l backend/config/database.php
php -l backend/services/GeminiService.php
npm test
php tests/verify_release_package.php <release-dir>
```

The GitHub Actions workflow (`.github/workflows/azure-webapp.yml`) gates Azure App Service deployment (`deploy` depends on `test-and-package`) on:
1. Installing production PHP dependencies (`composer install --no-dev --optimize-autoloader`) and running PHP/JS syntax checks.
2. Importing `database/schema.sql` into disposable MySQL 8.0 (`agap_test`) and upgrading a separate database from the pre-005 schema. The fixtures check that only invitations with a verified complaint link are backfilled.
3. Running `npm test` on PHP 8.3 against disposable MySQL, with preflight checks for the database name and required release columns.
4. Assembling `release/` with runtime code, `vendor/`, `backend/libs/dompdf/`, `frontend/assets/images/` document assets, and `database/schema.sql` + `database/migrations/`, while excluding `storage/` (preserving the Azure Files mount at `/home/site/wwwroot/storage`), `database/backups/`, `database/seeds/`, `database/seeders/`, `.env` / `.env.local` / `.env.*.local`, `logs/`, `output/`, `scratch/`, `tests/`, `node_modules/`, `*.pdf`, `*.xlsx`, `*.log`, `*.bak`, `*.tmp`, and `*.gz`.
5. Running `php tests/verify_release_package.php release`, which fails the workflow before deployment if any required runtime file is missing or any prohibited file is present.
6. Checking production database compatibility from the App Service container through authenticated Kudu access. After the schema check passes, the workflow deploys the code and checks the live login page.

Run the integration suite against an isolated local database using the [automated test setup](README.md#automated-tests).

Before go-live, replace all development passwords, remove test accounts, confirm backup/restore works, and conduct an authenticated smoke test of login, dashboard, complaint intake, document generation, and one consented AI request.

## November 26 closure and name protection upgrade

Configure persistent `APP_PII_KEY` and `APP_AUDIT_HMAC_KEY` server secrets before enabling the revision release. Apply migrations `20261126_001` through `004` in order, then run `php backend/cli/pii_backfill_and_rotate.php` with the intended database environment. This also encrypts existing names; schema migration alone does not encrypt old rows. Re-run the backfill after importing plaintext seed data. Verify readable resident names, name searches, duplicate matching, and generated documents before opening access. Keep the encryption key with protected recovery material; changing it without the legacy key prevents decryption. For rotation, configure `APP_PII_KEYS_LEGACY` and use `--rotate` as documented in the CLI utility.

Closure notices migrated without delivery proof remain `Unverified` and cannot time out. Staff can request closure again with a saved supporting record: the transaction cancels the unverified request, sends a new notice, and starts a new response window only after delivery succeeds. Delivery failure rolls back the replacement. Already delivered requests remain protected from duplicate requests.

The staff evidence selector includes saved records belonging to the complaint. Administrative Closure and Dismissal require a selected record; typed text or another complaint's attachment is rejected. The retired `save-complaint.php` endpoint returns HTTP 410; clients must use the current intake/edit flow.

Names in `residents` and `users` are encrypted by the shared PDO statement class for parameterized writes and decrypted for authorized reads, including SQL captions. Name lookup compares decrypted values on the server without a plaintext name index. Raw SQL literals and bulk SQL imports require the backfill. The `/* pii:raw */` marker is reserved for trusted migration/verification code; never derive SQL or this marker from request input. Large directories should be profiled because name lookup scans the name fields.

Name reads use result-column metadata and approved computed person-name captions. Narratives, notes, and audit JSON retain their exact text, even when they contain an encryption-looking prefix. New computed name captions should use an approved alias in `PiiNameStatement::NAME_CAPTIONS`; names copied into a plain-text snapshot must be resolved through the application before insertion. Authentication failures in protected name columns still raise an error.
