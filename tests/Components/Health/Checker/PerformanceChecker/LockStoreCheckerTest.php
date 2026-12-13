<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\PerformanceChecker\LockStoreChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(LockStoreChecker::class)]
class LockStoreCheckerTest extends TestCase
{
    /**
     * @return iterable<string, array{PersistingStoreInterface, string}>
     */
    public static function localStoreProvider(): iterable
    {
        yield 'flock' => [new FlockStore(), 'flock'];
        yield 'in-memory' => [new InMemoryStore(), 'in-memory'];
    }

    #[DataProvider('localStoreProvider')]
    public function testWarningForLocalStore(PersistingStoreInterface $store, string $name): void
    {
        $result = $this->collectOne([$store]);

        static::assertSame(SettingsResult::WARNING, $result->state);
        static::assertSame($name, $result->current);
        static::assertSame('remote store (e.g. redis)', $result->recommended);
    }

    public function testListsEveryLocalStoreOnce(): void
    {
        $result = $this->collectOne([new FlockStore(), new InMemoryStore(), new FlockStore()]);

        static::assertSame('flock, in-memory', $result->current);
    }

    public function testDoesNothingForRemoteStore(): void
    {
        $collection = $this->collect([static::createStub(PersistingStoreInterface::class)]);

        static::assertCount(0, $collection);
    }

    public function testDoesNothingWithoutClusterSetup(): void
    {
        $collection = $this->collect([new FlockStore()], false);

        static::assertCount(0, $collection);
    }

    public function testDoesNothingWithoutStores(): void
    {
        $collection = $this->collect([]);

        static::assertCount(0, $collection);
    }

    public function testKeepsLocalStoresFoundBeforeAStoreFailsToBeCreated(): void
    {
        $stores = (static function (): \Generator {
            yield new FlockStore();

            throw new \InvalidArgumentException('Unsupported Connection: "foo://".');
        })();

        $result = $this->collectOne($stores);

        static::assertSame('flock', $result->current);
    }

    /**
     * @param iterable<PersistingStoreInterface> $stores
     */
    private function collectOne(iterable $stores): SettingsResult
    {
        $collection = $this->collect($stores);
        static::assertCount(1, $collection);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame('lock-store', $result->id);

        return $result;
    }

    /**
     * @param iterable<PersistingStoreInterface> $stores
     */
    private function collect(iterable $stores, bool $clusterSetup = true): HealthCollection
    {
        $collection = new HealthCollection();
        (new LockStoreChecker($stores, $clusterSetup))->collect($collection);

        return $collection;
    }
}
