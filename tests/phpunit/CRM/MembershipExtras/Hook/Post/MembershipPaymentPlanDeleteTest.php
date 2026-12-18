<?php

use CRM_MembershipExtras_Hook_Post_MembershipPaymentPlanDelete as MembershipPaymentPlanDelete;
use CRM_MembershipExtras_Test_Fabricator_Contact as ContactFabricator;
use CRM_MembershipExtras_Test_Fabricator_Contribution as ContributionFabricator;
use CRM_MembershipExtras_Test_Fabricator_Membership as MembershipFabricator;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Fabricator_RecurringContribution as RecurringContributionFabricator;

/**
 * Class CRM_MembershipExtras_Hook_Post_MembershipPaymentPlanDeleteTest
 *
 * Clean-up when a membership is deleted.
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_Post_MembershipPaymentPlanDeleteTest extends BaseHeadlessTest {

  private $contactId;

  private $membershipTypeId;

  public function setUp(): void {
    $this->contactId = ContactFabricator::fabricate()['id'];
    $this->membershipTypeId = MembershipTypeFabricator::fabricate([
      'name' => 'Test Delete Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 120,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ])['id'];
  }

  public function testDeletingMembershipRemovesItsInstalmentsAndPaymentPlan() {
    $recurId = $this->createPaymentPlan(3);
    $membershipId = $this->createMembership($recurId);
    $contributionIds = [];
    for ($i = 0; $i < 3; $i++) {
      $contributionIds[] = $this->createInstalment($recurId, [$membershipId], "2026-0" . ($i + 4) . "-01");
    }

    civicrm_api3('Membership', 'delete', ['id' => $membershipId]);

    $this->assertSame(0, $this->rows('civicrm_membership', 'id', $membershipId));
    foreach ($contributionIds as $contributionId) {
      $this->assertSame(0, $this->rows('civicrm_contribution', 'id', $contributionId));
      $this->assertSame(0, $this->rows('civicrm_line_item', 'contribution_id', $contributionId));
    }
    $this->assertSame(0, $this->rows('civicrm_membership_payment', 'membership_id', $membershipId));
    $this->assertSame(0, $this->rows('civicrm_contribution_recur', 'id', $recurId));
  }

  public function testContributionSharedWithAnotherMembershipIsKept() {
    $recurId = $this->createPaymentPlan(2);
    $membershipId = $this->createMembership($recurId);
    $otherMembershipId = $this->createMembership($recurId);
    $sharedContributionId = $this->createInstalment($recurId, [$membershipId, $otherMembershipId], '2026-04-01');
    $ownContributionId = $this->createInstalment($recurId, [$membershipId], '2026-05-01');

    civicrm_api3('Membership', 'delete', ['id' => $membershipId]);

    $this->assertSame(0, $this->rows('civicrm_contribution', 'id', $ownContributionId));
    $this->assertSame(1, $this->rows('civicrm_contribution', 'id', $sharedContributionId));
    $this->assertSame(0, $this->rows('civicrm_membership_payment', 'membership_id', $membershipId));
    $this->assertSame(1, $this->rows('civicrm_membership_payment', 'membership_id', $otherMembershipId));
    $this->assertSame(1, $this->rows('civicrm_membership', 'id', $otherMembershipId));
    // The plan still pays the other membership.
    $this->assertSame(1, $this->rows('civicrm_contribution_recur', 'id', $recurId));
  }

  public function testEmptyPaymentPlanOfAnotherMembershipIsKept() {
    $recurId = $this->createPaymentPlan(2);
    $membershipId = $this->createMembership($recurId);
    $otherMembershipId = $this->createMembership($recurId);
    $this->createInstalment($recurId, [$membershipId], '2026-04-01');

    civicrm_api3('Membership', 'delete', ['id' => $membershipId]);

    // No contribution left, but the other membership still references the plan.
    $this->assertSame(0, $this->rows('civicrm_contribution', 'contribution_recur_id', $recurId));
    $this->assertSame(1, $this->rows('civicrm_contribution_recur', 'id', $recurId));
    $this->assertSame(1, $this->rows('civicrm_membership', 'id', $otherMembershipId));
  }

  public function testRecurringContributionWithoutInstalmentsIsNotAPaymentPlanAndIsKept() {
    $recurId = $this->createPaymentPlan(NULL);
    $membershipId = $this->createMembership($recurId);
    $contributionId = $this->createInstalment($recurId, [$membershipId], '2026-04-01');

    civicrm_api3('Membership', 'delete', ['id' => $membershipId]);

    $this->assertSame(0, $this->rows('civicrm_contribution', 'id', $contributionId));
    $this->assertSame(1, $this->rows('civicrm_contribution_recur', 'id', $recurId));
  }

  public function testMembershipWithoutPaymentsCanBeDeleted() {
    $membershipId = $this->createMembership(NULL);

    civicrm_api3('Membership', 'delete', ['id' => $membershipId]);

    $this->assertSame(0, $this->rows('civicrm_membership', 'id', $membershipId));
  }

  public function testNoBlockingMandatesWithoutSepa() {
    $membershipId = $this->createMembership(NULL);

    if (CRM_Core_DAO::checkTableExists('civicrm_sdd_mandate')) {
      $this->markTestSkipped('CiviSEPA is installed.');
    }
    $this->assertSame([], MembershipPaymentPlanDelete::getBlockingMandates($membershipId));
  }

  public function testBlockingMessageNamesInstalmentsAndMandates() {
    $message = MembershipPaymentPlanDelete::getBlockingMessage([17 => 'SDD-A', 18 => 'SDD-A', 23 => 'SDD-B']);

    $this->assertStringContainsString('17, 18, 23', $message);
    $this->assertStringContainsString('SDD-A, SDD-B', $message);
  }

  private function createPaymentPlan($instalments) {
    $params = [
      'contact_id' => $this->contactId,
      'amount' => 40,
      'frequency_unit' => 'month',
      'frequency_interval' => 1,
      'start_date' => '2026-04-01',
      'contribution_status_id' => 'Pending',
      'financial_type_id' => 'Member Dues',
      'payment_instrument_id' => 'EFT',
    ];
    if ($instalments) {
      $params['installments'] = $instalments;
    }

    return (int) RecurringContributionFabricator::fabricate($params)['id'];
  }

  private function createMembership($recurId) {
    $params = [
      'contact_id' => $this->contactId,
      'membership_type_id' => $this->membershipTypeId,
      'join_date' => '2026-04-01',
      'start_date' => '2026-04-01',
    ];
    if ($recurId) {
      $params['contribution_recur_id'] = $recurId;
    }

    return (int) MembershipFabricator::fabricate($params)['id'];
  }

  private function createInstalment($recurId, array $membershipIds, $receiveDate) {
    $contributionId = (int) ContributionFabricator::fabricate([
      'contact_id' => $this->contactId,
      'financial_type_id' => 'Member Dues',
      'total_amount' => 40,
      'receive_date' => $receiveDate,
      'contribution_recur_id' => $recurId,
      'contribution_status_id' => 'Pending',
      'is_pay_later' => 1,
    ])['id'];
    foreach ($membershipIds as $membershipId) {
      CRM_Core_DAO::executeQuery('INSERT INTO civicrm_membership_payment (membership_id, contribution_id) VALUES (%1, %2)', [
        1 => [$membershipId, 'Integer'],
        2 => [$contributionId, 'Integer'],
      ]);
    }

    return $contributionId;
  }

  private function rows($table, $column, $value) {
    return (int) CRM_Core_DAO::singleValueQuery("SELECT COUNT(*) FROM $table WHERE $column = %1", [1 => [$value, 'Integer']]);
  }

}
