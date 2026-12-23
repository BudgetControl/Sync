<?php
namespace Budgetcontrol\Sync\Service;

use Illuminate\Database\Capsule\Manager as DB;

class SyncService
{
    private EnableBanking $bank;
    private array $categoryKeywords = [];
    private ?CategoryClassifier $categoryClassifier = null;
    private ?bool $tracksOutOfSync = null;
    public function __construct(?EnableBanking $bank = null) { $this->bank = $bank ?? new EnableBanking(); }

    private function encryptionKey(): string
    {
        $key = base64_decode((string) env('SYNC_ENCRYPTION_KEY', ''), true);
        if ($key === false || strlen($key) !== 32) throw new \RuntimeException('Sync encryption key is not configured', 503);
        return $key;
    }

    private function encrypt(string $value): string
    {
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($value, 'aes-256-gcm', $this->encryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) throw new \RuntimeException('Unable to save bank connection', 503);
        return base64_encode($iv . $tag . $cipher);
    }

    public function banks(): array
    {
        $data = $this->bank->request('GET', '/aspsps', ['country' => 'IT', 'service' => 'AIS']);
        return ['banks' => array_values(array_map(fn($bank) => ['name' => $bank['name'], 'country' => $bank['country'], 'maximum_consent_validity' => $bank['maximum_consent_validity'] ?? null],
            array_filter($data['aspsps'] ?? [], fn($bank) => isset($bank['name']) && preg_match('/credem|credito emiliano|bbva|revolut/i', $bank['name']))))];
    }

    public function start(array $context, array $input): array
    {
        $name = $input['bank'] ?? '';
        $available = $this->banks()['banks'];
        $selected = null;
        foreach ($available as $bank) if ($bank['name'] === $name) $selected = $bank;
        if (!is_string($name) || !$selected) throw new \InvalidArgumentException('Select a supported bank', 422);
        $maximum = (int) ($selected['maximum_consent_validity'] ?? 0);
        $duration = $maximum > 0 ? min(90 * 86400, $maximum) : 90 * 86400;
        $redirect = (string) env('ENABLE_BANKING_REDIRECT_URL', '');
        if (!filter_var($redirect, FILTER_VALIDATE_URL) || parse_url($redirect, PHP_URL_SCHEME) !== 'https') throw new \RuntimeException('Bank callback URL is not configured', 503);
        $state = bin2hex(random_bytes(32));
        $result = $this->bank->request('POST', '/auth', [
            'access' => ['valid_until' => gmdate('Y-m-d\\TH:i:s\\Z', time() + $duration)],
            'aspsp' => ['name' => $name, 'country' => 'IT'], 'state' => $state,
            'redirect_url' => $redirect, 'psu_type' => 'personal']);
        if (empty($result['url']) || parse_url($result['url'], PHP_URL_SCHEME) !== 'https') throw new \RuntimeException('Invalid bank authorization URL', 503);
        DB::table('sync_authorizations')->insert(['state_hash' => hash('sha256', $state), 'user_uuid' => $context['user_uuid'],
            'workspace_id' => $context['workspace_id'], 'expires_at' => gmdate('Y-m-d H:i:s', time() + 900)]);
        return ['url' => $result['url']];
    }

