<?php
/**
 * ELLSMS — in-panel support tickets.
 *
 * Separate from the public "تماس با ما" contact form (public/contact.php),
 * which stays a stateless Telegram relay with no persistence. This is a
 * real, authenticated, threaded ticket system: users create/reply to
 * their own tickets, admins see and reply to all of them and control
 * status. A ticket's opening message is just the first row in
 * ellsms_ticket_replies — there is no separate body column on
 * ellsms_tickets, so rendering a thread never special-cases the first
 * message.
 *
 * Access control (who may call which function for which ticket) is the
 * caller's job — public/tickets.php enforces it before calling in, the
 * same way app/backend.php's bulk_send_batch() trusts its caller rather
 * than re-checking permissions internally.
 *
 * Phase 6 tenant model — DELIBERATE policy, explicit not accidental: tickets are USER-PRIVATE, not
 * organization-shared. A support ticket is a private conversation between one user and platform
 * admins (ellsms_meta.is_admin — see app/authorization.php), not something an organization's other
 * members should be able to browse. `organization_id` on ellsms_tickets is populated (for
 * reporting/audit purposes, same descriptive-label role it plays on ellsms_wallet_accounts) but is
 * NEVER read by any access-control check in this file or public/tickets.php — ownership is, and
 * remains, strictly `user_id`. Do not "fix" this by widening ticket visibility to organization
 * members; that would be a real behavior/privacy regression, not a bug fix. See
 * docs/multi-tenancy-architecture.md's Tickets section.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/telegram.php';

/** Best-effort Telegram notify — logs and swallows failure, never blocks the caller. */
function ticket_notify_telegram(int $ticketId, string $title, string $username, string $subject, string $body): void {
    $card = telegram_card($title, ['👤 کاربر' => $username, '📌 موضوع' => $subject], mb_strimwidth($body, 0, 500, '…'), ['🕒 ' . telegram_time()]);
    [$ok, $info] = telegram_send_html_to(telegram_chat_id(), $card, ['links' => ['💬 باز کردن و پاسخ' => '/tickets.php?id=' . $ticketId]]);
    if (!$ok) {
        Logger::warning('ticket.telegram_notify.failed', ['info' => $info]);
    }
}

/**
 * Tell the ticket's owner about it (panel + SMS, per the event's channel settings in
 * public/settings.php). The text never carries the subject or the reply body and stays within one
 * Persian SMS (70 characters): the conversation itself stays in the panel.
 * notification_dispatch_user() already logs and swallows any failure.
 */
function ticket_notify_owner(int $ownerUserId, ?int $organizationId, string $event, int $ticketId): void {
    [$title, $body] = $event === 'ticket.created'
        ? ["تیکت #{$ticketId} شما ثبت شد", 'به‌زودی پاسخ داده می‌شود.']
        : ["تیکت #{$ticketId} شما پاسخ داده شد", 'برای مشاهده به پنل مراجعه کنید.'];
    notification_dispatch_user($ownerUserId, $organizationId, $event, $title, $body, '/tickets.php?id=' . $ticketId, 'info');
}

/**
 * Create a ticket and its opening message in one transaction, then fire
 * the "ticket created" notifications (best-effort, after the transaction
 * commits — a notify failure must never roll back a saved ticket): the
 * owner gets a confirmation, and the reseller or platform support gets
 * the new ticket. Returns the new ticket id.
 */
