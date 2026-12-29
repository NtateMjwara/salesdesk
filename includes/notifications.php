<?php
/**
 * SalesDesk — Notifications (the bell's inbox, app/notifications.php).
 *
 * Since 13 Dec 2026 (Sfiso): a notification is read by opening it, like a lead on the Leads page: the list shows each
 * one's title and the start of its text; clicking it opens the full message beside the list (on its own screen on
 * phones) and marks it read. Nothing is marked read just by opening the page. "Mark all read" and "Mark as unread"
 * are there for tidying up.
 *
 * Every function takes the signed-in user's id: a person only ever sees and changes their own notifications.
 */

declare(strict_types=1);

const SD_NOTIF_PER_PAGE = 30;

/** Views of the list. */
const SD_NOTIF_VIEWS = ['' => 'All', 'unread' => 'Unread'];

/**
 * Icon, icon colour (sdUiRow tone: '' = blue, green, amber, red, grey) and a short kind label, by type.
 * Types are many and spread over the modules, so this goes by name.
 */
function sdNotifLook(string $type): array
{
    $t = strtolower($type);
    return match (true) {
        $t === 'message'                                        => ['fa-solid fa-comment-dots', '', 'Message'],
        str_starts_with($t, 'client_lock')                      => ['fa-solid fa-lock', 'amber', 'Your clients'],
        str_contains($t, 'announcement')                        => ['fa-solid fa-bullhorn', '', 'Announcement'],
        $t === 'new_lead'                                       => ['fa-solid fa-user-plus', 'green', 'New lead'],
        in_array($t, ['lead_lost', 'deal_disputed', 'lead_stale_flag'], true) => ['fa-solid fa-flag', 'red', 'Lead'],
        in_array($t, ['lead_stale', 'lead_untouched', 'lead_nudge', 'lead_task_due'], true) => ['fa-solid fa-clock', 'amber', 'Reminder'],
        str_starts_with($t, 'deal_')                            => ['fa-solid fa-handshake', 'green', 'Deal'],
        str_starts_with($t, 'lead') || str_contains($t, 'leads') => ['fa-solid fa-user', '', 'Lead'],
        $t === 'payout_failed'                                  => ['fa-solid fa-triangle-exclamation', 'red', 'Payout'],
        str_starts_with($t, 'payout') || str_contains($t, 'payout') => ['fa-solid fa-money-bill-transfer', 'green', 'Payout'],
        str_contains($t, 'credit') || in_array($t, ['stitch', 'billing', 'invoice'], true) || str_contains($t, 'invoice')
                                                                => ['fa-solid fa-wallet', '', 'Billing'],
        str_starts_with($t, 'push') || str_starts_with($t, 'listing') => ['fa-solid fa-rocket', '', 'Paid listings'],
        str_starts_with($t, 'exec') || str_contains($t, 'delegation') || str_starts_with($t, 'dealer_') || $t === 'agent_status'
                                                                => ['fa-solid fa-users', '', 'Team'],
        str_starts_with($t, 'plan') || $t === 'tier'            => ['fa-solid fa-star', 'amber', 'Plan'],
        $t === 'reach'                                          => ['fa-solid fa-satellite-dish', '', 'Reach'],
        str_contains($t, 'stock') || str_contains($t, 'import') => ['fa-solid fa-car', '', 'Stock'],
        str_contains($t, 'network') || str_contains($t, 'business') => ['fa-solid fa-building', '', 'Business'],
        default                                                 => ['fa-solid fa-circle-info', 'grey', 'Update'],
    };
}

/** The notification's link (meta.link), only if it's a same-site path. */
function sdNotifLink(?string $metaJson): ?string
{
    $meta = $metaJson ? json_decode($metaJson, true) : null;
    $link = is_array($meta) ? ($meta['link'] ?? null) : null;
    return is_string($link) && preg_match('#^/(?!/)[A-Za-z0-9/_\-.?=&%\#]*$#', $link) ? $link : null;
}