    public function complete(array $context, array $input): array
    {
        $state = $input['state'] ?? ''; $code = $input['code'] ?? '';
        if (!is_string($state) || !preg_match('/^[a-f0-9]{64}$/', $state) || !is_string($code) || $code === '' || strlen($code) > 2048) throw new \InvalidArgumentException('Invalid bank authorization', 400);
        // Consume state before exchanging the one-time code to prevent replay.
        $count = DB::table('sync_authorizations')->where('state_hash', hash('sha256', $state))
            ->where('user_uuid', $context['user_uuid'])->where('workspace_id', $context['workspace_id'])
            ->where('expires_at', '>', gmdate('Y-m-d H:i:s'))->delete();
        if ($count !== 1) throw new \InvalidArgumentException('Bank authorization expired; start again', 400);
        $session = $this->bank->request('POST', '/sessions', ['code' => $code]);
        if (empty($session['session_id']) || empty($session['accounts'])) throw new \RuntimeException('No accounts returned by the bank', 503);
        $accounts = [];
        foreach ($session['accounts'] as $account) {
            // Identification hash is stable across authorizations and required for safe deduplication.
            if (empty($account['uid']) || empty($account['identification_hash'])) continue;
            $accounts[] = ['uid' => $account['uid'], 'identification_hash' => $account['identification_hash'],
                'name' => $account['name'] ?? $account['product'] ?? 'Account', 'currency' => $account['currency'] ?? ''];
        }
        if (!$accounts) throw new \RuntimeException('Bank accounts lack a stable identifier', 503);
        $relinked = DB::connection()->transaction(function () use ($context, $session, $accounts) {
            $connectionId = (int) DB::table('sync_connections')->insertGetId(['user_uuid' => $context['user_uuid'], 'workspace_id' => $context['workspace_id'],
                'session_ciphertext' => $this->encrypt($session['session_id']), 'accounts_json' => json_encode($accounts),
                'valid_until' => empty($session['access']['valid_until']) ? null : gmdate('Y-m-d H:i:s', strtotime($session['access']['valid_until'])),
                'created_at' => gmdate('Y-m-d H:i:s')]);
            $relinked = $this->relinkWallets($context, $connectionId, $accounts);
            $this->removeReplacedConnections($context, $connectionId, $accounts);
            return $relinked;
        });
        return ['connected' => true, 'relinked_wallets' => $relinked];
    }

    /** Allows Sync to be deployed before the new schema during a rolling release. */
    private function tracksOutOfSync(): bool
    {
        return $this->tracksOutOfSync ??= DB::schema()->hasColumn('sync_connections', 'out_of_sync_at');
    }

    private function isOutOfSync(object $connection): bool
    {
        return !empty($connection->out_of_sync_at)
            || ($connection->valid_until && strtotime($connection->valid_until . ' UTC') <= time());
    }

    private function previousConnections(array $context, int $connectionId): \Illuminate\Support\Collection
    {
        return DB::table('sync_connections')->where('user_uuid', $context['user_uuid'])
            ->where('workspace_id', $context['workspace_id'])->where('id', '<', $connectionId)->orderByDesc('id')->get();
    }

    /** Moves the wallets of a renewed consent to the new connection, keeping their settings. */
    private function relinkWallets(array $context, int $connectionId, array $accounts): int
    {
        $available = array_column($accounts, null, 'identification_hash');
        $relinked = 0;
        foreach ($this->previousConnections($context, $connectionId) as $previous) {
            foreach (json_decode($previous->accounts_json, true) ?: [] as $old) {
                $account = $available[$old['identification_hash'] ?? ''] ?? null;
                if (!$account || $account['currency'] !== $old['currency']) continue;
                $values = ['connection_id' => $connectionId, 'account_uid' => $account['uid'], 'updated_at' => gmdate('Y-m-d H:i:s')];
                if ($this->tracksOutOfSync()) $values += ['out_of_sync_mail_sent_at' => null, 'out_of_sync_push_sent_at' => null];
                $updated = DB::table('sync_account_settings')->where('connection_id', $previous->id)
                    ->where('account_uid', $old['uid'])->update($values);
                // A bank account feeds one wallet only: the most recent link wins.
                if ($updated) { unset($available[$old['identification_hash']]); $relinked++; }
            }
        }
        return $relinked;
    }

