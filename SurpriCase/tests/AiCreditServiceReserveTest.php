<?php

declare(strict_types=1);

use App\Service\AiCreditService;
use App\Service\Database;

require dirname(__DIR__).'/vendor/autoload.php';

final class AiCreditReserveTestPdo extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = preg_replace('/^INSERT IGNORE INTO/i', 'INSERT OR IGNORE INTO', $query) ?? $query;
        return parent::prepare($query, $options);
    }
}

function expect(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "PDO SQLite est requis pour ce test.\n");
    exit(2);
}

$pdo = new AiCreditReserveTestPdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE ai_credit_accounts (user_id INTEGER PRIMARY KEY, balance_cents INTEGER NOT NULL)');
$pdo->exec('CREATE TABLE ai_credit_transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    calendar_id INTEGER NOT NULL,
    amount_cents INTEGER NOT NULL,
    event_type TEXT NOT NULL,
    feature TEXT NOT NULL,
    UNIQUE (user_id, calendar_id, event_type, feature)
)');
$pdo->exec('INSERT INTO ai_credit_accounts (user_id, balance_cents) VALUES (6, 5000)');

$databaseReflection = new ReflectionClass(Database::class);
$database = $databaseReflection->newInstanceWithoutConstructor();
$pdoProperty = $databaseReflection->getProperty('pdo');
$pdoProperty->setValue($database, $pdo);
$credits = new AiCreditService($database);

foreach (['case_correction' => 100, 'case_image' => 1500] as $feature => $charge) {
    expect($credits->reserve(6, $charge, $feature, 6), "La première réservation de $feature devrait réussir.");
    $balanceAfterFirstReservation = (int) $pdo->query('SELECT balance_cents FROM ai_credit_accounts WHERE user_id = 6')->fetchColumn();
    expect($credits->reserve(6, $charge, $feature, 6), "La réservation répétée de $feature devrait réutiliser la ligne existante.");
    $balanceAfterSecondReservation = (int) $pdo->query('SELECT balance_cents FROM ai_credit_accounts WHERE user_id = 6')->fetchColumn();
    expect($balanceAfterSecondReservation === $balanceAfterFirstReservation, "La réservation répétée de $feature ne doit pas débiter une seconde fois.");

    $count = $pdo->prepare("SELECT COUNT(*) FROM ai_credit_transactions WHERE user_id = 6 AND calendar_id = 6 AND event_type = 'usage' AND feature = ?");
    $count->execute([$feature]);
    expect((int) $count->fetchColumn() === 1, "Une seule ligne de réservation $feature doit exister.");
}

echo "OK : reserve() réutilise les réservations case_correction et case_image sans exception, débit supplémentaire ou doublon.\n";
