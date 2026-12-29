<?php

use CRM_MembershipExtras_Helper_ItemManagerInstalmentSchedule as Helper;
use CRM_MembershipExtras_Service_MembershipInstalmentsSchedule as MembershipInstalmentsSchedule;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;

/**
 * Class CRM_MembershipExtras_Service_ItemmanagerSeasonScheduleTest
 *
 * Instalment schedule taken from the Itemmanager period (needs the Itemmanager).
 *
 * @group headless
 */
class CRM_MembershipExtras_Service_ItemmanagerSeasonScheduleTest extends BaseHeadlessTest {

  private $membershipType;

  private $priceFieldValue;

  private $periodId;

  private $settingId;

  public function setUp(): void {
    $this->requireCompanion('org.stadtlandbeides.itemmanager');

    civicrm_api3('Setting', 'create', [
      'membershipextras_paymentplan_use_itemmanager_as_period_source' => 1,
      'membershipextras_paymentplan_enable_fixed_startdate' => 1,
      'membershipextras_paymentplan_fixed_day' => 1,
    ]);

    $type = MembershipTypeFabricator::fabricate([
      'name' => 'Test Season Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 120,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ]);
    $this->priceFieldValue = civicrm_api3('PriceFieldValue', 'get', [
      'sequential' => 1,
      'membership_type_id' => $type['id'],
      'options' => ['limit' => 1],
    ])['values'][0];
    $this->membershipType = CRM_Member_BAO_MembershipType::findById($type['id']);
    $this->membershipType->minimum_fee = $this->priceFieldValue['amount'];
    $this->membershipType->financial_type_id = $this->priceFieldValue['financial_type_id'];

    $priceSetId = civicrm_api3('PriceField', 'getvalue', ['return' => 'price_set_id', 'id' => $this->priceFieldValue['price_field_id']]);
    $this->periodId = \Civi\Api4\ItemmanagerPeriods::create(FALSE)->setValues([
      'price_set_id' => $priceSetId,
      'period_start_on' => '2026-04-01',
      'periods' => 12,
      'period_type' => Helper::PERIOD_TYPE_MONTH,
      'reverse' => FALSE,
      'hide' => FALSE,
    ])->execute()->first()['id'];
    $this->settingId = \Civi\Api4\ItemmanagerSettings::create(FALSE)->setValues([
      'price_field_value_id' => $this->priceFieldValue['id'],
      'itemmanager_periods_id' => $this->periodId,
      'enable_period_exception' => FALSE,
    ])->execute()->first()['id'];
  }

  private function priceValues() {
    return [$this->priceFieldValue['id'] => 1];
  }

  private function generate($schedule, $start, $join = NULL) {
    $service = new MembershipInstalmentsSchedule([$this->membershipType], $schedule);

    return $service->generate('EFT', new DateTime($start), NULL, $join ? new DateTime($join) : NULL, $this->priceValues());
  }

  private function dates(array $result) {
    return array_map(function ($instalment) {
      return $instalment->getInstalmentDate()->format('Y-m-d H:i:s');
    }, $result['instalments']);
  }

  private function amounts(array $result) {
    return array_map(function ($instalment) {
      return round($instalment->getInstalmentAmount()->getTotalAmount(), 2);
    }, $result['instalments']);
  }

  public function testPeriodsComeFromTheItemmanagerPeriod() {
    $data = Helper::getInstalmentCountBySchedule('monthly', new DateTime('2026-04-01'), $this->priceValues());

    $this->assertEquals(12, $data['InstalmentInterval']);
    $this->assertEquals($this->periodId, $data['ItemManagerPeriod']['id']);
    $this->assertEquals($this->settingId, $data['ItemManagerSettings']['id']);
  }

  public function testPeriodExceptionOfThePriceOptionWins() {
    \Civi\Api4\ItemmanagerSettings::update(FALSE)->addWhere('id', '=', $this->settingId)
      ->setValues(['enable_period_exception' => TRUE, 'exception_periods' => 6])->execute();

    $data = Helper::getInstalmentCountBySchedule('monthly', new DateTime('2026-04-01'), $this->priceValues());

    $this->assertEquals(6, $data['InstalmentInterval']);
  }

  /**
   * Four instalments of one year would be due one year apart; with months the exception stays possible.
   */
  public function testMoreInstalmentsThanYearsAreRejected() {
    \Civi\Api4\ItemmanagerPeriods::update(FALSE)->addWhere('id', '=', $this->periodId)
      ->setValues(['periods' => 1, 'period_type' => 3])->execute();
    \Civi\Api4\ItemmanagerSettings::update(FALSE)->addWhere('id', '=', $this->settingId)
      ->setValues(['enable_period_exception' => TRUE, 'exception_periods' => 4])->execute();

    ob_start();
    try {
      Helper::getInstalmentCountBySchedule('annual', new DateTime('2026-04-01'), $this->priceValues());
      $this->fail('the selection has to be rejected');
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
      $response = json_decode(ob_get_contents(), TRUE);
    }
    finally {
      ob_end_clean();
    }
    $this->assertTrue($response['is_error']);
    $this->assertStringContainsString('period exception', $response['error_message']);
  }

  public function testWholeSeasonMonthly() {
    $result = $this->generate('monthly', '2026-04-01');

    $this->assertCount(12, $result['instalments']);
    $this->assertSame('2026-04-01 00:00:00', $this->dates($result)[0]);
    $this->assertSame('2027-03-01 00:00:00', $this->dates($result)[11]);
    $this->assertSame(array_fill(0, 12, 10.0), $this->amounts($result));
    $this->assertEquals(120, $result['total_amount']);
    $this->assertSame(0, $result['dropped_instalments']);
  }

  public function testStartWithinTheSeasonDropsEarlierInstalmentsAndKeepsTheAmount() {
    $result = $this->generate('monthly', '2026-07-15', '2026-06-20');

    // Aligned to 1 July: April, May and June are dropped, each instalment stays 120 / 12.
    $this->assertCount(9, $result['instalments']);
    $this->assertSame('2026-07-01 00:00:00', $this->dates($result)[0]);
    $this->assertSame('2027-03-01 00:00:00', $this->dates($result)[8]);
    $this->assertSame(array_fill(0, 9, 10.0), $this->amounts($result));
    $this->assertEquals(90, $result['total_amount']);
    $this->assertSame(3, $result['dropped_instalments']);
    $this->assertEquals(120, $result['season_total_amount']);
  }

  public function testJoinInTheMiddleOfAMonthStartsWithTheNextFirst() {
    $result = $this->generate('monthly', '2026-07-15', '2026-07-15');

    $this->assertCount(8, $result['instalments']);
    $this->assertSame('2026-08-01 00:00:00', $this->dates($result)[0]);
  }

  public function testStartBeforeTheSeasonIsMovedToTheSeasonStart() {
    $result = $this->generate('monthly', '2026-02-10');

    $this->assertCount(12, $result['instalments']);
    $this->assertSame('2026-04-01 00:00:00', $this->dates($result)[0]);
  }

  public function testQuarterlyWithinTheSeason() {
    $result = $this->generate('quarterly', '2026-07-01');

    $this->assertSame(['2026-07-01 00:00:00', '2026-10-01 00:00:00', '2027-01-01 00:00:00'], $this->dates($result));
    $this->assertSame([30.0, 30.0, 30.0], $this->amounts($result));
    $this->assertSame(1, $result['dropped_instalments']);
  }

  public function testAllInstalmentsAreOnTheFirstAtMidnight() {
    foreach ($this->dates($this->generate('monthly', '2026-09-23 17:45:00', '2026-08-01')) as $date) {
      $this->assertStringEndsWith('-01 00:00:00', $date);
    }
  }

  public function testScheduleNotFittingThePeriodsIsRejected() {
    \Civi\Api4\ItemmanagerPeriods::update(FALSE)->addWhere('id', '=', $this->periodId)->setValues(['periods' => 10])->execute();

    $this->expectException(CRM_Core_Exception::class);
    $this->generate('quarterly', '2026-04-01');
  }

  public function testReversePeriodPricesEachPeriod() {
    \Civi\Api4\ItemmanagerPeriods::update(FALSE)->addWhere('id', '=', $this->periodId)->setValues(['reverse' => TRUE])->execute();

    $result = $this->generate('monthly', '2026-04-01');

    // "Price per period": the price of the option is the amount of one month.
    $this->assertCount(12, $result['instalments']);
    $this->assertSame(array_fill(0, 12, 120.0), $this->amounts($result));
  }

  private function setPeriod(array $values) {
    \Civi\Api4\ItemmanagerPeriods::update(FALSE)->addWhere('id', '=', $this->periodId)->setValues($values)->execute();
  }

  public function testPeriodInQuarters() {
    $this->setPeriod(['periods' => 4, 'period_type' => 4]);
    $result = $this->generate('quarterly', '2026-04-01');

    $this->assertSame(['2026-04-01 00:00:00', '2026-07-01 00:00:00', '2026-10-01 00:00:00', '2027-01-01 00:00:00'], $this->dates($result));
    $this->assertSame([30.0, 30.0, 30.0, 30.0], $this->amounts($result));
    $this->assertSame('2027-03-31', $result['membership_end_date']);
  }

  public function testReversePriceInQuartersIsThePriceOfOneQuarter() {
    $this->setPeriod(['periods' => 4, 'period_type' => 4, 'reverse' => TRUE]);
    $this->assertSame(array_fill(0, 4, 120.0), $this->amounts($this->generate('quarterly', '2026-04-01')));
  }

  public function testPeriodOfOneYear() {
    $this->setPeriod(['periods' => 1, 'period_type' => 3]);
    $result = $this->generate('annual', '2026-04-01');

    $this->assertSame(['2026-04-01 00:00:00'], $this->dates($result));
    $this->assertSame([120.0], $this->amounts($result));
    $this->assertSame('2027-03-31', $result['membership_end_date']);
  }

  public function testInstalmentsOfTwoYearsAreAYearApart() {
    $this->setPeriod(['periods' => 2, 'period_type' => 3]);
    $this->assertSame(['2026-04-01 00:00:00', '2027-04-01 00:00:00'], $this->dates($this->generate('annual', '2026-04-01')));
  }

  public function testMonthlyScheduleOfAYearlyPriceIsRejected() {
    $this->setPeriod(['periods' => 1, 'period_type' => 3]);
    $this->expectException(CRM_Core_Exception::class);
    $this->expectExceptionMessage('Annual');
    $this->generate('monthly', '2026-04-01');
  }

  public function testOnlyFittingSchedulesAreOffered() {
    $options = ['monthly' => 'M', 'quarterly' => 'Q', 'annual' => 'A'];
    $offered = function () use ($options) {
      return array_keys(Helper::filterSchedules($options, array_keys($this->priceValues())));
    };
    $this->assertSame(['monthly', 'quarterly', 'annual'], $offered());
    $this->setPeriod(['periods' => 4, 'period_type' => 4]);
    $this->assertSame(['quarterly', 'annual'], $offered());
    $this->setPeriod(['periods' => 1, 'period_type' => 3]);
    $this->assertSame(['annual'], $offered());
  }

}
