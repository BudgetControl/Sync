<?php declare(strict_types=1);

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
