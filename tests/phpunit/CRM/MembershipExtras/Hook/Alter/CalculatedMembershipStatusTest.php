<?php

use CRM_MembershipExtras_Hook_Alter_CalculatedMembershipStatus as CalculatedMembershipStatus;
use CRM_MembershipExtras_Test_Fabricator_Contact as ContactFabricator;
use CRM_MembershipExtras_Test_Fabricator_Contribution as ContributionFabricator;
use CRM_MembershipExtras_Test_Fabricator_Membership as MembershipFabricator;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Fabricator_RecurringContribution as RecurringContributionFabricator;

/**
 * Class CRM_MembershipExtras_Hook_Alter_CalculatedMembershipStatusTest
 *
 * Membership status rules with the events "in arrears" / "no longer in arrears".
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_Alter_CalculatedMembershipStatusTest extends BaseHeadlessTest {

  private $contactId;

  private $membershipTypeId;

  private $currentStatus;

  public function setUp(): void {
    $this->contactId = ContactFabricator::fabricate()['id'];
    $this->membershipTypeId = MembershipTypeFabricator::fabricate([
      'name' => 'Test Status Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 120,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ])['id'];
    $this->currentStatus = civicrm_api3('MembershipStatus', 'getsingle', ['name' => 'Current']);
    $this->resetStatusCache();
  }

  public function tearDown(): void {
    $this->resetStatusCache();
  }

  /**
   * The hook class caches the status rules for the whole request.
   */
  private function resetStatusCache() {
    $property = new ReflectionProperty(CalculatedMembershipStatus::class, 'memberShipStatuses');
    $property->setValue(NULL, []);
  }

  public function testMembershipWithOverdueInstalmentIsInArrears() {
    $overdue = $this->createArrearsStatus();
    $membershipId = $this->createPaymentPlanMembership(['-20 days' => 'Pending', '+10 days' => 'Pending']);

    $this->assertSame($overdue['name'], $this->calculate($membershipId)['name']);
  }

  public function testCoreStatusCalculationUsesTheArrearsRule() {
    $overdue = $this->createArrearsStatus();
    $membershipId = $this->createPaymentPlanMembership(['-20 days' => 'Pending']);

    $status = CRM_Member_BAO_MembershipStatus::getMembershipStatusByDate(
      date('Y-m-d', strtotime('-2 months')), date('Y-m-d', strtotime('+10 months')), date('Y-m-d', strtotime('-2 months')),
      'now', TRUE, $this->membershipTypeId, ['id' => $membershipId]
    );

    $this->assertEquals($overdue['id'], $status['id']);
  }

  public function testInstalmentsDueInTheFutureAreNoArrears() {
    $this->createArrearsStatus();
    $membershipId = $this->createPaymentPlanMembership(['-20 days' => 'Completed', '+10 days' => 'Pending']);

    $this->assertSame('Current', $this->calculate($membershipId)['name']);
  }

  public function testCancelledPaymentPlanIsNotInArrears() {
    $this->createArrearsStatus();
    $membershipId = $this->createPaymentPlanMembership(['-20 days' => 'Pending']);
    $cancelled = CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', 'Cancelled');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET contribution_status_id = $cancelled WHERE contact_id = {$this->contactId}");

    $this->assertSame('Current', $this->calculate($membershipId)['name']);
  }

  public function testGracePeriodOfTheRuleIsRespected() {
    $overdue = $this->createArrearsStatus(['start_event_adjust_unit' => 'day', 'start_event_adjust_interval' => 30]);
    $recent = $this->createPaymentPlanMembership(['-20 days' => 'Pending']);
    $old = $this->createPaymentPlanMembership(['-40 days' => 'Pending']);

    $this->assertSame('Current', $this->calculate($recent)['name']);
    $this->assertSame($overdue['name'], $this->calculate($old)['name']);
  }

  public function testRuleBehindTheCalculatedStatusIsNotConsidered() {
    $this->createArrearsStatus(['weight' => 99]);
    $membershipId = $this->createPaymentPlanMembership(['-20 days' => 'Pending']);

    $this->assertSame('Current', $this->calculate($membershipId)['name']);
  }

  public function testMembershipWithoutPaymentPlanKeepsItsStatus() {
    $this->createArrearsStatus();
    $membershipId = $this->createPaymentPlanMembership(['-20 days' => 'Pending'], NULL);

    $this->assertSame('Current', $this->calculate($membershipId)['name']);
  }

  public function testNewMembershipWithoutIdKeepsItsStatus() {
    $this->createArrearsStatus();

    $this->assertSame('Current', $this->calculate(NULL)['name']);
  }

  public function testWithoutArrearsRuleNothingChanges() {
    $membershipId = $this->createPaymentPlanMembership(['-20 days' => 'Pending']);

    $this->assertSame('Current', $this->calculate($membershipId)['name']);
  }

  private function calculate($membershipId) {
    $calculated = ['id' => $this->currentStatus['id'], 'name' => 'Current'];
    $arguments = [
      'status_date' => date('Y-m-d'),
      'start_date' => date('Y-m-d', strtotime('-2 months')),
      'end_date' => date('Y-m-d', strtotime('+10 months')),
      'join_date' => date('Y-m-d', strtotime('-2 months')),
    ];
    (new CalculatedMembershipStatus())->alterMembershipStatus($calculated, $arguments, $membershipId ? ['id' => $membershipId] : []);

    return $calculated;
  }

  private function createArrearsStatus(array $params = []) {
    $name = 'test_overdue_' . uniqid();
    // The API only accepts the core events; the status form adds the arrears
    // events (Hook_BuildForm_MembershipStatus) and stores them unchecked.
    $status = new CRM_Member_DAO_MembershipStatus();
    $status->copyValues(array_merge([
      'name' => $name,
      'label' => $name,
      'start_event' => 'in_arrears',
      'end_event' => 'not_arrears',
      'is_current_member' => 1,
      'is_active' => 1,
      'weight' => -1,
    ], $params));
    $status->save();
    $result = ['id' => $status->id];
    $this->resetStatusCache();

    return ['id' => $result['id'], 'name' => $name];
  }

  /**
   * @param array $instalments
   *   relative receive date => contribution status
   * @param int|null $instalmentCount
   *   NULL: recurring contribution without instalments (no payment plan)
   */
  private function createPaymentPlanMembership(array $instalments, $instalmentCount = 3) {
    $recurParams = [
      'contact_id' => $this->contactId,
      'amount' => 40,
      'frequency_unit' => 'month',
      'frequency_interval' => 1,
      'start_date' => date('Y-m-d', strtotime('-2 months')),
      'contribution_status_id' => 'Pending',
      'financial_type_id' => 'Member Dues',
      'payment_instrument_id' => 'EFT',
    ];
    if ($instalmentCount) {
      $recurParams['installments'] = $instalmentCount;
    }
    $recurId = RecurringContributionFabricator::fabricate($recurParams)['id'];
    $membershipId = MembershipFabricator::fabricate([
      'contact_id' => $this->contactId,
      'membership_type_id' => $this->membershipTypeId,
      'join_date' => date('Y-m-d', strtotime('-2 months')),
      'start_date' => date('Y-m-d', strtotime('-2 months')),
      'contribution_recur_id' => $recurId,
    ])['id'];
    foreach ($instalments as $when => $status) {
      $contributionId = ContributionFabricator::fabricate([
        'contact_id' => $this->contactId,
        'financial_type_id' => 'Member Dues',
        'total_amount' => 40,
        'receive_date' => date('Y-m-d', strtotime($when)),
        'contribution_recur_id' => $recurId,
        'contribution_status_id' => $status,
        'is_pay_later' => 1,
      ])['id'];
      CRM_Core_DAO::executeQuery("INSERT INTO civicrm_membership_payment (membership_id, contribution_id) VALUES ($membershipId, $contributionId)");
    }

    return (int) $membershipId;
  }

}