function ticket_create(int $userId, string $username, string $subject, string $body, ?int $organizationId = null): int {
    // A reseller's customer's ticket goes to that reseller (app/ResellerPanel.php), unless the
    // reseller sends its customers' tickets to platform support. Platform admins still see it.
    $assigneeId = reseller_ticket_assignee($userId);
    $ticketId = db_transaction(function (PDO $db) use ($userId, $subject, $body, $organizationId, $assigneeId): int {
        if ($assigneeId !== null) {
            $db->prepare('INSERT INTO ellsms_tickets (user_id, organization_id, subject, status, assignee_user_id) VALUES (?, ?, ?, ?, ?)')
               ->execute([$userId, $organizationId, $subject, 'open', $assigneeId]);
        } else {
            $db->prepare('INSERT INTO ellsms_tickets (user_id, organization_id, subject, status) VALUES (?, ?, ?, ?)')
               ->execute([$userId, $organizationId, $subject, 'open']);
        }
        $ticketId = (int)$db->lastInsertId();

        $db->prepare('INSERT INTO ellsms_ticket_replies (ticket_id, user_id, is_admin_reply, body) VALUES (?, ?, 0, ?)')
           ->execute([$ticketId, $userId, $body]);

        return $ticketId;
    });

    if ($assigneeId !== null) {
        notification_insert_panel($assigneeId, null, 'reseller.ticket', 'تیکت جدید از ' . $username, $subject, '/reseller/tickets?id=' . $ticketId, 'info');
    } else {
        ticket_notify_telegram($ticketId, "🎫 تیکت جدید #{$ticketId}", $username, $subject, $body);
    }
    ticket_notify_owner($userId, $organizationId, 'ticket.created', $ticketId);

    return $ticketId;
}

/**
 * Add a reply to an existing ticket and update its status per the
 * lifecycle rules: a user reply always moves the ticket to 'open'
 * (including reopening a 'closed' ticket); an admin reply moves it to
 * 'answered'. A user reply notifies the reseller (panel) or platform
 * support (Telegram); a support reply — platform admin or reseller —
 * notifies the ticket's owner (panel + SMS, see ticket_notify_owner()).
 */
