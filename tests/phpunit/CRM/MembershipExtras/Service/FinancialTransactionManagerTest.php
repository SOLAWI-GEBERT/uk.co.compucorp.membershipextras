<?php

use CRM_MembershipExtras_Service_FinancialTransactionManager as FinancialTransactionManager;
use CRM_MembershipExtras_Test_Fabricator_Contact as ContactFabricator;
use CRM_MembershipExtras_Test_Fabricator_Contribution as ContributionFabricator;
use CRM_MembershipExtras_Test_Fabricator_LineItem as LineItemFabricator;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;

/**
 * Class CRM_MembershipExtras_Service_FinancialTransactionManagerTest
 *
 * Financial records written when lines are added to or removed from an
 * instalment.
 *
 * @group headless
 */
class CRM_MembershipExtras_Service_FinancialTransactionManagerTest extends BaseHeadlessTest {

  private $contribution;

  public function setUp(): void {
    $this->contribution = ContributionFabricator::fabricate([
      'contact_id' => ContactFabricator::fabricate()['id'],
      'financial_type_id' => 'Member Dues',
      'total_amount' => 40,
      'receive_date' => '2026-04-01',
      'contribution_status_id' => 'Pending',
      'is_pay_later' => 1,
    ]);
    $this->contribution = civicrm_api3('Contribution', 'getsingle', ['id' => $this->contribution['id']]);
  }

  public function testRecordAdjustedAmount() {
    FinancialTransactionManager::recordAdjustedAmount($this->contribution, 65, 5);

    $row = CRM_Core_DAO::executeQuery("SELECT total_amount, net_amount, tax_amount FROM civicrm_contribution WHERE id = {$this->contribution['id']}")->fetchAll()[0];
    $this->assertEquals(65, $row['total_amount']);
    $this->assertEquals(65, $row['net_amount']);
    $this->assertEquals(5, $row['tax_amount']);
  }

  public function testRecordAdjustedAmountWithoutTaxKeepsTheTax() {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET tax_amount = 3 WHERE id = {$this->contribution['id']}");

    FinancialTransactionManager::recordAdjustedAmount($this->contribution, 50);

    $row = CRM_Core_DAO::executeQuery("SELECT total_amount, tax_amount FROM civicrm_contribution WHERE id = {$this->contribution['id']}")->fetchAll()[0];
    $this->assertEquals(50, $row['total_amount']);
    $this->assertEquals(3, $row['tax_amount']);
  }

  public function testFinancialTrxnEntryForAnAmountChangeIsNoPayment() {
    $trxnId = FinancialTransactionManager::createFinancialTrxnEntry($this->contribution['id'], 25);

    $trxn = civicrm_api3('FinancialTrxn', 'getsingle', ['id' => $trxnId]);
    $receivable = CRM_Contribute_PseudoConstant::getRelationalFinancialAccount($this->contribution['financial_type_id'], 'Accounts Receivable Account is');
    $this->assertEquals(25, $trxn['total_amount']);
    $this->assertEquals($receivable, $trxn['to_financial_account_id']);
    $this->assertEquals(0, $trxn['is_payment']);
    $this->assertSame(1, (int) CRM_Core_DAO::singleValueQuery(
      "SELECT COUNT(*) FROM civicrm_entity_financial_trxn WHERE financial_trxn_id = $trxnId AND entity_table = 'civicrm_contribution' AND entity_id = {$this->contribution['id']}"
    ));
  }

  public function testFinancialTrxnEntryToAGivenAccountIsAPayment() {
    $account = CRM_Core_DAO::singleValueQuery("SELECT id FROM civicrm_financial_account WHERE name = 'Deposit Bank Account'");

    $trxnId = FinancialTransactionManager::createFinancialTrxnEntry($this->contribution['id'], 25, $account);

    $trxn = civicrm_api3('FinancialTrxn', 'getsingle', ['id' => $trxnId]);
    $this->assertEquals($account, $trxn['to_financial_account_id']);
    $this->assertEquals(1, $trxn['is_payment']);
  }

  public function testAccountRelationshipIsIncomeWithoutRevenueRecognitionDate() {
    $this->assertSame('Income Account is', FinancialTransactionManager::getFinancialAccountRelationship($this->contribution['id']));
  }

  public function testAccountRelationshipIsDeferredRevenueIfRecognisedLater() {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET revenue_recognition_date = '2026-06-01' WHERE id = {$this->contribution['id']}");

    $this->assertSame('Deferred Revenue Account is', FinancialTransactionManager::getFinancialAccountRelationship($this->contribution['id']));
  }

  public function testAccountRelationshipIsIncomeIfRecognisedAtOnce() {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET revenue_recognition_date = '2026-04-01' WHERE id = {$this->contribution['id']}");

    $this->assertSame('Income Account is', FinancialTransactionManager::getFinancialAccountRelationship($this->contribution['id']));
  }

  public function testMembershipLineItemWithRevenueRecognitionDateIsDeferred() {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET revenue_recognition_date = '2026-04-01' WHERE id = {$this->contribution['id']}");
    $lineItem = $this->addMembershipLineItem();

    $this->assertSame('Deferred Revenue Account is', FinancialTransactionManager::getFinancialAccountRelationship($this->contribution['id'], $lineItem['id']));
  }

  public function testIsMembership() {
    $membershipLine = $this->addMembershipLineItem();

    $this->assertTrue(FinancialTransactionManager::isMembership($membershipLine['id']));
    $this->assertFalse(FinancialTransactionManager::isMembership($this->contributionLineItem()['id']));
    $this->assertFalse(FinancialTransactionManager::isMembership(0));
  }

