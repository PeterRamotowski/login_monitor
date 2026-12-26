<?php

declare(strict_types=1);

namespace Drupal\login_monitor\Plugin\QueueWorker;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\login_monitor\LoginEventType;
use Drupal\login_monitor\Service\LoginNotificationPayload;
use Drupal\login_monitor\Service\LoginNotificationService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes queued login notification emails.
 *
 * Queue items are created when the notification delivery mode is "delayed"
 * (sent during cron) or "deferred" (sent right after the response, with cron
 * retrying failures). Each item holds a LoginEventType and a
 * LoginNotificationPayload snapshot captured at the time of the login event.
 */
#[QueueWorker(
  id: 'login_monitor_notifications',
  title: new TranslatableMarkup('Login monitor notifications'),
  cron: ['time' => 30],
)]
final class LoginNotificationQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * The login notification service.
   */
  protected readonly LoginNotificationService $notificationService;

  /**
   * Constructs a LoginNotificationQueueWorker.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    LoginNotificationService $notification_service,
    protected readonly KeyValueExpirableFactoryInterface $keyValue,
    protected readonly TimeInterface $time,
    protected readonly LoggerChannelInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->notificationService = $notification_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('login_monitor.notification_service'),
      $container->get('keyvalue.expirable'),
      $container->get('datetime.time'),
      $container->get('logger.channel.login_monitor'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem(mixed $data): void {
    $recipient = $this->notificationService->recipient();
    if (!is_array($data) || $recipient === '' || ($data['recipient'] ?? NULL) !== hash('sha256', $recipient)) {
      return;
    }

    $eventType = $data['event_type'] ?? NULL;
    $payload = $data['payload'] ?? NULL;

    if (!$eventType instanceof LoginEventType || !$payload instanceof LoginNotificationPayload) {
      return;
    }

    $id = $data['notification_id'] ?? NULL;
    if (!is_string($id) || $id === '') {
      return;
    }

    $retries = $this->keyValue->get('login_monitor.notification_retries');
    $retry = $retries->get($id);
    $now = $this->time->getCurrentTime();
    if (($retry['after'] ?? 0) > $now) {
      throw new DelayedRequeueException($retry['after'] - $now);
    }

    $attempt = ($retry['attempt'] ?? 0) + 1;
    if ($this->notificationService->sendEmailNotification($eventType, $payload, $attempt > 1)) {
      if ($retry) {
        $retries->delete($id);
      }
      return;
    }
    if ($attempt >= 3) {
      $retries->delete($id);
      $this->logger->error('Login alert delivery failed after three attempts.');
      return;
    }

    $delay = 60 * $attempt;
    $retries->setWithExpire($id, [
      'attempt' => $attempt,
      'after' => $now + $delay,
    ], 30 * 86400);
    throw new DelayedRequeueException($delay);
  }

}
