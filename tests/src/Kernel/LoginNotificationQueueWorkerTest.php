<?php

declare(strict_types=1);

namespace Drupal\Tests\login_monitor\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\login_monitor\LoginEventType;
use Drupal\login_monitor\Plugin\QueueWorker\LoginNotificationQueueWorker;
use Drupal\login_monitor\Service\LoginNotificationPayload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests retry backoff and rate-limit handling in LoginNotificationQueueWorker.
 */
#[Group('login_monitor')]
#[CoversClass(LoginNotificationQueueWorker::class)]
#[IgnoreDeprecations]
#[RunTestsInSeparateProcesses]
class LoginNotificationQueueWorkerTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'login_monitor',
    'options',
    'system',
    'system_mail_failure_test',
    'token',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('login_log');
    $this->installConfig(['login_monitor']);
    $this->config('login_monitor.settings')
      ->set('send_email_notifications', TRUE)
      ->set('email_recipient', 'admin@example.com')
      ->set('notification_rate_limit', 1)
      ->save();
  }

  /**
   * Tests exponential backoff delays and cleanup after three failed attempts.
   */
  public function testRetryBackoffAndFailureCleanup(): void {
    $GLOBALS['config']['system.mail']['interface']['default'] = 'test_php_mail_failure';

    $now = 1_700_000_000;
    $worker = $this->createWorkerAtTime($now);
    $item = $this->buildQueueItem('retry-item-1');

    // Attempt 1 fails and delays 60 seconds.
    try {
      $worker->processItem($item);
      $this->fail('Expected DelayedRequeueException on first failure.');
    }
    catch (DelayedRequeueException $exception) {
      $this->assertSame(60, $exception->getDelay());
    }

    // Attempt 2 before the backoff window elapses delays the remaining time.
    $worker = $this->createWorkerAtTime($now + 20);
    try {
      $worker->processItem($item);
      $this->fail('Expected DelayedRequeueException before backoff expires.');
    }
    catch (DelayedRequeueException $exception) {
      $this->assertSame(40, $exception->getDelay());
    }

    // Attempt 2 after 60s fails and delays 120 seconds.
    $worker = $this->createWorkerAtTime($now + 60);
    try {
      $worker->processItem($item);
      $this->fail('Expected DelayedRequeueException on second failure.');
    }
    catch (DelayedRequeueException $exception) {
      $this->assertSame(120, $exception->getDelay());
    }

    // Attempt 3 after 120s gives up cleanly and removes retry metadata.
    $worker = $this->createWorkerAtTime($now + 180);
    $worker->processItem($item);

    $retries = $this->container->get('keyvalue.expirable')->get('login_monitor.notification_retries');
    $this->assertNull($retries->get('retry-item-1'));
  }

  /**
   * Tests that retries do not get blocked by the per-IP rate limit.
   */
  public function testRetrySucceedsWithoutDoubleChargingRateLimit(): void {
    $previousMailBackend = $GLOBALS['config']['system.mail']['interface']['default'] ?? 'test_mail_collector';
    $GLOBALS['config']['system.mail']['interface']['default'] = 'test_php_mail_failure';

    $now = 1_700_000_000;
    $worker = $this->createWorkerAtTime($now);
    $item = $this->buildQueueItem('retry-item-2');

    // Attempt 1 consumes the single rate-limit slot (limit = 1) and fails.
    try {
      $worker->processItem($item);
      $this->fail('Expected DelayedRequeueException on first failure.');
    }
    catch (DelayedRequeueException $exception) {
      $this->assertSame(60, $exception->getDelay());
    }

    // Restore working mail backend; attempt 2 should still send.
    $GLOBALS['config']['system.mail']['interface']['default'] = $previousMailBackend;
    $this->container->get('config.factory')->reset('system.mail');
    $worker = $this->createWorkerAtTime($now + 60);
    $worker->processItem($item);

    $this->assertCount(1, $this->getMails(['id' => 'login_monitor_login_notify']));
    $retries = $this->container->get('keyvalue.expirable')->get('login_monitor.notification_retries');
    $this->assertNull($retries->get('retry-item-2'));
  }

  /**
   * Creates a queue worker pinned to the given current timestamp.
   */
  private function createWorkerAtTime(int $timestamp): LoginNotificationQueueWorker {
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn($timestamp);
    $time->method('getRequestTime')->willReturn($timestamp);

    return new LoginNotificationQueueWorker(
      [],
      'login_monitor_notifications',
      [],
      $this->container->get('login_monitor.notification_service'),
      $this->container->get('keyvalue.expirable'),
      $time,
      $this->container->get('logger.channel.login_monitor'),
    );
  }

  /**
   * Builds a valid queue item for the configured recipient.
   */
  private function buildQueueItem(string $notificationId): array {
    return [
      'notification_id' => $notificationId,
      'event_type' => LoginEventType::SuccessLogin,
      'payload' => new LoginNotificationPayload('192.0.2.25', 'PHPUnit', 'tester', 2),
      'recipient' => hash('sha256', 'admin@example.com'),
    ];
  }

}
