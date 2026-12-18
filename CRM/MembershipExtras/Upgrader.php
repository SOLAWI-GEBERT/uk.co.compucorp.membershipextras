<?php

/**
 * Manages and configure entities during installation, uninstallation,
 * enabling and disabling the extension, and defines the database upgrade
 * steps (upgrade_NNNN methods, see upgrade_1000()).
 */
class CRM_MembershipExtras_Upgrader extends CRM_Extension_Upgrader_Base {

  public function postInstall() {
    // steps that create new entities.
    $creationSteps = [
      new CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessorType(),
      new CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessor(),
      new CRM_MembershipExtras_Setup_Manage_PaymentPlanActivityTypes(),
      new CRM_MembershipExtras_Setup_Manage_FutureMembershipStatusRules(),
    ];
    foreach ($creationSteps as $step) {
      $step->create();
    }

    // steps that configure existing entities or alter settings.
    $configurationSteps = [
      new CRM_MembershipExtras_Setup_Configure_SetManualPaymentProcessorAsDefaultProcessor(),
      new CRM_MembershipExtras_Setup_Configure_DisableContributionCancelActionsExtension(),
    ];
    foreach ($configurationSteps as $step) {
      $step->apply();
    }
  }

  public function enable() {
    $steps = [
      new CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessorType(),
      new CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessor(),
      new CRM_MembershipExtras_Setup_Manage_FutureMembershipStatusRules(),
      new CRM_MembershipExtras_Setup_Manage_PaymentPlanActivityTypes(),
      new CRM_MembershipExtras_Setup_Manage_CustomGroup_PaymentPlanExtraAttributes(),
    ];
    foreach ($steps as $step) {
      $step->activate();
    }
  }

  public function disable() {
    $steps = [
      new CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessor(),
      new CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessorType(),
      new CRM_MembershipExtras_Setup_Manage_FutureMembershipStatusRules(),
      new CRM_MembershipExtras_Setup_Manage_PaymentPlanActivityTypes(),
      new CRM_MembershipExtras_Setup_Manage_CustomGroup_PaymentPlanExtraAttributes(),
      new CRM_MembershipExtras_Setup_Manage_CustomGroup_OfflineAutorenewOption(),
    ];
    foreach ($steps as $step) {
      $step->deactivate();
    }
  }

  public function uninstall() {
    $removalSteps = [
      new CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessor(),
      new CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessorType(),
      new CRM_MembershipExtras_Setup_Manage_PaymentPlanActivityTypes(),
      new CRM_MembershipExtras_Setup_Manage_FutureMembershipStatusRules(),
      new CRM_MembershipExtras_Setup_Manage_CustomGroup_PaymentPlanExtraAttributes(),
      new CRM_MembershipExtras_Setup_Manage_CustomGroup_OfflineAutorenewOption(),
    ];
    foreach ($removalSteps as $step) {
      $step->remove();
    }
  }

  /**
   * Baseline revision of the upgrade tracking.
   *
   * How database upgrades work for this extension:
   *
   * - info.xml uses CiviMix\Schema\Membershipextras\AutomaticUpgrader, which
   *   delegates to this class. It only accepts the standard revision model of
   *   CRM_Extension_Upgrader_Base: overriding getRevisions(),
   *   hasPendingRevisions(), enqueuePendingRevisions(), getCurrentRevision(),
   *   setCurrentRevision(), appendTask() or onUpgrade() throws an exception
   *   ("AutomaticUpgrader is not compatible with ...").
   * - Each upgrade step therefore is a method named upgrade_NNNN() returning
   *   TRUE. CiviCRM runs pending steps in numeric order (Administer >
   *   System Settings > Extensions > upgrade, or API3 Extension.upgrade) and
   *   stores the last applied number in civicrm_extension.schema_version.
   * - A fresh installation records the highest revision without running the
   *   steps (see CRM_Extension_Upgrader_Base::onPostInstall()).
   * - Larger steps may keep their logic in a class in Upgrader/Steps/ and call
   *   it from the method, e.g.:
   *
   *     public function upgrade_1001(): bool {
   *       (new CRM_MembershipExtras_Upgrader_Steps_Step1001())->apply();
   *       return TRUE;
   *     }
   *
   * Revision 1000 is intentionally empty. Between 2024-12-09 (commit 91b5d5a)
   * and this revision the upgrade steps were not registered with CiviCRM, so
   * installations of that period have no stored revision. Their database
   * already matches the code, so they must not re-run the legacy upstream
   * steps 0007/0008 (Step0008 recalculated next_sched_contribution_date for
   * all offline payment plans and would overwrite live data). Running this
   * empty step once records the baseline; new steps start at 1001.
   *
   * @return bool
   */
  public function upgrade_1000(): bool {
    return TRUE;
  }

