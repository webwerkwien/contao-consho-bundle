<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use PHPUnit\Framework\TestCase;

/**
 * Within a transaction nothing is read before the order is locked.
 *
 * With REPEATABLE READ, MariaDB's default, the first plain read of a
 * transaction fixes what all later ones see. Read before the lock, the second
 * of two requests waits, gets the lock and still sees the state before the
 * first — a delivery not reported yet, a refund still open. SQLite cannot
 * show that, so the sources are read.
 */
final class OrderLockComesFirstTest extends TestCase
{
    public function testVorDerSperreWirdInDerTransaktionNichtsGelesen(): void
    {
        $checked = 0;
        $early = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = (string) file_get_contents((string) $file);

            foreach (self::beforeLocks($source) as $before) {
                ++$checked;

                if (str_contains($before, '->fetch')) {
                    $early[] = basename((string) $file).': '.trim($before);
                }
            }
        }

        self::assertGreaterThan(15, $checked);
        self::assertSame([], $early);
    }

    public function testErkenntDieFalscheReihenfolge(): void
    {
        $lock = '$this->orders->lockOrder($id);';
        $read = '$this->connection->fetchOne("");';

        self::assertStringContainsString('->fetch', self::beforeLocks("function a() { \$this->connection->beginTransaction(); $read $lock }")[0]);
        self::assertStringContainsString('->fetch', self::beforeLocks("function a() { $read $lock }")[0], 'called inside a transaction');
        self::assertStringNotContainsString('->fetch', self::beforeLocks("function a() { $read \$this->connection->beginTransaction(); $lock }")[0]);
        self::assertStringNotContainsString('->fetch', self::beforeLocks("function a() { $read \$this->connection->transactional(function () { $lock }) }")[0]);
    }

    /**
     * @return list<string> for each call, the code between the start of the transaction (or of the method) and the lock
     */
    private static function beforeLocks(string $source): array
    {
        $parts = explode('orders->lockOrder(', $source);
        array_pop($parts);
        $found = [];
        $code = '';

        foreach ($parts as $part) {
            $code .= $part;
            $start = 0;

            foreach (['beginTransaction()', '->transactional(', 'function '] as $marker) {
                $start = max($start, (int) strrpos($code, $marker));
            }

            $found[] = substr($code, $start);
            $code .= 'orders->lockOrder(';
        }

        return $found;
    }
}
