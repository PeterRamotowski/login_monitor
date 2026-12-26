<?php

declare(strict_types=1);

namespace Drupal\Tests\login_monitor\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\login_monitor\Service\LoginReportScheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests calendar period calculation and partial-coverage detection.
 */
#[Group('login_monitor')]
#[CoversClass(LoginReportScheduler::class)]
#[IgnoreDeprecations]
#[RunTestsInSeparateProcesses]
class LoginReportSchedulerTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'login_monitor',
    'options',
    'system',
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
    $this->config('system.site')
      ->set('name', 'Test Site')
      ->save();
  }

  /**
   * Covers a DST short day and a missed monthly cron run.
   */
  public function testCalendarPeriods(): void {
    $time = $this->createStub(TimeInterface::class);
    $previous = date_default_timezone_get();
    date_default_timezone_set('Europe/Warsaw');
    try {
      $time->method('getRequestTime')->willReturn(strtotime('2026-03-30 12:00'));
      $scheduler = new LoginReportScheduler($time, $this->container->get('state'));
      $day = $scheduler->getDailyPeriodIfDue();
      $this->assertSame(23 * 3600, $day['end'] - $day['start'] + 1);
      $this->assertSame(strtotime('2026-03-23'), $scheduler->getWeeklyPeriodIfDue()['start']);
      $scheduler->markSent('weekly');
      $this->assertNull($scheduler->getWeeklyPeriodIfDue());
      $this->assertSame(strtotime('2026-02-01'), $scheduler->getMonthlyPeriodIfDue()['start']);
    }
    finally {
      date_default_timezone_set($previous);
    }
  }

  /**
   * Tests partial coverage detection and report email notice.
   */
  public function testHasPartialCoverageAndReportNotice(): void {
    $state = $this->container->get('state');
    $scheduler = $this->container->get('login_monitor.report_scheduler');

    $period = $scheduler->getMonthlyPeriodIfDue();
    $this->assertNotNull($period);
    $this->assertFalse($scheduler->hasPartialCoverage($period['start']));

    $state->set('login_monitor.cleanup_cutoff', $period['start'] + 3600);
    $this->assertTrue($scheduler->hasPartialCoverage($period['start']));

    $this->config('login_monitor.settings')
      ->set('enable_email_reports', TRUE)
      ->set('report_frequency', 'monthly')
      ->set('report_recipient', 'reports@example.com')
      ->save();

    $reportService = $this->container->get('login_monitor.report_service');
    $reportService->processScheduledReports();

    $mails = $this->getMails(['id' => 'login_monitor_login_report']);
    $this->assertCount(1, $mails);
    $this->assertStringContainsString('Partial report.', $mails[0]['body']);
  }

}
