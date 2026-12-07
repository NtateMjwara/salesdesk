<?php
/**
 * CRM 0027: who works the lead, follow-ups, the log form and the timeline.
 * Needs: $crmLead, $crmTimeline, $crmTasks, $crmAssignees (empty when the viewer
 * can't assign), $crmCanWrite, $crmCanAssign, $crmPostUrl, $csrf.
 */
$e        = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$when     = static fn(string $dt): string => date('D j M, H:i', strtotime($dt));
$hidden   = static fn(string $action) => '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '">'
    . '<input type="hidden" name="action" value="' . $e($action) . '">'
    . '<input type="hidden" name="lead_id" value="' . (int) $crmLead['id'] . '">';
$isOpen   = in_array($crmLead['status'], SD_LEAD_OPEN_STATUSES, true);
$owner    = $crmLead['assigned_user_id'] ? ($crmLead['assignee_name'] ?? 'Former user') : null;
$open     = array_values(array_filter($crmTasks, fn($t) => $t['open']));
$finished = array_values(array_filter($crmTasks, fn($t) => !$t['open']));
$icons    = ['note' => 'fa-note-sticky', 'call' => 'fa-phone', 'whatsapp' => 'fa-comment-dots', 'email' => 'fa-envelope',
             'test_drive' => 'fa-car-side', 'status_change' => 'fa-arrow-right-arrow-left', 'assignment' => 'fa-user-tag',
             'task' => 'fa-list-check', 'system' => 'fa-circle-info'];
$taskIcon = ['call' => 'fa-phone', 'whatsapp' => 'fa-comment-dots', 'email' => 'fa-envelope', 'test_drive' => 'fa-car-side', 'other' => 'fa-list-check'];
$staffModes = ['operator' => 'SalesDesk operator', 'delegate' => 'SalesDesk, delegated', 'group' => 'group owner', 'refresh' => 'SalesDesk'];
$defaultDue = sdCrmNextBusinessMorning();
?>

<!-- Owner -->
<div class="d-detail-section crm-owner">
  <span class="d-detail-section__label">Working this lead</span>
  <?php if ($owner): ?>
  <p class="crm-owner__name"><i class="fa-solid fa-user" aria-hidden="true"></i> <?= $e($owner) ?></p>
  <?php else: ?>
  <?php if (sdCrmPlatformRun((int) ($crmLead['dealer_id'] ?? 0))): /* D4: the Platform's lead, worked by any admin who runs the dealership */ ?>
  <p class="crm-owner__name"><i class="fa-solid fa-user-group" aria-hidden="true"></i> SalesDesk team</p>
  <p class="crm-owner__note">Any SalesDesk admin who runs this dealership can work it. Assign it to a sales exec to hand it over.</p>
  <?php else: ?>
  <p class="crm-owner__name crm-owner__name--none"><i class="fa-solid fa-user-slash" aria-hidden="true"></i> Unassigned</p>
  <?php endif; ?>
  <?php endif; ?>
  <?php if ($crmCanAssign): ?>
  <form method="POST" action="<?= $e($crmPostUrl) ?>" class="crm-row crm-owner__form">
    <?= $hidden('crm_assign') ?>
    <label class="sr-only" for="crmAssignee">Assign to</label>
    <select class="finput" id="crmAssignee" name="assignee">
      <option value=""><?= $e(sdCrmNobodyLabel((int) ($crmLead['dealer_id'] ?? 0))) ?></option>
      <?php foreach ($crmAssignees as $a): ?>
      <option value="<?= (int) $a['user_id'] ?>" <?= (int) $crmLead['assigned_user_id'] === $a['user_id'] ? 'selected' : '' ?>>
        <?= $e($a['name']) ?><?= $a['role'] === 'principal' ? ' (principal)' : '' ?>
      </option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-ghost btn-sm" type="submit">Assign</button>
  </form>
  <?php if (!$crmAssignees): ?>
  <p class="crm-muted">No verified sales execs yet. Add them under Team.</p>
  <?php endif; ?>
  <?php endif; ?>
</div>

