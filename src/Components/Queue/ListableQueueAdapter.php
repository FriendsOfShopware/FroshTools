<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Queue;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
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
        $complete = true;
        // Every message gets one attempt. Skipped and failed messages can stay in the transport
        // and are listed first again, so each listing must reach past them. It at least doubles
        // their number: at least half of every listing is new, which keeps the total number of
        // listed messages linear instead of re-reading a prefix that grows by one batch.
        $visited = [];
        $leftInTransport = 0;

        do {
            $window = max(self::BATCH_SIZE, 2 * $leftInTransport);
            $listed = 0;
            $visitedInBatch = 0;
            foreach ($this->transport->all($window) as $envelope) {
                ++$listed;

                $key = $this->getVisitKey($envelope);
                if (isset($visited[$key])) {
                    continue;
                }

                // Bound memory and duration of one request; the caller retries the rest later.
                if (\count($visited) >= $limit) {
                    $complete = false;

                    break 2;
                }

                $visited[$key] = true;
                ++$visitedInBatch;

                $failureStamp = $envelope->last(SentToFailureTransportStamp::class);
                if ($failureStamp === null) {
                    ++$leftInTransport;

                    continue;
                }

                try {
                    $this->retryEnvelope($envelope, $failureStamp);
                    ++$retried;
                } catch (\Throwable $e) {
                    $firstError ??= $e;
                    ++$leftInTransport;
                }
            }
            // Stop when the transport is exhausted or a listing contained no new message.
        } while ($listed === $window && $visitedInBatch > 0);

        if ($firstError !== null) {
            throw $firstError;
        }

        return ['retried' => $retried, 'complete' => $complete];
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

    private function getVisitKey(Envelope $envelope): string
    {
        $idStamp = $envelope->last(TransportMessageIdStamp::class);

        return $idStamp !== null ? 'id:' . $idStamp->getId() : 'object:' . spl_object_id($envelope->getMessage());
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
