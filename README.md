# BudgetControl Sync

Prototype for manual, read-only Enable Banking expense synchronization. The Gateway authenticates the caller and forwards trusted identity and workspace context. This service allows only `marco.defelice890@gmail.com` and owns the provider integration, authorization flow and connection records. Entries owns expense creation and atomic duplicate detection.

## Setup

When deploying calculated manual wallet balances, install Schema Registry
migration `20261221000000_calculate_manual_wallet_balances` first. Linked wallets
continue to use the provider snapshot in `wallets.balance`. Sync locks affected
wallets when changing a link: a newly linked wallet keeps its last calculated
manual balance until a fresh snapshot is available, and a wallet losing its link
keeps its last bank snapshot as its manual reference. These changes do not alter
provider balance selection or duplicate detection. The handoff is skipped on the
old schema to allow Sync to be deployed during the transition.

1. Install PHP 8.3–8.5, Composer dependencies, the cURL and OpenSSL extensions, and configure the shared PostgreSQL database. Copy `.env.example` to `.env`.
2. Register an Enable Banking application for personal use, whitelist the bank accounts as required by the provider, and register the HTTPS callback `https://<app-host>/app/settings/open-banking`. Configure its application ID and mount its private key outside the repository. Set `ENABLE_BANKING_REDIRECT_URL` to exactly the registered URL.
3. Generate a random 32-byte key, encode it with base64 and set `SYNC_ENCRYPTION_KEY`. Keep it stable and secret. Set `SECRET_KEY` to the Gateway `API_SECRET`. Set `ENTRY_API_BASE_URL` and an independent `ENTRY_SYNC_SECRET`; configure the same value as `SYNC_API_SECRET` in Entries. Keep Sync and Entries on an internal network.
4. After the Schema Registry change has been released and the Composer dependency updated, run `vendor/bin/phinx migrate` against the same database used by Entries. The service uses the shared `ms_migrations` history. The schema registry migration creates `sync_imported_expenses`, which Entries writes atomically with an expense. Install a schema registry version containing `20261116000000_create_sync_tables.php` before running migrations. Deploy Entries, Sync, Gateway and PWA changes together.
5. Configure `SYNC_API_BASE_URL` in Gateway and `VUE_APP_SUPPORT_EMAIL` in the PWA. Connect a bank in the wallet screen, choose the account and expense settings, and start a manual sync.

Booked debits and credits with a stable `entry_reference`, account identification hash and matching currency are imported. Transactions missing these fields are counted as skipped. The categories chosen during manual setup are fallbacks. Sync first honours a unique keyword from a manually created entry, then uses `byjg/text-classifier` to compare the transaction description with the active subcategories of the same type. Common Italian forms such as `ristorante` and `ristoranti` are normalised to the restaurants category; uncertain or unknown text keeps the fallback. Imported entries get the `sync` label; editing an entry removes the label, while its permanent import marker prevents reimport or overwrite. Historical manually imported entries are not automatically matched.

When a user changes the category of a bank import, Entries uses that correction for new transactions in the same workspace and direction with the same or a very similar original bank note. A learned match takes priority over the category suggested by Sync. Generic notes and conflicting matches keep the Sync suggestion. Entries stores a signature keyed with its existing `APP_KEY`, so dates, reference numbers and later edits to the visible note do not affect the learned association. Existing imports can recover the original description on their first edit while they still have the `sync` label, or when the provider sends them again. Apply the Schema Registry migration `20261204000000_add_bank_category_memory.php` before deploying Entries and Sync.

Manual sync saves validated account settings before importing transactions for the CommandJobs `bank:sync` command. The association remains saved even if the bank balance cannot be aligned. CommandJobs calls the internal `/internal/scheduled-sync` route with both `X-API-SECRET` and the independent `X-Sync-Job-Secret`, matching `SECRET_KEY` and `SYNC_JOB_SECRET` respectively. Configure the same job secret in both services. Install and apply the Schema Registry migration `20261116010000_create_sync_account_settings.php` before deploying these changes.

After importing transactions, Sync aligns the wallet to the bank's current booked balance (interim booked preferred, then current closing booked). When neither is available, an interim or closing available balance is used instead; available balances can include pending activity. If no usable balance is returned, manual sync reports `balance_updated: false` and the PWA warns the user; the scheduled job reports a failure so the missing alignment is visible. The association and imported entries remain saved, and the final alignment leaves the wallet balance unchanged. The log records balance types, reference dates, currency match and amount format, without account details or amounts. The balance represents the bank snapshot at the last successful sync; it is not a real-time feed. Only one bank account can be mapped to a wallet. Existing bank connections are scoped to the user and workspace. Consent expiry requires a new connection (see below). American Express is not supported by this integration.

### Wallets out of sync

A wallet is out of sync when its connection has passed `valid_until`, or when the provider returns one of its session errors (closed, expired, revoked or unknown session), recorded in `sync_connections.out_of_sync_at`. Other authorization errors are treated as service failures, because they can depend on the application credentials. `connections` returns only usable connections and `wallet_ids`; wallets to reconnect are listed in `out_of_sync_wallets`. The scheduled route counts them in `out_of_sync` rather than `failed`, and CommandJobs `bank:sync` sends one email and one push per interruption.

When the user authorizes the bank again, wallets linked to the same account (matched by `identification_hash` and currency) move to the new connection with their settings, and the replaced connection is deleted. Accounts without a previous link still need a manual sync. Apply the Schema Registry migration `20261223000000_track_out_of_sync_wallets.php` first; without it Sync only recognizes expiry by date.

No provider credentials, tokens, authorization codes, transaction payloads or sensitive request headers should be logged. Back up the database and encryption key together. Do not expose the service directly to the Internet. Enable Banking credentials and approved account access are required for a live run.

## Checks

Run `php Test/ManualSyncCheck.php` for eligibility, authorization replay, pagination and sync mapping checks. In Entries, run `php test/Integration/SyncExpenseCheck.php` for duplicate handling and transaction rollback. By default the Sync check uses SQLite; the GitHub Actions workflow runs it against an isolated PostgreSQL service. The checks use simulated bank responses; a real provider connection requires the registered application and whitelisted accounts.

## GitHub Actions

Pull requests to `main` and `develop` run the Sync checks against PostgreSQL. A push to `main` (or a manual production deployment) runs the same checks before deploying to the `prod` environment. A push to `develop` or a manual development deployment uses the `dev` environment and the same checks. Configure its `SFTP_USER`, `SFTP_HOST`, `SFTP_PORT`, `SFTP_PATH`, `SFTP_PASSWORD` and/or `SSH_PRIVATE_KEY` secrets for the Sync installation and ensure the host already has the `budgetcontrol-ms-sync` container and its private runtime configuration.

Version tags matching `v*.*.*`, or a manual run, build and push `${DOCKER_USERNAME}/sync:<ref>` using the `docker-prod` environment and its `DOCKER_USERNAME` and `DOCKER_PASSWORD` secrets. A manually triggered image build requires an explicit Docker image tag. All image builds run the same PostgreSQL checks first. The production workflow does not run database migrations; release the Schema Registry and migrate PostgreSQL separately before deploying code that depends on the new tables.