    /** Deletes older connections to the same accounts, unless a wallet still depends on them. */
    private function removeReplacedConnections(array $context, int $connectionId, array $accounts): void
    {
        $hashes = array_column($accounts, 'identification_hash');
        foreach ($this->previousConnections($context, $connectionId) as $previous) {
            $old = array_column(json_decode($previous->accounts_json, true) ?: [], 'identification_hash');
            if (!array_intersect($old, $hashes)) continue;
            // A valid consent that also covers other accounts is still useful.
            if (array_diff($old, $hashes) && !$this->isOutOfSync($previous)) continue;
            if (DB::table('sync_account_settings')->where('connection_id', $previous->id)->exists()) continue;
            DB::table('sync_connections')->where('id', $previous->id)->delete();
        }
    }

    public function connections(array $context): array
    {
        $connections = DB::table('sync_connections')->where('user_uuid', $context['user_uuid'])->where('workspace_id', $context['workspace_id'])->orderBy('id', 'desc')->get();
        [$expired, $active] = $connections->partition(fn($connection) => $this->isOutOfSync($connection));
        $settings = DB::table('sync_account_settings')->where('user_uuid', $context['user_uuid'])
            ->where('workspace_id', $context['workspace_id'])->get(['connection_id', 'account_id']);
        $linkedTo = fn($group) => $settings->whereIn('connection_id', $group->pluck('id')->all())
            ->pluck('account_id')->map(fn($id) => (int) $id)->unique()->values()->all();
        $outOfSync = DB::table('wallets')->where('workspace_id', $context['workspace_id'])->whereIn('id', $linkedTo($expired))
            ->whereNull('deleted_at')->where('archived', false)->orderBy('name')->get(['id', 'name']);
        return ['wallet_ids' => $linkedTo($active),
            'out_of_sync_wallets' => $outOfSync->map(fn($wallet) => ['id' => (int) $wallet->id, 'name' => $wallet->name])->all(),
            'connections' => $active->map(function ($connection) {
            $accounts = json_decode($connection->accounts_json, true) ?: [];
            return ['id' => $connection->id, 'valid_until' => $connection->valid_until,
                'accounts' => array_map(fn($a) => ['uid' => $a['uid'], 'name' => $a['name'], 'currency' => $a['currency']], $accounts)];
        })->values()->all()];
    }

