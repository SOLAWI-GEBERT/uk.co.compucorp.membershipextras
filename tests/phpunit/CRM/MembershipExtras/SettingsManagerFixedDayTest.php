<?php

use CRM_MembershipExtras_SettingsManager as SettingsManager;

/**
 * Class CRM_MembershipExtras_SettingsManagerFixedDayTest
 *
 * Instalments on a fixed day of the month (the 1st) at 00:00.
 *
 * @group headless
 */
class CRM_MembershipExtras_SettingsManagerFixedDayTest extends BaseHeadlessTest {

  private function setFixedDay($enabled, $day) {
    civicrm_api3('Setting', 'create', [
      'membershipextras_paymentplan_enable_fixed_startdate' => $enabled,
      'membershipextras_paymentplan_fixed_day' => $day,
    ]);
  }

  private function align($start, $join = NULL) {
    return SettingsManager::alignToFixedDay(new DateTime($start), $join ? new DateTime($join) : NULL)->format('Y-m-d H:i:s');
  }

  public function testDisabledSettingLeavesStartDateUntouched() {
    $this->setFixedDay(0, 1);
    $start = new DateTime('2026-07-15 10:30:00');

    $this->assertSame($start, SettingsManager::alignToFixedDay($start));
  }

  public function testFixedDayZeroLeavesStartDateUntouched() {
    $this->setFixedDay(1, 0);

    $this->assertSame('2026-07-15 10:30:00', $this->align('2026-07-15 10:30:00'));
  }

  public function testStartIsMovedToFirstOfItsMonthAtMidnight() {
    $this->setFixedDay(1, 1);

    $this->assertSame('2026-07-01 00:00:00', $this->align('2026-07-15 10:30:00'));
    $this->assertSame('2026-07-01 00:00:00', $this->align('2026-07-01 23:59:59'));
    $this->assertSame('2026-07-01 00:00:00', $this->align('2026-07-31'));
  }

  public function testGivenStartDateIsNotChanged() {
    $this->setFixedDay(1, 1);
    $start = new DateTime('2026-07-15 10:30:00');
    SettingsManager::alignToFixedDay($start);

    $this->assertSame('2026-07-15 10:30:00', $start->format('Y-m-d H:i:s'));
  }

  public function testFirstInstalmentIsNotBeforeTheMemberJoined() {
    $this->setFixedDay(1, 1);

    $this->assertSame('2026-08-01 00:00:00', $this->align('2026-07-15', '2026-07-15'));
    $this->assertSame('2026-07-01 00:00:00', $this->align('2026-07-15', '2026-07-01'));
    $this->assertSame('2026-07-01 00:00:00', $this->align('2026-07-15', '2026-06-20'));
  }

  public function testJoinInDecemberMovesToJanuaryOfNextYear() {
    $this->setFixedDay(1, 1);

    $this->assertSame('2027-01-01 00:00:00', $this->align('2026-12-15', '2026-12-15'));
  }

  public function testFixedDayBeyondEndOfMonthIsLimitedToLastDay() {
    $this->setFixedDay(1, 31);

    $this->assertSame('2027-02-28 00:00:00', $this->align('2027-02-10'));
    $this->assertSame('2026-04-30 00:00:00', $this->align('2026-04-10'));
    // The aligned day (31 January) is not before the join date, so it stays in January.
    $this->assertSame('2027-01-31 00:00:00', $this->align('2027-01-10', '2027-01-20'));
  }

  public function testOtherFixedDay() {
    $this->setFixedDay(1, 15);

    $this->assertSame('2026-07-15 00:00:00', $this->align('2026-07-03'));
    $this->assertSame('2026-08-15 00:00:00', $this->align('2026-07-20', '2026-07-20'));
  }

}
