<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Security\Subscriber;

use Frosh\Tools\Components\Security\Subscriber\RecoveryActivitySubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Customer\Event\CustomerAccountRecoverRequestEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity;
use Shopware\Core\System\User\Recovery\UserRecoveryRecipientStruct;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryStruct;
use Symfony\Component\EventDispatcher\EventDispatcher;

/** @internal */
#[Package('framework')]
#[CoversClass(RecoveryActivitySubscriber::class)]
class RecoveryActivitySubscriberTest extends TestCase
{
    public function testUserRecoveryRecordsTargetWithoutResetUrl(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('user:recovery_requested', ['actorType' => 'anonymous', 'entityId' => 'user']);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RecoveryActivitySubscriber($logger));
        $event = new UserRecoveryRequestEvent($this->createUserRecovery(), 'https://example.com/secret-reset-token', Context::createDefaultContext());
        $dispatcher->dispatch($event, UserRecoveryRequestEvent::EVENT_NAME);
    }

    public function testCustomerRecoveryUsesItsOwnTarget(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('customer:recovery_requested', ['actorType' => 'anonymous', 'entityId' => 'customer']);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RecoveryActivitySubscriber($logger));
        $event = static::createStub(CustomerAccountRecoverRequestEvent::class);
        $event->method('getCustomerId')->willReturn('customer');
        $dispatcher->dispatch($event, CustomerAccountRecoverRequestEvent::EVENT_NAME);
    }

    private function createUserRecovery(): UserRecoveryStruct|UserRecoveryEntity
    {
        if (class_exists(UserRecoveryStruct::class)) {
            return new UserRecoveryStruct(
                recoveryId: 'recovery',
                userId: 'user',
                username: 'admin',
                createdAt: null,
                user: new UserRecoveryRecipientStruct('admin@example.com', 'Test', 'User'),
            );
        }

        $recovery = new UserRecoveryEntity();
        $recovery->setId('recovery');
        $recovery->setUserId('user');

        return $recovery;
    }
}