    public function sync(array $context, array $input): array
    {
        $walletId = filter_var($input['account_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($walletId === false) throw new \InvalidArgumentException('Select a wallet', 422);
        if (!isset($input['connection_id'])) {
            $setting = DB::table('sync_account_settings')->where('user_uuid', $context['user_uuid'])
                ->where('workspace_id', $context['workspace_id'])->where('account_id', $walletId)->first();
            if (!$setting) throw new \InvalidArgumentException('Wallet synchronization is not configured', 404);
            $input = (array) $setting;
        }
        $locked = false;
        if (DB::connection()->getDriverName() === 'pgsql') {
            $value = DB::selectOne('SELECT pg_try_advisory_lock(193687, ?) AS locked', [$walletId])->locked;
            $locked = in_array($value, [true, 1, '1', 't'], true);
            if (!$locked) throw new \RuntimeException('A synchronization is already running for this wallet', 409);
        }
        try {
            $result = $this->syncAccount($context, $input);
            $this->markInSync($context, (int) $input['connection_id'], $walletId);
            return $result;
        } catch (BankOutOfSyncException $e) {
            if ($this->tracksOutOfSync()) DB::table('sync_connections')->where('id', $input['connection_id'])
                ->where('user_uuid', $context['user_uuid'])->where('workspace_id', $context['workspace_id'])
                ->whereNull('out_of_sync_at')->update(['out_of_sync_at' => gmdate('Y-m-d H:i:s')]);
            throw $e;
        } finally {
            if ($locked) DB::selectOne('SELECT pg_advisory_unlock(193687, ?)', [$walletId]);
        }
    }

    private function markInSync(array $context, int $connectionId, int $walletId): void
    {
        if (!$this->tracksOutOfSync()) return;
        DB::table('sync_connections')->where('id', $connectionId)->whereNotNull('out_of_sync_at')->update(['out_of_sync_at' => null]);
        DB::table('sync_account_settings')->where('workspace_id', $context['workspace_id'])->where('account_id', $walletId)
            ->update(['out_of_sync_mail_sent_at' => null, 'out_of_sync_push_sent_at' => null]);
    }

    private function syncAccount(array $context, array $input): array
    {
        $connection = DB::table('sync_connections')->where('user_uuid', $context['user_uuid'])->where('workspace_id', $context['workspace_id'])->where('id', $input['connection_id'] ?? 0)->first();
        if (!$connection) throw new \InvalidArgumentException('Connection not found', 404);
        if ($connection->valid_until && strtotime($connection->valid_until . ' UTC') <= time()) throw new BankOutOfSyncException();
        $accounts = json_decode($connection->accounts_json, true) ?: [];
        $account = null;
        foreach ($accounts as $candidate) if ($candidate['uid'] === ($input['account_uid'] ?? null)) $account = $candidate;
        if (!$account) throw new \InvalidArgumentException('Account not found', 404);
        $input['income_category_id'] = $input['income_category_id'] ?? $input['category_id'] ?? null;
        foreach (['account_id', 'category_id', 'income_category_id', 'currency_id', 'payment_type'] as $field) {
            if (filter_var($input[$field] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) throw new \InvalidArgumentException('Select all expense settings', 422);
        }
        $selectedCurrency = DB::table('currencies')->where('id', (int) $input['currency_id'])->value('label');
        if (!$selectedCurrency || strtoupper($selectedCurrency) !== strtoupper($account['currency'])) throw new \InvalidArgumentException('Select the bank account currency', 422);
        $walletCurrency = DB::table('wallets')->where('id', (int) $input['account_id'])->where('workspace_id', $context['workspace_id'])->whereNull('deleted_at')->value('currency');
        if ($walletCurrency === null || ((string) $walletCurrency !== (string) $input['currency_id'] && strtoupper((string) $walletCurrency) !== strtoupper($selectedCurrency))) throw new \InvalidArgumentException('Select a wallet in the bank account currency', 422);
        $from = $input['date_from'] ?? '';
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        if (!$date || $date->format('Y-m-d') !== $from || $from > gmdate('Y-m-d')) throw new \InvalidArgumentException('Select a valid starting date', 422);
        foreach (['category_id', 'income_category_id'] as $field) {
            if (!DB::table('sub_categories')->where('id', (int) $input[$field])->whereNull('deleted_at')->exists()) {
                throw new \InvalidArgumentException('Select a valid category', 422);
            }
        }
        DB::connection()->transaction(function () use ($context, $input, $connection, $account, $accounts, $from) {
        $this->prepareWalletBalanceMode((int) $context['workspace_id'], (int) $connection->id, $account['uid'], (int) $input['account_id']);
        $other = DB::table('sync_account_settings')->where('workspace_id', $context['workspace_id'])
            ->where('account_id', $input['account_id'])
            ->where(function ($q) use ($connection, $account) {
                $q->where('connection_id', '!=', $connection->id)->orWhere('account_uid', '!=', $account['uid']);
            })->first();
        if ($other) {
            $oldConnection = DB::table('sync_connections')->where('id', $other->connection_id)
                ->where('user_uuid', $context['user_uuid'])->where('workspace_id', $context['workspace_id'])->first();
            $oldAccounts = $oldConnection ? (json_decode($oldConnection->accounts_json, true) ?: []) : [];
            $sameAccount = false;
            foreach ($oldAccounts as $oldAccount) {
                if (($oldAccount['uid'] ?? null) === $other->account_uid
                    && ($oldAccount['identification_hash'] ?? null) === $account['identification_hash']) $sameAccount = true;
            }
            if (!$sameAccount) throw new \InvalidArgumentException('Wallet is already linked to another bank account', 409);
            DB::table('sync_account_settings')->where('id', $other->id)->delete();
        }
        DB::table('sync_account_settings')->updateOrInsert(
            ['connection_id' => $connection->id, 'account_uid' => $account['uid']],
            ['user_uuid' => $context['user_uuid'], 'workspace_id' => $context['workspace_id'],
             'account_id' => (int) $input['account_id'], 'category_id' => (int) $input['category_id'],
             'income_category_id' => (int) $input['income_category_id'], 'currency_id' => (int) $input['currency_id'],
             'payment_type' => (int) $input['payment_type'], 'date_from' => $from, 'updated_at' => gmdate('Y-m-d H:i:s')]
        );
        $this->removeReplacedConnections($context, (int) $connection->id, $accounts);
        });
        $params = ['date_from' => $from, 'transaction_status' => 'BOOK'];
        $key = null; $seenKeys = []; $imported = 0; $duplicates = 0; $skipped = 0;
        do {
            $query = $params;
            if ($key !== null) $query['continuation_key'] = $key;
            $page = $this->bank->request('GET', '/accounts/' . rawurlencode($account['uid']) . '/transactions', $query);
            foreach (($page['transactions'] ?? []) as $tx) {
                $direction = $tx['credit_debit_indicator'] ?? '';
                if (($tx['status'] ?? '') !== 'BOOK' || !in_array($direction, ['DBIT', 'CRDT'], true)) continue;
                $reference = $tx['entry_reference'] ?? '';
                $amount = $tx['transaction_amount']['amount'] ?? '';
                $currency = $tx['transaction_amount']['currency'] ?? '';
                $booking = $tx['booking_date'] ?? '';
                if (!$reference || !is_numeric($amount) || (float)$amount == 0 || !$booking || !$account['currency'] || $currency !== $account['currency']) { $skipped++; continue; }
                $sourceHash = hash('sha256', json_encode(['enablebanking', $account['identification_hash'], (string) $reference]));
                $bankNote = trim(implode(' ', array_filter($tx['remittance_information'] ?? [])));
                if ($bankNote === '') {
                    $counterparty = $direction === 'CRDT' ? 'debtor' : 'creditor';
                    $bankNote = trim((string) ($tx[$counterparty]['name'] ?? ''));
                }
                $note = $bankNote !== '' ? $bankNote : ($tx['creditor']['name'] ?? $tx['debtor']['name'] ?? $tx['bank_transaction_code']['description'] ?? 'Bank transaction');
                $defaultCategory = (int) $input[$direction === 'CRDT' ? 'income_category_id' : 'category_id'];
                $category = $this->recognizeCategory($context['workspace_id'], $note, $direction, $defaultCategory);
                $expense = ['source_hash' => $sourceHash, 'date_time' => $booking . ' 12:00:00', 'amount' => ($direction === 'DBIT' ? '-' : '') . ltrim((string)$amount, '-+'),
                    'note' => mb_substr($note, 0, 255), 'bank_note' => $bankNote === '' ? null : mb_substr($bankNote, 0, 255),
                    'account_id' => (int)$input['account_id'], 'category_id' => $category,
                    'currency_id' => (int)$input['currency_id'], 'payment_type' => (int)$input['payment_type']];
                $result = $this->importExpense($context['workspace_id'], $expense);
                if ($result === 'created') $imported++; else $duplicates++;
            }
            $key = $page['continuation_key'] ?? null;
            if ($key !== null && (isset($seenKeys[$key]) || count($seenKeys) >= 500)) throw new \RuntimeException('Bank pagination could not be completed', 503);
            if ($key !== null) $seenKeys[$key] = true;
        } while ($key !== null);
        $balance_updated = $this->alignBalance($context, $account, (int) $input['account_id']);
        return compact('imported', 'duplicates', 'skipped', 'balance_updated');
    }

    private function recognizeCategory(int $workspaceId, string $note, string $direction, int $fallback): int
    {
        // Learn only from manually created entries; never amplify guesses made by sync itself.
        $cacheKey = $workspaceId . ':' . $direction;
        if (!isset($this->categoryKeywords[$cacheKey])) $this->categoryKeywords[$cacheKey] = DB::table('entries_keywords as k')
            ->join('entries as e', 'e.id', '=', 'k.entry_id')
            ->leftJoin('sync_imported_expenses as imported', function ($join) {
                $join->on('imported.entry_uuid', '=', 'e.uuid')->on('imported.workspace_id', '=', 'e.workspace_id');
            })
            ->where('e.workspace_id', $workspaceId)->where('e.type', $direction === 'CRDT' ? 'incoming' : 'expenses')
            ->whereNull('e.deleted_at')->whereNull('imported.entry_uuid')
            ->orderByDesc('e.id')->limit(1000)->get(['k.keyword', 'e.category_id']);
        $matches = []; $longest = 0;
        foreach ($this->categoryKeywords[$cacheKey] as $keyword) {
            $phrase = trim((string) $keyword->keyword);
            $length = mb_strlen($phrase);
            if ($length < 5 || !preg_match('/(?<![\pL\pN])' . preg_quote($phrase, '/') . '(?![\pL\pN])/iu', $note)) continue;
            if ($length > $longest) { $matches = []; $longest = $length; }
            if ($length === $longest) $matches[(int) $keyword->category_id] = true;
        }
        if (count($matches) === 1) {
            return (int) array_key_first($matches);
        }

        $type = $direction === 'CRDT' ? 'incoming' : 'expenses';
        return ($this->categoryClassifier ??= new CategoryClassifier())->classify($note, $type) ?? $fallback;
    }

    private function prepareWalletBalanceMode(int $workspaceId, int $connectionId, string $accountUid, int $walletId): void
    {
        // Allows Sync to be deployed before the new schema during a rolling release.
        if (!DB::schema()->hasColumn('wallets', 'opening_balance')) return;
        $previous = DB::table('sync_account_settings')->where('workspace_id', $workspaceId)
            ->where('connection_id', $connectionId)->where('account_uid', $accountUid)->lockForUpdate()->first();
        DB::table('wallets')->where('workspace_id', $workspaceId)
            ->whereIn('id', array_filter([$walletId, $previous->account_id ?? null]))->orderBy('id')->lockForUpdate()->get();

        $linked = DB::table('sync_account_settings')->where('workspace_id', $workspaceId)->where('account_id', $walletId)->exists();
        if (!$linked) {
            // Until the first bank snapshot arrives, retain the last calculated manual balance.
            $balance = DB::table('aggregated_balances')->where('id', $walletId)->where('workspace_id', $workspaceId)->value('balance');
            DB::table('wallets')->where('id', $walletId)->where('workspace_id', $workspaceId)->update(['balance' => $balance]);
        }

        if ($previous && (int) $previous->account_id !== $walletId
            && !DB::table('sync_account_settings')->where('workspace_id', $workspaceId)
                ->where('account_id', $previous->account_id)->where('id', '!=', $previous->id)->exists()) {
            // Reassigning a bank account makes the old wallet manual again. Its last
            // bank snapshot becomes the reference, without losing partial import history.
            DB::update("UPDATE wallets SET opening_balance = balance - (
                SELECT COALESCE(SUM(CAST(e.amount AS DECIMAL(20,2))), 0) FROM entries e
                WHERE e.account_id = wallets.id AND e.workspace_id = wallets.workspace_id
                AND e.confirmed = true AND e.planned = false AND e.deleted_at IS NULL
                AND e.type IN ('incoming', 'expenses', 'transfer', 'debit'))
                WHERE id = ? AND workspace_id = ?", [$previous->account_id, $workspaceId]);
        }
    }

    private function alignBalance(array $context, array $account, int $walletId): bool
    {
        $result = $this->bank->request('GET', '/accounts/' . rawurlencode($account['uid']) . '/balances');
        // A booked balance's reference_date is the last booking date, not the snapshot
        // time: it legitimately lags behind today (weekends, holidays, no recent activity).
        // The bank value is authoritative, so accept recent snapshots and let them overwrite
        // the wallet even when different; only clearly old snapshots are rejected as stale.
        $oldestAccepted = gmdate('Y-m-d', time() - 7 * 86400);
        $selected = null;
        foreach (['ITBD', 'CLBD', 'ITAV', 'CLAV'] as $type) {
            foreach ($result['balances'] ?? [] as $balance) {
                $amount = $balance['balance_amount']['amount'] ?? '';
                $currency = $balance['balance_amount']['currency'] ?? '';
                if (($balance['balance_type'] ?? '') === $type && $currency === $account['currency']
                    && is_string($amount) && preg_match('/^-?\d+(?:\.\d{1,2})?$/', $amount)
                    && (empty($balance['reference_date']) || $balance['reference_date'] >= $oldestAccepted)) {
                    $selected = $amount;
                    break 2;
                }
            }
        }
        if ($selected === null) {
            // Log only balance metadata to diagnose provider differences without exposing amounts or account data.
            $metadata = array_map(fn($balance) => [
                'type' => $balance['balance_type'] ?? null,
                'reference_date' => $balance['reference_date'] ?? null,
                'currency_matches' => ($balance['balance_amount']['currency'] ?? '') === $account['currency'],
                'amount_is_string' => is_string($balance['balance_amount']['amount'] ?? null),
            ], $result['balances'] ?? []);
            error_log('Bank balance unavailable: ' . json_encode($metadata));
            return false;
        }
        $updated = DB::table('wallets')->where('id', $walletId)->where('workspace_id', $context['workspace_id'])
            ->whereNull('deleted_at')->update(['balance' => $selected]);
        if (!$updated) throw new \RuntimeException('Unable to update wallet balance', 503);
        return true;
    }

    public function runScheduled(): array
    {
        $results = ['processed' => 0, 'failed' => 0, 'out_of_sync' => 0, 'workspace_ids' => []];
        foreach (DB::table('sync_account_settings')->orderBy('id')->get() as $setting) {
            $results['workspace_ids'][(int) $setting->workspace_id] = (int) $setting->workspace_id;
            try {
                $sync = $this->sync(['user_uuid' => $setting->user_uuid, 'workspace_id' => $setting->workspace_id], (array) $setting);
                if ($sync['balance_updated']) $results['processed']++;
                else {
                    $results['failed']++;
                    error_log('Scheduled sync could not align balance for setting ' . (int) $setting->id);
                }
            } catch (BankOutOfSyncException $e) {
                // Waiting for the user to reconnect is not a job failure; CommandJobs notifies them.
                $results['out_of_sync']++;
            } catch (\Throwable $e) {
                $results['failed']++;
                error_log('Scheduled sync failed for setting ' . (int) $setting->id . ': ' . get_class($e));
            }
        }
        $results['workspace_ids'] = array_values($results['workspace_ids']);
        return $results;
    }

    protected function importExpense(int $workspaceId, array $expense): string
    {
        $base = rtrim((string) env('ENTRY_API_BASE_URL', ''), '/');
        $secret = (string) env('ENTRY_SYNC_SECRET', '');
        if (!$base || !$secret) throw new \RuntimeException('Entries integration is not configured', 503);
        $curl = curl_init($base . '/' . $workspaceId . '/sync-expense');
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Sync-Secret: ' . $secret], CURLOPT_POSTFIELDS => json_encode($expense)]);
        $result = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
        if ($result === false || !in_array($status, [200, 201], true)) throw new \RuntimeException('Expense import failed; retry synchronization', 503);
        $body = json_decode($result, true);
        if (!in_array($body['status'] ?? '', ['created', 'duplicate'], true)) throw new \RuntimeException('Invalid expense import response', 503);
        return $body['status'];
    }
}
