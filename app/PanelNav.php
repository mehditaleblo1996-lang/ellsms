<?php
/**
 * ELLSMS — the panel menu a user sees. The sidebar of app/views/header.php and the mobile app's menu
 * (app/MobileApp.php, docs/mobile-app.md) are both built from this one function, so the app never
 * shows a menu the panel would hide (closed menus, disabled services, admin-only groups).
 *
 * @return array{nav: array<string, array{0:string,1:string,2:string}>, groups: array<string, array{0:string,1:array}>, org: ?array}
 *   nav = the customer-side items (key => [href, label, icon]), groups = the sidebar groups in display
 *   order (admin groups appended for platform admins), org = current_organization().
 */

declare(strict_types=1);

function panel_nav(array $me): array {
    $nav = [
        'dashboard'     => ['/index.php',         'داشبورد',         '▦'],
        'notifications' => ['/notifications.php', 'اعلان‌ها',         '🔔'],
        'guide'         => ['/guide.php',         'راهنمای کاربران',  '📘'],
    ];
    if ($me['role'] !== 'admin' && setting('onboarding_enabled', '1') !== '0') {
        $nav['onboarding'] = ['/onboarding.php', 'شروع کار', '✓'];
    }
    $nav += [
        'new_send'   => ['/new-send.php',    'ارسال پیامک',     '🆕'],
        'p2p'        => ['/p2p-send.php',    'نظیر به نظیر',    '⇄'],
        'smart'      => ['/smart-send.php',  'پیامک هوشمند',    '✦'],
        'schedules'  => ['/schedules.php',   'زمان‌بندی‌شده',    '◷'],
        'autoreply'  => ['/autoreply.php',   'منشی پیامک',      '🤖'],
        'reports'    => ['/reports.php',     'گزارش ارسال',     '≣'],
        'reports_bulk' => ['/reports-bulk.php', 'گزارش ارسال حجیم', '≣'],
        'inbox'      => ['/inbox.php',       'صندوق دریافت',    '✉'],
        'contacts'   => ['/contacts.php',    'مخاطبین',         '☰'],
        'blacklist'  => ['/blacklist.php',   'لیست سیاه',        '🚫'],
        'line_optouts' => ['/line-optouts.php', 'لغو عضویت (۱۱)', '⛔'],
        'tickets'    => ['/tickets.php',     'پشتیبانی',        '🎫'],
        'buy_credit' => ['/buy-credit.php',  'خرید اعتبار',      '💳'],
        'invoices'   => ['/invoices.php',    'فاکتورها',        '🧾'],
        'financial_log' => ['/financial-log.php', 'تاریخچه مالی', '📒'],
    ];
    // AI secretary (app/Ai/AiSecretary.php): only for accounts with a usable AI model and a line.
    if (ai_secretary_menu_visible($me)) {
        $nav = array_slice($nav, 0, (int)array_search('autoreply', array_keys($nav), true) + 1, true)
            + ['ai_secretary' => ['/ai-secretary.php', 'منشی هوشمند', '✦']] + $nav;
    }
    // «ریز مصرف» (public/usage.php) and «صورت‌حساب ماهانه» (public/statement.php) open with the financial log's menu (app/MenuAccess.php).
    if ($me['role'] === 'admin' || menu_access_allows($me, 'financial_log')) {
        $nav = array_slice($nav, 0, (int)array_search('financial_log', array_keys($nav), true) + 1, true)
            + ['usage' => ['/usage.php', 'ریز مصرف', '📊'], 'statement' => ['/statement.php', 'صورت‌حساب ماهانه', '🧮']] + $nav;
    }
    // The customer's own per-operator price list (public/my-tariff.php); admins set prices elsewhere.
    if ($me['role'] !== 'admin') {
        $nav['my_tariff'] = ['/my-tariff.php', 'تعرفه من', '💱'];
    }
    // «شماره‌ها»: the customer's own lines and the number shop (app/NumberShop.php); admins sell from
    // «فروش شماره» instead.
    if ($me['role'] !== 'admin' && number_shop_ready()) {
        $nav = array_slice($nav, 0, (int)array_search('buy_credit', array_keys($nav), true) + 1, true)
            + ['my_numbers' => ['/my-numbers.php', 'شماره‌ها', '📞']] + $nav;
    }
    // Operator reports (public/operator-reports.php) open with the send report's menu; by provider is admin-only.
    if ($me['role'] === 'admin' || menu_access_allows($me, 'reports')) {
        // «گزارش وضعیت‌ها» (public/status-report.php): messages and parts per state, per month or day.
        $nav['status_report'] = ['/status-report.php', 'گزارش وضعیت‌ها', '≣'];
        // «گزارش شماره‌های فرستنده» (public/sender-report.php): per line, and for admins per customer.
        $nav['sender_report'] = ['/sender-report.php', 'گزارش شماره‌های فرستنده', '≣'];
        $nav['operator_reports'] = ['/operator-reports.php', 'گزارش اپراتورها', '≣'];
        $nav['operator_reports_number'] = ['/operator-reports.php?view=number', 'گزارش اپراتورها بر اساس شماره', '≣'];
        if ($me['role'] === 'admin') {
            $nav['operator_reports_route'] = ['/operator-reports.php?view=route', 'گزارش اپراتورها بر اساس تأمین‌کننده', '≣'];
        }
    }
    // Per-customer message counts (app/Reports/CustomerMessageCounts.php): every customer at once, so admins only.
    if ($me['role'] === 'admin') {
        $nav['received_count_report'] = ['/received-count-report.php', 'گزارش تعداد پیام‌های دریافتی', '≣'];
        $nav['sent_count_report'] = ['/sent-count-report.php', 'گزارش تعداد پیام‌های ارسالی', '≣'];
    }
    // Bale gateways (app/BaleGateways.php): the report of what went to Bale.
    if (balegw_menu_visible($me)) {
        $nav['bale'] = ['/bale-report.php', 'گزارش Bale', '💬'];
    }
    // Telegram user-account service (app/TelegramUser.php): admins always, customers the admin enabled.
    if (tg_menu_visible($me)) {
        $nav['telegram'] = ['/telegram-accounts.php', 'اکانت‌های تلگرام', '✈'];
        $nav['telegram_send'] = ['/telegram-send.php', 'ارسال با تلگرام', '✈'];
        $nav['telegram_check'] = ['/telegram-check.php', 'بررسی شماره‌ها در تلگرام', '✈'];
        // Opens with the send page's menu, so roles made before the report existed keep working.
        if ($me['role'] === 'admin' || menu_access_allows($me, 'telegram_send')) {
            $nav['telegram_report'] = ['/telegram-report.php', 'گزارش تلگرام', '≣'];
        }
    }
    // WhatsApp service (app/WhatsApp.php): admins always, customers the admin enabled.
    if (wa_menu_visible($me)) {
        $nav['whatsapp'] = ['/whatsapp-accounts.php', 'شماره‌های واتس‌اپ', '🟢'];
        $nav['whatsapp_send'] = ['/whatsapp-send.php', 'ارسال با واتس‌اپ', '🟢'];
    }
    // Voice messages through ZarinCall, shown once the service is set up (admins always, to follow sends).
    if ($me['role'] === 'admin' || voice_configured()) {
        $nav['voice'] = ['/voice.php', 'پیام صوتی', '🔊'];
        $nav['voice_files'] = ['/voice-files.php', 'فایل‌های صوتی', '🎙'];
    }
    // #43 — regional bulk through Vesal, shown once it is set up (admins always, to set it up).
    if ($me['role'] === 'admin' || regional_bulk_configured()) {
        $nav['regional_bulk'] = ['/regional-bulk.php', 'ارسال منطقه‌ای', '🗺️'];
    }
    // LBA through LBA gateways (app/Lba.php): admins always, customers with a line that has an LBA gateway.
    if (lba_menu_visible($me)) {
        $nav['lba'] = ['/lba.php', 'ارسال پیام منطقه‌ای (LBA)', '📍'];
    }
    // Aimed bulk from ELLSMS's own subscriber bank, shown once enabled (admins always, to set it up).
    if ($me['role'] === 'admin' || aimed_bulk_enabled()) {
        $nav['aimed_bulk'] = ['/aimed-bulk.php', 'ارسال با کد پستی', '📮'];
    }
    $integrationNav = [];
    $navOrg = current_organization();
    if ($navOrg && membership_has_permission($navOrg, Permissions::API_KEYS_VIEW)) {
        $integrationNav['api_keys'] = ['/api-keys.php', 'کلیدهای API', '🔑'];
    }
    // Shared OTP templates (app/SharedOtp.php), once the service is on; admins manage it under their own menu.
    if ($me['role'] !== 'admin' && shared_otp_configured()) {
        $integrationNav['otp_templates'] = ['/otp-templates.php', 'کد تایید اشتراکی', '🔐'];
    }
    // Shared sending service (app/SharedService.php): recipient + text, no line of their own needed.
    if ($me['role'] !== 'admin' && shared_service_configured()) {
        $nav['shared_service'] = ['/shared-service.php', 'ارسال با خط اشتراکی', '📨'];
    }
    // WooCommerce plugin, SDKs and their guide — for whoever can see API keys (they are what the tools use).
    if ($me['role'] === 'admin' || ($navOrg && membership_has_permission($navOrg, Permissions::API_KEYS_VIEW))) {
        $integrationNav['integrations'] = ['/integrations.php', 'افزونه ووکامرس و SDK', '🧩'];
    }
    // #45 — a customer whose account has a database connection sees its read-only health card.
    if ($me['role'] !== 'admin') {
        try {
            $navRdb = db()->prepare('SELECT 1 FROM ellsms_remote_db_connections WHERE user_id = ? LIMIT 1');
            $navRdb->execute([(int)$me['id']]);
            if ($navRdb->fetchColumn()) $integrationNav['remote_db'] = ['/remote-db.php', 'اتصال به دیتابیس', '🗄'];
        } catch (PDOException) {
            // 2026_10_06_remote_db_connections.sql not applied yet: no entry.
        }
    }
    if ($navOrg && membership_has_permission($navOrg, Permissions::WEBHOOKS_VIEW)) {
        $integrationNav['webhooks'] = ['/webhooks.php', 'وب‌هوک‌ها', '🔗'];
    }
    // Per-line MO / delivery-report forwarding to a URL (app/NumberForwarding.php): for admins, and for
    // any customer with a line of their own to forward.
    if (number_forward_available() && ($me['role'] === 'admin' || allowed_originators($me) !== [])) {
        $integrationNav['number_forwards'] = ['/number-forwards.php', 'فوروارد پیامک به URL', '📡'];
    }
    if ($navOrg && membership_has_permission($navOrg, Permissions::BILLING_VIEW)) {
        $integrationNav['billing'] = ['/billing.php', 'اشتراک و مصرف', '📦'];
    }
    // Resellers and organizations manage their sub-accounts (app/CustomerHierarchy.php); a reseller in
    // its own panel (app/ResellerPanel.php).
    if ($me['role'] !== 'admin') {
        $navAccount = customer_account((int)$me['id']);
        if (customer_can_have_children($navAccount) || customer_child_ids((int)$me['id']) !== []) {
            $nav['subaccounts'] = ['/subaccounts.php', customer_type_label($navAccount) === 'سازمانی' ? 'زیرسازمان‌ها' : 'زیرمجموعه‌ها', '👥'];
        }
        // Follows the «زیرمجموعه‌ها» menu: closing it closes the panel too (app/MenuAccess.php).
        if ($navAccount['customer_type'] === 'reseller' && reseller_panel_available() && menu_access_allows($me, 'subaccounts')) {
            $nav['reseller_panel'] = ['/reseller', 'پنل نمایندگی', '👥'];
        }
        // A reseller's customer buys its reseller's packages and redeems its codes.
        if ($navAccount['parent_user_id'] !== null && reseller_panel_available() && reseller_is_reseller((int)$navAccount['parent_user_id'])
            && menu_access_allows($me, 'buy_credit')) {
            $nav['reseller_packages'] = ['/billing/packages', 'بسته‌های نماینده', '🎁'];
        }
        // Menus closed for this user (app/MenuAccess.php) are left out; their pages answer 403 too.
        $nav = array_filter($nav + $integrationNav, static fn(string $key): bool => menu_access_allows($me, $key), ARRAY_FILTER_USE_KEY);
    } else {
        $nav += $integrationNav;
    }
    $navGroups = menu_group_items($nav, menu_groups());
    $adminNav = [
        'users'                 => ['/users.php',                 'کاربران',            '👤'],
        'menu_roles'            => ['/menu-roles.php',            'نقش‌های دسترسی منو', '🧭'],
        'reseller_profits'      => ['/reseller-profits.php',      'سود نمایندگان',       '💹'],
        'user_send_policies'    => ['/user-send-policies.php',    'محدودیت ارسال کاربران', '🛡'],
        'registration_requests' => ['/registration-requests.php', 'درخواست‌های ثبت‌نام', '📝'],
        'kyc_review'            => ['/kyc-review.php',            'بررسی احراز هویت',   '🪪'],
        'kyc_gates'             => ['/kyc-gates.php',             'محدودیت‌های KYC',    '🔐'],
        'analytics'             => ['/analytics.php',             'آمار تفصیلی',        '📊'],
        'logs'                  => ['/logs.php',                  'لاگ فعالیت‌ها',       '📜'],
        'numbers'               => ['/numbers.php',               'شماره‌ها',            '📞'],
        'number_categories'     => ['/number-categories.php',     'دسته‌های شماره',      '🗂'],
        'number_shop_admin'     => ['/number-shop-admin.php',     'فروش شماره' . (($shopPending = number_shop_pending_approval_count()) > 0 ? ' (' . to_persian_digits((string)$shopPending) . ')' : ''), '🛒'],
        'landing_videos'        => ['/landing-videos.php',        'ویدیوهای صفحه‌ی اصلی', '🎬'],
        'pricing'               => ['/pricing.php',               'بسته‌های قیمتی',      '🏷'],
        'price_quote'           => ['/price-quote.php',           'فاکتور / لیست قیمت', '🧾'],
        'sms_pricing'           => ['/sms-pricing.php',           'تعرفه‌ی پیامک',       '💱'],
        'sms_gateways'          => ['/sms-gateways.php',          'درگاه‌های پیامک',     '🔌'],
        'ai_engines'            => ['/ai-engines.php',            'موتورهای هوش مصنوعی', '✦'],
        'lba_gateways'          => ['/lba-gateways.php',          'درگاه‌های LBA',       '📍'],
        'bale_gateways'         => ['/bale-gateways.php',         'درگاه‌های Bale',      '💬'],
        // #42 — the older direct channel to Bale's own business API (app/BaleChannel.php).
        'bale_legacy'           => ['/bale-messages.php',         'پنل قبلی بله',        '💬'],
        'voice_settings'        => ['/voice-settings.php',        'سرویس پیام صوتی',     '🔊'],
        'telegram_admin'        => ['/telegram-admin.php',        'سرویس تلگرام',        '✈'],
        'telegram_tariffs'      => ['/telegram-tariffs.php',      'تعرفه‌ی تلگرام',       '💱'],
        'whatsapp_admin'        => ['/whatsapp-admin.php',        'سرویس واتس‌اپ',       '🟢'],
        'shared_otp'            => ['/otp-templates.php',         'کد تایید اشتراکی',    '🔐'],
        'shared_service_admin'  => ['/shared-service.php',        'سرویس ارسال اشتراکی' . (($sharedHeld = shared_service_held_count()) > 0 ? ' (' . to_persian_digits((string)$sharedHeld) . ')' : ''), '📨'],
        'remote_db'             => ['/remote-db.php',             'اتصال به دیتابیس مشتری', '🗄'],
        'prohibited_words'      => ['/prohibited-words.php',      'کلمات ممنوع',         '🚷'],
        'queue_cancellation'    => ['/admin/queue/cancellation',  'لغو صف ارسال',        '🛑'],
        'api_monitor'           => ['/admin/api-monitor', 'مرکز پایش API', '📊'],
        'queue_monitor'         => ['/admin/queue/monitor',       'مانیتورینگ صف‌ها',    '📈'],
        'system_status'         => ['/admin/system-status',       'وضعیت سرویس‌ها',      '🩺'],
        'alerts'                => ['/admin/alerts',               'هشدارها',             '🔔'],
        'bulk_archive'          => ['/admin/bulk-archive',        'آرشیو شش‌ماهه پیام‌ها', '🗄'],
        'sms_gateway_clone'     => ['/sms-gateway-clone.php',     'کپی کامل درگاه',      '⧉'],
        'guide_admin'           => ['/guide-admin.php',           'راهنمای استفاده',     '📘'],
        'billing_admin'         => ['/billing-admin.php',         'مدیریت اشتراک‌ها',    '📦'],
        'financial_admin'       => ['/financial-admin.php',       'گزارش مالی',          '🧾'],
        'manual_payments'       => ['/manual-payments.php',       'پرداخت‌های دستی',     '💵'],
        'system_account'        => ['/admin/system-account',       'حساب پیامک سامانه',   '💳'],
        'settings'              => ['/settings.php',              'تنظیمات',             '⚙'],
    ];
    // AI engines (app/Ai/AiEngines.php): only once 2026_11_03_ai_engines.sql is applied.
    if ($me['role'] === 'admin' && !ai_engines_available()) unset($adminNav['ai_engines']);
    // Admin-only groups, shown under the customer groups (menu_groups()).
    $adminNavGroups = menu_group_items($adminNav, [
        'admin_users'    => ['کاربران و نمایندگان', ['users', 'registration_requests', 'menu_roles', 'reseller_profits', 'user_send_policies']],
        'admin_kyc'      => ['احراز هویت',          ['kyc_review', 'kyc_gates']],
        'admin_numbers'  => ['شماره‌ها و درگاه‌ها',  ['numbers', 'number_shop_admin', 'number_categories', 'sms_gateways', 'bale_gateways', 'lba_gateways', 'sms_gateway_clone', 'voice_settings', 'remote_db']],
        'admin_ai'       => ['هوش مصنوعی',          ['ai_engines']],
        'admin_finance'  => ['قیمت‌گذاری و مالی',    ['pricing', 'sms_pricing', 'telegram_tariffs', 'price_quote', 'billing_admin', 'financial_admin', 'manual_payments', 'system_account']],
        'admin_sending'  => ['کنترل ارسال',          ['shared_otp', 'shared_service_admin', 'telegram_admin', 'whatsapp_admin', 'bale_legacy', 'prohibited_words', 'queue_cancellation', 'bulk_archive']],
        'admin_monitor'  => ['نظارت و گزارش',        ['system_status', 'api_monitor', 'queue_monitor', 'analytics', 'logs', 'alerts']],
        'admin_content'  => ['محتوا و تنظیمات',      ['landing_videos', 'guide_admin', 'settings']],
    ]);
    $sidebarGroups = $me['role'] === 'admin' ? $navGroups + $adminNavGroups : $navGroups;
    return ['nav' => $nav, 'groups' => $sidebarGroups, 'org' => $navOrg];
}
