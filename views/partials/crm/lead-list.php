<?php
/**
 * CRM / UX phase 2: the list of leads on the dealer and exec leads screens, as shared list rows.
 * Needs: $leads, $crmReady, $untouchedHours, $leadRowUrl (fn(int $id): string), $selectedId,
 *        $showAssignee (bool), $assignees (user_id => ['name' => …]), $emptyHtml (shown when there are none).
 */
if (!$leads) {
    echo $emptyHtml;
    return;
}
?>
<div class="ui-list lead-list">
  <?php foreach ($leads as $lead):
    $removed = $lead['buyer_name'] === null || trim((string) $lead['buyer_name']) === '';
    $meta    = [$lead['desk_name'] ?? $lead['broker_email'] ?? 'SalesDesk (no broker)'];
    if ($showAssignee && $crmReady) {
        if ($lead['assigned_user_id']) {
            $meta[] = $lead['assignee_name'] ?? ($assignees[(int) $lead['assigned_user_id']]['name'] ?? 'Former user');
        } elseif (in_array($lead['status'], SD_LEAD_OPEN_STATUSES, true)) {
            $meta[] = sdCrmNobodyLabel((int) ($lead['dealer_id'] ?? 0));   // D4: "SalesDesk team" on a dealership SalesDesk runs
        }
    }
    $meta[] = sdLeadAge((string) $lead['created_at']);
    $extra  = ($lead['buyer_intent'] === 'within_30d' ? sdUiPill('hot', 'Buying within 30 days', 'green') : '')
            . ($crmReady ? sdCrmRowFlags($lead, $untouchedHours) : '');
    echo sdUiRow([
        'title'  => $removed ? 'Buyer details removed' : $lead['buyer_name'],
        'muted'  => $removed,
        'sub'    => trim("{$lead['year']} {$lead['make']} {$lead['model']}"),
        'meta'   => $meta,
        'pill'   => sdUiPill($lead['status']),
        'extra'  => $extra,
        'href'   => $leadRowUrl((int) $lead['id']),
        'active' => $selectedId === (int) $lead['id'],
    ]);
  endforeach; ?>
</div>
<?php if (count($leads) >= 200): ?>
<p class="ui-field__help lead-list__cap">Showing the newest 200. Search or filter to find older leads.</p>
<?php endif; ?>
