<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Queue;

use Frosh\Tools\Components\Queue\FailedMessageRetrier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

#[CoversClass(FailedMessageRetrier::class)]
class FailedMessageRetrierTest extends TestCase
{
    public function testDispatchesEveryMessageToItsOriginalTransportBeforeAcknowledgingIt(): void
    {
        $receiver = new DeliveringReceiver([self::failedEnvelope(1, 'async'), self::failedEnvelope(2, 'low_priority')]);
        $calls = [];

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use (&$calls): Envelope {
            $calls[] = 'dispatch ' . $envelope->getMessage()->id . ' to ' . implode(',', $envelope->last(TransportNamesStamp::class)?->getTransportNames() ?? []);
            // A fresh envelope: received or failure stamps would change how the bus handles it.
            static::assertCount(1, $envelope->all());

            return $envelope;
        });
        $receiver->onAck = static function (Envelope $envelope) use (&$calls): void {
            $calls[] = 'ack ' . $envelope->getMessage()->id;
        };

        static::assertSame(
            ['retried' => 2, 'complete' => true, 'error' => null],
            (new FailedMessageRetrier($bus))->retryAll($receiver, 1000),
        );
        static::assertSame(['dispatch 1 to async', 'ack 1', 'dispatch 2 to low_priority', 'ack 2'], $calls);
        static::assertSame(0, $receiver->getMessageCount());
    }

    public function testIsCompleteRightAwayForAnEmptyTransport(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        static::assertSame(
            ['retried' => 0, 'complete' => true, 'error' => null],
            (new FailedMessageRetrier($bus))->retryAll(new DeliveringReceiver([]), 1000),
        );
    }

    public function testStopsAtTheLimitAndGoesOnWithTheNextRequest(): void
    {
        $receiver = new DeliveringReceiver(array_map(static fn (int $id) => self::failedEnvelope($id, 'async'), range(1, 5)));
        $retrier = new FailedMessageRetrier(self::forwardingBus());

        static::assertSame(['retried' => 2, 'complete' => false, 'error' => null], $retrier->retryAll($receiver, 2));
        static::assertSame(['retried' => 2, 'complete' => false, 'error' => null], $retrier->retryAll($receiver, 2));
        static::assertSame(['retried' => 1, 'complete' => true, 'error' => null], $retrier->retryAll($receiver, 2));
    }

    public function testIsCompleteWhenTheLastMessageHitsTheLimit(): void
    {
        $receiver = new DeliveringReceiver([self::failedEnvelope(1, 'async'), self::failedEnvelope(2, 'async')]);

        static::assertSame(
            ['retried' => 2, 'complete' => true, 'error' => null],
            (new FailedMessageRetrier(self::forwardingBus()))->retryAll($receiver, 2),
        );
    }

    public function testCannotTellCompletenessAtTheLimitWithoutAMessageCount(): void
    {
        $receiver = $this->createMock(ReceiverInterface::class);
        $receiver->method('get')->willReturn([self::failedEnvelope(1, 'async')]);

        static::assertSame(
            ['retried' => 1, 'complete' => false, 'error' => null],
            (new FailedMessageRetrier(self::forwardingBus()))->retryAll($receiver, 1),
        );
    }

    public function testIsNotCompleteWhenAnEmptyReadLeavesMessagesBehind(): void
    {
        // The Doctrine receiver returns nothing after a deadlock or lock timeout.
        $receiver = $this->createMockForIntersectionOfInterfaces([ReceiverInterface::class, MessageCountAwareInterface::class]);
        $receiver->method('get')->willReturn([]);
        $receiver->method('getMessageCount')->willReturn(3);

        static::assertSame(
            ['retried' => 0, 'complete' => false, 'error' => null],
            (new FailedMessageRetrier(self::forwardingBus()))->retryAll($receiver, 1000),
        );
    }

    public function testLeavesAMessageThatCannotBeDispatchedUnacknowledgedAndGoesOn(): void
    {
        $broken = self::failedEnvelope(1, 'removed_transport');
        $healthy = self::failedEnvelope(2, 'async');
        $receiver = new DeliveringReceiver([$broken, $healthy]);
        $dispatched = [];

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use (&$dispatched): Envelope {
            if ($envelope->last(TransportNamesStamp::class)?->getTransportNames() === ['removed_transport']) {
                throw new \RuntimeException('Unknown transport "removed_transport"');
            }

            $dispatched[] = $envelope->getMessage();

            return $envelope;
        });

        static::assertSame(
            ['retried' => 1, 'complete' => true, 'error' => 'Unknown transport "removed_transport"'],
            (new FailedMessageRetrier($bus))->retryAll($receiver, 1000),
        );
        static::assertSame([$healthy->getMessage()], $dispatched);
        // Still in the transport, the receiver hands it out again after its redelivery timeout.
        static::assertSame([$broken], $receiver->unacknowledged());
    }

    public function testStopsWhenTheTransportHandsOutAnUnacknowledgedMessageAgain(): void
    {
        $broken = self::failedEnvelope(1, 'removed_transport');
        $receiver = new DeliveringReceiver([$broken, self::failedEnvelope(2, 'async')]);
        // The Redis receiver hands its own pending messages out first, again and again.
        $receiver->handsOutUnacknowledgedFirst = true;

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')->willThrowException(new \RuntimeException('Unknown transport "removed_transport"'));

        static::assertSame(
            ['retried' => 0, 'complete' => false, 'error' => 'Unknown transport "removed_transport"'],
            (new FailedMessageRetrier($bus))->retryAll($receiver, 1000),
        );
        static::assertSame([$broken], $receiver->unacknowledged());
    }

    public function testDoesNotDispatchAMessageWithoutFailureStamp(): void
    {
        $plain = new Envelope((object) ['id' => 1], [new TransportMessageIdStamp(1)]);
        $receiver = new DeliveringReceiver([$plain, self::failedEnvelope(2, 'async')]);

        $result = (new FailedMessageRetrier(self::forwardingBus()))->retryAll($receiver, 1000);

        static::assertSame(1, $result['retried']);
        static::assertTrue($result['complete']);
        static::assertStringContainsString('has no SentToFailureTransportStamp', (string) $result['error']);
        static::assertSame([$plain], $receiver->unacknowledged());
    }

    public function testReportsAFailedAcknowledgementAfterTheMessageWasDispatched(): void
    {
        $receiver = new DeliveringReceiver([self::failedEnvelope(1, 'async')]);
        $receiver->onAck = static function (): void {
            throw new \RuntimeException('Connection lost');
        };

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')->willReturnArgument(0);

        static::assertSame(
            ['retried' => 0, 'complete' => true, 'error' => 'Connection lost'],
            (new FailedMessageRetrier($bus))->retryAll($receiver, 1000),
        );
    }

    private static function failedEnvelope(int $id, string $failedOn): Envelope
    {
        return new Envelope((object) ['id' => $id], [new TransportMessageIdStamp($id), new SentToFailureTransportStamp($failedOn)]);
    }

    private static function forwardingBus(): MessageBusInterface
    {
        $bus = static::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnArgument(0);

        return $bus;
    }
}

