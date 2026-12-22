<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/app/tickets.php';

/** Whose name a ticket reply shows: a platform admin's is always «واحد پشتیبانی». */
final class TicketReplyAuthorTest extends TestCase
{
    public function testAPlatformAdminsReplyShowsTheSupportUnit(): void
    {
        $ticket = ['assignee_user_id' => null];
        $reply = ['user_id' => 1, 'is_admin_reply' => 1, 'username' => 'boss'];
        self::assertSame('واحد پشتیبانی', ticket_reply_author($ticket, $reply));
        self::assertSame('', ticket_reply_role_label($ticket, $reply));
    }

    public function testCustomersAndResellersKeepTheirName(): void
    {
        $ticket = ['assignee_user_id' => 7];
        $customer = ['user_id' => 9, 'is_admin_reply' => 0, 'username' => 'customer'];
        self::assertSame('customer', ticket_reply_author($ticket, $customer));
        self::assertSame('', ticket_reply_role_label($ticket, $customer));

        $reseller = ['user_id' => 7, 'is_admin_reply' => 1, 'username' => 'reseller'];
        self::assertSame('reseller', ticket_reply_author($ticket, $reseller));
        self::assertSame(' (پشتیبانی نماینده)', ticket_reply_role_label($ticket, $reseller));
    }
}
