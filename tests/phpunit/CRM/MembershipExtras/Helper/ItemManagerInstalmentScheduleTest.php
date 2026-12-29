<?php

use CRM_MembershipExtras_Helper_ItemManagerInstalmentSchedule as Helper;

/**
 * Class CRM_MembershipExtras_Helper_ItemManagerInstalmentScheduleTest
 *
 * Season shortening with the Itemmanager period (pure calculation, no Itemmanager needed).
 *
 * @group headless
 */
class CRM_MembershipExtras_Helper_ItemManagerInstalmentScheduleTest extends BaseHeadlessTest {

  /**
   * Season April to March, counted in months.
   */
  private function season($startOn = '2026-04-01 00:00:00') {
    return ['period_start_on' => $startOn, 'period_type' => Helper::PERIOD_TYPE_MONTH];
  }

  public function testPeriodsPerInstalment() {
    $this->assertSame(1, Helper::getPeriodsPerInstalment('monthly'));
    $this->assertSame(3, Helper::getPeriodsPerInstalment('quarterly'));
    $this->assertSame(12, Helper::getPeriodsPerInstalment('annual'));
  }

  public function testInstalmentCountForPeriods() {
    $this->assertSame(12, Helper::getInstalmentCountForPeriods(12, 'monthly'));
    $this->assertSame(4, Helper::getInstalmentCountForPeriods(12, 'quarterly'));
    $this->assertSame(1, Helper::getInstalmentCountForPeriods(12, 'annual'));
    $this->assertSame(2, Helper::getInstalmentCountForPeriods('6', 'quarterly'));
  }

  /**
   * @dataProvider unfittingPeriods
   */
  public function testInstalmentCountForPeriodsRejectsUnfittingSchedule($periods, $schedule) {
    $this->expectException(CRM_Core_Exception::class);
    Helper::getInstalmentCountForPeriods($periods, $schedule);
  }

  public function unfittingPeriods() {
    return [
      'quarterly, not a multiple of 3' => [10, 'quarterly'],
      'quarterly, shorter than one quarter' => [2, 'quarterly'],
      'annual, shorter than a year' => [6, 'annual'],
      'no periods' => [0, 'monthly'],
    ];
  }

  /**
   * @dataProvider seasonPlans
   */
  public function testSeasonPlan($schedule, $start, $expectedStart, $expectedInstalments, $expectedFull) {
    $plan = Helper::getSeasonPlan($this->season(), 12, $schedule, new DateTime($start));

    $this->assertSame($expectedStart, $plan['start_date']->format('Y-m-d H:i:s'));
    $this->assertSame('2027-03-31', $plan['end_date']->format('Y-m-d'));
    $this->assertSame($expectedInstalments, $plan['instalments']);
    $this->assertSame($expectedFull, $plan['full_instalments']);
  }

  public function seasonPlans() {
    return [
      'monthly, start of season' => ['monthly', '2026-04-01', '2026-04-01 00:00:00', 12, 12],
      'monthly, before season: moved to season start' => ['monthly', '2026-03-10', '2026-04-01 00:00:00', 12, 12],
      'monthly, July: April to June dropped' => ['monthly', '2026-07-01', '2026-07-01 00:00:00', 9, 12],
      'monthly, time of day is dropped' => ['monthly', '2026-07-01 14:30:00', '2026-07-01 00:00:00', 9, 12],
      'monthly, January of the following year' => ['monthly', '2027-01-01', '2027-01-01 00:00:00', 3, 12],
      'monthly, last month' => ['monthly', '2027-03-01', '2027-03-01 00:00:00', 1, 12],
      'quarterly, start of season' => ['quarterly', '2026-04-01', '2026-04-01 00:00:00', 4, 4],
      'quarterly, July: one quarter dropped' => ['quarterly', '2026-07-01', '2026-07-01 00:00:00', 3, 4],
      'quarterly, August: started quarter counts' => ['quarterly', '2026-08-01', '2026-08-01 00:00:00', 3, 4],
      'quarterly, last month' => ['quarterly', '2027-03-01', '2027-03-01 00:00:00', 1, 4],
      'annual, mid season: one instalment' => ['annual', '2026-07-01', '2026-07-01 00:00:00', 1, 1],
    ];
  }