/**
 * Behaves like the Doctrine transport: get() hands out the next message nobody received yet
 * and marks it as delivered, ack() removes it, and the count leaves out delivered messages.
 */
class DeliveringReceiver implements ReceiverInterface, MessageCountAwareInterface
{
    /**
     * @var (\Closure(Envelope): void)|null
     */
    public ?\Closure $onAck = null;

    public bool $handsOutUnacknowledgedFirst = false;

    /**
     * @var list<Envelope>
     */
    private array $delivered = [];

    /**
     * @param list<Envelope> $waiting
     */
    public function __construct(private array $waiting)
    {
    }

    public function get(): iterable
    {
        if ($this->handsOutUnacknowledgedFirst && $this->delivered !== []) {
            return [$this->delivered[0]];
        }

        $envelope = array_shift($this->waiting);
        if ($envelope === null) {
            return [];
        }

        $this->delivered[] = $envelope;

        return [$envelope];
    }

    public function ack(Envelope $envelope): void
    {
        if ($this->onAck !== null) {
            ($this->onAck)($envelope);
        }

        $this->delivered = array_values(array_filter($this->delivered, static fn (Envelope $candidate) => $candidate !== $envelope));
    }

    public function reject(Envelope $envelope): void
    {
        throw new \LogicException('Retrying must never reject, that would lose the message');
    }

    public function getMessageCount(): int
    {
        return \count($this->waiting);
    }

    /**
     * @return list<Envelope>
     */
    public function unacknowledged(): array
    {
        return $this->delivered;
    }
}
