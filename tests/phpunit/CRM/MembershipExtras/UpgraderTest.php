<?php

use CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessor as ManualPaymentProcessor;

/**
 * Class CRM_MembershipExtras_UpgraderTest
 *
 * Upgrade steps of the fork (without 1004, which changes the schema).
 *
 * @group headless
 */
class CRM_MembershipExtras_UpgraderTest extends BaseHeadlessTest {

  private function upgrader() {
    return new CRM_MembershipExtras_Upgrader();
  }

  private function settingRows($name) {
    return (int) CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_setting WHERE name = %1', [1 => [$name, 'String']]);
  }

  private function insertSetting($name) {
    CRM_Core_DAO::executeQuery("INSERT INTO civicrm_setting (name, value, domain_id, is_domain) VALUES (%1, %2, 1, 1)", [
      1 => [$name, 'String'],
      2 => [serialize(1), 'String'],
    ]);
  }

  private function processor($column, $isTest = 0) {
    return CRM_Core_DAO::singleValueQuery("SELECT $column FROM civicrm_payment_processor WHERE name = %1 AND is_test = $isTest", [
      1 => [ManualPaymentProcessor::NAME, 'String'],
    ]);
  }

  public function testBaselineStepDoesNothing() {
    $this->assertTrue($this->upgrader()->upgrade_1000());
  }

  public function testStep1001RemovesTheAutoRenewalJobAndItsSetting() {
    civicrm_api3('Job', 'create', [
      'name' => 'Test offline auto renewal',
      'api_entity' => 'OfflineAutoRenewalJob',
      'api_action' => 'run',
      'run_frequency' => 'Daily',
      'is_active' => 0,
    ]);
    $this->insertSetting('membershipextras_paymentplan_disable_autorenew');

    $this->assertTrue($this->upgrader()->upgrade_1001());

    $this->assertSame(0, (int) CRM_Core_DAO::singleValueQuery("SELECT COUNT(*) FROM civicrm_job WHERE api_entity = 'OfflineAutoRenewalJob'"));
    $this->assertSame(0, $this->settingRows('membershipextras_paymentplan_disable_autorenew'));
  }

  public function testStep1001LeavesOtherJobsAlone() {
    $jobs = (int) CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_job');

    $this->upgrader()->upgrade_1001();

    $this->assertSame($jobs, (int) CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_job'));
  }

  public function testStep1002RemovesTheAutoRenewalSettingsOnly() {
    $removed = [
      'membershipextras_paymentplan_days_to_renew_in_advance',
      'membershipextras_paymentplan_use_membership_latest_price',
      'membershipextras_paymentplan_update_start_date_renewal',
    ];
    foreach ($removed as $name) {
      $this->insertSetting($name);
    }
    civicrm_api3('Setting', 'create', ['membershipextras_paymentplan_fixed_day' => 1]);

    $this->assertTrue($this->upgrader()->upgrade_1002());

    foreach ($removed as $name) {
      $this->assertSame(0, $this->settingRows($name));
    }
    $this->assertSame(1, $this->settingRows('membershipextras_paymentplan_fixed_day'));
  }

  public function testStep1002DeactivatesTheAutoRenewCustomGroupAndKeepsIt() {
    $existing = civicrm_api3('CustomGroup', 'get', ['name' => 'offline_autorenew_option']);
    if (empty($existing['id'])) {
      civicrm_api3('CustomGroup', 'create', [
        'name' => 'offline_autorenew_option',
        'title' => 'Offline auto-renew pricing',
        'extends' => 'Membership',
        'is_active' => 1,
      ]);
    }
    else {
      civicrm_api3('CustomGroup', 'create', ['id' => $existing['id'], 'is_active' => 1]);
    }

    $this->upgrader()->upgrade_1002();

    $group = civicrm_api3('CustomGroup', 'getsingle', ['name' => 'offline_autorenew_option']);
    $this->assertEquals(0, $group['is_active']);
  }

  public function testStep1003GivesTheProcessorItsTitle() {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_payment_processor SET title = name, frontend_title = '' WHERE name = %1", [
      1 => [ManualPaymentProcessor::NAME, 'String'],
    ]);

    $this->assertTrue($this->upgrader()->upgrade_1003());

    foreach ([0, 1] as $isTest) {
      $this->assertSame(ManualPaymentProcessor::TITLE, $this->processor('title', $isTest));
      $this->assertSame(ManualPaymentProcessor::TITLE, $this->processor('frontend_title', $isTest));
    }
    $this->assertSame(ManualPaymentProcessor::NAME, $this->processor('name'));
  }

  public function testStep1003KeepsATitleChangedByAnAdministrator() {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_payment_processor SET title = 'Eigener Titel' WHERE name = %1", [
      1 => [ManualPaymentProcessor::NAME, 'String'],
    ]);

    $this->upgrader()->upgrade_1003();

    $this->assertSame('Eigener Titel', $this->processor('title'));
  }

  public function testStep1003RepairsADanglingDefaultProcessor() {
    civicrm_api3('Setting', 'create', ['membershipextras_paymentplan_default_processor' => 999999]);

    $this->upgrader()->upgrade_1003();

    $this->assertEquals($this->processor('id'), CRM_MembershipExtras_SettingsManager::getDefaultProcessorID());
  }

  public function testStep1003KeepsAnExistingDefaultProcessor() {
    $testProcessorId = $this->processor('id', 1);
    civicrm_api3('Setting', 'create', ['membershipextras_paymentplan_default_processor' => $testProcessorId]);

    $this->upgrader()->upgrade_1003();

    $this->assertEquals($testProcessorId, CRM_MembershipExtras_SettingsManager::getDefaultProcessorID());
  }

}
