<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Mcp;

use Doctrine\DBAL\Connection;
use Frosh\Tools\Acl\FroshToolsPrivileges;
use Frosh\Tools\Components\Health\SettingsResult;
use Frosh\Tools\Components\Queue\QueueAdapter;
use Frosh\Tools\Components\Queue\QueueMessage;
use Frosh\Tools\Components\Queue\QueueRegistry;
use Frosh\Tools\Components\Scheduler\Struct\RecurringMessageStruct;
use Frosh\Tools\Components\Scheduler\Struct\ScheduleStruct;
use Frosh\Tools\Components\Scheduler\SymfonyScheduleCollector;
use Frosh\Tools\Mcp\Tool\DataIntegrityTool;
use Frosh\Tools\Mcp\Tool\HealthTool;
use Frosh\Tools\Mcp\Tool\LogFilesTool;
use Frosh\Tools\Mcp\Tool\LogSearchTool;
use Frosh\Tools\Mcp\Tool\QueueMessagesTool;
use Frosh\Tools\Mcp\Tool\QueueStatusTool;
use Frosh\Tools\Mcp\Tool\ScheduledTasksTool;
use Frosh\Tools\Tests\IntegrationTestCase;
use Mcp\Capability\Attribute\McpTool;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The tool classes cannot be loaded in Shopware versions without the MCP helpers, so they must not be
 * named in a coverage attribute.
 */
#[CoversNothing]
class McpToolsTest extends IntegrationTestCase
{
    private ?Request $request = null;

    protected function setUp(): void
    {
        if (!method_exists(McpToolResponse::class, 'successResult')) {
            static::markTestSkipped('This Shopware version does not support the MCP tools');
        }
    }

    protected function tearDown(): void
    {
        if ($this->request !== null) {
            static::getContainer()->get(RequestStack::class)->pop();
        }
    }

    /**
     * @param class-string $class
     * @param list<string> $privileges
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('tools')]
    public function testToolIsReadOnlyAndNeedsEveryDeclaredPrivilege(string $class, string $name, array $privileges, array $arguments = []): void
    {
        $reflection = new \ReflectionClass($class);
        $tool = $reflection->getAttributes(McpTool::class)[0]->newInstance();

        static::assertSame($name, $tool->name);
        static::assertTrue($tool->annotations?->readOnlyHint);
        static::assertSame($privileges, array_map(
            static fn (\ReflectionAttribute $attribute) => $attribute->newInstance()->privilege,
            $reflection->getAttributes(McpToolRequires::class),
        ));

        foreach ($privileges as $missing) {
            $this->authenticate(array_values(array_diff($privileges, [$missing])));

            static::assertSame('Missing privilege: ' . $missing, $this->call($class, $arguments)->error?->message);
        }
    }

    public function testEveryToolIsCovered(): void
    {
        $classes = array_map(
            static fn (string $file) => 'Frosh\\Tools\\Mcp\\Tool\\' . basename($file, '.php'),
            glob(\dirname(__DIR__, 2) . '/src/Mcp/Tool/*.php') ?: [],
        );
        $covered = array_column(iterator_to_array(self::tools()), 0);

        sort($classes);
        sort($covered);

        static::assertSame($classes, $covered);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: list<string>, 3?: array<string, mixed>}>
     */
    public static function tools(): iterable
    {
        yield 'health' => [HealthTool::class, 'frosh-tools-health', [FroshToolsPrivileges::READ]];
        yield 'data integrity' => [DataIntegrityTool::class, 'frosh-tools-data-integrity', [FroshToolsPrivileges::READ]];
        yield 'log files' => [LogFilesTool::class, 'frosh-tools-log-files', [FroshToolsPrivileges::LOGS_READ]];
        yield 'log search' => [LogSearchTool::class, 'frosh-tools-log-search', [FroshToolsPrivileges::LOGS_READ], ['file' => 'dev.log']];
        yield 'queue status' => [QueueStatusTool::class, 'frosh-tools-queue-status', [FroshToolsPrivileges::QUEUE_READ]];
        yield 'queue messages' => [QueueMessagesTool::class, 'frosh-tools-queue-messages', [FroshToolsPrivileges::QUEUE_READ], ['transport' => 'failed']];
        yield 'scheduled tasks' => [ScheduledTasksTool::class, 'frosh-tools-scheduled-tasks', [FroshToolsPrivileges::SCHEDULED_TASK_READ, 'scheduled_task:read']];
    }

