<?php

use CRM_MembershipExtras_Service_MembershipInstalmentsSchedule as InstalmentsScheduleService;
use Civi\Api4\ItemmanagerPeriods;
use Civi\Api4\ItemmanagerSettings;
use CRM_MembershipExtras_SettingsManager as SettingsManager;

class CRM_MembershipExtras_Helper_ItemManagerInstalmentSchedule {

  /**
   * Itemmanager period type "month".
   */
  const PERIOD_TYPE_MONTH = 2;

  /**
   * Itemmanager period types counted in months, with the months of one period:
   * month, year and quarter. Days and weeks have no schedule here.
   */
  const MONTHS_OF_PERIOD_TYPE = [self::PERIOD_TYPE_MONTH => 1, 3 => 12, 4 => 3];

  /**
   * Gets Instalment Details by given $schedule and membership ID
   * The instalment details include instalment_count, instalment_frequency
   * and instalment_frequency_unit
   *
   * @param $schedule
   * @param $membershipID
   * @param null $payments_storage retrieved data from user
   *
   * @return array
   * @throws CiviCRM_API3_Exception
   */
  public static function getInstalmentDetails($schedule, $membershipID, $payments_storage = null) {
    $membershipType = civicrm_api3('Membership', 'get', [
      'sequential' => 1,
      'id' => $membershipID,
      'api.MembershipType.get' => [],
    ])['values'][0]['api.MembershipType.get']['values'][0];

    $durationUnit = $membershipType['duration_unit'];
    if ($membershipType['period_type'] == 'rolling' && ($durationUnit == 'lifetime' || $durationUnit == 'month')) {
      $instalmentDetails['instalments_count'] = 1;
    }
    else {
        if (empty($payments_storage))
            $instalmentDetails['instalments_count'] = self::getInstalmentCountBySchedule($schedule);
        else
            // Instalments dropped before the start of a shortened season still count
            // for the amount of one instalment (see getSeasonPlan).
            $instalmentDetails['instalments_count'] = count($payments_storage['payment_selected'])
              + max(0, (int) ($payments_storage['dropped'] ?? 0));
    }
    $instalmentDetails['instalments_frequency'] = self::getFrequencyInterval($schedule);
    $instalmentDetails['instalments_frequency_unit'] = self::getFrequencyUnit($schedule, $instalmentDetails['instalments_frequency']);

    return $instalmentDetails;
  }

  /**
   * Number of Itemmanager periods one instalment covers.
   *
   * @param string $schedule
   * @param int $periodType
   *   Period type of the Itemmanager period, default: months.
   *
   * @return int
   * @throws CRM_Core_Exception
   *   If one period is longer than one instalment, e.g. a price per quarter
   *   paid monthly: the Itemmanager counts one instalment per quarter then.
   */
  public static function getPeriodsPerInstalment($schedule, $periodType = self::PERIOD_TYPE_MONTH) {
    $months = [
      InstalmentsScheduleService::QUARTERLY => 3,
      InstalmentsScheduleService::ANNUAL => 12,
    ][$schedule] ?? 1;
    $monthsOfPeriod = self::MONTHS_OF_PERIOD_TYPE[(int) $periodType] ?? 1;
    if ($months < $monthsOfPeriod) {
      throw new CRM_Core_Exception(ts('The Itemmanager settings of the price set count in periods of %1 months. Choose the schedule "%2".', [
        1 => $monthsOfPeriod,
        2 => $monthsOfPeriod === 12 ? ts('Annual') : ts('Quarterly') . '" / "' . ts('Annual'),
      ]));
    }

    return intdiv($months, $monthsOfPeriod);
  }

  /**
   * Schedules (keys of the options) whose instalments are at least as long as
   * the Itemmanager period of the price values.
   *
   * @param array $options
   *   Schedule => label.
   * @param array $priceFieldValueIds
   *
   * @return array
   */
  public static function filterSchedules(array $options, array $priceFieldValueIds) {
    $setting = ItemmanagerSettings::get(FALSE)
      ->addSelect('itemmanager_periods_id')
      ->addWhere('price_field_value_id', 'IN', $priceFieldValueIds)
      ->execute()->first();
    $period = $setting ? ItemmanagerPeriods::get(FALSE)
      ->addSelect('period_type')
      ->addWhere('id', '=', $setting['itemmanager_periods_id'])
      ->execute()->first() : NULL;
    if (!$period) {
      return $options;
    }

    return array_filter($options, function ($schedule) use ($period) {
      try {
        return self::getPeriodsPerInstalment($schedule, $period['period_type']) > 0;
      }
      catch (CRM_Core_Exception $e) {
        return FALSE;
      }
    }, ARRAY_FILTER_USE_KEY);
  }

