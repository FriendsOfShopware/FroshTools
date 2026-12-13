<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Queue;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * Sends the messages of a failure transport back to their original transports. It consumes
 * the failure transport like a worker does, so it works with every transport type and never
 * gets a message that a worker is handling at the same time.
 */
class FailedMessageRetrier
{
    public function __construct(private readonly MessageBusInterface $bus)
    {
    }

    /**
     * Attempts no more than $limit retries; complete is false when messages may remain.
     * A message that cannot be retried stays unacknowledged and does not stop the others:
     * the transport hands it out again after its redelivery timeout (Doctrine) or once the
     * connection closes (AMQP). The Redis receiver hands it out again right away, before any
     * other message, so retry all stops there. error holds the first failure.
     *
     * @return array{retried: int, complete: bool, error: string|null}
     */
    public function retryAll(ReceiverInterface $receiver, int $limit): array
    {
        $retried = 0;
        $attempted = 0;
        $firstError = null;
        $drained = false;
        $blocked = false;
        $seen = [];

        while ($attempted < $limit) {
            $received = false;
            foreach ($receiver->get() as $envelope) {
                $received = true;

                // A message seen before comes first again and would hold up every later read.
                $id = $envelope->last(TransportMessageIdStamp::class)?->getId();
                if ($id !== null) {
                    if (isset($seen[$id])) {
                        $blocked = true;

                        break 2;
                    }
                    $seen[$id] = true;
                }

                ++$attempted;

                try {
                    $this->retry($receiver, $envelope);
                    ++$retried;
                } catch (\Throwable $e) {
                    $firstError ??= $e->getMessage();
                }
            }

            if (!$received) {
                $drained = true;

                break;
            }
        }

        return [
            'retried' => $retried,
            'complete' => !$blocked && $this->isEmpty($receiver, $drained),
            'error' => $firstError,
        ];
    }

    /**
     * The envelope that sends a failed message back to the transport it failed on.
     */
    public static function createRetryEnvelope(Envelope $failed): Envelope
    {
        $failureStamp = $failed->last(SentToFailureTransportStamp::class)
            ?? throw new \RuntimeException('Only failed messages can be retried, this message has no SentToFailureTransportStamp');

        // A fresh envelope on purpose: carrying over stamps like ReceivedStamp would make
        // the bus handle the message synchronously instead of sending it to the transport
        return new Envelope($failed->getMessage(), [
            new TransportNamesStamp([$failureStamp->getOriginalReceiverName()]),
        ]);
    }

    private function retry(ReceiverInterface $receiver, Envelope $envelope): void
    {
        $this->bus->dispatch(self::createRetryEnvelope($envelope));

        // Acknowledge only after dispatching: a failed acknowledgement retries the message
        // twice, while the other order would lose it when dispatching fails.
        $receiver->ack($envelope);
    }

    /**
     * Prefers the message count over an empty read: the Doctrine receiver also returns nothing
     * after a deadlock or lock timeout.
     */
    private function isEmpty(ReceiverInterface $receiver, bool $drained): bool
    {
        if (!$receiver instanceof MessageCountAwareInterface) {
            return $drained;
        }

        try {
            return $receiver->getMessageCount() === 0;
        } catch (\Throwable) {
            return false;
        }
    }
}
