<?php declare(strict_types=1);

use Budgetcontrol\Sync\Service\EnableBanking;
use Budgetcontrol\Sync\Service\SyncService;
use Illuminate\Database\Capsule\Manager as DB;
use Phinx\Db\Adapter\SQLiteAdapter;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

require_once __DIR__ . '/../vendor/autoload.php';
require_once (getenv('BUDGETCONTROL_BALANCE_MIGRATION') ?: __DIR__ . '/../vendor/budgetcontrol/schema-registry-service/resources/migrations/20261221000000_calculate_manual_wallet_balances.php');

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletBalanceModeTest extends TestCase
{
    protected function setUp(): void
    {
        $db = new DB();
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->setAsGlobal();
        $db->bootEloquent();
        $pdo = DB::connection()->getPdo();
        $pdo->exec('CREATE TABLE wallets (id INTEGER PRIMARY KEY, workspace_id INTEGER, balance DECIMAL(20,2))');
        $pdo->exec('CREATE TABLE sync_account_settings (id INTEGER PRIMARY KEY, connection_id INTEGER, account_uid TEXT, account_id INTEGER, workspace_id INTEGER)');
        $pdo->exec('CREATE TABLE entries (id INTEGER PRIMARY KEY, workspace_id INTEGER, account_id INTEGER, amount DECIMAL(20,2), type TEXT, confirmed BOOLEAN DEFAULT true, planned BOOLEAN DEFAULT false, deleted_at TEXT)');
        $pdo->exec('CREATE VIEW aggregated_balances AS SELECT * FROM wallets');
        $migration = new CalculateManualWalletBalances('test', 20261221000000, null, new NullOutput());
        $migration->setAdapter(new SQLiteAdapter(['adapter' => 'sqlite', 'connection' => $pdo, 'name' => ':memory:'], null, new NullOutput()));
        $migration->up();
        $pdo->exec('INSERT INTO wallets (id,workspace_id,balance,opening_balance) VALUES (1,1,800,500),(2,1,888,200)');
        $pdo->exec("INSERT INTO entries (workspace_id,account_id,amount,type) VALUES (1,1,-100,'expenses')");
    }

    public function testFirstLinkRetainsTheCalculatedBalanceUntilABankSnapshotArrives(): void
    {
        $this->link(1);
        self::assertSame(400.0, $this->balance(1));
        DB::table('entries')->update(['amount' => -150]);
        self::assertSame(400.0, $this->balance(1));
        DB::table('wallets')->where('id', 1)->update(['balance' => 450]);
        $this->link(1);
        self::assertSame(450.0, $this->balance(1));
    }

    public function testReassignmentPreservesTheOldSnapshotAsAManualReference(): void
    {
        DB::table('sync_account_settings')->insert(['connection_id' => 10, 'account_uid' => 'account', 'account_id' => 1, 'workspace_id' => 1]);
        $this->link(2);
        self::assertSame(800.0, $this->balance(1));
        self::assertSame(200.0, $this->balance(2));
        DB::table('entries')->update(['amount' => -150]);
        self::assertSame(750.0, $this->balance(1));
        self::assertSame(200.0, $this->balance(2));
    }

    public function testSyncOverwritesALinkedWalletWithTheAuthoritativeBankBalance(): void
    {
        $pdo = DB::connection()->getPdo();
        // Wallet 1 is already inserted with balance 800 (different from the bank's 0.17).
        $pdo->exec('ALTER TABLE wallets ADD COLUMN currency TEXT');
        $pdo->exec('ALTER TABLE wallets ADD COLUMN deleted_at TEXT');
        $pdo->exec('UPDATE wallets SET currency = \'2\' WHERE id = 1');
        foreach (['user_uuid TEXT', 'category_id INTEGER', 'income_category_id INTEGER', 'currency_id INTEGER', 'payment_type INTEGER', 'date_from TEXT', 'updated_at TEXT'] as $column) {
            $pdo->exec('ALTER TABLE sync_account_settings ADD COLUMN ' . $column);
        }
        $pdo->exec('CREATE TABLE sync_connections (id INTEGER PRIMARY KEY, user_uuid TEXT, workspace_id INTEGER, session_ciphertext TEXT, accounts_json TEXT, valid_until TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE currencies (id INTEGER PRIMARY KEY, label TEXT)');
        $pdo->exec('CREATE TABLE sub_categories (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $pdo->exec("INSERT INTO currencies (id,label) VALUES (2,'EUR')");
        $pdo->exec('INSERT INTO sub_categories (id) VALUES (1),(2)');
        $pdo->exec("INSERT INTO sync_connections (id,user_uuid,workspace_id,accounts_json) VALUES (10,'user-1',1,'[{\"uid\":\"account-1\",\"identification_hash\":\"stable\",\"name\":\"BBVA\",\"currency\":\"EUR\"}]')");
        $pdo->exec("INSERT INTO sync_account_settings (connection_id,account_uid,user_uuid,workspace_id,account_id,category_id,income_category_id,currency_id,payment_type,date_from) VALUES (10,'account-1','user-1',1,1,1,2,2,1,'2026-01-01')");

        // A booked balance dated yesterday: reference_date lags today, but the value is authoritative.
        $bank = new class extends EnableBanking {
            public array $balances = [['balance_type' => 'ITBD', 'reference_date' => 'yesterday', 'balance_amount' => ['amount' => '0.17', 'currency' => 'EUR']]];
            public function request(string $method, string $path, array $data = []): array
            {
                if (str_ends_with($path, '/balances')) return ['balances' => $this->balances];
                if (str_ends_with($path, '/transactions')) return ['transactions' => []];
                throw new \RuntimeException('Unexpected provider request: ' . $path);
            }
        };
        $bank->balances[0]['reference_date'] = gmdate('Y-m-d', time() - 86400);
        $service = new class($bank) extends SyncService {
            protected function importExpense(int $workspaceId, array $expense): string { return 'duplicate'; }
        };
        $context = ['user_uuid' => 'user-1', 'workspace_id' => 1];

        self::assertSame(800.0, $this->balance(1));
        $result = $service->sync($context, ['account_id' => 1]);
        self::assertTrue($result['balance_updated']);
        self::assertSame(0.17, $this->balance(1));
        self::assertSame(0.17, (float) DB::table('wallets')->where('id', 1)->value('balance'));

        // A clearly stale snapshot must still not overwrite the wallet.
        // Silence the provider-metadata error_log so it does not pollute the PHPUnit process output.
        ini_set('error_log', '/dev/null');
        $bank->balances[0]['reference_date'] = '2020-01-01';
        $bank->balances[0]['balance_amount']['amount'] = '3.50';
        $stale = $service->sync($context, ['account_id' => 1]);
        self::assertFalse($stale['balance_updated']);
        self::assertSame(0.17, $this->balance(1));
    }

    private function link(int $walletId): void
    {
        DB::transaction(function () use ($walletId): void {
            $reflection = new ReflectionClass(SyncService::class);
            $reflection->getMethod('prepareWalletBalanceMode')->invoke($reflection->newInstanceWithoutConstructor(), 1, 10, 'account', $walletId);
            DB::table('sync_account_settings')->updateOrInsert(['connection_id' => 10, 'account_uid' => 'account'], ['account_id' => $walletId, 'workspace_id' => 1]);
        });
    }

    private function balance(int $id): float
    {
        return (float) DB::table('aggregated_balances')->where('id', $id)->value('balance');
    }
}
