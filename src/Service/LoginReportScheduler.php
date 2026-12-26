<?php

declare(strict_types=1);

namespace Drupal\login_monitor\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\StateInterface;

/**
 * Determines which login report periods are currently due for sending.
 *
 * Stores last-sent timestamps in the State API (not configuration) so that
 * runtime operational data is never exported to code via drush config:export.
 */
final class LoginReportScheduler {

  /**
   * State key prefix for report timestamps.
   */
  private const STATE_PREFIX = 'login_monitor.last_report.';

  /**
   * Constructs a LoginReportScheduler.
   *
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state API service.
   */
  public function __construct(
    private readonly TimeInterface $time,
    private readonly StateInterface $state,
  ) {}

  /**
   * Checks whether cleanup has reached the reporting period.
   */
  public function hasPartialCoverage(int $start): bool {
    return $this->state->get('login_monitor.cleanup_cutoff', 0) > $start;
  }

  /**
   * Returns a time-period array when a daily report is due, or NULL otherwise.
   *
   * @return array{start: int, end: int}|null
   *   Period boundaries, or NULL when no report is due.
   */
  public function getDailyPeriodIfDue(): ?array {
    return $this->period('daily', 'today', '-1 day');
  }

  /**
   * Returns a time-period array when a weekly report is due, or NULL otherwise.
   *
   * @return array{start: int, end: int}|null
   *   Period boundaries, or NULL when no report is due.
   */
  public function getWeeklyPeriodIfDue(): ?array {
    return $this->period('weekly', 'monday this week', '-1 week');
  }

  /**
   * Returns a monthly period array when a report is due, or NULL otherwise.
   *
   * @return array{start: int, end: int}|null
   *   Period boundaries, or NULL when no report is due.
   */
  public function getMonthlyPeriodIfDue(): ?array {
    return $this->period('monthly', 'first day of this month', '-1 month');
  }

  /**
   * Returns the most recent complete calendar period once.
   */
  private function period(string $frequency, string $boundary, string $interval): ?array {
    $end = $this->getDateTime($this->time->getRequestTime())->modify($boundary)->setTime(0, 0);
    if ($this->getLastSent($frequency) >= $end->getTimestamp()) {
      return NULL;
    }
    return [
      'start' => $end->modify($interval)->getTimestamp(),
      'end' => $end->getTimestamp() - 1,
    ];
  }

  /**
   * Records the last-sent timestamp for the given report frequency.
   *
   * @param string $frequency
   *   One of 'daily', 'weekly', or 'monthly'.
   */
  public function markSent(string $frequency): void {
    $this->state->set(self::STATE_PREFIX . $frequency, $this->time->getRequestTime());
  }

  /**
   * Returns the last-sent timestamp for the given frequency.
   *
   * @param string $frequency
   *   One of 'daily', 'weekly', or 'monthly'.
   *
   * @return int
   *   Unix timestamp of the last sent report, or 0 if never sent.
   */
  private function getLastSent(string $frequency): int {
    return (int) $this->state->get(self::STATE_PREFIX . $frequency, 0);
  }

  /**
   * Returns a DateTimeImmutable set to the site default timezone.
   *
   * @param int $timestamp
   *   The Unix timestamp to convert.
   *
   * @return \DateTimeImmutable
   *   DateTime in the site timezone.
   */
  private function getDateTime(int $timestamp): \DateTimeImmutable {
    return (new \DateTimeImmutable('@' . $timestamp))
      ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
  }

}
