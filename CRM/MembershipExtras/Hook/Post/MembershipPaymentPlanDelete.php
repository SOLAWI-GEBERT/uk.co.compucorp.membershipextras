<?php

/**
 * Cleans up everything that belongs to a membership before the membership
 * itself gets deleted (called from the pre hook, op "delete").
 *
 * - contributions paying only this membership are deleted with their line
 *   items and financial records,
 * - contributions shared with another membership stay, only the link and the
 *   membership line items of the deleted membership go,
 * - payment plans (recurring contributions with instalments) that are left
 *   without contribution and without membership are deleted with their
 *   subscription lines,
 * - nothing is deleted when a contribution cannot be deleted (first
 *   contribution of a SEPA mandate): the deletion is refused up front.
 */
class CRM_MembershipExtras_Hook_Post_MembershipPaymentPlanDelete {

  /**
   * @var string
   */
  private $operation;

  /**
   * ID of the membership.
   *
   * @var int
   */
  private $id;

  /**
   * @var mixed
   */
  private $params;

  public function __construct($operation, $objectId, $params) {
    $this->operation = $operation;
    $this->id = (int) $objectId;
    $this->params = &$params;
  }

  /**
   * Contributions of the membership that block its deletion because a SEPA
   * mandate references them as first contribution (FK RESTRICT).
   *
   * @param int $membershipId
   *
   * @return array
   *   contribution id => mandate reference
   */
  public static function getBlockingMandates($membershipId) {
    if (!CRM_Core_DAO::checkTableExists('civicrm_sdd_mandate')) {
      return [];
    }

    $blocking = [];
    $dao = CRM_Core_DAO::executeQuery('
      SELECT mp.contribution_id, m.reference
      FROM civicrm_membership_payment mp
      INNER JOIN civicrm_sdd_mandate m ON m.first_contribution_id = mp.contribution_id
      WHERE mp.membership_id = %1
        AND NOT EXISTS (
          SELECT 1 FROM civicrm_membership_payment other
          WHERE other.contribution_id = mp.contribution_id AND other.membership_id <> mp.membership_id
        )', [1 => [(int) $membershipId, 'Integer']]);
    while ($dao->fetch()) {
      $blocking[(int) $dao->contribution_id] = $dao->reference;
    }

    return $blocking;
  }

  /**
   * Message shown when the deletion is refused.
   *
   * @param array $blocking
   *
   * @return string
   */
  public static function getBlockingMessage(array $blocking) {
    return ts('The membership cannot be deleted: its instalment %1 is the first collection of the SEPA mandate %2. Please remove the instalment from the mandate (or delete the mandate) first. Nothing has been deleted.', [
      1 => implode(', ', array_keys($blocking)),
      2 => implode(', ', array_unique($blocking)),
    ]);
  }

  /**
   * Deletes what belongs to the membership.
   */
  public function postProcess() {
    $blocking = self::getBlockingMandates($this->id);
    if (!empty($blocking)) {
      throw new CRM_Core_Exception(self::getBlockingMessage($blocking));
    }

    $payments = $this->getPayments();
    $recurIds = $this->getPaymentPlanIds($payments);

    $transaction = new CRM_Core_Transaction();
    try {
      CRM_Price_BAO_LineItem::deleteLineItems($this->id, 'civicrm_membership');

      foreach ($payments as $payment) {
        if (!$payment['shared']) {
          CRM_Price_BAO_LineItem::deleteLineItems($payment['contribution_id'], 'civicrm_contribution');
          CRM_Contribute_BAO_Contribution::deleteContribution($payment['contribution_id']);
        }
      }

      // The links are removed here; the core would call the pre hooks with an
      // object instead of an array, which CiviSEPA does not accept.
      CRM_Core_DAO::executeQuery('DELETE FROM civicrm_membership_payment WHERE membership_id = %1', [
        1 => [$this->id, 'Integer'],
      ]);

      foreach ($recurIds as $recurId) {
        $this->deleteEmptyPaymentPlan($recurId);
      }
    }
    catch (Exception $e) {
      $transaction->rollback();
      throw $e;
    }
    $transaction->commit();
  }

  /**
   * All contributions linked to the membership (no limit).
   *
   * @return array
   */
  private function getPayments() {
    $payments = [];
    $dao = CRM_Core_DAO::executeQuery('
      SELECT mp.contribution_id, c.contribution_recur_id,
        (SELECT COUNT(*) FROM civicrm_membership_payment other
          WHERE other.contribution_id = mp.contribution_id AND other.membership_id <> mp.membership_id) AS others
      FROM civicrm_membership_payment mp
      INNER JOIN civicrm_contribution c ON c.id = mp.contribution_id
      WHERE mp.membership_id = %1
      ORDER BY mp.contribution_id DESC', [1 => [$this->id, 'Integer']]);
    while ($dao->fetch()) {
      $payments[] = [
        'contribution_id' => (int) $dao->contribution_id,
        'contribution_recur_id' => $dao->contribution_recur_id ? (int) $dao->contribution_recur_id : NULL,
        'shared' => $dao->others > 0,
      ];
    }

    return $payments;
  }

  /**
   * Payment plans of the membership: of its contributions and its own.
   *
   * @param array $payments
   *
   * @return int[]
   */
  private function getPaymentPlanIds(array $payments) {
    $recurIds = array_filter(array_column($payments, 'contribution_recur_id'));
    $own = CRM_Core_DAO::singleValueQuery('SELECT contribution_recur_id FROM civicrm_membership WHERE id = %1', [
      1 => [$this->id, 'Integer'],
    ]);
    if ($own) {
      $recurIds[] = (int) $own;
    }

    return array_unique($recurIds);
  }

  /**
   * Deletes a payment plan that has no contribution and no other membership
   * left. SEPA mandates and plans without instalments are not touched.
   *
   * @param int $recurId
   */
  private function deleteEmptyPaymentPlan($recurId) {
    $query = '
      SELECT r.id FROM civicrm_contribution_recur r
      WHERE r.id = %1 AND r.installments > 0
        AND NOT EXISTS (SELECT 1 FROM civicrm_contribution c WHERE c.contribution_recur_id = r.id)
        AND NOT EXISTS (SELECT 1 FROM civicrm_membership m WHERE m.contribution_recur_id = r.id AND m.id <> %2)';
    $params = [1 => [(int) $recurId, 'Integer'], 2 => [$this->id, 'Integer']];
    if (!CRM_Core_DAO::singleValueQuery($query, $params)) {
      return;
    }
    if (CRM_Core_DAO::checkTableExists('civicrm_sdd_mandate') && CRM_Core_DAO::singleValueQuery(
      "SELECT 1 FROM civicrm_sdd_mandate WHERE entity_table = 'civicrm_contribution_recur' AND entity_id = %1 LIMIT 1",
      [1 => [(int) $recurId, 'Integer']])) {
      return;
    }

    CRM_Core_DAO::executeQuery('UPDATE civicrm_membership SET contribution_recur_id = NULL WHERE id = %2 AND contribution_recur_id = %1', $params);
    // The subscription lines go with their line items (FK CASCADE).
    CRM_Price_BAO_LineItem::deleteLineItems((int) $recurId, 'civicrm_contribution_recur');
    CRM_Core_DAO::executeQuery('DELETE FROM membershipextras_subscription_line WHERE contribution_recur_id = %1', [
      1 => [(int) $recurId, 'Integer'],
    ]);
    civicrm_api3('ContributionRecur', 'delete', ['id' => (int) $recurId]);
  }

}