  public function testTaxTotalSumsTheLinesWithQuantity() {
    $line = $this->contributionLineItem();
    CRM_Core_DAO::executeQuery("UPDATE civicrm_line_item SET tax_amount = 4.5 WHERE id = {$line['id']}");
    $second = $this->addMembershipLineItem();
    CRM_Core_DAO::executeQuery("UPDATE civicrm_line_item SET tax_amount = 2 WHERE id = {$second['id']}");
    $removed = $this->addMembershipLineItem();
    CRM_Core_DAO::executeQuery("UPDATE civicrm_line_item SET tax_amount = 9, qty = 0 WHERE id = {$removed['id']}");

    $this->assertEquals(6.5, FinancialTransactionManager::calculateTaxAmountTotalFromContributionID($this->contribution['id']));
  }

  public function testAddedLineItemGetsAnUnpaidFinancialItem() {
    $lineItem = $this->addMembershipLineItem();
    $before = $this->financialItems($lineItem['id']);

    FinancialTransactionManager::insertFinancialItemOnLineItemAddition($lineItem);

    $items = array_values(array_diff_key($this->financialItems($lineItem['id']), $before));
    $this->assertCount(1, $items);
    $this->assertEquals(30, $items[0]['amount']);
    $this->assertEquals($this->unpaidStatus(), $items[0]['status_id']);
    $this->assertEquals($this->contribution['contact_id'], $items[0]['contact_id']);
    $this->assertSame(1, (int) CRM_Core_DAO::singleValueQuery(
      "SELECT COUNT(*) FROM civicrm_entity_financial_trxn eft
       INNER JOIN civicrm_financial_trxn t ON t.id = eft.financial_trxn_id
       WHERE eft.entity_table = 'civicrm_financial_item' AND eft.entity_id = {$items[0]['id']} AND t.total_amount = 30"
    ));
  }

  public function testAddedLineItemWithTaxGetsASecondFinancialItem() {
    $lineItem = $this->addMembershipLineItem();
    $lineItem['tax_amount'] = 3;
    $taxAccount = CRM_Core_DAO::singleValueQuery("SELECT id FROM civicrm_financial_account WHERE is_tax = 1 LIMIT 1");
    if (!$taxAccount) {
      $taxAccount = civicrm_api3('FinancialAccount', 'create', [
        'name' => 'Test Sales Tax', 'is_tax' => 1, 'tax_rate' => 10, 'financial_account_type_id' => 'Liability', 'is_active' => 1,
      ])['id'];
    }
    civicrm_api3('EntityFinancialAccount', 'create', [
      'entity_table' => 'civicrm_financial_type',
      'entity_id' => $lineItem['financial_type_id'],
      'account_relationship' => 'Sales Tax Account is',
      'financial_account_id' => $taxAccount,
    ]);
    $before = $this->financialItems($lineItem['id']);

    FinancialTransactionManager::insertFinancialItemOnLineItemAddition($lineItem);

    $amounts = array_map('floatval', array_column(array_diff_key($this->financialItems($lineItem['id']), $before), 'amount'));
    sort($amounts);
    $this->assertSame([3.0, 30.0], $amounts);
  }

  public function testRemovedLineItemGetsAReversingFinancialItem() {
    $lineBefore = $this->contributionLineItem();
    $before = $this->financialItems($lineBefore['id']);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_line_item SET qty = 0, line_total = 0 WHERE id = {$lineBefore['id']}");

    FinancialTransactionManager::insertFinancialItemOnLineItemDeletion($lineBefore);

    $items = array_values(array_diff_key($this->financialItems($lineBefore['id']), $before));
    $this->assertCount(1, $items);
    $this->assertEquals(-40, $items[0]['amount']);
    $this->assertEquals($this->unpaidStatus(), $items[0]['status_id']);
  }

  public function testUnchangedLineItemGetsNoFinancialItem() {
    $line = $this->contributionLineItem();
    $before = $this->financialItems($line['id']);

    FinancialTransactionManager::insertFinancialItemOnLineItemDeletion($line);

    $this->assertCount(count($before), $this->financialItems($line['id']));
  }

  private function contributionLineItem() {
    return civicrm_api3('LineItem', 'get', ['sequential' => 1, 'contribution_id' => $this->contribution['id'], 'options' => ['limit' => 1, 'sort' => 'id ASC']])['values'][0];
  }

  private function addMembershipLineItem() {
    $type = MembershipTypeFabricator::fabricate([
      'name' => 'Test Booking Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 30,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ]);
    $priceFieldValue = civicrm_api3('PriceFieldValue', 'get', ['sequential' => 1, 'membership_type_id' => $type['id'], 'options' => ['limit' => 1]])['values'][0];
    $lineItem = LineItemFabricator::fabricate([
      'entity_table' => 'civicrm_contribution',
      'entity_id' => $this->contribution['id'],
      'contribution_id' => $this->contribution['id'],
      'price_field_id' => $priceFieldValue['price_field_id'],
      'price_field_value_id' => $priceFieldValue['id'],
      'label' => 'Test Booking Membership',
      'qty' => 1,
      'unit_price' => 30,
      'line_total' => 30,
      'financial_type_id' => 'Member Dues',
    ]);

    return civicrm_api3('LineItem', 'getsingle', ['id' => $lineItem['id']]);
  }

  private function financialItems($lineItemId) {
    $items = [];
    foreach (CRM_Core_DAO::executeQuery("SELECT id, amount, status_id, contact_id FROM civicrm_financial_item WHERE entity_table = 'civicrm_line_item' AND entity_id = $lineItemId")->fetchAll() as $row) {
      $items[$row['id']] = $row;
    }

    return $items;
  }

  private function unpaidStatus() {
    return CRM_Core_PseudoConstant::getKey('CRM_Financial_DAO_FinancialItem', 'status_id', 'Unpaid');
  }

}
