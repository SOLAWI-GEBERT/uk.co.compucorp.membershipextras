<?php

use CRM_MembershipExtras_Test_Fabricator_Contact as ContactFabricator;
use CRM_MembershipExtras_Test_Fabricator_Contribution as ContributionFabricator;
use CRM_MembershipExtras_Test_Fabricator_LineItem as LineItemFabricator;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Entity_PaymentPlanMembershipOrder as PaymentPlanMembershipOrder;
use CRM_MembershipExtras_Test_Fabricator_PaymentPlanOrder as PaymentPlanOrderFabricator;
use CRM_MembershipExtras_Test_Fabricator_Membership as MembershipFabricator;
use CRM_MembershipExtras_Hook_Pre_MembershipEdit as MembershipEditHook;

/**
 * Class CRM_MembershipExtras_Hook_Pre_MembershipEditTest
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_Pre_MembershipEditTest extends BaseHeadlessTest {

  /**
   * Helper function to create memberships and its default price field value.
   *
   * @param array $params
   *
   * @return \stdClass
   * @throws \CiviCRM_API3_Exception
   */
  private function createMembershipType($params) {
    $membershipType = MembershipTypeFabricator::fabricate($params);
    $priceFieldValue = civicrm_api3('PriceFieldValue', 'get', [
      'sequential' => 1,
      'membership_type_id' => $membershipType['id'],
      'options' => ['limit' => 1],
    ])['values'][0];

    $result = new stdClass();
    $result->membershipType = $membershipType;
    $result->priceFieldValue = $priceFieldValue;

    return $result;
  }

  /**
   * Creates a payment plan with the given mebership type.
   *
   * @param $membershipType
   * @param string $frequency
   *
   * @return array
   */
  private function createPaymentPlan($membershipType, $frequency = 'Monthly') {
    $paymentPlanMembershipOrder = new PaymentPlanMembershipOrder();
    $paymentPlanMembershipOrder->membershipStartDate = date('Y-m-d', strtotime('-1 year -1 month'));
    $paymentPlanMembershipOrder->paymentPlanFrequency = $frequency;
    $paymentPlanMembershipOrder->paymentPlanStatus = 'Completed';
    $paymentPlanMembershipOrder->lineItems[] = [
      'entity_table' => 'civicrm_membership',
      'price_field_id' => $membershipType->priceFieldValue['price_field_id'],
      'price_field_value_id' => $membershipType->priceFieldValue['id'],
      'label' => $membershipType->membershipType['name'],
      'qty' => 1,
      'unit_price' => $membershipType->priceFieldValue['amount'],
      'line_total' => $membershipType->priceFieldValue['amount'],
      'financial_type_id' => 'Member Dues',
      'non_deductible_amount' => 0,
      'auto_renew' => 1,
    ];

    return PaymentPlanOrderFabricator::fabricate($paymentPlanMembershipOrder);
  }

  /**
   * Obtains memberships set to auto-renew for payment plan.
   *
   * @param int $paymentPlanID
   *
   * @return array
   * @throws \CiviCRM_API3_Exception
   */
  private function getPaymentPlanRenewableMemberships($paymentPlanID) {
    return civicrm_api3('Membership', 'get', [
      'sequential' => 1,
      'contribution_recur_id' => $paymentPlanID,
    ])['values'];
  }

  /**
   * Returns list of contributions associated to given recurring contribution.
   *
   * @param int $paymentPlanID
   *
   * @return mixed
   * @throws \CiviCRM_API3_Exception
   */
  private function getPaymentPlanContributions($paymentPlanID) {
    return civicrm_api3('Contribution', 'get', [
      'sequential' => 1,
      'contribution_recur_id' => $paymentPlanID,
      'options' => ['limit' => 0],
    ])['values'];
  }

  public function testPreventExtendingPaymentPlanMembershipAfterContributionEdit() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType);
    $contributions = $this->getPaymentPlanContributions($paymentPlan['id']);
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);
    $membershipParams['end_date'] = date('Y-m-d');
    $paymentType = 'owed';

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams, $contributions[0]['id'], $paymentType);
    $hook->preProcess();

    $this->assertArrayNotHasKey('end_date', $membershipParams);
  }

  public function testPreventExtendingPaymentPlanMembershipOnRecordingPayment() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType);
    $contributions = $this->getPaymentPlanContributions($paymentPlan['id']);
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);
    $membershipParams['end_date'] = date('Y-m-d');
    $paymentType = 'owed';

    $tmpGlobals = [];
    $tmpGlobals['_REQUEST']['entryURL'] = 'http://localhost/civicrm/payment?action=add&amp;id=' . $contributions[0]['id'];
    CRM_Utils_GlobalStack::singleton()->push($tmpGlobals);

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams, NULL, $paymentType);
    $hook->preProcess();

    $this->assertArrayNotHasKey('end_date', $membershipParams);
    CRM_Utils_GlobalStack::singleton()->pop();
  }

  public function testPreventExtendingPaymentPlanMembershipOnBulkStatusUpdate() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType);
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);
    $membershipParams['end_date'] = date('Y-m-d');
    $paymentType = 'owed';

    $tmpGlobals = [];
    $urlVar = CRM_Core_Config::singleton()->userFrameworkURLVar;
    $tmpGlobals['_GET'][$urlVar] = $tmpGlobals['_REQUEST'][$urlVar] = 'civicrm/contribute/search';
    $tmpGlobals['_REQUEST']['_qf_Status_next'] = 'Update Pending Status';
    $tmpGlobals['_REQUEST']['contribution_status_id'] = '1';
    CRM_Utils_GlobalStack::singleton()->push($tmpGlobals);

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams, NULL, $paymentType);
    $hook->preProcess();

    $this->assertArrayNotHasKey('end_date', $membershipParams);
    CRM_Utils_GlobalStack::singleton()->pop();
  }

  /**
   * MB-52: every paid instalment extended a running membership by one term.
   */
  public function testPayingInstalmentsDoesNotExtendTheMembership() {
    $type = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);
    $paymentPlan = $this->createPaymentPlan($type);
    $contributions = $this->getPaymentPlanContributions($paymentPlan['id']);
    $membershipId = $this->getPaymentPlanRenewableMemberships($paymentPlan['id'])[0]['id'];
    $get = function () use ($membershipId) {
      return CRM_Core_DAO::executeQuery('SELECT m.start_date, m.end_date, s.name AS status FROM civicrm_membership m
        INNER JOIN civicrm_membership_status s ON s.id = m.status_id WHERE m.id = %1', [1 => [$membershipId, 'Integer']])->fetchAll()[0];
    };

    // running, and already ended when the last instalments are paid
    foreach (['+2 months' => 'Current', '-6 months' => 'Expired'] as $end => $status) {
      $endDate = date('Y-m-d', strtotime($end));
      $startDate = date('Y-m-d', strtotime($endDate . ' -12 months +1 day'));
      CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET join_date = %2, start_date = %2, end_date = %3,
        status_id = (SELECT id FROM civicrm_membership_status WHERE name = 'Current') WHERE id = %1",
        [1 => [$membershipId, 'Integer'], 2 => [$startDate, 'String'], 3 => [$endDate, 'String']]);
      foreach (array_splice($contributions, 0, 2) as $contribution) {
        // a new request does not know the contribution yet
        $params = ['id' => $membershipId, 'membership_activity_status' => 'Completed', 'contribution_recur_id' => $paymentPlan['id'],
          'end_date' => date('Ymd', strtotime($endDate . ' +1 year')), 'status_id' => 1];
        (new MembershipEditHook($membershipId, $params, NULL, ''))->preProcess();
        $this->assertArrayNotHasKey('end_date', $params);

        civicrm_api3('Payment', 'create', ['contribution_id' => $contribution['id'], 'total_amount' => $contribution['total_amount']]);
        $this->assertEquals(['start_date' => $startDate, 'end_date' => $endDate, 'status' => $status], $get());
      }
    }
  }

  public function testMembershipNotInPaymentPlanIsNotPreventedFromExtending() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ]);
    $contact = ContactFabricator::fabricate();
    $membership = MembershipFabricator::fabricate([
      'contact_id' => $contact['id'],
      'membership_type_id' => $mainMembershipType->membershipType['id'],
      'join_date' => date('Y-m-d'),
      'start_date' => date('Y-m-d'),
      'financial_type_id' => 'Member Dues',
      'skipLineItem' => 0,
    ]);
    $payment = ContributionFabricator::fabricate([
      'is_pay_later' => TRUE,
      'skipLineItem' => 1,
      'skipCleanMoney' => TRUE,
      'receive_date' => date('Y-m-d'),
      'contact_id' => $contact['id'],
      'fee_amount' => 0,
      'net_amount' => "{$mainMembershipType->priceFieldValue['amount']}",
      'total_amount' => "{$mainMembershipType->priceFieldValue['amount']}",
      'payment_instrument_id' => 'EFT',
      'financial_type_id' => 'Member Dues',
    ]);
    LineItemFabricator::fabricate([
      'entity_table' => 'civicrm_membership',
      'entity_id' => $membership['id'],
      'contribution_id' => $payment['id'],
      'price_field_id' => $mainMembershipType->priceFieldValue['price_field_id'],
      'price_field_value_id' => $mainMembershipType->priceFieldValue['id'],
      'label' => $mainMembershipType->membershipType['name'],
      'qty' => 1,
      'unit_price' => $mainMembershipType->priceFieldValue['amount'],
      'line_total' => $mainMembershipType->priceFieldValue['amount'],
      'financial_type_id' => 'Member Dues',
      'non_deductible_amount' => 0,
      'auto_renew' => 0,
    ]);

    $newEndDate = date('Y-m-d', strtotime($membership['end_date'] . '+2 years'));
    $membership['end_date'] = $newEndDate;
    $paymentType = 'owed';
    $hook = new MembershipEditHook($membership['id'], $membership, $payment['id'], $paymentType);
    $hook->preProcess();

    $this->assertEquals($newEndDate, $membership['end_date']);
  }

  public function testExtendPendingPaymentPlanMembershipOnRenewal() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType);
    $contributions = $this->getPaymentPlanContributions($paymentPlan['id']);
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);
    $membershipEndDate = $membershipParams['end_date'];
    $paymentType = 'owed';

    $tmpGlobals = [];
    $tmpGlobals['_REQUEST']['action'] = CRM_Core_Action::RENEW;
    $tmpGlobals['_REQUEST']['contribution_status_id'] = civicrm_api3('OptionValue', 'getvalue', [
      'return' => 'value',
      'option_group_id' => 'contribution_status',
      'name' => 'Pending',
    ]);
    $tmpGlobals['_REQUEST']['installments'] = $paymentPlan['installments'];
    $tmpGlobals['_REQUEST']['record_contribution'] = 1;
    $tmpGlobals['_REQUEST']['contribution_type_toggle'] = 'payment_plan';
    CRM_Utils_GlobalStack::singleton()->push($tmpGlobals);

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams, $contributions[0]['id'], $paymentType);
    $hook->preProcess();

    $this->assertEquals(
      date('Y-m-d', strtotime($membershipEndDate . ' +12 months')),
      date('Y-m-d', strtotime($membershipParams['end_date']))
    );
    CRM_Utils_GlobalStack::singleton()->pop();
  }

  public function testExtendPendingPlanWithFixedMembershipAndOneInstalment() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Test Fixed Membership',
      'period_type' => 'fixed',
      'minimum_fee' => 0,
      'duration_unit' => 'year',
      'duration_interval' => 1,
      'fixed_period_start_day' => '1201',
      'fixed_period_rollover_day' => '1130',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType, 'Yearly');
    $contributions = $this->getPaymentPlanContributions($paymentPlan['id']);
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);
    $membershipEndDate = $membershipParams['end_date'];
    $paymentType = 'owed';

    $tmpGlobals['_REQUEST']['action'] = CRM_Core_Action::RENEW;
    $tmpGlobals['_REQUEST']['contribution_status_id'] = civicrm_api3('OptionValue', 'getvalue', [
      'return' => 'value',
      'option_group_id' => 'contribution_status',
      'name' => 'Pending',
    ]);
    $tmpGlobals['_REQUEST']['installments'] = $paymentPlan['installments'];
    $tmpGlobals['_REQUEST']['record_contribution'] = 1;
    $tmpGlobals['_REQUEST']['contribution_type_toggle'] = 'payment_plan';
    CRM_Utils_GlobalStack::singleton()->push($tmpGlobals);

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams, $contributions[0]['id'], $paymentType);
    $hook->preProcess();

    $this->assertEquals(
      date('Y-m-d', strtotime($membershipEndDate . ' +12 months')),
      date('Y-m-d', strtotime($membershipParams['end_date']))
    );
    CRM_Utils_GlobalStack::singleton()->pop();
  }

  public function testVerifyMembershipStartDate() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType);
    $contributions = $this->getPaymentPlanContributions($paymentPlan['id']);
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);
    $originalStartDate = $membershipParams['start_date'];
    $membershipParams['start_date'] = date('Y-m-d', strtotime('+1000 years'));
    $paymentType = 'owed';

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams, $contributions[0]['id'], $paymentType);
    $hook->preProcess();

    $this->assertEquals($originalStartDate, $membershipParams['start_date']);
  }

}
