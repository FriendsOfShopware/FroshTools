<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Security\Subscriber;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Customer\Event\CustomerAccountRecoverRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
final class RecoveryActivitySubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire(service: 'monolog.logger.system_activity')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            UserRecoveryRequestEvent::EVENT_NAME => 'onRecoveryRequested',
            CustomerAccountRecoverRequestEvent::EVENT_NAME => 'onRecoveryRequested',
        ];
    }

    public function onRecoveryRequested(UserRecoveryRequestEvent|CustomerAccountRecoverRequestEvent $event): void
    {
        $isUser = $event instanceof UserRecoveryRequestEvent;
        $targetId = $isUser ? $this->getRecoveryUserId($event) : $event->getCustomerId();
        $this->logger->info($isUser ? 'user:recovery_requested' : 'customer:recovery_requested', [
            'actorType' => 'anonymous',
            'entityId' => $targetId,
        ]);
    }

    private function getRecoveryUserId(UserRecoveryRequestEvent $event): string
    {
        // Shopware 6.6 and older 6.7 patches do not have getRecoveryData().
        // @phpstan-ignore function.alreadyNarrowedType
        if (method_exists($event, 'getRecoveryData')) {
            return $event->getRecoveryData()->getUserId();
        }

        // Only reached on Shopware versions that still use the recovery entity.
        // @phpstan-ignore method.deprecated, method.deprecatedClass
        return $event->getUserRecovery()->getUserId();
    }
}
