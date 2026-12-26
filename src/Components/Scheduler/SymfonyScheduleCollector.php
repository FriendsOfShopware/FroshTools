<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Scheduler;

use Frosh\Tools\Components\Scheduler\Struct\RecurringMessageStruct;
use Frosh\Tools\Components\Scheduler\Struct\ScheduleStruct;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\JitterTrigger;
use Symfony\Component\Scheduler\Trigger\MessageProviderInterface;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\StatefulTriggerInterface;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Reads the schedules registered by symfony/scheduler.
 *
 * The component keeps no per-task state: there is no last run, no status and no failure
 * information for a single recurring message. The only stored state is one checkpoint per
 * stateful schedule, which is also what the next run dates are computed from.
 */
class SymfonyScheduleCollector
{
    /**
     * Mirrors every `scheduled_task` row into the scheduler. It is always registered, but only
     * drives the tasks when a worker consumes its transport instead of `scheduled-task:run`.
     */
    private const SHOPWARE_BRIDGE_PROVIDER = 'Shopware\\Core\\Framework\\MessageQueue\\ScheduledTask\\SymfonyBridge\\ScheduleProvider';

    /**
     * @param ServiceProviderInterface<ScheduleProviderInterface> $schedules
     */
    public function __construct(
        #[AutowireLocator('scheduler.schedule_provider', indexAttribute: 'name')]
        private readonly ServiceProviderInterface $schedules,
    ) {
    }

    /**
     * @return ScheduleStruct[]
     */
    public function collect(): array
    {
        if (!interface_exists(ScheduleProviderInterface::class)) {
            return [];
        }

        $result = [];

        foreach (array_keys($this->schedules->getProvidedServices()) as $name) {
            $name = (string) $name;

            try {
                $provider = $this->schedules->get($name);

                $isBridge = is_a($provider, self::SHOPWARE_BRIDGE_PROVIDER);
                $schedule = $this->collectSchedule($name, $provider->getSchedule(), $isBridge);

                // Without a checkpoint no worker ever consumed the bridge, so it would only
                // duplicate the scheduled task list
                if ($isBridge && $schedule->checkpoint === null) {
                    continue;
                }

                $result[] = $schedule;
            } catch (\Throwable $e) {
                $result[] = new ScheduleStruct($name, error: $e->getMessage());
            }
        }

        return $result;
    }

    /**
     * Returns when the next Shopware scheduled task is due according to the Symfony Scheduler,
     * or null when no worker has consumed the Shopware schedule.
     *
     * Tasks started by the Symfony Scheduler carry no task id, so Shopware does not update their
     * `scheduled_task` rows. The checkpoint is the only sign that they are being processed: a
     * healthy worker keeps this date in the future, a stopped one lets it fall behind.
     */
    public function getShopwareNextRunDate(): ?\DateTimeImmutable
    {
        foreach ($this->collect() as $schedule) {
            if ($schedule->shopwareBridge) {
                // Messages are sorted by their next run date
                return ($schedule->messages[0] ?? null)?->nextRunDate;
            }
        }

        return null;
    }

    public function findRecurringMessage(string $scheduleName, string $id): ?RecurringMessage
    {
        if (!$this->schedules->has($scheduleName)) {
            return null;
        }

        foreach ($this->schedules->get($scheduleName)->getSchedule()->getRecurringMessages() as $recurringMessage) {
            if ($recurringMessage->getId() === $id) {
                return $recurringMessage;
            }
        }

        return null;
    }

    private function collectSchedule(string $name, Schedule $schedule, bool $shopwareBridge): ScheduleStruct
    {
        [$checkpoint, $startedAt] = $this->getCheckpoint($schedule, $name);
        $from = $checkpoint ?? new \DateTimeImmutable();

        $messages = array_map(
            fn (RecurringMessage $recurringMessage) => $this->describe($name, $recurringMessage, $from, $startedAt),
            $schedule->getRecurringMessages(),
        );

        usort($messages, static function (RecurringMessageStruct $a, RecurringMessageStruct $b): int {
            $aDate = $a->nextRunDate;
            $bDate = $b->nextRunDate;

            if ($aDate === null || $bDate === null) {
                return ($aDate === null ? 1 : 0) <=> ($bDate === null ? 1 : 0);
            }

            return $aDate <=> $bDate;
        });

        return new ScheduleStruct($name, $schedule->getState() !== null, $checkpoint, $messages, shopwareBridge: $shopwareBridge);
    }

