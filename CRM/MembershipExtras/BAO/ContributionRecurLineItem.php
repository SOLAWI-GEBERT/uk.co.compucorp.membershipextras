<?php
use CRM_MembershipExtras_ExtensionUtil as E;

class CRM_MembershipExtras_BAO_ContributionRecurLineItem extends CRM_MembershipExtras_DAO_ContributionRecurLineItem {

  /**
   * Create a new ContributionRecurLineItem based on array-data
   *
   * @param array $params key-value pairs
   *
   * @return CRM_MembershipExtras_DAO_ContributionRecurLineItem|NULL
   */
  public static function create($params) {
    $className = 'CRM_MembershipExtras_DAO_ContributionRecurLineItem';
    $entityName = 'ContributionRecurLineItem';
    $hook = empty($params['id']) ? 'create' : 'edit';

    // A new line is not removed unless stated (the column default of older
    // installations is TRUE).
    if ($hook === 'create' && !isset($params['is_removed'])) {
      $params['is_removed'] = 0;
    }

    CRM_Utils_Hook::pre($hook, $entityName, $params['id'] ?? NULL, $params);
    $instance = new $className();
    $instance->copyValues($params);
    $instance->save();
    CRM_Utils_Hook::post($hook, $entityName, $instance->id, $instance);

    return $instance;
  }

}