  /**
   * Removes the retired offline auto-renewal: the scheduled job and the
   * setting that switched it off. Renewals are done by the Itemmanager.
   * Flags and tables (auto_renew, subscription lines) are left untouched.
   *
   * @return bool
   */
  public function upgrade_1001(): bool {
    civicrm_api3('Job', 'get', [
      'api_entity' => 'OfflineAutoRenewalJob',
      'options' => ['limit' => 0],
      'api.Job.delete' => ['id' => '$value.id'],
    ]);
    CRM_Core_DAO::executeQuery(
      "DELETE FROM civicrm_setting WHERE name = 'membershipextras_paymentplan_disable_autorenew'"
    );

    return TRUE;
  }

  /**
   * Removes the remains of the retired auto-renewal: its settings and the
   * membership custom group "Offline auto-renew pricing" (only deactivated,
   * the stored values are kept). The auto_renew columns stay untouched.
   *
   * @return bool
   */
  public function upgrade_1002(): bool {
    CRM_Core_DAO::executeQuery(
      "DELETE FROM civicrm_setting WHERE name IN (
        'membershipextras_paymentplan_days_to_renew_in_advance',
        'membershipextras_paymentplan_use_membership_latest_price',
        'membershipextras_paymentplan_update_start_date_renewal'
      )"
    );
    civicrm_api3('CustomGroup', 'get', [
      'name' => 'offline_autorenew_option',
      'api.CustomGroup.create' => ['id' => '$value.id', 'is_active' => 0],
    ]);

    return TRUE;
  }

  /**
   * Gives the manual payment processor of payment plans the title
   * "Ratenplan (Abrechnung)". The internal name stays, it is the lookup key.
   * A title changed by an administrator is kept. Makes sure the processor is
   * the default processor of payment plans.
   *
   * @return bool
   */
  public function upgrade_1003(): bool {
    $name = CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessor::NAME;
    $title = CRM_MembershipExtras_Setup_Manage_ManualPaymentProcessor::TITLE;
    foreach (['title', 'frontend_title'] as $column) {
      CRM_Core_DAO::executeQuery(
        "UPDATE civicrm_payment_processor SET $column = %1
         WHERE name = %2 AND class_name = 'Payment_Manual' AND ($column IS NULL OR $column = '' OR $column = %2)",
        [1 => [$title, 'String'], 2 => [$name, 'String']]
      );
    }

    // The processor is the default for payment plans. A choice made by an
    // administrator is kept, only a missing or dangling setting is repaired.
    $default = CRM_MembershipExtras_SettingsManager::getDefaultProcessorID();
    $exists = !empty($default) && CRM_Core_DAO::singleValueQuery(
      'SELECT 1 FROM civicrm_payment_processor WHERE id = %1', [1 => [$default, 'Integer']]
    );
    if (!$exists) {
      (new CRM_MembershipExtras_Setup_Configure_SetManualPaymentProcessorAsDefaultProcessor())->apply();
    }

    return TRUE;
  }

  /**
   * Sets the column default of is_removed on the subscription lines to 0, as
   * in the schema. Installations created from the fork between 2024-12-09
   * and the corrected schema have the default 1, so a line inserted without
   * the field counted as removed. Only the default changes, rows are kept.
   *
   * @return bool
   */
  public function upgrade_1004(): bool {
    if (CRM_Core_BAO_SchemaHandler::checkIfFieldExists('membershipextras_subscription_line', 'is_removed')) {
      CRM_Core_DAO::executeQuery(
        'ALTER TABLE membershipextras_subscription_line ALTER COLUMN is_removed SET DEFAULT 0'
      );
    }

    return TRUE;
  }

}