    private function describe(string $scheduleName, RecurringMessage $recurringMessage, \DateTimeImmutable $from, ?\DateTimeImmutable $startedAt): RecurringMessageStruct
    {
        $trigger = $recurringMessage->getTrigger();

        // Periodic triggers count from the start of the schedule. Without it every checkpoint
        // would push their next run a full interval further into the future.
        if ($startedAt !== null && $trigger instanceof StatefulTriggerInterface) {
            $trigger->continue($startedAt);
        }

        $nextRunDate = $trigger->getNextRunDate($from);
        $provider = $recurringMessage->getProvider();

        [$label, $messageClass, $transports] = $this->describeProvider($scheduleName, $recurringMessage, $provider);

        return new RecurringMessageStruct(
            id: $recurringMessage->getId(),
            scheduleName: $scheduleName,
            label: $label,
            messageClass: $messageClass,
            trigger: (string) $trigger,
            triggerType: match (true) {
                $trigger instanceof CronExpressionTrigger => 'cron',
                $trigger instanceof PeriodicalTrigger => 'periodic',
                $trigger instanceof JitterTrigger => 'jitter',
                default => 'other',
            },
            transports: $transports,
            nextRunDate: $nextRunDate,
            terminated: $nextRunDate === null,
        );
    }

    /**
     * @return array{0: string, 1: string, 2: string[]}
     */
    private function describeProvider(string $scheduleName, RecurringMessage $recurringMessage, MessageProviderInterface $provider): array
    {
        // Only static providers can be read safely here: a custom provider may hit the
        // database or an API to yield its messages, which must not happen on a list request.
        if (!$provider instanceof StaticMessageProvider) {
            return [
                $this->describeProviderLabel($provider),
                $provider::class,
                [],
            ];
        }

        $context = new MessageContext($scheduleName, $recurringMessage->getId(), $recurringMessage->getTrigger(), new \DateTimeImmutable());
        $labels = [];
        $classes = [];
        $transports = [];

        foreach ($provider->getMessages($context) as $message) {
            if ($message instanceof RedispatchMessage) {
                $transports = array_merge($transports, (array) $message->transportNames);
                $message = $message->envelope instanceof Envelope ? $message->envelope->getMessage() : $message->envelope;
            }

            $classes[] = $message::class;
            $labels[] = $this->describeMessage($message);
        }

        if ($labels === []) {
            return [$this->describeProviderLabel($provider), $provider::class, []];
        }

        return [implode(', ', $labels), implode(', ', array_unique($classes)), array_values(array_unique($transports))];
    }

    private function describeProviderLabel(MessageProviderInterface $provider): string
    {
        return $provider instanceof \Stringable ? (string) $provider : $provider->getId();
    }

    private function describeMessage(object $message): string
    {
        if ($message instanceof ScheduledTask) {
            return $message::getTaskName();
        }

        return $message instanceof \Stringable ? (string) $message : $message::class;
    }

    /**
     * Reads a stateful schedule's last checkpoint and start time without populating the cache.
     *
     * Mirrors the worker's checkpoint storage (key and
     * `[\DateTimeImmutable $time, int $index, \DateTimeImmutable $from]` tuple, owned by
     * {@see \Symfony\Component\Scheduler\Generator\Checkpoint}) the same way `debug:scheduler`
     * does. Best effort only: anything unexpected falls back to `null`.
     *
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable}
     */
    private function getCheckpoint(Schedule $schedule, string $name): array
    {
        if (!$state = $schedule->getState()) {
            return [null, null];
        }

        try {
            $checkpoint = $this->readState($state, 'scheduler_checkpoint_' . $name);
        } catch (\Throwable) {
            return [null, null];
        }

        if (!\is_array($checkpoint)) {
            return [null, null];
        }

        return [
            ($checkpoint[0] ?? null) instanceof \DateTimeImmutable ? $checkpoint[0] : null,
            ($checkpoint[2] ?? null) instanceof \DateTimeImmutable ? $checkpoint[2] : null,
        ];
    }

    /**
     * Reads a cache key without populating it. The return type is deliberately widened: the
     * callback only describes the miss case, while a hit returns whatever the worker stored.
     */
    private function readState(CacheInterface $state, string $key): mixed
    {
        return $state->get($key, static function (ItemInterface $item, bool &$save) {
            $save = false;

            return null;
        });
    }
}
