<?php

declare(strict_types=1);

namespace Drupal\login_monitor\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DestructableInterface;
use Drupal\Core\Queue\DelayableQueueInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\login_monitor\LoginEventType;
use Psr\Log\LoggerInterface;

/**
 * Routes login notifications to immediate, deferred, or cron delivery.
 */
final class LoginNotificationDispatcher implements DestructableInterface {

  /**
   * The queue holding notification snapshots.
   */
  public const QUEUE_NAME = 'login_monitor_notifications';

  /**
   * Seconds a queue item stays claimed while it is sent after the response.
   */
  private const DEFERRED_LEASE_TIME = 60;

  /**
   * Number of notifications queued in deferred mode during this request.
   */
  private int $deferredCount = 0;

  /**
   * Constructs a LoginNotificationDispatcher.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The configuration factory.
   * @param \Drupal\login_monitor\Service\LoginNotificationService $notificationService
   *   The notification service for immediate email delivery.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory for queued delivery.
   * @param \Drupal\Core\Queue\QueueWorkerManagerInterface $queueWorkerManager
   *   The queue worker manager used to send deferred notifications.
   * @param \Psr\Log\LoggerInterface $logger
   *   The login monitor logger.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoginNotificationService $notificationService,
    private readonly QueueFactory $queueFactory,
    private readonly QueueWorkerManagerInterface $queueWorkerManager,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Dispatches a notification for the given event using the configured mode.
   *
   * @param \Drupal\login_monitor\LoginEventType $eventType
   *   The login event type.
   * @param \Drupal\login_monitor\Service\LoginEventDataInterface $loginEventData
   *   The login event data or a pre-captured payload snapshot.
   */
  public function dispatch(LoginEventType $eventType, LoginEventDataInterface $loginEventData): void {
    $recipient = $this->notificationService->recipient();
    if ($recipient === '') {
      return;
    }
    $mode = $this->configFactory->get('login_monitor.settings')->get('notification_delivery') ?? 'deferred';
    if (!in_array($mode, ['deferred', 'delayed'], TRUE)) {
      $this->notificationService->sendEmailNotification($eventType, $loginEventData);
      return;
    }

    $payload = $loginEventData instanceof LoginEventData
      ? LoginNotificationPayload::fromLoginEventData($loginEventData)
      : $loginEventData;
    $accepted = $this->getQueue()->createItem([
      'notification_id' => bin2hex(random_bytes(16)),
      'event_type' => $eventType,
      'payload' => $payload,
      'recipient' => hash('sha256', $recipient),
    ]);
    if ($accepted === FALSE) {
      $this->logger->error('Could not queue a login notification.');
    }
    elseif ($mode === 'deferred') {
      $this->deferredCount++;
    }
  }

  /**
   * Drains up to one queued item per accepted deferred notification.
   */
  public function destruct(): void {
    if ($this->deferredCount === 0) {
      return;
    }

    $queue = $this->getQueue();
    $worker = $this->queueWorkerManager->createInstance(self::QUEUE_NAME);
    $remaining = $this->deferredCount;
    $this->deferredCount = 0;

    while ($remaining > 0) {
      $item = $queue->claimItem(self::DEFERRED_LEASE_TIME);
      if (!is_object($item)) {
        return;
      }
      $remaining--;
      try {
        $worker->processItem($item->data);
        $queue->deleteItem($item);
      }
      catch (DelayedRequeueException $exception) {
        if ($queue instanceof DelayableQueueInterface) {
          $queue->delayItem($item, $exception->getDelay());
        }
        // Other backends make the item available when its lease expires.
      }
      catch (\Throwable $exception) {
        $queue->releaseItem($item);
        $this->logger->warning(
          'Deferred login notification left in the queue for cron: @message',
          ['@message' => $exception->getMessage()],
        );
        return;
      }
    }
  }

  /**
   * Returns the notification queue.
   *
   * @return \Drupal\Core\Queue\QueueInterface
   *   The reliable notification queue.
   */
  private function getQueue(): QueueInterface {
    return $this->queueFactory->get(self::QUEUE_NAME, TRUE);
  }

}