  public function testSeasonPlanStartDayBeforeSeasonDayCountsTheStartedMonth() {
    $plan = Helper::getSeasonPlan($this->season('2026-04-15 00:00:00'), 12, 'monthly', new DateTime('2026-07-10'));

    // Season months run from the 15th: 10 July is still in the month starting 15 June.
    $this->assertSame(10, $plan['instalments']);
    $this->assertSame('2027-04-14', $plan['end_date']->format('Y-m-d'));
  }

  public function testSeasonPlanDoesNotChangeTheGivenStartDate() {
    $start = new DateTime('2026-03-10 09:00:00');
    Helper::getSeasonPlan($this->season(), 12, 'monthly', $start);

    $this->assertSame('2026-03-10 09:00:00', $start->format('Y-m-d H:i:s'));
  }

  public function testNoSeasonPlanAfterTheSeason() {
    $this->assertNull(Helper::getSeasonPlan($this->season(), 12, 'monthly', new DateTime('2027-04-01')));
  }

  public function testNoSeasonPlanWithoutSeasonStart() {
    $this->assertNull(Helper::getSeasonPlan(['period_type' => Helper::PERIOD_TYPE_MONTH], 12, 'monthly', new DateTime('2026-07-01')));
  }

  public function testNoSeasonPlanIfPeriodIsNotCountedInMonths() {
    $period = ['period_start_on' => '2026-04-01', 'period_type' => 1];
    $this->assertNull(Helper::getSeasonPlan($period, 12, 'monthly', new DateTime('2026-07-01')));
  }

  public function testNoSeasonPlanWithoutPeriods() {
    $this->assertNull(Helper::getSeasonPlan($this->season(), 0, 'monthly', new DateTime('2026-07-01')));
  }

  public function testSeasonPlanRejectsUnfittingSchedule() {
    $this->expectException(CRM_Core_Exception::class);
    Helper::getSeasonPlan($this->season(), 10, 'quarterly', new DateTime('2026-07-01'));
  }

  public function testPaymentPlanSchedule() {
    $this->assertSame('monthly', Helper::getPaymentPlanSchedule('month', 1, 12));
    $this->assertSame('quarterly', Helper::getPaymentPlanSchedule('month', 3, 4));
    $this->assertSame('annual', Helper::getPaymentPlanSchedule('year', 1, 1));
    $this->assertNull(Helper::getPaymentPlanSchedule('month', 1, 9));
  }

  public function testPeriodsPerInstalmentOfQuartersAndYears() {
    $this->assertSame(1, Helper::getPeriodsPerInstalment('quarterly', 4));
    $this->assertSame(4, Helper::getPeriodsPerInstalment('annual', 4));
    $this->assertSame(1, Helper::getPeriodsPerInstalment('annual', 3));
    $this->assertSame(4, Helper::getInstalmentCountForPeriods(4, 'quarterly', 4));
    $this->assertSame(1, Helper::getInstalmentCountForPeriods(4, 'annual', 4));
  }

  /**
   * @dataProvider schedulesShorterThanThePeriod
   */
  public function testScheduleShorterThanThePeriodIsRejected($schedule, $periodType) {
    $this->expectException(CRM_Core_Exception::class);
    Helper::getPeriodsPerInstalment($schedule, $periodType);
  }

  public function schedulesShorterThanThePeriod() {
    return [['monthly', 4], ['monthly', 3], ['quarterly', 3]];
  }

  public function testSeasonPlanInQuartersAndYears() {
    $quarters = ['period_start_on' => '2026-04-01', 'period_type' => 4];
    $plan = Helper::getSeasonPlan($quarters, 4, 'quarterly', new DateTime('2026-08-01'));
    $this->assertSame([3, 4, '2027-03-31'], [$plan['instalments'], $plan['full_instalments'], $plan['end_date']->format('Y-m-d')]);

    $year = ['period_start_on' => '2026-04-01', 'period_type' => 3];
    $plan = Helper::getSeasonPlan($year, 1, 'annual', new DateTime('2026-04-01'));
    $this->assertSame([1, 1, '2027-03-31'], [$plan['instalments'], $plan['full_instalments'], $plan['end_date']->format('Y-m-d')]);
  }

}