<!-- Follow-ups -->
<div class="d-detail-section crm-tasks">
  <span class="d-detail-section__label">Follow-ups</span>
  <?php if (!$open): ?>
  <p class="crm-muted"><?= $isOpen ? 'Nothing scheduled.' : 'None open.' ?></p>
  <?php else: ?>
  <ul class="crm-task-list">
    <?php foreach ($open as $t): ?>
    <li class="crm-task <?= $t['overdue'] ? 'crm-task--overdue' : '' ?>">
      <i class="fa-solid <?= $taskIcon[$t['type']] ?? 'fa-list-check' ?> crm-task__icon" aria-hidden="true"></i>
      <div class="crm-task__main">
        <div class="crm-task__title"><?= $e($t['title']) ?></div>
        <div class="crm-task__meta">
          <?= $t['overdue'] ? '<strong>Overdue</strong> · ' : '' ?>Due <?= $e($when($t['due_at'])) ?> · <?= $e($t['assignee_name']) ?>
        </div>
        <?php if ($crmCanWrite): ?>
        <div class="crm-task__actions">
          <form method="POST" action="<?= $e($crmPostUrl) ?>">
            <?= $hidden('crm_task') ?>
            <input type="hidden" name="task_id" value="<?= (int) $t['id'] ?>">
            <button class="btn btn-ghost btn-xs" name="task_action" value="done" type="submit">
              <i class="fa-solid fa-check" aria-hidden="true"></i> Done
            </button>
          </form>
          <details class="crm-inline">
            <summary class="btn btn-ghost btn-xs">Move</summary>
            <form method="POST" action="<?= $e($crmPostUrl) ?>" class="crm-row">
              <?= $hidden('crm_task') ?>
              <input type="hidden" name="task_id" value="<?= (int) $t['id'] ?>">
              <label class="sr-only" for="crmDue<?= (int) $t['id'] ?>">New due date</label>
              <input class="finput" type="datetime-local" id="crmDue<?= (int) $t['id'] ?>" name="due"
                     value="<?= $e(date('Y-m-d\TH:i', strtotime($t['due_at']))) ?>" required>
              <button class="btn btn-ghost btn-xs" name="task_action" value="reschedule" type="submit">Save</button>
            </form>
          </details>
          <form method="POST" action="<?= $e($crmPostUrl) ?>">
            <?= $hidden('crm_task') ?>
            <input type="hidden" name="task_id" value="<?= (int) $t['id'] ?>">
            <button class="btn btn-ghost btn-xs crm-quiet" name="task_action" value="cancel" type="submit"
                    data-confirm="Cancel this follow-up?">Cancel</button>
          </form>
        </div>
        <?php endif; ?>
      </div>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>

  <?php if ($crmCanWrite && $isOpen): ?>
  <details class="crm-add" <?= !$open ? 'open' : '' ?>>
    <summary><i class="fa-solid fa-plus" aria-hidden="true"></i> Add a follow-up</summary>
    <form method="POST" action="<?= $e($crmPostUrl) ?>" class="crm-add__form">
      <?= $hidden('crm_task_add') ?>
      <div class="fgroup">
        <label class="flabel" for="crmTaskTitle">What needs doing</label>
        <input class="finput" id="crmTaskTitle" name="title" maxlength="150" required placeholder="e.g. Call back about finance">
      </div>
      <div class="crm-grid">
        <div class="fgroup">
          <label class="flabel" for="crmTaskType">Type</label>
          <select class="finput" id="crmTaskType" name="type">
            <?php foreach (SD_CRM_TASK_TYPES as $k => $label): ?>
            <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="crmTaskDue">Due</label>
          <input class="finput" type="datetime-local" id="crmTaskDue" name="due" value="<?= $e($defaultDue) ?>" required>
        </div>
      </div>
      <?php if ($crmCanAssign && $crmAssignees): ?>
      <div class="fgroup">
        <label class="flabel" for="crmTaskAssignee">For</label>
        <select class="finput" id="crmTaskAssignee" name="assignee">
          <option value="">Whoever works the lead</option>
          <?php foreach ($crmAssignees as $a): ?>
          <option value="<?= (int) $a['user_id'] ?>"><?= $e($a['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>
      <button class="btn btn-primary btn-sm" type="submit">Add follow-up</button>
    </form>
  </details>
  <?php endif; ?>

  <?php if ($finished): ?>
  <details class="crm-done">
    <summary>Done &amp; cancelled (<?= count($finished) ?>)</summary>
    <ul class="crm-task-list crm-task-list--done">
      <?php foreach ($finished as $t): ?>
      <li class="crm-task crm-task--finished">
        <i class="fa-solid <?= $t['done_at'] ? 'fa-check' : 'fa-xmark' ?> crm-task__icon" aria-hidden="true"></i>
        <div class="crm-task__main">
          <div class="crm-task__title"><?= $e($t['title']) ?></div>
          <div class="crm-task__meta"><?= $t['done_at'] ? 'Done ' . $e($when($t['done_at'])) : 'Cancelled ' . $e($when($t['cancelled_at'])) ?></div>
        </div>
      </li>
      <?php endforeach; ?>
    </ul>
  </details>
  <?php endif; ?>
</div>

<!-- Log -->
<?php if ($crmCanWrite): ?>
<div class="d-detail-section crm-log" id="crm-log">
  <span class="d-detail-section__label">Log an update</span>
  <form method="POST" action="<?= $e($crmPostUrl) ?>" data-crm-log-form>
    <?= $hidden('crm_log') ?>
    <div class="crm-grid">
      <div class="fgroup">
        <label class="flabel" for="crmLogType">What happened</label>
        <select class="finput" id="crmLogType" name="type" data-crm-log-type>
          <?php foreach (SD_CRM_LOG_TYPES as $k => $label): ?>
          <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="fgroup" data-crm-log-outcome>
        <label class="flabel" for="crmLogOutcome">Call outcome</label>
        <select class="finput" id="crmLogOutcome" name="outcome">
          <option value="">—</option>
          <?php foreach (SD_CRM_CALL_OUTCOMES as $k => $label): ?>
          <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div class="fgroup">
      <label class="sr-only" for="crmLogBody">Details</label>
      <textarea class="finput" id="crmLogBody" name="body" rows="3" maxlength="<?= SD_CRM_BODY_MAX ?>"
                placeholder="What was said, what's next. Only what the sale needs: no ID numbers or banking details."></textarea>
    </div>
    <button class="btn btn-primary btn-sm" type="submit">Add to timeline</button>
  </form>
</div>
<?php endif; ?>

<!-- Timeline -->
<div class="d-detail-section crm-timeline">
  <span class="d-detail-section__label">Timeline</span>
  <?php if (!$crmTimeline): ?>
  <p class="crm-muted">Nothing logged yet.</p>
  <?php else: ?>
  <ol class="crm-timeline__list">
    <?php foreach ($crmTimeline as $a): ?>
    <li class="crm-entry crm-entry--<?= $e($a['type']) ?>">
      <span class="crm-entry__icon"><i class="fa-solid <?= $icons[$a['type']] ?? 'fa-circle' ?>" aria-hidden="true"></i></span>
      <div class="crm-entry__main">
        <div class="crm-entry__title"><?= $e(sdCrmActivityTitle($a)) ?></div>
        <?php if ($a['body'] !== null && $a['body'] !== ''): ?>
        <div class="crm-entry__body"><?= nl2br($e($a['body'])) ?></div>
        <?php endif; ?>
        <div class="crm-entry__meta">
          <?= $e($a['actor_name']) ?><?= isset($staffModes[$a['actor_mode'] ?? '']) ? ' · ' . $e($staffModes[$a['actor_mode']]) : '' ?>
          · <time datetime="<?= $e(date('c', strtotime($a['created_at']))) ?>"><?= $e(date('j M Y, H:i', strtotime($a['created_at']))) ?></time>
        </div>
      </div>
    </li>
    <?php endforeach; ?>
  </ol>
  <?php endif; ?>
</div>