    public function testHealthHidesPassedChecksByDefault(): void
    {
        $this->authenticate([FroshToolsPrivileges::READ]);

        $problems = $this->call(HealthTool::class);
        $all = $this->call(HealthTool::class, ['includeOk' => true]);

        static::assertNull($problems->error);
        static::assertNotContains(SettingsResult::GREEN, array_column($problems->data['health'], 'state'));
        static::assertContains(SettingsResult::GREEN, array_column($all->data['health'], 'state'));
        static::assertContains('scheduled_task', array_column($all->data['health'], 'id'));
        static::assertNotEmpty($all->data['performance']);
    }

    public function testDataIntegrityReportsFindingsAndTheirRecords(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE `rule` SET invalid = 0');
        $ruleId = Uuid::randomHex();
        $connection->insert('rule', [
            'id' => Uuid::fromHexToBytes($ruleId),
            'name' => 'Frosh MCP rule',
            'priority' => 1,
            'invalid' => 1,
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        $this->authenticate([FroshToolsPrivileges::READ]);
        $findings = $this->call(DataIntegrityTool::class, ['refresh' => true]);

        static::assertSame('1', array_column($findings->data, 'current', 'id')['rule-invalid']);
        static::assertNotContains(SettingsResult::GREEN, array_column($findings->data, 'state'));
        static::assertSame('Missing privilege: rule:read', $this->call(DataIntegrityTool::class, ['checkId' => 'rule-invalid'])->error?->message);

        $connection->executeStatement('UPDATE `rule` SET invalid = 0');
        static::assertContains('rule-invalid', array_column($this->call(DataIntegrityTool::class)->data, 'id'), 'The result should be cached');
        static::assertNotContains('rule-invalid', array_column($this->call(DataIntegrityTool::class, ['refresh' => true])->data, 'id'));
        $connection->executeStatement('UPDATE `rule` SET invalid = 1 WHERE id = ?', [Uuid::fromHexToBytes($ruleId)]);

        $this->authenticate([FroshToolsPrivileges::READ, 'rule:read']);
        static::assertSame(['entity' => 'rule', 'total' => 1, 'ids' => [$ruleId]], $this->call(DataIntegrityTool::class, ['checkId' => 'rule-invalid'])->data);
        static::assertSame([], $this->call(DataIntegrityTool::class, ['checkId' => 'rule-invalid', 'page' => \PHP_INT_MAX])->data['ids']);
        static::assertSame('not_found', $this->call(DataIntegrityTool::class, ['checkId' => 'unknown'])->error?->code);
    }

    public function testLogSearchRejectsInvalidArguments(): void
    {
        $this->authenticate([FroshToolsPrivileges::LOGS_READ]);

        static::assertSame('not_found', $this->call(LogSearchTool::class, ['file' => '../../.env'])->error?->code);

        $logDir = static::getContainer()->getParameter('kernel.logs_dir');
        static::assertIsString($logDir);
        $file = 'frosh-mcp-' . Uuid::randomHex() . '.log';
        // The log directory does not exist until something was logged
        (new Filesystem())->dumpFile($logDir . '/' . $file, "[2026-01-01T08:00:00+00:00] app.ERROR: Broken [] []\n");

        try {
            static::assertContains($file, array_column($this->call(LogFilesTool::class)->data, 'name'));
            static::assertSame('Broken [] []', $this->call(LogSearchTool::class, ['file' => $file, 'minLevel' => 'error'])->data[0]['message']);
            static::assertSame('invalid_arguments', $this->call(LogSearchTool::class, ['file' => $file, 'minLevel' => 'loud'])->error?->code);
            static::assertSame('invalid_arguments', $this->call(LogSearchTool::class, ['file' => $file, 'since' => 'not a date'])->error?->code);
        } finally {
            unlink($logDir . '/' . $file);
        }
    }

    public function testQueueStatusMarksTheFailureTransport(): void
    {
        $this->authenticate([FroshToolsPrivileges::QUEUE_READ]);

        $transports = array_column($this->call(QueueStatusTool::class)->data, 'failureTransport', 'name');

        static::assertTrue($transports['failed']);
        static::assertFalse($transports['async']);
    }

    public function testQueueMessagesExplainFailuresWithoutTheMessageContent(): void
    {
        $adapter = $this->createStub(QueueAdapter::class);
        $adapter->method('isBrowsable')->willReturn(true);
        $adapter->method('getMessageCount')->willReturn(1);
        $adapter->method('getMessages')->willReturn([
            new QueueMessage('7', 'App\\Mail', 3, ['recipient' => 'customer@example.com'], errorMessage: 'RuntimeException: SMTP down', originalTransport: 'async'),
        ]);

        $result = $this->queueMessages($adapter);

        static::assertSame([[
            'id' => '7',
            'messageClass' => 'App\\Mail',
            'errorMessage' => 'RuntimeException: SMTP down',
            'retryCount' => 3,
            'originalTransport' => 'async',
            'timestamp' => null,
        ]], $result->data);
    }

    public function testQueueMessagesDoNotRequeue(): void
    {
        $adapter = $this->createMock(QueueAdapter::class);
        $adapter->method('isBrowsable')->willReturn(true);
        $adapter->method('requeuesOnBrowse')->willReturn(true);
        $adapter->expects($this->never())->method('getMessages');

        static::assertNotNull($this->queueMessages($adapter)->error);
    }

    public function testScheduledTasksReportFailedAndOverdueTasks(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE scheduled_task SET status = "scheduled", next_execution_time = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        $connection->executeStatement('UPDATE scheduled_task SET next_execution_time = "2020-01-01" WHERE name = "log_entry.cleanup"');
        $connection->executeStatement('UPDATE scheduled_task SET status = "inactive", next_execution_time = "2020-01-01" WHERE name = "product_export_generate_task"');
        $connection->executeStatement('UPDATE scheduled_task SET status = "failed" WHERE name = "cart.cleanup"');

        $this->authenticate([FroshToolsPrivileges::SCHEDULED_TASK_READ, 'scheduled_task:read']);

        $problems = $this->call(ScheduledTasksTool::class, ['onlyProblems' => true]);

        static::assertNull($problems->error);
        static::assertSame(['log_entry.cleanup' => true, 'cart.cleanup' => false], array_column($problems->data['tasks'], 'overdue', 'name'));
        static::assertGreaterThan(2, \count($this->call(ScheduledTasksTool::class)->data['tasks']));
    }

    public function testScheduledTasksReportSymfonySchedulesWithoutAWorker(): void
    {
        $collector = $this->createStub(SymfonyScheduleCollector::class);
        $now = new \DateTimeImmutable();
        $due = static fn (string $modify) => [new RecurringMessageStruct(label: 'job', nextRunDate: $now->modify($modify))];
        $collector->method('collect')->willReturn([
            new ScheduleStruct('healthy', true, $now, $due('+1 hour')),
            new ScheduleStruct('stopped', true, $now->modify('-3 hours'), $due('-2 hours')),
            new ScheduleStruct('never', true, null, $due('+1 hour')),
            new ScheduleStruct('stateless', false, null, $due('+1 hour')),
            new ScheduleStruct('broken', error: 'boom'),
        ]);

        $this->authenticate([FroshToolsPrivileges::SCHEDULED_TASK_READ, 'scheduled_task:read']);
        $container = static::getContainer();
        $tool = new ScheduledTasksTool(
            $container->get('scheduled_task.repository'),
            $collector,
            $container->get(SystemConfigService::class),
            $container->get('parameter_bag'),
            $container->get(McpContextProvider::class),
        );

        $schedules = $tool(true)->data['symfonySchedules'];

        static::assertSame(['stopped', 'never', 'broken'], array_column($schedules, 'name'));
        static::assertSame([true, false, false], array_column($schedules, 'overdue'));
        static::assertSame([false, true, false], array_column($schedules, 'neverConsumed'));
        static::assertCount(5, $tool()->data['symfonySchedules']);
    }

    private function queueMessages(QueueAdapter $adapter): McpToolResult
    {
        $registry = $this->createStub(QueueRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('get')->willReturn($adapter);

        $this->authenticate([FroshToolsPrivileges::QUEUE_READ]);

        return (new QueueMessagesTool($registry, static::getContainer()->get(McpContextProvider::class)))('failed');
    }

    /**
     * @param list<string> $privileges
     */
    private function authenticate(array $privileges): void
    {
        if ($this->request === null) {
            $this->request = new Request();
            static::getContainer()->get(RequestStack::class)->push($this->request);
        }

        $source = new AdminApiSource(null);
        $source->setPermissions($privileges);
        $this->request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, new Context($source));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(string $class, array $arguments = []): McpToolResult
    {
        $tool = static::getContainer()->get($class);
        static::assertIsCallable($tool);

        $result = $tool(...$arguments);
        static::assertInstanceOf(McpToolResult::class, $result);

        return $result;
    }
}
