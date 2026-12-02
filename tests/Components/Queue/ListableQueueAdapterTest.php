<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Queue;

use Frosh\Tools\Components\Queue\ListableQueueAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

#[CoversClass(ListableQueueAdapter::class)]
class ListableQueueAdapterTest extends TestCase
{
    public function testRetryRemovesFailureCopyBeforeDispatching(): void
    {
        $calls = [];
        $failedEnvelope = new Envelope(new \stdClass(), [new SentToFailureTransportStamp('async')]);

        $transport = $this->createMock(ListableReceiverInterface::class);
        $transport->method('find')->with('42')->willReturn($failedEnvelope);
        $transport->method('reject')->willReturnCallback(static function (Envelope $envelope) use (&$calls, $failedEnvelope): void {
            static::assertSame($failedEnvelope, $envelope);
            $calls[] = 'reject';
        });

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use (&$calls): Envelope {
            $calls[] = 'dispatch';
            static::assertSame(['async'], $envelope->last(TransportNamesStamp::class)?->getTransportNames());

            return $envelope;
        });

        (new ListableQueueAdapter('failed', $transport, $bus))->retryMessage('42');

        static::assertSame(['reject', 'dispatch'], $calls);
    }

    public function testRetryDoesNotDispatchWhenRemovingFailureCopyFails(): void
    {
        $failedEnvelope = new Envelope(new \stdClass(), [new SentToFailureTransportStamp('async')]);
        $error = new \RuntimeException('Message was consumed concurrently');

        $transport = $this->createMock(ListableReceiverInterface::class);
        $transport->method('find')->with('42')->willReturn($failedEnvelope);
        $transport->method('reject')->willThrowException($error);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        $this->expectExceptionObject($error);

        (new ListableQueueAdapter('failed', $transport, $bus))->retryMessage('42');
    }

    public function testRetryAllDispatchesFailedMessagesToTheirOriginalTransport(): void
    {
        $asyncEnvelope = self::storedEnvelope(1, 'async');
        $lowPriorityEnvelope = self::storedEnvelope(2, 'low_priority');
        $notFailedEnvelope = self::storedEnvelope(3);
        $stored = [$asyncEnvelope, $lowPriorityEnvelope, $notFailedEnvelope];
        $transport = $this->createStoredTransport($stored);
        $dispatched = [];

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use (&$dispatched): Envelope {
            $dispatched[] = [$envelope->getMessage(), $envelope->last(TransportNamesStamp::class)?->getTransportNames()];

            return $envelope;
        });

        $result = (new ListableQueueAdapter('failed', $transport, $bus))->retryAll(1000);

        static::assertSame(['retried' => 2, 'complete' => true, 'error' => null], $result);
        static::assertSame([$notFailedEnvelope], $stored);
        static::assertSame([
            [$asyncEnvelope->getMessage(), ['async']],
            [$lowPriorityEnvelope->getMessage(), ['low_priority']],
        ], $dispatched);
    }

    public function testRetryAllProcessesAllBatches(): void
    {
        $stored = array_map(static fn (int $index) => self::storedEnvelope($index, 'async'), range(1, 101));
        $transport = $this->createStoredTransport($stored);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->exactly(101))->method('dispatch')->willReturnArgument(0);

        static::assertSame(['retried' => 101, 'complete' => true, 'error' => null], (new ListableQueueAdapter('failed', $transport, $bus))->retryAll(1000));
        static::assertSame([], $stored);
    }

    public function testRetryAllStopsWhenTheTransportHoldsOnlyMessagesWithoutFailureStamp(): void
    {
        $stored = array_map(static fn (int $index) => self::storedEnvelope($index), range(1, 100));
        $transport = $this->createStoredTransport($stored);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        static::assertSame(['retried' => 0, 'complete' => true, 'error' => null], (new ListableQueueAdapter('failed', $transport, $bus))->retryAll(1000));
        static::assertCount(100, $stored);
    }

    public function testRetryAllReachesFailedMessagesBehindAFullBatchWithoutFailureStamp(): void
    {
        $stored = array_map(static fn (int $index) => self::storedEnvelope($index), range(1, 100));
        $failedEnvelope = self::storedEnvelope(101, 'async');
        $stored[] = $failedEnvelope;
        $transport = $this->createStoredTransport($stored);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')->willReturnArgument(0);

        static::assertSame(['retried' => 1, 'complete' => true, 'error' => null], (new ListableQueueAdapter('failed', $transport, $bus))->retryAll(1000));
        static::assertNotContains($failedEnvelope, $stored);
    }

    public function testRetryAllListsMessagesWithoutFailureStampOnlyAFewTimes(): void
    {
        $stored = array_map(static fn (int $index) => self::storedEnvelope($index), range(1, 1000));
        $failedEnvelope = self::storedEnvelope(1001, 'async');
        $stored[] = $failedEnvelope;
        $listedTotal = 0;
        $transport = $this->createStoredTransport($stored, $listedTotal);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')->willReturnArgument(0);

        static::assertSame(['retried' => 1, 'complete' => true, 'error' => null], (new ListableQueueAdapter('async', $transport, $bus))->retryAll(10000));
        // Re-reading a prefix that grows by one batch per round would list 6,501 entries here.
        static::assertLessThanOrEqual(3 * \count($stored), $listedTotal);
    }

    public function testRetryAllRejectsTransportsWithoutMessageIds(): void
    {
        $transport = $this->createMock(ListableReceiverInterface::class);
        $transport->method('all')->willReturn([new Envelope(new \stdClass(), [new SentToFailureTransportStamp('async')])]);
        $transport->expects($this->never())->method('reject');

        $this->expectExceptionMessage('Transport "failed" listed a message without an id');

        (new ListableQueueAdapter('failed', $transport, static::createStub(MessageBusInterface::class)))->retryAll(1000);
    }

    public function testRetryAllStopsAtTheLimitAndReportsTheRest(): void
    {
        $stored = array_map(static fn (int $index) => self::storedEnvelope($index, 'async'), range(1, 5));
        $transport = $this->createStoredTransport($stored);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->exactly(5))->method('dispatch')->willReturnArgument(0);

        $adapter = new ListableQueueAdapter('failed', $transport, $bus);

        static::assertSame(['retried' => 2, 'complete' => false, 'error' => null], $adapter->retryAll(2));
        static::assertCount(3, $stored);
        static::assertSame(['retried' => 2, 'complete' => false, 'error' => null], $adapter->retryAll(2));
        static::assertSame(['retried' => 1, 'complete' => true, 'error' => null], $adapter->retryAll(2));
        static::assertSame([], $stored);
    }

    public function testRetryAllDoesNotCountSkippedMessagesTowardsTheLimit(): void
    {
        $stored = array_map(static fn (int $index) => self::storedEnvelope($index), range(1, 3));
        $stored[] = self::storedEnvelope(4, 'async');
        $stored[] = self::storedEnvelope(5, 'async');
        $transport = $this->createStoredTransport($stored);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->exactly(2))->method('dispatch')->willReturnArgument(0);

        static::assertSame(['retried' => 2, 'complete' => true, 'error' => null], (new ListableQueueAdapter('failed', $transport, $bus))->retryAll(2));
        static::assertCount(3, $stored);
    }

    public function testRetryAllIsCompleteWhenTheLastMessageHitsTheLimit(): void
    {
        $stored = array_map(static fn (int $index) => self::storedEnvelope($index, 'async'), range(1, 2));
        $transport = $this->createStoredTransport($stored);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnArgument(0);

        static::assertSame(['retried' => 2, 'complete' => true, 'error' => null], (new ListableQueueAdapter('failed', $transport, $bus))->retryAll(2));
    }

    public function testRetryAllContinuesAfterAFullBatchOfFailedDispatches(): void
    {
        $stored = array_map(static fn (int $index) => self::storedEnvelope($index, 'removed_transport'), range(1, 100));
        $healthyEnvelope = self::storedEnvelope(101, 'async');
        $stored[] = $healthyEnvelope;
        $transport = $this->createStoredTransport($stored);
        $error = new \RuntimeException('Unknown transport "removed_transport"');
        $dispatched = [];

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use (&$dispatched, $error): Envelope {
            if ($envelope->last(TransportNamesStamp::class)?->getTransportNames() === ['removed_transport']) {
                throw $error;
            }

            $dispatched[] = $envelope->getMessage();

            return $envelope;
        });

        static::assertSame(
            ['retried' => 1, 'complete' => true, 'error' => 'Unknown transport "removed_transport"'],
            (new ListableQueueAdapter('failed', $transport, $bus))->retryAll(1000),
        );
        static::assertSame([$healthyEnvelope->getMessage()], $dispatched);
    }

    public function testRetryAllContinuesAfterRejectFailureAndReportsIt(): void
    {
        $brokenEnvelope = self::storedEnvelope(1, 'async');
        $okEnvelope = self::storedEnvelope(2, 'async');
        $error = new \RuntimeException('Message was consumed concurrently');
        $dispatched = [];

        $transport = $this->createMock(ListableReceiverInterface::class);
        $transport->method('all')->willReturn([$brokenEnvelope, $okEnvelope]);
        $transport->method('reject')->willReturnCallback(static function (Envelope $envelope) use ($brokenEnvelope, $error): void {
            if ($envelope === $brokenEnvelope) {
                throw $error;
            }
        });

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use (&$dispatched): Envelope {
            $dispatched[] = $envelope->getMessage();

            return $envelope;
        });

        static::assertSame(
            ['retried' => 1, 'complete' => true, 'error' => 'Message was consumed concurrently'],
            (new ListableQueueAdapter('failed', $transport, $bus))->retryAll(1000),
        );
        static::assertSame([$okEnvelope->getMessage()], $dispatched);
    }

    public function testPurgeContinuesAfterConcurrentRemoval(): void
    {
        $firstBatch = array_map(static fn (int $index) => new Envelope((object) ['id' => $index]), range(1, 100));
        $remainingMessage = (object) ['id' => 101];
        $remainingEnvelope = new Envelope($remainingMessage);
        $error = new \RuntimeException('Message was consumed concurrently');
        $rejectedMessages = [];

        $transport = $this->createMock(ListableReceiverInterface::class);
        $transport->method('all')->willReturnOnConsecutiveCalls($firstBatch, [$remainingEnvelope]);
        $transport->method('reject')->willReturnCallback(static function (Envelope $envelope) use (&$rejectedMessages, $firstBatch, $error): void {
            if ($envelope === $firstBatch[0]) {
                throw $error;
            }

            $rejectedMessages[] = $envelope->getMessage();
        });

        $this->expectExceptionObject($error);

        try {
            (new ListableQueueAdapter('async', $transport, static::createStub(MessageBusInterface::class)))->purge();
        } finally {
            static::assertTrue(\in_array($remainingMessage, $rejectedMessages, true));
            static::assertCount(100, $rejectedMessages);
        }
    }

    private static function storedEnvelope(int $id, ?string $failedOn = null): Envelope
    {
        $stamps = [new TransportMessageIdStamp($id)];
        if ($failedOn !== null) {
            $stamps[] = new SentToFailureTransportStamp($failedOn);
        }

        return new Envelope((object) ['id' => $id], $stamps);
    }

    /**
     * A transport backed by $stored, behaving like the Doctrine transport: all() lists the
     * stored messages from the start and reject() removes one.
     *
     * @param list<Envelope> $stored
     * @param int $listedTotal counts the listed messages
     */
    private function createStoredTransport(array &$stored, int &$listedTotal = 0): ListableReceiverInterface
    {
        $transport = $this->createMock(ListableReceiverInterface::class);
        $transport->method('all')->willReturnCallback(static function (?int $limit) use (&$stored, &$listedTotal): array {
            $listed = \array_slice($stored, 0, $limit);
            $listedTotal += \count($listed);

            return $listed;
        });
        $transport->method('reject')->willReturnCallback(static function (Envelope $envelope) use (&$stored): void {
            $stored = array_values(array_filter($stored, static fn (Envelope $candidate) => $candidate !== $envelope));
        });

        return $transport;
    }
}
