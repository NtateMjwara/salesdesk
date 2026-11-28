<?php
/**
 * CRM 0027: buyer contact block with WhatsApp / Call / Email buttons.
 * Each button logs the contact (crm.js) without blocking the app it opens.
 * Needs: $crmLead, $crmCanWrite, $crmPostUrl, $csrf.
 */
$e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$car    = trim("{$crmLead['year']} {$crmLead['make']} {$crmLead['model']}");
$first  = strtok(trim((string) $crmLead['buyer_name']), ' ') ?: '';
$phone  = trim((string) ($crmLead['buyer_phone'] ?? ''));
$email  = trim((string) ($crmLead['buyer_email'] ?? ''));
$waText = "Hi {$first}, thanks for your interest in the {$car}. I'm following up on your enquiry.";
?>
<div class="d-detail-section crm-contact"
  <?php if ($crmCanWrite): ?>data-crm-contact-log="<?= $e($crmPostUrl) ?>" data-csrf="<?= $e($csrf) ?>" data-lead="<?= (int) $crmLead['id'] ?>"<?php endif; ?>>
  <span class="d-detail-section__label">Contact</span>

  <?php if ($phone === '' && $email === ''): ?>
  <p class="crm-muted">The buyer’s contact details have been removed (POPIA retention).</p>
  <?php else: ?>
  <div class="crm-contact__buttons">
    <?php if ($phone !== ''): ?>
    <a class="crm-btn crm-btn--whatsapp" data-crm-contact="whatsapp" target="_blank" rel="noopener"
       href="https://wa.me/<?= $e(sdCrmWhatsappNumber($phone)) ?>?text=<?= rawurlencode($waText) ?>">
      <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> WhatsApp
    </a>
    <a class="crm-btn" data-crm-contact="call" href="tel:<?= $e(preg_replace('/[^\d+]/', '', $phone)) ?>">
      <i class="fa-solid fa-phone" aria-hidden="true"></i> Call
    </a>
    <?php endif; ?>
    <?php if ($email !== ''): ?>
    <a class="crm-btn" data-crm-contact="email"
       href="mailto:<?= $e($email) ?>?subject=<?= rawurlencode('Your enquiry: ' . $car) ?>">
      <i class="fa-solid fa-envelope" aria-hidden="true"></i> Email
    </a>
    <?php endif; ?>
  </div>
  <div class="crm-contact__details">
    <?php if ($phone !== ''): ?><span><?= $e($phone) ?></span><?php endif; ?>
    <?php if ($email !== ''): ?><span class="crm-contact__email"><?= $e($email) ?></span><?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($crmCanWrite): ?>
  <form class="crm-outcome" method="POST" action="<?= $e($crmPostUrl) ?>" data-crm-outcome-form hidden>
    <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="action" value="crm_outcome">
    <input type="hidden" name="lead_id" value="<?= (int) $crmLead['id'] ?>">
    <input type="hidden" name="activity_id" value="" data-crm-outcome-id>
    <p class="crm-outcome__title" data-crm-outcome-title role="status">Logged. How did it go?</p>
    <div class="fgroup" data-crm-outcome-call>
      <label class="flabel" for="crmOutcome">Call outcome</label>
      <select class="finput" id="crmOutcome" name="outcome">
        <option value="">—</option>
        <?php foreach (SD_CRM_CALL_OUTCOMES as $k => $label): ?>
        <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <label class="sr-only" for="crmOutcomeBody">Summary</label>
    <textarea class="finput" id="crmOutcomeBody" name="body" rows="2" maxlength="<?= SD_CRM_BODY_MAX ?>"
              placeholder="Optional: what was said, next step…"></textarea>
    <div class="crm-row">
      <button class="btn btn-primary btn-sm" type="submit">Save</button>
      <button class="btn btn-ghost btn-sm" type="button" data-crm-outcome-skip>Skip</button>
    </div>
  </form>
  <?php endif; ?>

  <?php if (!empty($crmLead['buyer_message'])): ?>
  <div class="d-buyer-message">“<?= $e($crmLead['buyer_message']) ?>”</div>
  <?php endif; ?>
  <p class="crm-consent">
    <?php if (!empty($crmLead['consent_given'])): ?>
    <i class="fa-solid fa-shield-halved" aria-hidden="true"></i>
    Consented to be contacted<?= !empty($crmLead['consent_at']) ? ' on ' . $e(date('j M Y', strtotime($crmLead['consent_at']))) : '' ?>
    <?php else: ?>
    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> No contact consent recorded
    <?php endif; ?>
  </p>
</div>