  /**
   * Number of instalments for the given number of Itemmanager periods.
   *
   * @param int $periods
   * @param string $schedule
   * @param int $periodType
   *
   * @return int
   * @throws CRM_Core_Exception
   */
  public static function getInstalmentCountForPeriods($periods, $schedule, $periodType = self::PERIOD_TYPE_MONTH) {
    $step = self::getPeriodsPerInstalment($schedule, $periodType);
    $periods = (int) $periods;
    if ($periods < $step || $periods % $step !== 0) {
      throw new CRM_Core_Exception(ts('The schedule "%1" does not fit the %2 periods of the Itemmanager period (must be a multiple of %3).', [
        1 => $schedule,
        2 => $periods,
        3 => $step,
      ]));
    }

    return intdiv($periods, $step);
  }

  /**
   * Fits a payment plan into the season of the Itemmanager period.
   *
   * The season runs from "period_start_on" for the given number of periods. A
   * membership starting within the season only gets the instalments from its
   * start to the end of the season; the amount of one instalment stays the
   * price divided by the instalments of the whole season. A start before the
   * season is moved to the first day of the season. The membership ends with
   * the season.
   *
   * @param array $period
   *   Itemmanager period record.
   * @param int $periods
   *   Number of periods (months, quarters or years) of the season.
   * @param string $schedule
   * @param DateTime $startDate
   *   Date of the first instalment.
   *
   * @return array|null
   *   NULL if the period is counted in days or weeks or the start is not before
   *   the end of the season; otherwise: start_date, end_date (DateTime),
   *   instalments (to create), full_instalments (whole season).
   * @throws CRM_Core_Exception
   */
  public static function getSeasonPlan(array $period, $periods, $schedule, DateTime $startDate) {
    $periods = (int) $periods;
    $periodType = (int) ($period['period_type'] ?? 0);
    if (empty($period['period_start_on']) || !isset(self::MONTHS_OF_PERIOD_TYPE[$periodType]) || $periods < 1) {
      return NULL;
    }
    $monthsOfPeriod = self::MONTHS_OF_PERIOD_TYPE[$periodType];
    $months = $periods * $monthsOfPeriod;

    $seasonStart = new DateTime(substr($period['period_start_on'], 0, 10));
    $seasonEnd = (clone $seasonStart)->modify("+{$months} months");
    $start = new DateTime($startDate->format('Y-m-d'));
    if ($start >= $seasonEnd) {
      return NULL;
    }

    $offset = 0;
    if ($start <= $seasonStart) {
      $start = clone $seasonStart;
    }
    else {
      $offset = ((int) $start->format('Y') - (int) $seasonStart->format('Y')) * 12
        + (int) $start->format('n') - (int) $seasonStart->format('n');
      if ((int) $start->format('j') < (int) $seasonStart->format('j')) {
        $offset--;
      }
      $offset = max(0, $offset);
    }

    $step = self::getPeriodsPerInstalment($schedule, $periodType) * $monthsOfPeriod;
    $fullInstalments = self::getInstalmentCountForPeriods($periods, $schedule, $periodType);

    return [
      'start_date' => $start,
      'end_date' => (clone $seasonEnd)->modify('-1 day'),
      'instalments' => min($fullInstalments, (int) ceil(($months - $offset) / $step)),
      'full_instalments' => $fullInstalments,
    ];
  }

  /**
   * Gets the frequency interval of the schedule.
   *
   * @param string $schedule
   *
   * @return int
   */
  public static function getFrequencyInterval($schedule) {
    return CRM_MembershipExtras_Helper_InstalmentSchedule::getFrequencyInterval($schedule);
  }

  /**
   * Gets the frequency unit of the schedule.
   *
   * @param string $schedule
   * @param int $interval
   *
   * @return string
   */
  public static function getFrequencyUnit($schedule, $interval) {
    return CRM_MembershipExtras_Helper_InstalmentSchedule::getFrequencyUnit($schedule, $interval);
  }