function ticket_add_reply(int $ticketId, int $userId, string $username, string $body, bool $isAdmin): void {
    $db = db();
    $db->prepare('INSERT INTO ellsms_ticket_replies (ticket_id, user_id, is_admin_reply, body) VALUES (?, ?, ?, ?)')
       ->execute([$ticketId, $userId, $isAdmin ? 1 : 0, $body]);

    $newStatus = $isAdmin ? 'answered' : 'open';
    $db->prepare('UPDATE ellsms_tickets SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$newStatus, $ticketId]);

    if ($isAdmin) {
        $ticket = ticket_find($ticketId);
        // An admin answering their own ticket doesn't need to be told about it.
        if ($ticket && (int)$ticket['user_id'] !== $userId) {
            $organizationId = $ticket['organization_id'] !== null ? (int)$ticket['organization_id'] : null;
            ticket_notify_owner((int)$ticket['user_id'], $organizationId, 'ticket.answered', $ticketId);
        }
    } else {
        $ticket = ticket_find($ticketId);
        $assigneeId = (int)($ticket['assignee_user_id'] ?? 0);
        if ($assigneeId > 0) {
            notification_insert_panel($assigneeId, null, 'reseller.ticket', 'پاسخ مشتری روی تیکت #' . $ticketId, mb_strimwidth($body, 0, 300, '…'), '/reseller/tickets?id=' . $ticketId, 'info');
        } else {
            ticket_notify_telegram($ticketId, "💬 پاسخ مشتری روی تیکت #{$ticketId}", $username, (string)($ticket['subject'] ?? ''), $body);
        }
    }
}

/**
 * Tickets a reseller answers (assignee_user_id), paged like ticket_list(). Returns [rows, total].
 */
function ticket_list_for_assignee(int $assigneeId, string $statusFilter, int $page, int $per): array {
    $where = 't.assignee_user_id = ?';
    $params = [$assigneeId];
    if (in_array($statusFilter, ['open', 'answered', 'closed'], true)) {
        $where .= ' AND t.status = ?';
        $params[] = $statusFilter;
    }
    $c = db()->prepare("SELECT COUNT(*) FROM ellsms_tickets t WHERE {$where}");
    $c->execute($params);
    $total = (int)$c->fetchColumn();
    $per = max(1, $per);
    $off = max(0, ($page - 1) * $per);
    $st = db()->prepare("SELECT t.* FROM ellsms_tickets t WHERE {$where} ORDER BY t.status = 'open' DESC, t.updated_at DESC LIMIT {$per} OFFSET {$off}");
    $st->execute($params);
    $rows = $st->fetchAll();
    $usernames = backend_usernames_by_ids(array_column($rows, 'user_id'));
    foreach ($rows as &$r) {
        $r['username'] = $usernames[(int)$r['user_id']] ?? null;
    }
    unset($r);
    return [$rows, $total];
}

/** Set a ticket's status directly. No-ops silently on an invalid value. Caller enforces admin-only. */
function ticket_set_status(int $ticketId, string $status): void {
    if (!in_array($status, ['open', 'answered', 'closed'], true)) {
        return;
    }
    db()->prepare('UPDATE ellsms_tickets SET status = ? WHERE id = ?')->execute([$status, $ticketId]);
}

/** One ticket, joined with the owner's username. Null if it doesn't exist. */
function ticket_find(int $ticketId): ?array {
    $st = db()->prepare('SELECT * FROM ellsms_tickets WHERE id = ?');
    $st->execute([$ticketId]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    $row['username'] = backend_usernames_by_ids([$row['user_id']])[(int)$row['user_id']] ?? null;
    return $row;
}

/** Every reply for a ticket, oldest first, joined with each author's username. */
function ticket_replies(int $ticketId): array {
    $st = db()->prepare('SELECT * FROM ellsms_ticket_replies WHERE ticket_id = ? ORDER BY created_at ASC, id ASC');
    $st->execute([$ticketId]);
    $rows = $st->fetchAll();
    $usernames = backend_usernames_by_ids(array_column($rows, 'user_id'));
    foreach ($rows as &$r) {
        $r['username'] = $usernames[(int)$r['user_id']] ?? null;
    }
    unset($r);
    return $rows;
}

/**
 * Paged ticket list, newest-activity-first. Returns [rows, totalCount].
 * $ownerUserId = 0 means "every user's tickets" — the caller (page-level
 * code) must only pass 0 when the viewer is an admin. $statusFilter is
 * '' for "all statuses" or one of open/answered/closed.
 */
function ticket_list(int $ownerUserId, string $statusFilter, int $page, int $per): array {
    $where  = [];
    $params = [];
    if ($ownerUserId > 0) {
        $where[] = 't.user_id = ?';
        $params[] = $ownerUserId;
    }
    if (in_array($statusFilter, ['open', 'answered', 'closed'], true)) {
        $where[] = 't.status = ?';
        $params[] = $statusFilter;
    }
    $W = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $db = db();
    $c = $db->prepare("SELECT COUNT(*) c FROM ellsms_tickets t {$W}");
    $c->execute($params);
    $total = (int)$c->fetch()['c'];

    $per = max(1, $per);
    $off = max(0, ($page - 1) * $per);
    $st = $db->prepare(
        "SELECT t.* FROM ellsms_tickets t
         {$W} ORDER BY t.updated_at DESC LIMIT {$per} OFFSET {$off}"
    );
    $st->execute($params);
    $rows = $st->fetchAll();
    $usernames = backend_usernames_by_ids(array_column($rows, 'user_id'));
    foreach ($rows as &$r) {
        $r['username'] = $usernames[(int)$r['user_id']] ?? null;
    }
    unset($r);

    return [$rows, $total];
}

/** The name shown on every platform admin's reply; who wrote it stays in the row's user_id and the audit log. */
const TICKET_SUPPORT_AUTHOR = 'واحد پشتیبانی';

/** True when a support reply was written by the reseller the ticket is assigned to, or its staff. */
function ticket_reply_is_from_reseller(array $ticket, array $reply): bool {
    if (empty($reply['is_admin_reply'])) return false;
    $assigneeId = (int)($ticket['assignee_user_id'] ?? 0);
    $authorId = (int)$reply['user_id'];
    return $assigneeId > 0
        && ($authorId === $assigneeId || (reseller_staff_row($authorId)['reseller_user_id'] ?? 0) === $assigneeId);
}

/** Who a reply is shown as: «واحد پشتیبانی» for a platform admin, else the author's username. */
function ticket_reply_author(array $ticket, array $reply): string {
    if (!empty($reply['is_admin_reply']) && !ticket_reply_is_from_reseller($ticket, $reply)) {
        return TICKET_SUPPORT_AUTHOR;
    }
    return (string)($reply['username'] ?? '');
}

/** ' (پشتیبانی نماینده)' after a reseller's support reply's author, '' for everyone else. */
function ticket_reply_role_label(array $ticket, array $reply): string {
    return ticket_reply_is_from_reseller($ticket, $reply) ? ' (پشتیبانی نماینده)' : '';
}
