<?php

declare(strict_types=1);

namespace Drupal\Tests\login_monitor\Kernel;

use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\login_monitor\LoginEventType;
use Drupal\login_monitor\Service\LoginNotificationDispatcher;
use Drupal\login_monitor\Service\LoginNotificationPayload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

/**
 * Tests the notification delivery modes of the dispatcher.
 */
#[Group('login_monitor')]
#[CoversClass(LoginNotificationDispatcher::class)]
#[IgnoreDeprecations]
#[RunTestsInSeparateProcesses]
class LoginNotificationDispatcherTest extends KernelTestBase {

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
      ->save();
  }

  /**
   * Verifies that disabled events never enter the queue.
   */
  public function testDisabledNotifications(): void {
    $this->config('login_monitor.settings')->set('send_email_notifications', FALSE)->save();
    foreach (['immediate', 'delayed', 'deferred'] as $mode) {
      $this->dispatch($mode)->destruct();
    }
    $this->assertSame(0, $this->getQueueSize());
    $this->assertCount(0, $this->getMails());
  }

  /**
   * Prevents pending notifications from changing recipients.
   */
  public function testChangedRecipient(): void {
    $dispatcher = $this->dispatch('deferred');
    $this->config('login_monitor.settings')->set('email_recipient', 'new@example.com')->save();
    $dispatcher->destruct();
    $this->assertCount(0, $this->getMails());
    $this->assertSame(0, $this->getQueueSize());
  }

  /**
   * Does not claim another event after a refused enqueue.
   */
  public function testQueueRefusal(): void {
    $queue = $this->createMock(QueueInterface::class);
    $queue->expects($this->once())->method('createItem')->willReturn(FALSE);
    $queue->expects($this->never())->method('claimItem');
    $factory = $this->createStub(QueueFactory::class);
    $factory->method('get')->willReturn($queue);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error');
    $dispatcher = new LoginNotificationDispatcher(
      $this->container->get('config.factory'),
      $this->container->get('login_monitor.notification_service'),
      $factory,
      $this->container->get('plugin.manager.queue_worker'),
      $logger,
    );
    $dispatcher->dispatch(LoginEventType::SuccessLogin, new LoginNotificationPayload('192.0.2.1', NULL, 'test', 2));
    $dispatcher->destruct();
  }

  /**
   * Tests that new installs default to deferred delivery.
   */
  public function testDefaultModeIsDeferred(): void {
    $this->assertSame('deferred', $this->config('login_monitor.settings')->get('notification_delivery'));
  }

  /**
   * Tests that deferred mode queues first and sends after the response.
   */
  public function testDeferredModeSendsOnDestruct(): void {
    $dispatcher = $this->dispatch('deferred');

    $this->assertSame(1, $this->getQueueSize());
    $this->assertCount(0, $this->getMails());

    $dispatcher->destruct();

    $this->assertSame(0, $this->getQueueSize());
    $this->assertCount(1, $this->getMails(['id' => 'login_monitor_login_notify']));
  }

  /**
   * Tests that a failed deferred send stays queued for cron.
   */
  public function testDeferredModeKeepsFailedItemQueued(): void {
    // Kernel tests override system.mail in $GLOBALS['config'].
    $GLOBALS['config']['system.mail']['interface']['default'] = 'test_php_mail_failure';
    $dispatcher = $this->dispatch('deferred');

    $dispatcher->destruct();

    $this->assertSame(1, $this->getQueueSize());
  }

  /**
   * Tests that delayed mode leaves the notification for cron.
   */
  public function testDelayedModeWaitsForCron(): void {
    $dispatcher = $this->dispatch('delayed');
    $dispatcher->destruct();

    $this->assertSame(1, $this->getQueueSize());
    $this->assertCount(0, $this->getMails());
  }

  /**
   * Tests that immediate mode sends during the request without queueing.
   */
  public function testImmediateModeSendsDirectly(): void {
    $this->dispatch('immediate');

    $this->assertSame(0, $this->getQueueSize());
    $this->assertCount(1, $this->getMails(['id' => 'login_monitor_login_notify']));
  }

  /**
   * Dispatches one successful-login notification in the given mode.
   *
   * @param string $mode
   *   The notification delivery mode.
   *
   * @return \Drupal\login_monitor\Service\LoginNotificationDispatcher
   *   The dispatcher service that handled the notification.
   */
  private function dispatch(string $mode): LoginNotificationDispatcher {
    $this->config('login_monitor.settings')->set('notification_delivery', $mode)->save();
    $dispatcher = $this->container->get('login_monitor.notification_dispatcher');
    $dispatcher->dispatch(
      LoginEventType::SuccessLogin,
      new LoginNotificationPayload('192.0.2.10', 'PHPUnit', 'tester', 2),
    );
    return $dispatcher;
  }

  /**
   * Returns the number of items in the notification queue.
   *
   * @return int
   *   The queue size.
   */
  private function getQueueSize(): int {
    return $this->container->get('queue')
      ->get(LoginNotificationDispatcher::QUEUE_NAME)
      ->numberOfItems();
  }

}