  /**
   * Gets Instalment interval number by given schedule
   *
   * @param $schedule
   * @param DateTime|null $startDate start of the new membership
   * @param null $priceValues current selected price values
   * @return int
   */
  public static function getInstalmentCountBySchedule($schedule, DateTime $startDate = NULL, $priceValues = NULL):array {

      $instalmentData = array(
          'InstalmentInterval' => 0,
          'ItemManagerSettings' => NULL,
          'ItemManagerPeriod' => 0
      );

      # Can do nothing here
      if (empty($priceValues) || empty($startDate))
      {
          $errorResponse = [
              'is_error' => TRUE,
              'error_message' => ts('At least start date and and one price values must be selected.'),
          ];
          CRM_Core_Page_AJAX::returnJsonResponse($errorResponse);

          return $instalmentData;
      }



      $priceValueKeys = array_keys($priceValues);
      # we need to check a consistent period exception selection

      # we need to check a consistent period exception selection
      $noExceptionsCount = ItemmanagerSettings::get()
          ->addWhere('price_field_value_id','IN',$priceValueKeys)
          ->addWhere('enable_period_exception','=',false)
          ->execute()
          ->count();

      $isExceptionsCount = ItemmanagerSettings::get()
          ->addWhere('price_field_value_id','IN',$priceValueKeys)
          ->addWhere('enable_period_exception','=',true)
          ->execute()
          ->count();

      if ($noExceptionsCount > 0 && $isExceptionsCount > 0)
      {
          $errorResponse = [
              'is_error' => TRUE,
              'error_message' => ts('The selected set of price values belongs to different time intervals.'),
          ];
          CRM_Core_Page_AJAX::returnJsonResponse($errorResponse);

          return $instalmentData;
      }

      # start here to get the first setting (all records)
      $firstSetting = ItemmanagerSettings::get()
          ->addWhere('price_field_value_id','IN',$priceValueKeys)
          ->execute()
          ->first();

      if (empty($firstSetting))
      {
          $errorResponse = [
              'is_error' => TRUE,
              'error_message' => ts('No ItemmanagerSettings has been found. Inform administrator.'),
          ];
          CRM_Core_Page_AJAX::returnJsonResponse($errorResponse);

          return $instalmentData;
      }

      # now we need the period record
      $relatedPeriod = ItemmanagerPeriods::get()
          ->addWhere('id','=',$firstSetting['itemmanager_periods_id'])
          ->execute()
          ->single();

      # more instalments than periods would run beyond the season, one quarter or year apart
      if ($firstSetting['enable_period_exception'] && $firstSetting['exception_periods'] > $relatedPeriod['periods']
          && (self::MONTHS_OF_PERIOD_TYPE[(int) $relatedPeriod['period_type']] ?? 1) > 1)
      {
          $errorResponse = [
              'is_error' => TRUE,
              'error_message' => ts('A period exception with more instalments than periods needs a price set with periods of months.'),
          ];
          CRM_Core_Page_AJAX::returnJsonResponse($errorResponse);

          return $instalmentData;
      }

      # now we can calculate the base amount
      $instalmentInterval = $firstSetting['enable_period_exception'] ?
                                $firstSetting['exception_periods']:$relatedPeriod['periods'];

      $instalmentData['InstalmentInterval'] = $instalmentInterval;
      $instalmentData['ItemManagerSettings'] = $firstSetting;
      $instalmentData['ItemManagerPeriod'] = $relatedPeriod;

      return $instalmentData;

  }

  /**
   * Checks if Payment Plan
   *
   * @return bool
   */
  public static function isPaymentPlanPayment() {
    $isSavingContribution = CRM_Utils_Request::retrieve('record_contribution', 'Int');
    $contributionIsPaymentPlan = CRM_Utils_Request::retrieve('contribution_type_toggle', 'String') === 'payment_plan';

    if ($isSavingContribution && $contributionIsPaymentPlan) {
      return TRUE;
    }

    return FALSE;
  }

  public static function getPaymentPlanSchedule($frequencyUnit, $frequencyInterval, $installmentsCount) {
    if ($frequencyUnit == 'month' && $frequencyInterval == 1 && $installmentsCount == 12) {
      return InstalmentsScheduleService::MONTHLY;
    }

    if ($frequencyUnit == 'month' && $frequencyInterval == 3 && $installmentsCount == 4) {
      return InstalmentsScheduleService::QUARTERLY;
    }

    if ($frequencyUnit == 'year' && $frequencyInterval == 1 && $installmentsCount == 1) {
      return InstalmentsScheduleService::ANNUAL;
    }
  }

}
