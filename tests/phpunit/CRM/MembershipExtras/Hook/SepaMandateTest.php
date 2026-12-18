<?php

use CRM_MembershipExtras_Hook_Post_MembershipPaymentPlanDelete as MembershipPaymentPlanDelete;
use CRM_MembershipExtras_Test_Fabricator_Contact as ContactFabricator;
use CRM_MembershipExtras_Test_Fabricator_Contribution as ContributionFabricator;
use CRM_MembershipExtras_Test_Fabricator_Membership as MembershipFabricator;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Fabricator_RecurringContribution as RecurringContributionFabricator;

/**
 * Class CRM_MembershipExtras_Hook_SepaMandateTest
 *
 * How the hooks treat contributions and payment plans of CiviSEPA mandates
 * (needs CiviSEPA).
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_SepaMandateTest extends BaseHeadlessTest {

  private $contactId;

  private $membershipTypeId;

  public function setUp(): void {
    $this->requireCompanion('org.project60.sepa');

    $this->contactId = ContactFabricator::fabricate()['id'];
    $this->membershipTypeId = MembershipTypeFabricator::fabricate([
      'name' => 'Test Sepa Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 120,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ])['id'];
  }

  public function testMembershipWithFirstCollectionOfAMandateCannotBeDeleted() {
    $recurId = $this->createRecur(3);
    $membershipId = $this->createMembership($recurId);
    $first = $this->createInstalment($recurId, [$membershipId], '2026-04-01');
    $second = $this->createInstalment($recurId, [$membershipId], '2026-05-01');
    $this->createMandate('SDD-TEST-1', 'civicrm_contribution_recur', $recurId, $first);

    $this->assertSame([$first => 'SDD-TEST-1'], MembershipPaymentPlanDelete::getBlockingMandates($membershipId));

    try {
      civicrm_api3('Membership', 'delete', ['id' => $membershipId]);
      $this->fail('The deletion must be refused.');
    }
    catch (Exception $e) {
      $this->assertStringContainsString('SDD-TEST-1', $e->getMessage());
    }

    // Nothing has been deleted.
    $this->assertSame(1, $this->rows('civicrm_membership', 'id', $membershipId));
    $this->assertSame(1, $this->rows('civicrm_contribution', 'id', $first));
    $this->assertSame(1, $this->rows('civicrm_contribution', 'id', $second));
    $this->assertSame(2, $this->rows('civicrm_membership_payment', 'membership_id', $membershipId));
    $this->assertSame(1, $this->rows('civicrm_contribution_recur', 'id', $recurId));
  }

  public function testFirstCollectionSharedWithAnotherMembershipDoesNotBlock() {
    $recurId = $this->createRecur(3);
    $membershipId = $this->createMembership($recurId);
    $otherMembershipId = $this->createMembership($recurId);
    $first = $this->createInstalment($recurId, [$membershipId, $otherMembershipId], '2026-04-01');
    $this->createMandate('SDD-TEST-2', 'civicrm_contribution_recur', $recurId, $first);

    $this->assertSame([], MembershipPaymentPlanDelete::getBlockingMandates($membershipId));

    civicrm_api3('Membership', 'delete', ['id' => $membershipId]);

    $this->assertSame(0, $this->rows('civicrm_membership', 'id', $membershipId));
    $this->assertSame(1, $this->rows('civicrm_contribution', 'id', $first));
  }

  public function testEmptyRecurringContributionOfAMandateIsKept() {
    $recurId = $this->createRecur(3);
    $membershipId = $this->createMembership($recurId);
    $contributionId = $this->createInstalment($recurId, [$membershipId], '2026-04-01');
    $this->createMandate('SDD-TEST-3', 'civicrm_contribution_recur', $recurId, NULL);

    civicrm_api3('Membership', 'delete', ['id' => $membershipId]);

    $this->assertSame(0, $this->rows('civicrm_contribution', 'id', $contributionId));
    // Without mandate this empty payment plan would be deleted.
    $this->assertSame(1, $this->rows('civicrm_contribution_recur', 'id', $recurId));
    $this->assertSame(1, $this->rows('civicrm_sdd_mandate', 'entity_id', $recurId));
  }

  public function testNextCollectionDateOfAMandateCanBeChangedButNotOfAPaymentPlan() {
    $planId = $this->createRecur(3);
    $mandateRecurId = $this->createRecur(3);
    $this->createMandate('SDD-TEST-4', 'civicrm_contribution_recur', $mandateRecurId, NULL);

    foreach ([$planId, $mandateRecurId] as $recurId) {
      civicrm_api3('ContributionRecur', 'create', ['id' => $recurId, 'next_sched_contribution_date' => '2026-09-01']);
    }

    $this->assertNull($this->nextDate($planId));
    $this->assertSame('2026-09-01 00:00:00', $this->nextDate($mandateRecurId));
  }

  public function testAmountOfAMandateCollectionIsNotResetToItsLineItems() {
    $planId = $this->createRecur(3);
    $mandateRecurId = $this->createRecur(3);
    $this->createMandate('SDD-TEST-5', 'civicrm_contribution_recur', $mandateRecurId, NULL);
    $planContribution = $this->createInstalment($planId, [], '2026-04-01');
    $mandateContribution = $this->createInstalment($mandateRecurId, [], '2026-04-01');

    foreach ([$planContribution, $mandateContribution] as $contributionId) {
      civicrm_api3('Contribution', 'create', ['id' => $contributionId, 'total_amount' => 55]);
    }

    $this->assertEquals(40, $this->amount($planContribution));
    $this->assertEquals(55, $this->amount($mandateContribution));
  }

  public function testAmountOfAOneOffMandateCollectionIsNotReset() {
    $contributionId = $this->createInstalment(NULL, [], '2026-04-01');
    $this->createMandate('SDD-TEST-6', 'civicrm_contribution', $contributionId, NULL, 'OOFF');

    civicrm_api3('Contribution', 'create', ['id' => $contributionId, 'total_amount' => 55]);

    $this->assertEquals(55, $this->amount($contributionId));
  }

  public function testMandatesOfAPermanentlyDeletedContactAreRemoved() {
    $recurId = $this->createRecur(3);
    $this->createMandate('SDD-TEST-7', 'civicrm_contribution_recur', $recurId, NULL);
    $otherContactId = ContactFabricator::fabricate()['id'];
    $otherMandateId = $this->createMandate('SDD-TEST-8', 'civicrm_contribution_recur', $recurId, NULL, 'RCUR', $otherContactId);

    civicrm_api3('Contact', 'delete', ['id' => $this->contactId, 'skip_undelete' => 1]);

    $this->assertSame(0, (int) CRM_Core_DAO::singleValueQuery("SELECT COUNT(*) FROM civicrm_sdd_mandate WHERE reference = 'SDD-TEST-7'"));
    $this->assertSame(1, $this->rows('civicrm_sdd_mandate', 'id', $otherMandateId));
  }

  public function testMembershipTypeInUseCannotBeDeleted() {
    $this->createMembership(NULL);

    try {
      civicrm_api3('MembershipType', 'delete', ['id' => $this->membershipTypeId]);
      $this->fail('The deletion must be refused.');
    }
    catch (Exception $e) {
      $this->assertStringContainsString('cannot be deleted', $e->getMessage());
    }
    $this->assertSame(1, $this->rows('civicrm_membership_type', 'id', $this->membershipTypeId));
  }

  private function createRecur($instalments) {
    return (int) RecurringContributionFabricator::fabricate([
      'contact_id' => $this->contactId,
      'amount' => 40,
      'frequency_unit' => 'month',
      'frequency_interval' => 1,
      'installments' => $instalments,
      'start_date' => '2026-04-01',
      'contribution_status_id' => 'Pending',
      'financial_type_id' => 'Member Dues',
      'payment_instrument_id' => 'EFT',
    ])['id'];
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
    $params = [
      'contact_id' => $this->contactId,
      'financial_type_id' => 'Member Dues',
      'total_amount' => 40,
      'receive_date' => $receiveDate,
      'contribution_status_id' => 'Pending',
      'is_pay_later' => 1,
    ];
    if ($recurId) {
      $params['contribution_recur_id'] = $recurId;
    }
    $contributionId = (int) ContributionFabricator::fabricate($params)['id'];
    foreach ($membershipIds as $membershipId) {
      CRM_Core_DAO::executeQuery('INSERT INTO civicrm_membership_payment (membership_id, contribution_id) VALUES (%1, %2)', [
        1 => [$membershipId, 'Integer'],
        2 => [$contributionId, 'Integer'],
      ]);
    }

    return $contributionId;
  }

  /**
   * Mandate record as CiviSEPA stores it (no creditor needed for these tests).
   */
  private function createMandate($reference, $entityTable, $entityId, $firstContributionId, $type = 'RCUR', $contactId = NULL) {
    CRM_Core_DAO::executeQuery('
      INSERT INTO civicrm_sdd_mandate (reference, entity_table, entity_id, date, contact_id, iban, type, status, first_contribution_id)
      VALUES (%1, %2, %3, NOW(), %4, %5, %6, %6, ' . ($firstContributionId ? (int) $firstContributionId : 'NULL') . ')', [
        1 => [$reference, 'String'],
        2 => [$entityTable, 'String'],
        3 => [$entityId, 'Integer'],
        4 => [$contactId ?: $this->contactId, 'Integer'],
        5 => ['DE02370502990000684712', 'String'],
        6 => [$type, 'String'],
      ]);

    return (int) CRM_Core_DAO::singleValueQuery('SELECT id FROM civicrm_sdd_mandate WHERE reference = %1', [1 => [$reference, 'String']]);
  }

  private function nextDate($recurId) {
    return CRM_Core_DAO::singleValueQuery('SELECT next_sched_contribution_date FROM civicrm_contribution_recur WHERE id = %1', [1 => [$recurId, 'Integer']]);
  }

  private function amount($contributionId) {
    return CRM_Core_DAO::singleValueQuery('SELECT total_amount FROM civicrm_contribution WHERE id = %1', [1 => [$contributionId, 'Integer']]);
  }

  private function rows($table, $column, $value) {
    return (int) CRM_Core_DAO::singleValueQuery("SELECT COUNT(*) FROM $table WHERE $column = %1", [1 => [$value, 'Integer']]);
  }

}