/** What the button to the link says, by where it goes. */
function sdNotifLinkLabel(string $link): string
{
    $path = strtolower((string) parse_url($link, PHP_URL_PATH));
    return match (true) {
        str_contains($path, 'messages')      => 'Open the conversation',
        str_contains($path, 'announcements') => 'See announcements',
        str_contains($path, 'leads')         => 'Open the lead',
        str_contains($path, 'payout') || str_contains($path, 'earnings') => 'See earnings',
        str_contains($path, 'billing') || str_contains($path, 'invoice') || str_contains($path, 'credit') => 'See billing',
        str_contains($path, 'push')          => 'See paid listings',
        str_contains($path, 'plan')          => 'See your plan',
        str_contains($path, 'team') || str_contains($path, 'exec') => 'See the team',
        str_contains($path, 'inventory') || str_contains($path, 'cars') => 'See the cars',
        default                              => 'Open',
    };
}

/** "Just now", "3h ago", "2d ago", "4 Dec 2026". */
function sdNotifAge(string $createdAt): string
{
    $ts  = strtotime($createdAt) ?: time();
    $ago = time() - $ts;
    return match (true) {
        $ago < 3600   => $ago < 120 ? 'Just now' : (int) floor($ago / 60) . ' min ago',
        $ago < 86400  => (int) floor($ago / 3600) . 'h ago',
        $ago < 604800 => (int) floor($ago / 86400) . 'd ago',
        default       => date('j M Y', $ts),
    };
}

/** The first line of the text, shortened, for the list. */
function sdNotifExcerpt(?string $body, int $len = 110): string
{
    $one = trim((string) preg_replace('/\s+/u', ' ', (string) $body));
    return mb_strlen($one) > $len ? rtrim(mb_substr($one, 0, $len - 1)) . '…' : $one;
}

/** Counts for the views: ['' => all, 'unread' => n]. */
function sdNotifCounts(int $userId): array
{
    $st = Database::getInstance()->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(is_read = 0), 0) AS u FROM notifications WHERE user_id = ?");
    $st->execute([$userId]);
    $r = $st->fetch() ?: ['n' => 0, 'u' => 0];
    return ['' => (int) $r['n'], 'unread' => (int) $r['u']];
}

/** One page of the list. */
function sdNotifList(int $userId, string $view, int $page): array
{
    $st = Database::getInstance()->prepare("
        SELECT id, type, title, body, meta, is_read, read_at, created_at
        FROM notifications
        WHERE user_id = ?" . ($view === 'unread' ? " AND is_read = 0" : '') . "
        ORDER BY created_at DESC, id DESC
        LIMIT ? OFFSET ?");
    $st->bindValue(1, $userId, PDO::PARAM_INT);
    $st->bindValue(2, SD_NOTIF_PER_PAGE, PDO::PARAM_INT);
    $st->bindValue(3, (max(1, $page) - 1) * SD_NOTIF_PER_PAGE, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll();
}

/** One of the user's notifications, or null. */
function sdNotifGet(int $userId, int $id): ?array
{
    $st = Database::getInstance()->prepare("SELECT id, type, title, body, meta, is_read, read_at, created_at FROM notifications WHERE id = ? AND user_id = ?");
    $st->execute([$id, $userId]);
    return $st->fetch() ?: null;
}

/** Mark one read or unread. Returns true if it changed. */
function sdNotifSetRead(int $userId, int $id, bool $read): bool
{
    $st = Database::getInstance()->prepare($read
        ? "UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ? AND user_id = ? AND is_read = 0"
        : "UPDATE notifications SET is_read = 0, read_at = NULL WHERE id = ? AND user_id = ? AND is_read = 1");
    $st->execute([$id, $userId]);
    return $st->rowCount() > 0;
}

/** Mark all read. Returns how many changed. */
function sdNotifMarkAllRead(int $userId): int
{
    $st = Database::getInstance()->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0");
    $st->execute([$userId]);
    return $st->rowCount();
}
