<?php
/**
 * SalesDesk — buyer enquiries by WhatsApp (buyer experience phase 3, 0035).
 *
 * Decided (Sfiso, 30 Nov 2026): a WhatsApp enquiry is recorded first, like the enquiry form (name, phone,
 * POPIA consent, the same attribution to the desk or ?ref=), and only then does WhatsApp open. It opens to the
 * dealership side, never the broker: the sales exec who works the lead (the verified exec who listed the car,
 * see sdCrmOnNewLead()), otherwise the dealer principal. A platform-run dealership with nobody to message has
 * no WhatsApp button; its buyers use the form.
 *
 * The number is never in the page: api/leads/submit.php returns the WhatsApp link only after the lead is saved.
 */

require_once __DIR__ . '/database.php';

/** True once 0035 has added leads.enquiry_channel. */
function sdEnquiryChannelReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) Database::getInstance()->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'enquiry_channel'"
            )->fetchColumn();
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** A South African phone number as WhatsApp wants it (27…), or '' if it isn't usable. */
function sdWhatsAppDigits(?string $phone): string
{
    $d = preg_replace('/\D/', '', (string) $phone) ?? '';
    if ($d === '') {
        return '';
    }
    if (str_starts_with($d, '00')) {
        $d = substr($d, 2);
    }
    if (str_starts_with($d, '0')) {
        $d = '27' . substr($d, 1);
    } elseif (strlen($d) === 9) {
        $d = '27' . $d;          // "82 123 4567" without the leading 0
    }
    return (strlen($d) >= 11 && strlen($d) <= 15) ? $d : '';
}

/**
 * Who a WhatsApp enquiry about this car goes to: ['user_id', 'first_name', 'digits', 'role' => exec|dealer],
 * or null when nobody on the dealership side has a usable number.
 * $assigneeId: the lead's assignee when the lead exists (they work it), else the listing exec is used.
 */
function sdEnquiryWhatsAppContact(int $carId, ?int $assigneeId = null): ?array
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("
        SELECT c.dealer_id, d.user_id AS dealer_user_id, se.user_id AS exec_user_id
        FROM cars c
        JOIN dealers d                ON d.id = c.dealer_id
        LEFT JOIN sales_executives se ON se.id = c.uploaded_by_exec_id
                                     AND se.dealer_id = c.dealer_id
                                     AND se.verification_status = 'verified'
        WHERE c.id = ?
    ");
    $st->execute([$carId]);
    $car = $st->fetch();
    if (!$car) {
        return null;
    }
    $candidates = [];
    if ($assigneeId) {
        $candidates[] = [$assigneeId, 'exec'];
    } elseif ($car['exec_user_id']) {
        $candidates[] = [(int) $car['exec_user_id'], 'exec'];
    }
    if ($car['dealer_user_id']) {
        $candidates[] = [(int) $car['dealer_user_id'], 'dealer'];
    }
    $who = $pdo->prepare("
        SELECT u.id, p.first_name, p.phone
        FROM users u LEFT JOIN profiles p ON p.user_id = u.id
        WHERE u.id = ? AND u.status = 'active'
    ");
    foreach ($candidates as [$uid, $role]) {
        $who->execute([$uid]);
        $u = $who->fetch();
        $digits = $u ? sdWhatsAppDigits($u['phone'] ?? '') : '';
        if ($digits !== '') {
            return ['user_id' => (int) $u['id'], 'first_name' => trim((string) ($u['first_name'] ?? '')), 'digits' => $digits,
                    'role' => $role];
        }
    }
    return null;
}

/** The WhatsApp link with a ready-made message from the buyer. */
function sdEnquiryWhatsAppUrl(array $contact, string $buyerName, string $carTitle, string $priceText, string $carUrl): string
{
    $hi   = $contact['first_name'] !== '' ? 'Hi ' . $contact['first_name'] : 'Hi';
    $name = trim(strtok($buyerName, ' ') ?: $buyerName);
    $msg  = "{$hi}, this is {$name}. I've just enquired on SalesDesk about the {$carTitle} ({$priceText}). Is it still available? {$carUrl}";
    return 'https://wa.me/' . $contact['digits'] . '?text=' . rawurlencode($msg);
}
