<?php

declare(strict_types=1);

namespace Frosh\Tools\Mcp\Tool;

use Frosh\Tools\Acl\FroshToolsPrivileges;
use Frosh\Tools\Components\Scheduler\Struct\RecurringMessageStruct;
use Frosh\Tools\Components\Scheduler\SymfonyScheduleCollector;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

#[McpTool(
    name: 'frosh-tools-scheduled-tasks',
    title: 'Scheduled Tasks',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    description: 'Check whether scheduled tasks (cron jobs) run: last and next execution, status, and which tasks failed or are overdue. Use this, not shopware-entity-search, because it also knows the configured grace time and tasks run by the Symfony Scheduler.',
)]
#[McpToolGroup('frosh-tools', description: 'Diagnose problems of the shop system, read-only: health and performance checks, log files, message queue, scheduled tasks and data integrity. Enable it for errors, a slow shop, stuck queues or cron jobs, and inconsistent data.')]
#[McpToolRequires(FroshToolsPrivileges::SCHEDULED_TASK_READ)]
#[McpToolRequires(ScheduledTaskDefinition::ENTITY_NAME . ':read')]
class ScheduledTasksTool extends McpToolResponse
{
    private const DEFAULT_GRACE_MINUTES = 10;

    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        private readonly EntityRepository $scheduledTaskRepository,
        private readonly SymfonyScheduleCollector $scheduleCollector,
        private readonly SystemConfigService $configService,
        private readonly ParameterBagInterface $parameterBag,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Return only tasks and schedules that failed, are overdue or were never consumed by a worker.')]
        bool $onlyProblems = false,
    ): McpToolResult {
        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilegeResult($context, FroshToolsPrivileges::SCHEDULED_TASK_READ, ScheduledTaskDefinition::ENTITY_NAME . ':read')) {
            return $error;
        }

        $graceMinutes = $this->configService->getInt('FroshTools.config.monitorTaskGraceTime') ?: self::DEFAULT_GRACE_MINUTES;
        $overdueBefore = new \DateTimeImmutable(\sprintf('-%d minutes', $graceMinutes));

        // The Symfony Scheduler runs the tasks without updating their rows, see TaskChecker
        $schedulerNextRun = $this->scheduleCollector->getShopwareNextRunDate();
        $schedulerIsHealthy = $schedulerNextRun !== null && $schedulerNextRun >= $overdueBefore;

        $criteria = new Criteria();
        $criteria->addSorting(new FieldSorting('nextExecutionTime'));

        $scheduledTasks = $this->scheduledTaskRepository->search($criteria, $context)->getEntities();

        $tasks = [];
        foreach ($scheduledTasks as $task) {
            $overdue = !$schedulerIsHealthy && $task->getNextExecutionTime() < $overdueBefore && $this->isExpectedToRun($task->getStatus(), $task->getScheduledTaskClass());

            if ($onlyProblems && !$overdue && $task->getStatus() !== ScheduledTaskDefinition::STATUS_FAILED) {
                continue;
            }

            $tasks[] = [
                'name' => $task->getName(),
                'status' => $task->getStatus(),
                'overdue' => $overdue,
                'runIntervalSeconds' => $task->getRunInterval(),
                'lastExecutionTime' => $task->getLastExecutionTime()?->format(\DATE_ATOM),
                'nextExecutionTime' => $task->getNextExecutionTime()->format(\DATE_ATOM),
            ];
        }

        return $this->successResult([
            'tasks' => $tasks,
            'symfonySchedules' => $this->getSymfonySchedules($onlyProblems, $overdueBefore),
        ], [
            'graceMinutes' => $graceMinutes,
            // The execution times of the tasks are outdated then
            'tasksRunBySymfonyScheduler' => $schedulerIsHealthy,
        ]);
    }

    private function isExpectedToRun(string $status, string $taskClass): bool
    {
        if (\in_array($status, [ScheduledTaskDefinition::STATUS_INACTIVE, ScheduledTaskDefinition::STATUS_SKIPPED], true)) {
            return false;
        }

        // The class is missing when its plugin was removed
        return !method_exists($taskClass, 'shouldRun') || $taskClass::shouldRun($this->parameterBag);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getSymfonySchedules(bool $onlyProblems, \DateTimeImmutable $overdueBefore): array
    {
        $schedules = [];
        foreach ($this->scheduleCollector->collect() as $schedule) {
            // Mirrors the scheduled tasks above
            if ($schedule->shopwareBridge) {
                continue;
            }

            // Only a stateful schedule tells whether a worker consumes it, see SymfonySchedulerChecker
            $neverConsumed = $schedule->stateful && $schedule->checkpoint === null;
            // Messages are sorted by their next run date, which is computed from the checkpoint
            $nextRunDate = ($schedule->messages[0] ?? null)?->nextRunDate;
            $overdue = $schedule->stateful && !$neverConsumed && $nextRunDate !== null && $nextRunDate < $overdueBefore;

            if ($onlyProblems && $schedule->error === null && !$neverConsumed && !$overdue) {
                continue;
            }

            $schedules[] = [
                'name' => $schedule->name,
                'error' => $schedule->error,
                'overdue' => $overdue,
                'neverConsumed' => $neverConsumed,
                'messages' => array_map(static fn (RecurringMessageStruct $message) => [
                    'label' => $message->label,
                    'trigger' => $message->trigger,
                    'nextRunDate' => $message->nextRunDate?->format(\DATE_ATOM),
                ], array_values($schedule->messages)),
            ];
        }

        return $schedules;
    }
}
