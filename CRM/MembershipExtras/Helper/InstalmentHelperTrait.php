<?php

define('__ROOT__', dirname(dirname(__FILE__)));

require_once(__ROOT__.'/Helper/InstalmentSchedule.php');
require_once(__ROOT__.'/Helper/ItemManagerInstalmentSchedule.php');

use CRM_MembershipExtras_Service_MembershipInstalmentsSchedule as InstalmentsSchedule;
use CRM_MembershipExtras_Service_MembershipTypeDurationCalculator as DurationCalculator;
use CRM_MembershipExtras_Service_MembershipTypeDatesCalculator as DateCalculator;
use CRM_MembershipExtras_SettingsManager as SettingsManager;

trait CRM_MembershipExtras_Helper_InstalmentHelperTrait {

  /**
   * Period type of the Itemmanager period of the price set, set by
   * getInstalmentsNumber(). Month without price set.
   *
   * @var int
   */
  private $itemmanagerPeriodType = CRM_MembershipExtras_Helper_ItemManagerInstalmentSchedule::PERIOD_TYPE_MONTH;

  /**
   * Gets Membership start date
   *
   * @param int $membershipTypeId
   * @param DateTime|NULL $startDate
   * @param DateTime|NULL $endDate
   * @param DateTime|NULL $joinDate
   *
   * @return mixed
   */
  private function getMembershipStartDate(int $membershipTypeId, DateTime $startDate = NULL, DateTime $endDate = NULL, DateTime $joinDate = NULL) {
    $membershipTypeDatesCalculator = new CRM_MembershipExtras_Service_MembershipTypeDatesCalculator();
    $membershipDates = $membershipTypeDatesCalculator->getDatesForMembershipType(
      $membershipTypeId,
      $startDate,
      $endDate,
      $joinDate
    );

    return $membershipDates['start_date'];
  }

  /**
   * Gets number of instalments based on membership period type id, start date, duration unit and/or schedule
   *
   * @param $membershipType
   * @param $schedule
   * @param $startDate
   * @param DateTime|NULL $endDate
   * @param DateTime|NULL $joinDate
   * @param null $priceValues Array of selected pricevalues
   *
   * @return array
   *   Number of instalments, reverse flag and - with an Itemmanager season -
   *   the season plan (CRM_MembershipExtras_Helper_ItemManagerInstalmentSchedule::getSeasonPlan).
   * @throws Exception
   */
  private function getInstalmentsNumber($membershipType,
                                        $schedule,
                                        $startDate = NULL,
                                        $endDate = NULL,
                                        $joinDate = NULL,
                                        $priceValues = NULL
  ): array {
    if ($membershipType->period_type == 'fixed' && $schedule == InstalmentsSchedule::MONTHLY && !is_null($startDate)) {
      $durationCalculator = new DurationCalculator($membershipType, new DateCalculator());

      return [(int) $durationCalculator->calculateMonthsBasedOnDates($startDate, $endDate, $joinDate), FALSE];
    }

    $durationUnit = $membershipType->duration_unit;
    if ($membershipType->period_type == 'rolling' && ($durationUnit == 'month' || $durationUnit == 'lifetime')) {
      return [1 , false] ;
    }

    if ( SettingsManager::getAllowItemmanager())
    {
        $resultData = CRM_MembershipExtras_Helper_ItemManagerInstalmentSchedule::getInstalmentCountBySchedule(
        $schedule,
        $startDate,
        $priceValues);

        $reverse = (bool)$resultData['ItemManagerPeriod']['reverse'];
        $this->itemmanagerPeriodType = (int) $resultData['ItemManagerPeriod']['period_type'];

        $season = NULL;
        if (is_array($resultData['ItemManagerPeriod']) && $startDate instanceof DateTime) {
          $season = CRM_MembershipExtras_Helper_ItemManagerInstalmentSchedule::getSeasonPlan(
            $resultData['ItemManagerPeriod'],
            $resultData['InstalmentInterval'],
            $schedule,
            $startDate
          );
        }
        if (!is_null($season)) {
          return [$season['instalments'], $reverse, $season];
        }

        $instalmentCount = CRM_MembershipExtras_Helper_ItemManagerInstalmentSchedule::getInstalmentCountForPeriods(
          $resultData['InstalmentInterval'],
          $schedule,
          $resultData['ItemManagerPeriod']['period_type']
        );

        return [$instalmentCount, $reverse, NULL];

    }
    else
        return [CRM_MembershipExtras_Helper_InstalmentSchedule::getInstalmentCountBySchedule($schedule), false];
  }

}
