<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Queue;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * Works for every transport implementing ListableReceiverInterface (e.g. the Doctrine
 * transport used by Shopware by default), which allows listing messages non-destructively.
 */
class ListableQueueAdapter implements QueueAdapter
{
    private const BATCH_SIZE = 100;

    public function __construct(
        private readonly string $name,
        private readonly ListableReceiverInterface $transport,
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        $parts = explode('\\', $this->transport::class);
        $shortName = end($parts);

        return str_ends_with($shortName, 'Transport') ? substr($shortName, 0, -\strlen('Transport')) : $shortName;
    }

    public function getMessageCount(): ?int
    {
        if ($this->transport instanceof MessageCountAwareInterface) {
            try {
                return $this->transport->getMessageCount();
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    public function getOldestMessageAge(): ?int
    {
        return null;
    }

    public function isBrowsable(): bool
    {
        return true;
    }

    public function requeuesOnBrowse(): bool
    {
        return false;
    }

    public function getMessages(int $limit): array
    {
        $messages = [];

        foreach ($this->transport->all($limit) as $envelope) {
            $messages[] = QueueMessage::fromEnvelope($envelope);
        }

        return $messages;
    }

    public function supportsRemove(): bool
    {
        return true;
    }

    public function removeMessage(string $id): void
    {
        $this->transport->reject($this->findEnvelope($id));
    }

    public function supportsRetry(): bool
    {
        return true;
    }

    public function retryMessage(string $id): void
    {
        $envelope = $this->findEnvelope($id);

        $failureStamp = $envelope->last(SentToFailureTransportStamp::class);
        if ($failureStamp === null) {
            throw new \RuntimeException(\sprintf('Message "%s" is not a failed message, only failed messages can be retried', $id));
        }

        $this->retryEnvelope($envelope, $failureStamp);
    }

    public function retryAll(int $limit): array
    {
        $firstError = null;
        $retried = 0;
        $attempted = 0;
        $complete = true;
        $visited = [];

        do {
            // Every message gets one attempt. Skipped and failed messages can stay in the
            // transport and are listed first again, so each listing must reach past them. It at
            // least doubles their number, which keeps the total number of listed messages linear,
            // but lists no more than one message beyond what is left of the limit.
            $leftInTransport = \count($visited) - $retried;
            $window = min(max(self::BATCH_SIZE, 2 * $leftInTransport), $leftInTransport + $limit - $attempted + 1);
            $visitedBefore = \count($visited);
            $listed = 0;
            foreach ($this->transport->all($window) as $envelope) {
                ++$listed;

                $key = QueueMessage::idOf($envelope)
                    ?? throw new \RuntimeException(\sprintf('Transport "%s" listed a message without an id, retry all cannot keep track of it', $this->name));
                if (isset($visited[$key])) {
                    continue;
                }

                $visited[$key] = true;

                $failureStamp = $envelope->last(SentToFailureTransportStamp::class);
                if ($failureStamp === null) {
                    continue;
                }

                // Bound the writes and duration of one request; the caller retries the rest later.
                // Only retry attempts count, so messages that stay in the transport cannot use up
                // the limit of every following request.
                if ($attempted >= $limit) {
                    $complete = false;

                    break 2;
                }
                ++$attempted;

                try {
                    $this->retryEnvelope($envelope, $failureStamp);
                    ++$retried;
                } catch (\Throwable $e) {
                    $firstError ??= $e;
                }
            }
            // Stop when the transport is exhausted or a listing contained no new message.
        } while ($listed === $window && \count($visited) > $visitedBefore);

        // Report the first error with the progress instead of throwing, so the caller can go on
        // with the remaining messages.
        return ['retried' => $retried, 'complete' => $complete, 'error' => $firstError?->getMessage()];
    }

    public function supportsPurge(): bool
    {
        return true;
    }

    public function purge(): void
    {
        $firstError = null;

        do {
            $listed = 0;
            $rejected = 0;
            foreach ($this->transport->all(self::BATCH_SIZE) as $envelope) {
                ++$listed;

                try {
                    $this->transport->reject($envelope);
                    ++$rejected;
                } catch (\Throwable $e) {
                    $firstError ??= $e;
                }
            }
        } while ($listed === self::BATCH_SIZE && $rejected > 0);

        if ($firstError !== null) {
            throw $firstError;
        }
    }

    private function retryEnvelope(Envelope $envelope, SentToFailureTransportStamp $failureStamp): void
    {
        // Remove the failure copy before dispatching so a failed reject cannot leave two
        // independently retryable copies of the same message.
        $this->transport->reject($envelope);

        // A fresh envelope on purpose: carrying over stamps like ReceivedStamp would make
        // the bus handle the message synchronously instead of sending it to the transport
        $this->bus->dispatch(new Envelope($envelope->getMessage(), [
            new TransportNamesStamp([$failureStamp->getOriginalReceiverName()]),
        ]));
    }

    private function findEnvelope(string $id): Envelope
    {
        $envelope = $this->transport->find($id);

        if ($envelope === null) {
            throw new \RuntimeException(\sprintf('Message "%s" was not found in transport "%s", it may have been processed already', $id, $this->name));
        }

        return $envelope;
    }
}
