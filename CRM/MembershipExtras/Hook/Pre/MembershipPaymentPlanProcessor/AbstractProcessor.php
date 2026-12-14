<?php

use CRM_MembershipExtras_Helper_InstalmentSchedule as InstalmentScheduleHelper;
use CRM_MembershipExtras_Service_MembershipPeriodType_FixedPeriodTypeCalculator as FixedPeriodTypeCalculator;
use CRM_MembershipExtras_Service_MembershipInstalmentAmountCalculator as InstalmentAmountCalculator;
use CRM_MembershipExtras_Service_MembershipTypeDurationCalculator as MembershipTypeDurationCalculator;
use CRM_MembershipExtras_Service_MembershipTypeDatesCalculator as MembershipTypeDatesCalculator;
use CRM_MembershipExtras_Service_MembershipPeriodType_RollingPeriodTypeCalculator as RollingPeriodTypeCalculator;
use CRM_MembershipExtras_SettingsManager as SettingsManager;

class CRM_MembershipExtras_Hook_Pre_MembershipPaymentPlanProcessor_AbstractProcessor {

  /**
   * Membership ID is attached to an object either Contribution or Line Item.
   *
   * The variable is declared as static variable so it can be shared between sub classes
   * as the membership ID may not exist in line item object e.g. non membership type
   * line item
   *
   * @var int
   */
  public static $membership_id;

  /**
   * The number of instalments to be created.
   *
   * @var int
   */
  protected $instalmentsCount;

  /**
   * The frequency of the recurring contribution instalments.
   *
   * @var int
   */
  protected $instalmentsFrequency;

  /**
   * The frequency unit of the recurring contribution instalments.
   *
   * @var string
   */
  protected $instalmentsFrequencyUnit;

  /**
   * The selected payment plan schedule.
   *
   * @var string
   */
  protected $paymentPlanSchedule;

  /**
   * The contribution or line item to-be-created parameters passed from the hook.
   *
   * @var array
   */
  protected $params;

    /**
     * The period calculation is calculated in reverse
     * @var bool
     */
  protected $reverse;

  /**
   * Checks if priceset was selected on the form to create the membership.
   *
   * @throws CRM_Core_Exception
   */
  protected function isUsingPriceSet() {
    $priceSetID = CRM_Utils_Request::retrieve('price_set_id', 'Int');

    if (!empty($priceSetID)) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Number of Itemmanager periods one instalment covers (1 without Itemmanager).
   *
   * @return int
   */
  protected function getPeriodsPerInstalment() {
    if (!SettingsManager::getAllowItemmanager()) {
      return 1;
    }

    return CRM_MembershipExtras_Helper_ItemManagerInstalmentSchedule::getPeriodsPerInstalment($this->paymentPlanSchedule);
  }

  /**
   * The amounts sent by the membership form are always those of the whole
   * plan: the form total is set from the schedule preview, which already
   * applied the "reverse" (price per period) logic. So the amount of one
   * instalment is always the form amount divided by the number of
   * instalments, and "reverse" must not be applied a second time here.
   *
   * @return bool
   */
  public static function retrieveReverse() {
    return FALSE;
  }

  /**
   * Asigns instalments count, instalments frequency,
   * instalment frequency unit from payment plan schedule param
   *
   * @throws CRM_Core_Exception
   * @throws CiviCRM_API3_Exception
   */
  protected function assignInstalmentDetails() {
    $this->paymentPlanSchedule = CRM_Utils_Request::retrieve('payment_plan_schedule', 'String');
    $this->reverse = self::retrieveReverse();
    if (SettingsManager::getAllowItemmanager())
    {
        $storage = json_decode(CRM_Utils_Request::retrieve('payment_plan_datastorage', 'String'), true);
        $instalmentDetails = CRM_MembershipExtras_Helper_ItemManagerInstalmentSchedule::getInstalmentDetails($this->paymentPlanSchedule, self::$membership_id, $storage);
    }
    else
        $instalmentDetails = InstalmentScheduleHelper::getInstalmentDetails($this->paymentPlanSchedule, self::$membership_id);
    $this->instalmentsCount = $instalmentDetails['instalments_count'];
    $this->instalmentsFrequency = $instalmentDetails['instalments_frequency'];
    $this->instalmentsFrequencyUnit = $instalmentDetails['instalments_frequency_unit'];
  }

  protected function getInstalmentAmountCalculator(array $membershipTypes, $periodType = 'rolling') {
    if ($periodType == 'fixed') {
      $calculator = new FixedPeriodTypeCalculator($membershipTypes, $this->reverse);
      $calculator->setStartDate(new DateTime($this->getMembership()['start_date']));
      $calculator->setEndDate(new DateTime($this->getMembership()['end_date']));
      $calculator->setJoinDate(new DateTime($this->getMembership()['join_date']));
    }
    else {
      $calculator = new RollingPeriodTypeCalculator($membershipTypes, $this->reverse);
    }

    $instalmentAmountCalculator = new InstalmentAmountCalculator($calculator, $this->reverse);
    $instalmentAmountCalculator->setPeriodsPerInstalment($this->getPeriodsPerInstalment());
    $instalmentAmountCalculator->getCalculator()->calculate();

    return $instalmentAmountCalculator;
  }

  /**
   * @throws Exception
   */
  protected function getInstalmentCount($membershipType = NULL) {
    if ($this->instalmentsCount == 1) {
      return $this->instalmentsCount;
    }

      if (SettingsManager::getAllowItemmanager())
      {
          return $this->instalmentsCount;
      }



    if (is_null($membershipType)) {
      $membershipType = CRM_Member_BAO_MembershipType::findById($this->getMembership()['membership_type_id']);
    }

    $membershipTypeDurationCalculator = new MembershipTypeDurationCalculator($membershipType, new MembershipTypeDatesCalculator());

    $startDate = new DateTime($this->getMembership()['start_date']);
    $endDate = new DateTime($this->getMembership()['end_date']);
    return $membershipTypeDurationCalculator->calculateMonthsBasedOnDates($startDate, $endDate);
  }

  protected function getMembership() {
    return civicrm_api3('Membership', 'get', [
      'sequential' => 1,
      'id' => self::$membership_id,
    ])['values'][0];
  }

}
