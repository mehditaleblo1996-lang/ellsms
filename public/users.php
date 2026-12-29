<?php
require_once __DIR__ . '/../app/backend.php'; // needed for backend_create_account()
require_once __DIR__ . '/../app/PriceChanges.php';
$me = require_admin();
$pageTitle = 'کاربران';
$active = 'users';
$extraStyles = ['/assets/css/user-admin.css'];

/*
 * حساب‌سازی واقعی: از اندپوینت خودِ سامانه‌ی مرکزی (POST /api/users/)
 * استفاده می‌شود، نه نوشتن مستقیم در جدول user_ — چون آن اندپوینت همان
 * منطق هش رمز عبور و مقداردهی پیش‌فرض‌ها را دارد که بقیه‌ی سامانه انتظارش
 * را دارد. هر دامنه (Domain) باید از قبل در سامانه‌ی مرکزی ساخته شده
 * باشد؛ ELLSMS دامنه نمی‌سازد، فقط از میان دامنه‌های موجود انتخاب می‌کند.
 */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($do === 'grant') {
        // Phase 8 (Invariant B): identity provider, not a direct user_ query.
        $targetUserId = backend_find_user_id_by_username(trim($_POST['username'] ?? ''));
        if (!$targetUserId) {
            flash('error', 'حسابی با این نام کاربری پیدا نشد.');
        } else {
            db()->prepare('INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator)
                           VALUES (?,1,0,?)
                           ON DUPLICATE KEY UPDATE panel_access=1')
               ->execute([$targetUserId, '']); // no sender until a line is assigned (system_default_originator())
            audit((int)$me['id'], 'user.grant_access', (string)$targetUserId);
            Logger::info('user.grant_access', ['actor_id' => $me['id'], 'target_id' => $targetUserId]);
            // Every ELLSMS-managed account needs a valid organization context (docs/profile-kyc.md)
            // — an account brought in through "grant" (as opposed to "create_account", which makes a
            // brand-new backend user) may be years old and still never have one. Zero-cost when it
            // already does: ensure_user_has_organization() only acts on the genuinely empty case.
            $identity = backend_users_by_ids([$targetUserId])[$targetUserId] ?? null;
            $displayName = $identity ? (trim($identity['first_name'] . ' ' . $identity['last_name']) ?: $identity['username']) : ('user#' . $targetUserId);
            $orgResult = ensure_user_has_organization($targetUserId, $displayName . "'s Workspace");
            if ($orgResult['created']) {
                audit((int)$me['id'], 'user.organization_ensured', "#{$targetUserId} org=#{$orgResult['organization_id']}");
            }
            flash('success', 'دسترسی به داتیس رایان گستر ایرانیان داده شد.');
        }
    } elseif ($do === 'restore_access') {
        // Undoes «لغو دسترسی» from the list. The account is outside resolve_ellsms_managed_user()'s gate
        // by definition, so the gate here is: it has an ellsms_meta row whose access was taken away.
        $target = backend_find_user_by_id($id);
        if (!$target || $target['deleted'] || $target['panel_access']) {
            flash('error', 'این حساب یافت نشد یا غیرفعال نیست.');
        } else {
            db()->prepare('UPDATE ellsms_meta SET panel_access = 1 WHERE user_id = ?')->execute([$id]);
            audit((int)$me['id'], 'user.restore_access', "#{$id}");
            Logger::info('user.restore_access', ['actor_id' => $me['id'], 'target_id' => $id]);
            flash('success', 'حساب «' . $target['username'] . '» دوباره فعال شد.');
        }
    } elseif ($do === 'enable_2fa_all') {
        $n = db()->exec('UPDATE ellsms_meta SET twofa_enabled = 1 WHERE panel_access = 1');
        audit((int)$me['id'], 'user.enable_2fa_all', (string)$n);
        flash('success', 'ورود دومرحله‌ای برای همه‌ی کاربران فعال شد.');
    } elseif (in_array($do, ['revoke', 'toggle_admin', 'toggle_2fa', 'login_limits_reset', 'originator', 'credit', 'password', 'mobile', 'ensure_organization', 'customer_save', 'menu_save', 'operator_prices_save',
                               'price_change_confirm', 'price_change_discard', 'price_change_cancel', 'price_change_revert', 'delivery_billing_save', 'vip_save', 'p2p_auto_send_save', 'optout_suffix_save', 'min_purchase_save'], true)) {
        /*
         * Every action in this branch targets an EXISTING ELLSMS-managed
         * account only — an ELLSMS admin is not automatically a global
         * administrator of the backend platform
         * (docs/security-review.md CRITICAL finding #2).
         * resolve_ellsms_managed_user() (app/authorization.php) is the
         * one gate all of them go through now instead of each having its
         * own subtly different (or missing) check; "grant" and
         * "create_account" are the sole, deliberate exceptions, since
         * their entire purpose is bringing a not-yet-managed account in.
         */
        $target = resolve_ellsms_managed_user($id);
        if (!$target) {
            flash('error', 'این حساب در محدوده‌ی مدیریت داتیس رایان گستر ایرانیان نیست یا یافت نشد.');
        } elseif (in_array($do, ['revoke', 'toggle_admin'], true) && !can_demote_or_revoke($me, $id)) {
            flash('error', 'شما نمی‌توانید این عملیات را روی حساب خودتان انجام دهید.');
        } elseif ($do === 'revoke') {
            db()->prepare('UPDATE ellsms_meta SET panel_access=0, is_admin=0 WHERE user_id=?')->execute([$id]);
            audit((int)$me['id'], 'user.revoke_access', "#{$id}");
            Logger::info('user.revoke_access', ['actor_id' => $me['id'], 'target_id' => $id]);
            flash('info', 'دسترسی این حساب لغو شد؛ در فهرست با وضعیت «غیرفعال» می‌ماند و از همان‌جا دوباره فعال می‌شود.');
        } elseif ($do === 'toggle_admin') {
            // The switch on the user's page sends the wanted state (set=1, on=1|absent), so a double
            // submit cannot flip it back; a bare toggle_admin (older forms) still flips.
            if (isset($_POST['set'])) {
                db()->prepare('UPDATE ellsms_meta SET is_admin = ? WHERE user_id=?')->execute([empty($_POST['on']) ? 0 : 1, $id]);
            } else {
                db()->prepare('UPDATE ellsms_meta SET is_admin = 1 - is_admin WHERE user_id=?')->execute([$id]);
            }
            audit((int)$me['id'], 'user.toggle_admin', "#{$id}");
            Logger::info('user.toggle_admin', ['actor_id' => $me['id'], 'target_id' => $id]);
            flash('info', 'نقش مدیر تغییر کرد.');
        } elseif ($do === 'toggle_2fa') {
            if (isset($_POST['set'])) {
                db()->prepare('UPDATE ellsms_meta SET twofa_enabled = ? WHERE user_id=?')->execute([empty($_POST['on']) ? 0 : 1, $id]);
            } else {
                db()->prepare('UPDATE ellsms_meta SET twofa_enabled = 1 - twofa_enabled WHERE user_id=?')->execute([$id]);
            }
            audit((int)$me['id'], 'user.toggle_2fa', "#{$id}");
            flash('info', 'وضعیت ورود دومرحله‌ای تغییر کرد.');
        } elseif ($do === 'login_limits_reset') {
            login_limits_reset($id, (string)$target['username']);
            audit((int)$me['id'], 'user.login_limits_reset', "#{$id}");
            Logger::info('user.login_limits_reset', ['actor_id' => $me['id'], 'target_id' => $id]);
            flash('success', 'محدودیت‌های ورود «' . $target['username'] . '» صفر شد؛ همین حالا می‌تواند وارد شود یا کد بگیرد.');
        } elseif ($do === 'originator') {
            $newOriginator = normalize_originator($_POST['originator'] ?? '') ?? '';
            if (is_system_line($newOriginator)) {
                // The system line only carries the platform's own OTP/notification messages.
                flash('error', 'خط سامانه فقط برای ارسال کد یکبارمصرف و پیام‌های سامانه است و به کاربر اختصاص داده نمی‌شود.');
            } else {
                db()->prepare('UPDATE ellsms_meta SET originator=? WHERE user_id=?')
                   ->execute([$newOriginator, $id]);
                audit((int)$me['id'], 'user.originator_update', "#{$id}");
                flash('success', 'خط ارسال به‌روزرسانی شد.');
            }
        } elseif ($do === 'credit') {
            // Phase 3 (STEP 17): goes through the wallet ledger instead of
            // a direct UPDATE currentcredit — every manual adjustment is
            // now an auditable, idempotent ellsms_wallet_transactions row
            // (type manual_credit/manual_debit), not just an audit-log
            // line with no durable link to a specific balance change. A
            // debit larger than the account's balance still clamps at
            // zero (wallet_manual_adjustment()'s own docblock), matching
            // the pre-Phase-3 GREATEST(0, ...) behavior exactly.
            $amount = (int)($_POST['amount'] ?? 0);
            $reason = trim($_POST['reason'] ?? '') ?: 'تنظیم دستی اعتبار توسط مدیر';
            // A 10-second dedup window on the exact (target, amount,
            // reason) tuple — enough to absorb an accidental double-
            // submit (double-click, browser back-and-resubmit) without
            // blocking a deliberate identical adjustment made later.
            $idempotencyKey = 'user_credit:' . $id . ':' . $amount . ':' . sha1($reason) . ':' . (int)floor(time() / 10);
            $adj = wallet_manual_adjustment($id, $amount, (int)$me['id'], $reason, $idempotencyKey);
            audit((int)$me['id'], 'user.credit', "#{$id} " . ($amount >= 0 ? '+' : '') . $amount . ' — ' . $reason);
            Logger::info('user.credit_adjusted', ['actor_id' => $me['id'], 'target_id' => $id, 'amount' => $amount, 'reason' => $reason]);
            flash('success', 'اعتبار به میزان ' . to_persian_digits(number_format($amount)) . ' ریال تغییر کرد.');
        } elseif ($do === 'password') {
            $p = (string)($_POST['password'] ?? '');
            $targetUsername = (string)(backend_find_user_login_state_by_id($id)['username'] ?? '');
            if (($policyError = password_policy_error($p, $targetUsername)) !== null) {
                flash('error', $policyError);
            } else {
                // Also signs that account out everywhere (app/PasswordSecurity.php).
                account_password_set($id, $p);
                audit((int)$me['id'], 'user.password_reset', "#{$id}");
                Logger::info('user.password_reset', ['actor_id' => $me['id'], 'target_id' => $id]);
                flash('success', 'رمز عبور تغییر کرد. توجه: این رمز همه‌جا برای این حساب استفاده می‌شود، نه فقط در داتیس رایان گستر ایرانیان.');
            }
        } elseif ($do === 'mobile') {
            [$ok, $info] = mobile_change_by_admin((int)$me['id'], $id, (string)($_POST['mobile'] ?? ''));
            flash($ok ? 'success' : 'error', $info);
        } elseif ($do === 'ensure_organization') {
            // Admin repair path for requirement §6 — safe ONLY because ensure_user_has_organization()
            // itself refuses to act on anyone who already has a membership (ambiguous or not); this
            // button can never reassign a user to an existing/arbitrary organization.
            $displayName = trim($target['first_name'] . ' ' . $target['last_name']) ?: $target['username'];
            $orgResult = ensure_user_has_organization($id, $displayName . "'s Workspace");
            if ($orgResult['ok'] && $orgResult['created']) {
                audit((int)$me['id'], 'user.organization_ensured', "#{$id} org=#{$orgResult['organization_id']}");
                flash('success', 'سازمان پیش‌فرض برای این کاربر ساخته شد.');
            } elseif ($orgResult['ok'] && !$orgResult['created']) {
                flash('info', 'این کاربر از قبل سازمان دارد؛ تغییری اعمال نشد.');
            } else {
                flash('error', 'ساخت سازمان پیش‌فرض ممکن نشد. دوباره تلاش کنید.');
            }
        } elseif ($do === 'customer_save') {
            // Reseller / organization hierarchy (app/CustomerHierarchy.php). The parent is looked up
            // by username and must itself be an ELLSMS-managed account.
            $parentUsername = trim((string)($_POST['parent_username'] ?? ''));
            $parentId = $parentUsername === '' ? 0 : (int)(backend_find_user_id_by_username($parentUsername) ?? -1);
            if ($parentId < 0 || ($parentId > 0 && !resolve_ellsms_managed_user($parentId))) {
                flash('error', 'حساب والد با این نام کاربری در داتیس رایان گستر ایرانیان پیدا نشد.');
            } else {
                $result = customer_admin_save($id, [
                    'customer_type'    => $_POST['customer_type'] ?? 'normal',
                    'parent_user_id'   => $parentId,
                    'max_subset_limit' => (int)from_persian_digits((string)($_POST['max_subset_limit'] ?? '0')),
                    'tariff_bp'        => CUSTOMER_TARIFF_BASE_BP, // prices come from «تعرفه‌ی اختصاصی» / named tariffs
                    'expires_on'       => jalali_request_to_gregorian('expires_on'), // left blank = no expiry
                    'suspended'        => !empty($_POST['suspended']),
                ], (int)$me['id']);
                flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'نوع مشتری و نمایندگی ذخیره شد.' : customer_error_message((string)$result['reason']));
            }
        } elseif (in_array($do, ['operator_prices_save', 'price_change_confirm', 'price_change_discard', 'price_change_cancel', 'price_change_revert'], true)) {
            // The account's own price matrix (app/GatewayPrices.php): gateway x operator x encoding.
            // An empty cell falls back to the global matrix. Nothing is saved unless every cell parses,
            // and nothing before the admin has seen the preview of its effect and confirmed it, now or
            // at a chosen time (app/PriceChanges.php).
            price_change_handle_post((string)$do, $id, $me, 'operator_prices_save');
            redirect('/users.php?edit=' . $id . '#operator-prices');
        } elseif ($do === 'delivery_billing_save') {
            // Delivery-based billing (app/DeliveryRefunds.php): admin-only per-user switch plus the
            // share of an undelivered message's price that goes back to the wallet.
            $enabled = !empty($_POST['delivery_billing_enabled']);
            $percent = delivery_billing_parse_percent($_POST['refund_percent'] ?? '');
            $result = $percent === null ? ['ok' => false, 'reason' => 'invalid_percent'] : delivery_billing_save($id, $enabled, $percent, (int)$me['id']);
            flash($result['ok'] ? 'success' : 'error', $result['ok']
                ? ($result['reason'] === 'unchanged' ? 'تغییری در تنظیمات ارسال بر اساس تحویل نبود.'
                    : ($enabled ? 'ارسال بر اساس تحویل فعال شد؛ از همین لحظه برای پیام‌های جدید اعمال می‌شود.' : 'ارسال بر اساس تحویل غیرفعال شد.'))
                : delivery_billing_error_message((string)$result['reason']));
        } elseif ($do === 'vip_save') {
            // «مشتری ویژه» (app/VipCustomers.php): admin-only, never shown to the customer.
            $vip = !empty($_POST['is_vip']);
            if (!vip_available()) {
                flash('error', 'برای علامت‌گذاری مشتری ویژه ابتدا مهاجرت 2026_11_12_vip_customers.sql را اجرا کنید.');
            } elseif (vip_set($id, $vip, (int)$me['id'])) {
                flash('success', $vip ? 'این کاربر به‌عنوان «مشتری ویژه» علامت خورد.' : 'این کاربر از مشتریان ویژه خارج شد.');
            } else {
                flash('info', 'تغییری در «مشتری ویژه» نبود.');
            }
        } elseif ($do === 'p2p_auto_send_save') {
            // «ارسال خودکار نظیر به نظیر» (app/P2pAutoSend.php): large P2P files start without confirmation.
            $on = !empty($_POST['p2p_auto_send']);
            if (!p2p_auto_send_available()) {
                flash('error', 'برای ارسال خودکار نظیر به نظیر ابتدا مهاجرت 2026_11_15_p2p_auto_send.sql را اجرا کنید.');
            } elseif (p2p_auto_send_set($id, $on, (int)$me['id'])) {
                flash('success', $on ? 'ارسال‌های نظیر به نظیر این کاربر از این پس پس از بارگذاری بدون تأیید شروع می‌شوند.'
                                     : 'ارسال‌های نظیر به نظیر این کاربر دوباره منتظر تأیید می‌مانند.');
            } else {
                flash('info', 'تغییری در «ارسال خودکار نظیر به نظیر» نبود.');
            }
        } elseif ($do === 'optout_suffix_save') {
            // «افزودن لغو۱۱ به انتهای پیام» (app/OptoutSuffix.php): only the admin decides, per user.
            $on = !empty($_POST['optout_suffix']);
            if (!optout_suffix_user_column_available()) {
                flash('error', 'برای این تنظیم ابتدا مهاجرت 2026_11_24_user_optout_suffix.sql را اجرا کنید.');
            } elseif (optout_suffix_set_for_user($id, $on, (int)$me['id'])) {
                flash('success', $on ? 'از این پس «لغو۱۱» به انتهای پیام‌های این کاربر اضافه می‌شود.'
                                     : 'از این پس «لغو۱۱» به پیام‌های این کاربر اضافه نمی‌شود.');
            } else {
                flash('info', 'تغییری در «افزودن لغو۱۱» نبود.');
            }
        } elseif ($do === 'min_purchase_save') {
            // The fewest SMS this user may buy at a time (app/CreditPurchase.php); empty = the general rule.
            $raw = str_replace([',', '٬', ' '], '', trim(from_persian_digits((string)($_POST['min_purchase_count'] ?? ''))));
            $count = $raw === '' ? null : (int)$raw;
            if (!credit_purchase_user_min_available()) {
                flash('error', 'برای این تنظیم ابتدا مهاجرت 2026_12_29_user_min_purchase_count.sql را اجرا کنید.');
            } elseif ($raw !== '' && (!ctype_digit($raw) || $count < 1 || $count > CREDIT_PURCHASE_MAX_COUNT)) {
                flash('error', 'حداقل تعداد خرید باید عددی بین ۱ و ' . to_persian_digits(number_format(CREDIT_PURCHASE_MAX_COUNT)) . ' باشد.');
            } elseif (credit_purchase_user_min_set($id, $count, (int)$me['id'])) {
                flash('success', $count !== null ? 'این کاربر از این پس کمتر از ' . to_persian_digits(number_format($count)) . ' پیامک نمی‌تواند بخرد.'
                                                 : 'حداقل خرید این کاربر دوباره از تنظیمات عمومی پیروی می‌کند.');
            } else {
                flash('info', 'تغییری در «حداقل تعداد خرید» نبود.');
            }
        } elseif ($do === 'menu_save') {
            $roleId = (int)($_POST['menu_role_id'] ?? 0) ?: null;
            $result = menu_user_access_save($id, $roleId, (array)($_POST['menu_override'] ?? []), null, (int)$me['id']);
            flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'دسترسی منوها ذخیره شد.' : menu_access_error_message((string)$result['reason']));
        }
    }

    if ($do === 'create_account') {
        $username   = trim($_POST['username'] ?? '');
        $password   = $_POST['password'] ?? '';
        $firstName  = trim($_POST['first_name'] ?? '');
        $lastName   = trim($_POST['last_name'] ?? '');
        $email      = trim($_POST['email'] ?? '');
        $mobile     = normalize_msisdn($_POST['mobile'] ?? '');
        $domainId   = (int)($_POST['domain_id'] ?? 0);
        $dailyLimit = max(1, (int)($_POST['daily_limit'] ?? 1000));
        // Everything about who the customer is — the person, and for a «حقوقی» account the company and
        // its managing director, plus the address — comes from the one form
        // (app/views/customer_identity_fields.php) and is checked BEFORE the account is made, so a
        // typo never leaves a half-registered customer behind.
        $identity   = profile_identity_from_request($_POST);
        $nationalId = profile_normalize_national_code($identity['user']['national_code']);
        $gender     = $identity['user']['gender'] === 'female' ? 'FEMALE' : 'MALE';
        $identityError = profile_identity_validate($identity, true);

        if ($username === '' || $firstName === '' || $lastName === ''
            || $email === '' || !$mobile || !$domainId) {
            flash('error', 'همه‌ی فیلدهای ستاره‌دار را به‌درستی پر کنید.');
        } elseif (($policyError = password_policy_error((string)$password, $username)) !== null) {
            flash('error', $policyError);
        } elseif ($identityError !== null) {
            flash('error', profile_error_message($identityError));
        } else {
            [$ok, $info, $created] = backend_create_account([
                'username'         => $username,
                'password'         => $password,
                'first_name'       => $firstName,
                'last_name'        => $lastName,
                'email'            => $email,
                'mobile'           => (int)$mobile,
                'national_id'      => $nationalId,
                'domain_id'        => $domainId,
                'gender'           => $gender,
                'code'             => (string)random_int(10000000, 99999999),
                'daily_limit'      => $dailyLimit,
                'min_credit_notify'=> 0,
                'limit_time_from'  => '00:00',
                'limit_time_to'    => '23:59',
            ]);

            if ($ok && $created && !empty($created['id'])) {
                $newUserId = (int)$created['id'];
                // Everything ELLSMS itself owns for this brand-new user — panel access, its default
                // organization, and that organization's profile — is written as one local transaction
                // (backend_create_account() above already made its own, separate, external call to the
                // shared backend and cannot be folded into this one; see app/backend.php's own docblock
                // on that boundary). ensure_user_has_organization() is lock-protected and idempotent on
                // its own, so a retried/duplicated POST here still never creates a second organization.
                $profileResult = db_transaction(function () use ($newUserId, $username, $firstName, $lastName, $identity, $me): array {
                    db()->prepare('INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator)
                                   VALUES (?,1,0,?)
                                   ON DUPLICATE KEY UPDATE panel_access=1')
                       ->execute([$newUserId, '']); // no sender until a line is assigned (system_default_originator())

                    $displayName = $identity['account_type'] === 'legal' && $identity['organization']['legal_name'] !== ''
                        ? $identity['organization']['legal_name']
                        : (trim($firstName . ' ' . $lastName) ?: $username) . "'s Workspace";
                    $orgResult = ensure_user_has_organization($newUserId, $displayName);
                    return $orgResult['ok'] && $orgResult['organization_id']
                        ? profile_identity_save($newUserId, (int)$orgResult['organization_id'], $identity, (int)$me['id'])
                        : ['ok' => false, 'reason' => 'invalid_organization'];
                });
                audit((int)$me['id'], 'user.create_account', $username . ' type=' . $identity['account_type']);
                if (!empty($_POST['is_vip'])) {
                    vip_set($newUserId, true, (int)$me['id']); // «مشتری ویژه» ticked on the create form
                }
                if ($profileResult['ok']) {
                    flash('success', 'حساب «' . $username . '» ساخته شد و دسترسی داتیس رایان گستر ایرانیان نیز فعال شد.');
                } else {
                    flash('error', 'حساب «' . $username . '» ساخته شد، اما مشخصات آن ذخیره نشد: ' . profile_error_message((string)$profileResult['reason']) . ' — از همین صفحه تکمیل کنید.');
                }
                redirect('/users.php?edit=' . $newUserId);
            } else {
                flash('error', 'ساخت حساب ناموفق بود: ' . $info);
            }
        }
    }

    // Customer/organization profile (docs/customer-profile.md). Kept in its own branch rather than
    // folded into the list above because these actions are scoped differently: the personal profile
    // targets the USER being edited, while company/address/alerts target that user's ORGANIZATION.
    if (in_array($do, ['profile_identity', 'profile_notifications', 'profile_document_upload', 'profile_document_archive'], true)) {
        $target = resolve_ellsms_managed_user($id);
        if (!$target) {
            flash('error', 'این حساب در محدوده‌ی مدیریت داتیس رایان گستر ایرانیان نیست یا یافت نشد.');
        } else {
            // The organization is resolved from the TARGET's own memberships, never from the request:
            // accepting an organization_id here would let a crafted POST write another tenant's
            // company profile through the admin page.
            $targetOrganizationId = (int)($_POST['organization_id'] ?? 0);
            $targetOrganizationId = $targetOrganizationId > 0 && can_access_organization($id, $targetOrganizationId)
                ? $targetOrganizationId
                : (int)(user_default_organization_id($id) ?? 0);

            if ($targetOrganizationId <= 0) {
                flash('error', 'این کاربر عضو هیچ سازمانی نیست، بنابراین مشخصات آن قابل ثبت نیست — ابتدا سازمان پیش‌فرض را بسازید.');
            } elseif ($do === 'profile_identity') {
                // «مشخصات مشتری» — person, account type, company and address in one form.
                $identity = profile_identity_from_request($_POST);
                $reason = profile_identity_validate($identity, false);
                $result = $reason === null ? profile_identity_save($id, $targetOrganizationId, $identity, (int)$me['id']) : ['ok' => false, 'reason' => $reason];
                flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'مشخصات مشتری ذخیره شد.' : profile_error_message((string)$result['reason']));
            } elseif ($do === 'profile_notifications') {
                $result = profile_notifications_save($targetOrganizationId, $_POST, (int)$me['id']);
                flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'تنظیمات اعلان ذخیره شد.' : profile_error_message((string)$result['reason']));
            } elseif ($do === 'profile_document_upload') {
                $owner = ($_POST['owner'] ?? 'user') === 'organization' ? ['organization' => $targetOrganizationId] : ['user' => $id];
                try {
                    profile_document_store($owner, (string)($_POST['document_type'] ?? ''), 'document', (int)$me['id']);
                    flash('success', 'مدرک بارگذاری شد.');
                } catch (RuntimeException $e) {
                    flash('error', $e->getMessage());
                }
            } elseif ($do === 'profile_document_archive') {
                $owner = ($_POST['owner'] ?? 'user') === 'organization' ? ['organization' => $targetOrganizationId] : ['user' => $id];
                $result = profile_document_archive($owner, (int)($_POST['document_id'] ?? 0), (int)$me['id']);
                flash($result['ok'] ? 'info' : 'error', $result['ok'] ? 'مدرک بایگانی شد.' : 'مدرک یافت نشد.');
            }
        }
        redirect('/users.php?edit=' . $id);
    }

    redirect('/users.php' . (!empty($_POST['back']) ? '?edit=' . $id : ''));
}

$editUser = null;
if (!empty($_GET['edit'])) {
    // resolve_ellsms_managed_user() (app/authorization.php) — same gate
    // every mutating action above uses. Previously this queried user_
    // directly with no panel_access filter, so any id in the shared
    // backend database could be loaded here regardless of whether it
    // was ever granted ELLSMS access (docs/security-review.md CRITICAL
    // finding #2).
    $editUser = resolve_ellsms_managed_user((int)$_GET['edit']);
    if (!$editUser) {
        flash('error', 'این حساب در محدوده‌ی مدیریت داتیس رایان گستر ایرانیان نیست یا یافت نشد.');
    } else {
        // Customer/organization profile. The organization comes from the TARGET's memberships —
        // this page never accepts one from the request (docs/customer-profile.md).
        $editUserId = (int)$editUser['id'];
        $editProfile = profile_user_get($editUserId);
        $editUserDocuments = profile_documents_list(['user' => $editUserId]);
        $editMemberships = user_organization_memberships($editUserId);
        // user_default_organization_id() deliberately returns null for anything but EXACTLY one
        // membership (it feeds behavioral resolution elsewhere, e.g. legal-representative linking,
        // where guessing among several would be wrong). This admin screen instead falls back to
        // user_primary_organization_id_for_display() for a multi-organization user — display only,
        // never written anywhere without the admin explicitly choosing that organization_id — so the
        // page shows real data instead of silently omitting every organization-scoped card. Root
        // cause of the originally-reported bug: a user with ZERO memberships (created via the
        // create_account/grant flows before they called ensure_user_has_organization()) resolved to
        // organization_id 0 here exactly like this, and every card below was skipped without
        // explanation — see the "no organization" branch further down for that case specifically.
        $editOrganizationId = (int)(user_default_organization_id($editUserId) ?? user_primary_organization_id_for_display($editUserId) ?? 0);
        $editOrganization = $editOrganizationId > 0 ? organization_membership($editUserId, $editOrganizationId) : null;
        // The lines this user may actually send from — the same rule the send path enforces
        // (app/authorization.php). The system line is never one of them.
        $editSendUser = [
            'id' => $editUserId, 'role' => $editUser['is_admin'] ? 'admin' : 'user',
            'organization_id' => $editOrganizationId ?: null, 'originator' => (string)$editUser['originator'],
        ];
        $editSendNumbers = user_sendable_numbers($editSendUser);
        $editLegacyOriginator = user_legacy_originator($editSendUser) ?? '';
        $systemOriginator = system_default_originator() ?? '';
        $editOrgProfile = $editOrganizationId > 0 ? profile_organization_get($editOrganizationId) : null;
        $editAddress = $editOrganizationId > 0 ? profile_address_get($editOrganizationId) : null;
        $editNotifications = $editOrganizationId > 0 ? profile_notifications_get($editOrganizationId) : null;
        $editOrgDocuments = $editOrganizationId > 0 ? profile_documents_list(['organization' => $editOrganizationId]) : [];

        // Reseller / organization hierarchy and menu access (app/CustomerHierarchy.php, app/MenuAccess.php).
        $editCustomer = customer_account($editUserId);
        $editCustomerParent = $editCustomer['parent_user_id'] !== null ? (backend_users_by_ids([$editCustomer['parent_user_id']])[$editCustomer['parent_user_id']] ?? null) : null;
        $editCustomerChildren = backend_users_by_ids(customer_child_ids($editUserId));
        $editMenuAccess = menu_user_access_get($editUserId);
        // Customer-database connections (#45, app/RemoteDb/), managed on /remote-db.php; listed here
        // so they are found from the user. Absent until 2026_10_06_remote_db_connections.sql.
        $editRemoteDb = null;
        try {
            $rdb = db()->prepare('SELECT id, name, enabled, driver, host, port, database_name, consecutive_failures, poll_interval_s, last_success_at, last_error
                                  FROM ellsms_remote_db_connections WHERE user_id = ? ORDER BY id');
            $rdb->execute([$editUserId]);
            $editRemoteDb = $rdb->fetchAll();
        } catch (PDOException) {
        }
        // The account's own price matrix (app/GatewayPrices.php).
        $editPricesReady = gateway_prices_available();
        $editPriceOwner = $editPricesReady ? customer_price_owner($editUserId) : null;
        $editMenuEffective = menu_access_effective($editUserId);
        // Delivery-based billing (app/DeliveryRefunds.php).
        $editDeliveryReady = delivery_billing_available();
        $editDeliveryPolicy = delivery_billing_policy($editUserId);
        $editDeliveryTotals = delivery_refund_totals($editUserId);
        $editDeliveryPeriods = delivery_billing_periods($editUserId, 10);
        $editDeliveryRefunds = delivery_refunds_recent($editUserId, 20);
        // The profile card at the top (app/views/user_admin_header.php).
        $editSentCount = (int)(backend_outbound_sent_counts_for_users([$editUserId])[$editUserId] ?? 0);
        $lastLogin = db()->prepare("SELECT created_at, ip FROM ellsms_audit_log
                                    WHERE user_id = ? AND action IN ('login', 'login_2fa', 'login_totp')
                                    ORDER BY id DESC LIMIT 1");
        $lastLogin->execute([$editUserId]);
        $editLastLogin = $lastLogin->fetch() ?: null;
    }
}

// Phase 8 (Invariant A/B): the ELLSMS-owned half (ellsms_meta) stays a direct query here; the
// backend-owned half (user_ identity fields, outbound_message counts) is fetched in bulk through
// the identity/message repositories and merged in PHP, instead of one query joining across the
// ownership boundary. Accounts whose access was revoked (panel_access = 0) stay listed as «غیرفعال».
$metaRows = db()->query(
    "SELECT m.user_id, m.panel_access, m.is_admin, m.originator, m.twofa_enabled" . (vip_available() ? ', m.is_vip' : ', 0 AS is_vip') . "
     FROM ellsms_meta m"
)->fetchAll();
$userIds = array_column($metaRows, 'user_id');
$identities = backend_users_by_ids($userIds);
$sentCounts = backend_outbound_sent_counts_for_users($userIds);
$limitsReached = login_limits_reached(); // whose sign-in is locked right now

// نوع حساب per row — TWO bulk queries total for the whole list, never one per user (STEP: no N+1).
// A user with more than one organization shows the account_type of their oldest membership (display
// only, same deterministic rule as user_primary_organization_id_for_display()); a user with zero
// memberships shows as "بدون سازمان" — itself a useful signal, not an error swallowed silently.
$accountTypeByUser = [];
if ($userIds) {
    $placeholders = implode(',', array_fill(0, count($userIds), '?'));
    $orgByUser = [];
    $membershipRows = db()->prepare(
        "SELECT user_id, organization_id FROM ellsms_organization_memberships
         WHERE status = 'active' AND user_id IN ({$placeholders}) ORDER BY id"
    );
    $membershipRows->execute($userIds);
    foreach ($membershipRows->fetchAll() as $row) {
        $uid = (int)$row['user_id'];
        if (!isset($orgByUser[$uid])) { // first (oldest) membership only, per user
            $orgByUser[$uid] = (int)$row['organization_id'];
        }
    }
    if ($orgByUser) {
        $orgIds = array_values(array_unique($orgByUser));
        $orgPlaceholders = implode(',', array_fill(0, count($orgIds), '?'));
        $profileRows = db()->prepare(
            "SELECT organization_id, account_type FROM ellsms_organization_profiles WHERE organization_id IN ({$orgPlaceholders})"
        );
        $profileRows->execute($orgIds);
        $typeByOrg = [];
        foreach ($profileRows->fetchAll() as $row) {
            $typeByOrg[(int)$row['organization_id']] = (string)$row['account_type'];
        }
        foreach ($orgByUser as $uid => $organizationId) {
            // No ellsms_organization_profiles row yet is exactly PROFILE_ACCOUNT_TYPES's own default
            // ('individual') — the same fallback profile_organization_get() already applies.
            $accountTypeByUser[$uid] = $typeByOrg[$organizationId] ?? 'individual';
        }
    }
}

// نوع مشتری (app/CustomerHierarchy.php) — one bulk query for the whole list.
$customerAccounts = customer_accounts_by_ids($userIds);
$customerParentNames = backend_usernames_by_ids(array_filter(array_column($customerAccounts, 'parent_user_id')));

$panelUsers = [];
foreach ($metaRows as $meta) {
    $identity = $identities[(int)$meta['user_id']] ?? null;
    if (!$identity) {
        continue; // an ellsms_meta row whose backend account vanished — not this listing's concern to guess at
    }
    $customerAccount = $customerAccounts[(int)$meta['user_id']];
    $customerParentAccount = $customerAccount['parent_user_id'] !== null ? ($customerAccounts[$customerAccount['parent_user_id']] ?? null) : null;
    $panelUsers[] = array_merge($identity, $meta, [
        'sent_count' => $sentCounts[(int)$meta['user_id']] ?? 0,
        'account_type' => $accountTypeByUser[(int)$meta['user_id']] ?? null,
        'status' => user_list_status($identity, $meta, $customerAccount),
        'customer_label' => customer_type_label($customerAccount, $customerParentAccount),
        'customer_parent' => $customerAccount['parent_user_id'] !== null ? ($customerParentNames[$customerAccount['parent_user_id']] ?? '#' . $customerAccount['parent_user_id']) : null,
    ]);
}
// Admins first, revoked accounts last.
usort($panelUsers, static fn($a, $b) => ((int)$b['panel_access'] <=> (int)$a['panel_access']) ?: ((int)$b['is_admin'] <=> (int)$a['is_admin']) ?: ($a['username'] <=> $b['username']));
// «مشتری ویژه» (app/VipCustomers.php): the list can show VIP customers only.
$vipCount = count(array_filter($panelUsers, static fn(array $u): bool => (int)$u['is_vip'] === 1));
$vipOnly = vip_available() && ($_GET['vip'] ?? '') === '1';
$listedUsers = $vipOnly ? array_values(array_filter($panelUsers, static fn(array $u): bool => (int)$u['is_vip'] === 1)) : $panelUsers;

$domains = backend_list_domains();

require __DIR__ . '/../app/views/header.php';
?>

<?php if ($editUser): ?>
<?php require __DIR__ . '/../app/views/user_admin_header.php'; ?>

<div class="tabs" data-tabs="user-edit">
<nav class="tabs-nav" role="tablist" aria-label="بخش‌های ویرایش کاربر">
  <button type="button" role="tab" data-tab="account">حساب و اعتبار</button>
  <?php if ($editOrganizationId > 0): ?>
    <button type="button" role="tab" data-tab="alerts">هشدار اعتبار</button>
  <?php endif; ?>
  <button type="button" role="tab" data-tab="documents">مدارک</button>
  <button type="button" role="tab" data-tab="hierarchy">نمایندگی و دسترسی منو</button>
  <button type="button" role="tab" data-tab="operator-prices">تعرفه‌ی اختصاصی</button>
  <button type="button" role="tab" data-tab="delivery-billing">ارسال بر اساس تحویل</button>
  <button type="button" role="tab" data-tab="remote-db">اتصال به دیتابیس</button>
</nav>

<section class="tab-panel" data-panel="account" role="tabpanel">
<?php if ($editOrganizationId === 0): ?>
<div class="card">
  <h2>مشخصات مشتری</h2>
  <div class="flash flash-error">
    این کاربر به هیچ سازمانی متصل نیست، بنابراین نوع حساب (حقیقی/حقوقی)، مشخصات و آدرس آن قابل نمایش یا ثبت نیستند.
    این وضعیت معمولاً برای حساب‌های قدیمی‌تر از فعال‌سازی خودکار سازمان رخ می‌دهد و با یک کلیک قابل رفع است.
  </div>
  <form method="post" style="margin-top:10px">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="ensure_organization">
    <input type="hidden" name="id" value="<?= $editUserId ?>">
    <input type="hidden" name="back" value="1">
    <button class="btn btn-primary btn-sm">ساخت سازمان پیش‌فرض برای این کاربر</button>
  </form>
  <p class="hint">این عملیات فقط وقتی کاربر عضو هیچ سازمانی نباشد اثر می‌کند؛ هرگز کاربر را به سازمان دیگری متصل نمی‌کند.</p>
</div>
<?php else: ?>
<div class="card">
  <div class="card-head">
    <div>
      <h2>مشخصات مشتری</h2>
      <p class="hint">نام، نام‌خانوادگی، موبایل و ایمیل از سامانه‌ی مرکزی می‌آید (بالای صفحه). نوع حساب را «حقیقی» یا «حقوقی» انتخاب کنید؛ برای حساب حقوقی مشخصات شرکت هم نمایش داده می‌شود.</p>
      <?php if (count($editMemberships) > 1): ?>
        <p class="hint">این کاربر عضو <?= to_persian_digits((string)count($editMemberships)) ?> سازمان است؛ مشخصات زیر مربوط به سازمان «<?= e((string)($editOrganization['name'] ?? '')) ?>» است.</p>
      <?php endif; ?>
    </div>
  </div>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="profile_identity">
    <input type="hidden" name="id" value="<?= $editUserId ?>">
    <input type="hidden" name="organization_id" value="<?= $editOrganizationId ?>">
    <?php
    $idf = ['mode' => 'edit', 'account_type' => (string)($editOrgProfile['account_type'] ?? 'individual'),
            'user' => $editProfile, 'org' => $editOrgProfile, 'address' => $editAddress, 'id' => 'edit_account'];
    require __DIR__ . '/../app/views/customer_identity_fields.php';
    ?>
    <div class="form-actions"><button class="btn btn-primary">ذخیره‌ی مشخصات مشتری</button></div>
  </form>
</div>
<?php endif; ?>
<div class="card">
    <h2>خطوط ارسال</h2>
    <p class="hint">
      خط پیش‌فرض سامانه<?php if ($systemOriginator !== ''): ?> (<span class="ltr msisdn"><?= e($systemOriginator) ?></span>)<?php endif; ?>
      فقط برای ارسال کد یکبارمصرف (OTP) و پیام‌های سامانه به کاربران است و کاربر نمی‌تواند با آن پیامک بفرستد.
    </p>
    <?php if ($editUser['is_admin']): ?>
      <p class="hint">مدیر می‌تواند از هر خطی ارسال کند.</p>
    <?php elseif ($editSendNumbers): ?>
      <p>خطوطی که این کاربر می‌تواند با آن‌ها ارسال کند:
        <?php foreach ($editSendNumbers as $i => $n): ?><?= $i ? '، ' : '' ?><span class="ltr msisdn"><?= e((string)$n['number']) ?></span><?php endforeach; ?>
      </p>
    <?php else: ?>
      <div class="flash flash-error">
        هنوز هیچ خطی به این کاربر اختصاص داده نشده و تا آن زمان امکان ارسال پیامک ندارد.
        برای تخصیص خط به صفحه‌ی <a href="/numbers.php">شماره‌ها</a> بروید.
      </div>
    <?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="originator">
      <input type="hidden" name="id" value="<?= $editUser['id'] ?>">
      <div class="form-grid">
        <label>خط اختصاصی قدیمی <input type="text" name="originator" value="<?= e($editLegacyOriginator) ?>" class="ltr"></label>
        <div class="field span-2" style="align-self:end">
          <div class="hint">روش قدیمی تخصیص خط؛ فقط وقتی از صفحه‌ی «شماره‌ها» هیچ شماره‌ای به این کاربر یا سازمانش تخصیص داده نشده باشد استفاده می‌شود. خط پیش‌فرض سامانه را نمی‌توان اینجا ثبت کرد. ترجیحاً خالی بگذارید و از صفحه‌ی «شماره‌ها» تخصیص دهید.</div>
        </div>
      </div>
      <div class="form-actions"><button class="btn btn-primary btn-sm">ذخیره‌ی خط</button></div>
    </form>
  </div>

<div class="grid grid-2">
  <div class="card" id="uh-password">
    <h2>تعیین رمز عبور جدید</h2>
    <p class="hint">این کار رمز عبور حساب را همه‌جا تغییر می‌دهد، نه فقط در داتیس رایان گستر ایرانیان.</p>
    <form method="post" style="margin-top:var(--sp-3)">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="password">
      <input type="hidden" name="id" value="<?= $editUser['id'] ?>">
      <input type="hidden" name="back" value="1">
      <label>رمز عبور جدید <input type="password" name="password" autocomplete="new-password" required<?= password_policy_input_attrs() ?>></label>
      <?= password_policy_hint_html(false) ?>
      <div class="form-actions"><button class="btn btn-primary btn-sm">تغییر رمز عبور</button></div>
    </form>
  </div>
  <div class="card" id="uh-mobile">
    <h2>تغییر شماره موبایل</h2>
    <p class="hint">بدون کد تأیید و همان لحظه ذخیره می‌شود. کد ورود دومرحله‌ای این حساب از این پس به شماره‌ی جدید می‌رود.</p>
    <form method="post" style="margin-top:var(--sp-3)">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="mobile">
      <input type="hidden" name="id" value="<?= $editUser['id'] ?>">
      <input type="hidden" name="back" value="1">
      <label>شماره موبایل <input type="text" name="mobile" class="ltr" inputmode="tel" maxlength="20" value="<?= e((string)$editUser['mobile']) ?>" required></label>
      <div class="form-actions"><button class="btn btn-primary btn-sm">تغییر شماره</button></div>
    </form>
  </div>
  <div class="card" id="uh-credit">
    <h2>اعتبار — فعلی: <span class="num"><?= to_persian_digits(number_format((float)$editUser['credit'])) ?></span> ریال</h2>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="credit">
      <input type="hidden" name="id" value="<?= $editUser['id'] ?>">
      <input type="hidden" name="back" value="1">
      <div class="form-grid cols-2">
        <label>افزایش / کاهش اعتبار (ریال) <input type="number" name="amount" value="1000000" required>
          <span class="hint" style="display:block">برای کاهش، عدد منفی وارد کنید.</span>
        </label>
        <label>دلیل (اختیاری) <input type="text" name="reason" maxlength="190" placeholder="مثلاً: جبران خطای ارسال">
          <span class="hint" style="display:block">در تاریخچه‌ی مالی ثبت می‌شود.</span>
        </label>
      </div>
      <div class="form-actions"><button class="btn btn-primary btn-sm">اعمال</button></div>
    </form>
  </div>
  <?php if (credit_purchase_user_min_available()): ?>
  <div class="card" id="uh-min-purchase">
    <h2>حداقل تعداد خرید</h2>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="min_purchase_save">
      <input type="hidden" name="id" value="<?= (int)$editUser['id'] ?>">
      <input type="hidden" name="back" value="1">
      <label>حداقل تعداد پیامک در هر خرید اعتبار
        <input type="number" name="min_purchase_count" min="1" max="<?= CREDIT_PURCHASE_MAX_COUNT ?>" step="1" value="<?= credit_purchase_user_min((int)$editUser['id']) ?? '' ?>" placeholder="طبق تنظیمات عمومی">
        <span class="hint" style="display:block">مثلاً ۵۰۰۰۰ یعنی این کاربر در هر خرید کمتر از ۵۰ هزار پیامک نمی‌تواند بخرد. خالی بگذارید تا حداقل عمومی (تنظیمات پرداخت) اعمال شود.</span>
      </label>
      <div class="form-actions"><button class="btn btn-primary btn-sm">ذخیره</button></div>
    </form>
  </div>
  <?php endif; ?>
</div>
</section>

<?php if ($editOrganizationId > 0): ?>
<section class="tab-panel" data-panel="alerts" role="tabpanel">
<div class="card">
  <h2>هشدار اعتبار کم</h2>
  <p class="hint">وقتی اعتبار این مشتری از حد هشدار کمتر شود به او خبر داده می‌شود. حد پیش‌فرض همه‌ی مشتری‌ها در <a href="/admin/alerts#low-credit">هشدارها</a> تنظیم می‌شود.</p>
  <?php
  $lowCreditPrefs = $editNotifications;
  $lowCreditDisabled = '';
  $lowCreditHidden = ['id' => $editUserId, 'organization_id' => $editOrganizationId];
  require __DIR__ . '/../app/views/low_credit_form.php';
  ?>
</div>
</section>
<?php endif; ?>

<?php
$adminDocumentSections = [['owner' => 'user', 'title' => 'مدارک فردی', 'types' => PROFILE_USER_DOCUMENT_TYPES, 'documents' => $editUserDocuments]];
if ($editOrganizationId > 0) {
    $adminDocumentSections[] = ['owner' => 'organization', 'title' => 'مدارک سازمان', 'types' => PROFILE_ORGANIZATION_DOCUMENT_TYPES, 'documents' => $editOrgDocuments];
}
?>
<section class="tab-panel" data-panel="documents" role="tabpanel">
<?php foreach ($adminDocumentSections as $section): ?>
<div class="card">
  <h2><?= e($section['title']) ?></h2>
  <div class="table-wrap">
  <table>
    <tr><th>نوع مدرک</th><th>وضعیت</th><th>تاریخ</th><th></th></tr>
    <?php foreach ($section['documents'] as $document): ?>
      <tr>
        <td><?= e(profile_document_type_label((string)$document['document_type'])) ?></td>
        <td><span class="badge badge-<?= $document['status'] === 'active' ? 'ok' : 'off' ?>"><?= $document['status'] === 'active' ? 'فعال' : 'بایگانی' ?></span></td>
        <td><?= e(jdate((string)$document['created_at'])) ?></td>
        <td>
          <div class="toolbar" style="margin:0">
            <a class="btn btn-sm" href="/profile-document.php?id=<?= (int)$document['id'] ?>" target="_blank" rel="noopener">مشاهده</a>
            <?php if ($document['status'] === 'active'): ?>
              <form method="post" style="margin:0">
                <?= csrf_field() ?>
                <input type="hidden" name="do" value="profile_document_archive">
                <input type="hidden" name="id" value="<?= $editUserId ?>">
                <input type="hidden" name="organization_id" value="<?= $editOrganizationId ?>">
                <input type="hidden" name="owner" value="<?= e($section['owner']) ?>">
                <input type="hidden" name="document_id" value="<?= (int)$document['id'] ?>">
                <button class="btn btn-sm">بایگانی</button>
              </form>
            <?php endif; ?>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$section['documents']): ?><tr><td colspan="4" class="empty">مدرکی ثبت نشده است.</td></tr><?php endif; ?>
  </table>
  </div>
  <form method="post" enctype="multipart/form-data" class="form-section" style="margin-top:var(--sp-4);padding-top:var(--sp-4);border-top:1px solid var(--line)">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="profile_document_upload">
    <input type="hidden" name="id" value="<?= $editUserId ?>">
    <input type="hidden" name="organization_id" value="<?= $editOrganizationId ?>">
    <input type="hidden" name="owner" value="<?= e($section['owner']) ?>">
    <h3 class="subsection-title">بارگذاری مدرک جدید</h3>
    <div class="form-grid">
      <label>نوع مدرک
        <select name="document_type">
          <?php foreach ($section['types'] as $value => $label): ?>
            <option value="<?= e($value) ?>"><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>فایل <input type="file" name="document" accept=".jpg,.jpeg,.png,.webp,.pdf" required></label>
      <div class="field" style="align-self:end"><button class="btn btn-primary btn-sm">بارگذاری</button></div>
    </div>
  </form>
</div>
<?php endforeach; ?>
</section>


<section class="tab-panel" data-panel="remote-db" role="tabpanel">
<div class="card">
  <h2>اتصال به دیتابیس مشتری</h2>
  <?php if ($editRemoteDb === null): ?>
    <div class="flash flash-error">جدول‌های اتصال به دیتابیس هنوز ساخته نشده‌اند (مهاجرت 2026_10_06_remote_db_connections.sql).</div>
  <?php else: ?>
    <p class="hint">
      پیام‌هایی که این کاربر در جدولی از دیتابیس خودش ثبت می‌کند، از حساب او ارسال می‌شوند و وضعیت ارسال و تحویل در همان ردیف نوشته می‌شود.
      تنظیم کامل اتصال (مشخصات دیتابیس، جدول و ستون‌ها، تست اتصال) در صفحه‌ی <a href="/remote-db.php">اتصال به دیتابیس مشتری</a> است.
    </p>
    <?php if ($editRemoteDb): ?>
    <div class="table-wrap">
      <table>
        <tr><th>نام</th><th>دیتابیس</th><th>وضعیت</th><th>آخرین موفقیت</th><th>آخرین خطا</th><th></th></tr>
        <?php foreach ($editRemoteDb as $c): ?>
          <tr>
            <td><a href="/remote-db.php?id=<?= (int)$c['id'] ?>"><?= e((string)$c['name']) ?></a></td>
            <td class="ltr"><?= e(REMOTE_DB_DRIVERS[$c['driver']]['label'] ?? (string)$c['driver']) ?> · <?= e($c['host'] . ':' . $c['port'] . '/' . $c['database_name']) ?></td>
            <td><?php if (!(int)$c['enabled']): ?><span class="badge badge-closed">متوقف</span>
                <?php elseif ((int)$c['consecutive_failures'] > 0): ?><span class="badge badge-failed">خطا</span>
                <?php elseif ($c['last_success_at'] === null): ?><span class="badge badge-pending">در انتظار اولین اجرا</span>
                <?php else: ?><span class="badge badge-active">فعال</span><?php endif; ?></td>
            <td class="num"><?= $c['last_success_at'] ? jdate((string)$c['last_success_at']) : '—' ?></td>
            <td class="muted"><?= e(mb_strimwidth((string)($c['last_error'] ?? ''), 0, 80, '…')) ?></td>
            <td><a class="btn btn-sm" href="/remote-db.php?edit=<?= (int)$c['id'] ?>">ویرایش</a></td>
          </tr>
        <?php endforeach; ?>
      </table>
    </div>
    <?php else: ?>
      <p class="empty">برای این کاربر اتصالی تعریف نشده است.</p>
    <?php endif; ?>
    <div class="form-actions">
      <a class="btn btn-primary btn-sm" href="/remote-db.php?new=1&amp;user=<?= urlencode((string)$editUser['username']) ?>">تعریف اتصال جدید برای این کاربر</a>
    </div>
  <?php endif; ?>
</div>
</section>

<section class="tab-panel" data-panel="operator-prices" role="tabpanel">
<div class="card">
  <h2>تعرفه‌ی اختصاصی (عامل ارسال × اپراتور)</h2>
  <?php if (!$editPricesReady): ?>
    <div class="flash flash-error"><?= e(gateway_price_error_message('not_migrated')) ?></div>
  <?php elseif ($editPriceOwner !== (int)$editUser['id']): ?>
    <p class="hint">
      <?php if ($editPriceOwner === null): ?>
        این حساب زیرمجموعه‌ی یک نماینده است؛ قیمتش را تعرفه‌ای که نماینده تعیین کرده مشخص می‌کند و تعرفه‌ی اختصاصی برایش تعریف نمی‌شود.
      <?php else: ?>
        این حساب زیرسازمان است و با تعرفه‌ی سازمان والدش ارسال می‌کند.
        <a href="/users.php?edit=<?= (int)$editPriceOwner ?>">تعرفه‌ی اختصاصی سازمان والد</a>
      <?php endif; ?>
    </p>
  <?php else: ?>
    <p class="hint">
      قیمت هر بخش پیامک به ریال برای همین کاربر. هر خانه‌ای که پر شود دقیقاً با همان مبلغ حساب می‌شود.
      اگر این کاربر نماینده باشد، همین قیمت‌ها قیمت خرید اوست و نمی‌تواند به مشتریانش ارزان‌تر بفروشد؛ اختلاف قیمت مشتری با این قیمت سود اوست.
      سطر «پیش‌فرض همه‌ی درگاه‌ها» قیمت این کاربر برای هر درگاهی است که در آن خانه قیمت جدا ندارد.
      عدد خاکستری قیمت پیش‌فرض همین کاربر است (تعرفه‌ی عمومی) و تا تغییرش ندهید ذخیره نمی‌شود؛ خالی‌کردن یک خانه آن را به پیش‌فرض برمی‌گرداند.
      تعرفه‌ی عمومی در «تعرفه‌ی پیامک ← تعرفه‌ی درگاه‌ها» است.
      با دکمه‌ی ↓ مقدار ردیف بالا در همه‌ی درگاه‌های آن ستون نوشته می‌شود. پیش از ذخیره، اثر تغییر بر ارسال‌های ماه گذشته‌ی این حساب
      (و زیرمجموعه‌هایش) نشان داده می‌شود و می‌توانید آن را از همین حالا یا در زمانی دیگر اعمال کنید؛ هر تغییر اعمال‌شده با یک کلیک برمی‌گردد.
      <?php if ($editCustomerChildren): ?>زیرسازمان‌های این حساب هم با همین قیمت‌ها ارسال می‌کنند.<?php endif; ?>
    </p>
    <?php
      $matrixGateways = gateway_price_matrix_gateways();
      $matrixColumns = gateway_price_matrix_columns();
      $matrixValues = gateway_prices_current((int)$editUser['id']);
      $matrixDefaults = gateway_price_defaults((int)$editUser['id']);
      $matrixHidden = csrf_field() . '<input type="hidden" name="do" value="operator_prices_save"><input type="hidden" name="id" value="' . (int)$editUser['id'] . '"><input type="hidden" name="back" value="1">';
      $matrixSubmitLabel = price_changes_available() ? 'پیش‌نمایش اثر و ذخیره‌ی تعرفه‌ی اختصاصی' : 'ذخیره‌ی تعرفه‌ی اختصاصی';
      require __DIR__ . '/../app/views/price_matrix.php';
      $priceChangeSlot = (int)$editUser['id'];
      $priceChangeHidden = csrf_field() . '<input type="hidden" name="id" value="' . (int)$editUser['id'] . '"><input type="hidden" name="back" value="1">';
      require __DIR__ . '/../app/views/price_changes.php';
    ?>
  <?php endif; ?>
</div>
</section>

<section class="tab-panel" data-panel="delivery-billing" role="tabpanel">
<div class="card">
  <h2>ارسال بر اساس تحویل</h2>
  <?php if (!$editDeliveryReady): ?>
    <div class="flash flash-error"><?= e(delivery_billing_error_message('not_migrated')) ?></div>
  <?php else: ?>
    <p class="hint">
      وقتی فعال باشد، هزینه‌ی هر پیامکی که این کاربر از طریق درگاه ارسال می‌کند و گزارش نهایی آن «تحویل نشده»، «رد شده» یا «منقضی شده» است،
      به نسبت درصد زیر به کیف پولش برمی‌گردد. پیامی که گزارش نهایی ندارد (وضعیت نامشخص) برگشت داده نمی‌شود.
      درصدی ملاک است که هنگام <strong>ارسال</strong> پیام فعال بوده؛ تغییر یا غیرفعال‌کردن، پیام‌های در راه را تغییر نمی‌دهد.
      ارسال‌های مسیر قدیمی (API سامانه‌ی مرکزی) شامل این سرویس نمی‌شوند.
    </p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="delivery_billing_save">
      <input type="hidden" name="id" value="<?= (int)$editUser['id'] ?>">
      <input type="hidden" name="back" value="1">
      <div class="form-grid cols-2">
        <label class="check"><input type="checkbox" name="delivery_billing_enabled" value="1"<?= $editDeliveryPolicy['enabled'] ? ' checked' : '' ?>> ارسال بر اساس تحویل برای این کاربر فعال است</label>
        <label>درصد بازگشت هزینه‌ی پیام تحویل‌نشده
          <input type="text" name="refund_percent" class="ltr" inputmode="numeric" maxlength="3" value="<?= (int)$editDeliveryPolicy['refund_percent'] ?>" required>
          <span class="hint" style="display:block">عددی از ۱ تا ۱۰۰؛ ۱۰۰ یعنی کل هزینه برمی‌گردد.</span>
        </label>
      </div>
      <div class="form-actions"><button class="btn btn-primary btn-sm">ذخیره</button></div>
    </form>
    <div class="summary-grid" style="margin-top:14px">
      <div class="summary-item">
        <div class="summary-label">وضعیت</div>
        <div class="summary-value"><?= $editDeliveryPolicy['enabled']
            ? 'فعال از ' . e(jdate((string)$editDeliveryPolicy['enabled_since'])) . ' — ' . to_persian_digits((string)$editDeliveryPolicy['refund_percent']) . '٪'
            : 'غیرفعال' ?></div>
      </div>
      <div class="summary-item">
        <div class="summary-label">پیام‌های برگشت‌داده‌شده</div>
        <div class="summary-value num"><?= to_persian_digits(number_format($editDeliveryTotals['count'])) ?></div>
      </div>
      <div class="summary-item">
        <div class="summary-label">مجموع مبلغ برگشتی (ریال)</div>
        <div class="summary-value num"><?= to_persian_digits(number_format($editDeliveryTotals['amount'])) ?></div>
      </div>
    </div>
  <?php endif; ?>
</div>
<?php if ($editDeliveryReady && $editDeliveryPeriods): ?>
<div class="card">
  <h2>دوره‌های فعال بودن</h2>
  <div class="table-wrap">
    <table>
      <thead><tr><th>از</th><th>تا</th><th>درصد بازگشت</th></tr></thead>
      <tbody>
      <?php foreach ($editDeliveryPeriods as $period): ?>
        <tr>
          <td class="num"><?= e(jdate((string)$period['started_at'])) ?></td>
          <td class="num"><?= $period['ended_at'] !== null ? e(jdate((string)$period['ended_at'])) : 'اکنون' ?></td>
          <td class="num"><?= to_persian_digits((string)(int)$period['refund_percent']) ?>٪</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>
<?php if ($editDeliveryReady && $editDeliveryRefunds): ?>
<div class="card">
  <h2>آخرین بازگشت‌ها</h2>
  <div class="table-wrap">
    <table>
      <thead><tr><th>زمان</th><th>گیرنده</th><th>ارسال</th><th>وضعیت</th><th>هزینه (ریال)</th><th>بازگشت (ریال)</th></tr></thead>
      <tbody>
      <?php foreach ($editDeliveryRefunds as $refund): ?>
        <tr>
          <td class="num"><?= e(jdate($refund['created_at'])) ?></td>
          <td class="ltr"><?= e($refund['destination']) ?></td>
          <td><?php if ($refund['job_id'] !== null): ?><a href="/bulk-job.php?id=<?= (int)$refund['job_id'] ?>">انبوه #<?= to_persian_digits((string)$refund['job_id']) ?></a><?php elseif ($refund['source'] === 'bulk_item'): ?>انبوه (بایگانی‌شده)<?php else: ?>ارسال تکی / API<?php endif; ?></td>
          <td><?= e(delivery_refund_state_label($refund['delivery_status'])) ?></td>
          <td class="num"><?= to_persian_digits(number_format($refund['charged_amount'])) ?></td>
          <td class="num"><?= to_persian_digits(number_format($refund['refund_amount'])) ?> (<?= to_persian_digits((string)$refund['refund_percent']) ?>٪)</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>
</section>

<section class="tab-panel" data-panel="hierarchy" role="tabpanel">
<?php if (!customer_hierarchy_available()): ?>
  <div class="flash flash-error"><?= e(customer_error_message('not_migrated')) ?></div>
<?php else: ?>
<div class="card">
  <h2>نوع مشتری و نمایندگی</h2>
  <p class="hint">
    نماینده (سطح صفر) می‌تواند مشتری عادی، سازمانی و زیرنماینده بسازد؛ زیرنماینده فقط مشتری عادی و سازمانی؛ سازمان فقط زیرسازمان، و زیرسازمان زیرمجموعه ندارد.
    قیمت نماینده را در زبانه‌ی «تعرفه‌ی اختصاصی» تعیین کنید؛ نماینده برای مشتریانش تعرفه می‌سازد که از قیمت خودش کمتر نیست و اختلاف آن سود نماینده است.
  </p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="customer_save">
    <input type="hidden" name="id" value="<?= $editUser['id'] ?>">
    <input type="hidden" name="back" value="1">
    <div class="form-grid">
      <label>نوع مشتری
        <select name="customer_type">
          <?php foreach (CUSTOMER_TYPES as $typeKey => $typeLabel): ?>
            <option value="<?= e($typeKey) ?>"<?= $editCustomer['customer_type'] === $typeKey ? ' selected' : '' ?>><?= e($typeLabel) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>نام کاربری والد (خالی = سطح بالا)
        <input type="text" name="parent_username" class="ltr" value="<?= e((string)($editCustomerParent['username'] ?? '')) ?>">
      </label>
      <label>سقف زیرمجموعه
        <input type="text" name="max_subset_limit" class="ltr" inputmode="numeric" value="<?= (int)$editCustomer['max_subset_limit'] ?>">
        <span class="hint" style="display:block">استفاده‌شده: <?= to_persian_digits((string)customer_used_subset((int)$editUser['id'])) ?></span>
      </label>
      <label>تاریخ انقضا <?= jalali_date_select('expires_on', $editCustomer['expires_on'], yearsAhead: 5, yearsBack: 1, allowEmpty: true) ?>
        <span class="hint" style="display:block">برای «بدون انقضا» روز، ماه و سال را خالی بگذارید.</span>
      </label>
      <label class="check"><input type="checkbox" name="suspended" value="1"<?= $editCustomer['suspended'] ? ' checked' : '' ?>> حساب معلق است (امکان ورود ندارد)</label>
    </div>
    <div class="form-actions"><button class="btn btn-primary btn-sm">ذخیره</button></div>
  </form>
  <?php if ($editCustomerChildren): ?>
    <h3 style="margin-top:var(--sp-4)">زیرمجموعه‌ها (<?= to_persian_digits((string)count($editCustomerChildren)) ?>)</h3>
    <div class="table-wrap">
      <table>
        <thead><tr><th>نام کاربری</th><th>نام</th><th>نوع</th><th>اعتبار (ریال)</th><th>تعرفه</th></tr></thead>
        <tbody>
        <?php foreach ($editCustomerChildren as $childId => $child): ?>
          <?php $childAccount = customer_account((int)$childId); ?>
          <tr>
            <td class="ltr"><a href="/users.php?edit=<?= (int)$childId ?>"><?= e((string)$child['username']) ?></a></td>
            <td><?= e(trim($child['first_name'] . ' ' . $child['last_name'])) ?></td>
            <td><?= e(customer_type_label($childAccount, $editCustomer)) ?></td>
            <td class="num"><?= to_persian_digits(number_format((float)$child['credit'])) ?></td>
            <td><?= e(customer_tariff_label((int)$childId)) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="card">
  <h2>دسترسی منوها</h2>
  <p class="hint">نقش‌ها در صفحه‌ی <a href="/menu-roles.php">نقش‌های دسترسی منو</a> تعریف می‌شوند.<?= $editCustomer['parent_user_id'] !== null ? ' این حساب زیرمجموعه است و هرگز منویی بیش از والدش نمی‌بیند.' : '' ?></p>
  <?php
  $menuForm = [
      'user_id'   => (int)$editUser['id'],
      'access'    => $editMenuAccess,
      'roles'     => menu_roles_for(null),
      'grantable' => null,
      'effective' => $editMenuEffective,
      'hidden'    => ['do' => 'menu_save', 'id' => (int)$editUser['id'], 'back' => '1'],
  ];
  require __DIR__ . '/../app/views/menu_access_form.php';
  ?>
</div>
<?php endif; ?>
</section>
</div>
<?php else: ?>
<div class="tabs" data-tabs="users">
<nav class="tabs-nav" role="tablist" aria-label="مدیریت حساب‌ها">
  <button type="button" role="tab" data-tab="list">حساب‌ها<span class="tab-count">(<?= to_persian_digits((string)count($panelUsers)) ?>)</span></button>
  <button type="button" role="tab" data-tab="create">ساخت حساب تازه</button>
  <button type="button" role="tab" data-tab="grant">دسترسی به حساب موجود</button>
</nav>

<section class="tab-panel" data-panel="list" role="tabpanel">
<div class="card">
  <h2>حساب‌های دارای دسترسی داتیس رایان گستر ایرانیان</h2>
  <form method="post" onsubmit="return confirm('ورود دومرحله‌ای با پیامک برای همه‌ی کاربران فعال شود؟')" style="margin-bottom:14px">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="enable_2fa_all">
    <button class="btn btn-sm">فعال‌سازی ورود دومرحله‌ای برای همه</button>
  </form>
  <?php if (vip_available()): ?>
  <nav class="vip-filter" aria-label="نمایش مشتریان">
    <?php if ($vipOnly): ?>
      <a class="btn btn-sm btn-ghost" href="/users.php">همه‌ی حساب‌ها (<?= to_persian_digits((string)count($panelUsers)) ?>)</a>
      <span class="btn btn-sm btn-primary" aria-current="page">★ مشتریان ویژه (<?= to_persian_digits((string)$vipCount) ?>)</span>
    <?php else: ?>
      <span class="btn btn-sm btn-primary" aria-current="page">همه‌ی حساب‌ها (<?= to_persian_digits((string)count($panelUsers)) ?>)</span>
      <a class="btn btn-sm btn-ghost" href="/users.php?vip=1">★ مشتریان ویژه (<?= to_persian_digits((string)$vipCount) ?>)</a>
    <?php endif; ?>
  </nav>
  <?php endif; ?>
  <div class="table-wrap">
  <table>
    <tr><th>نام کاربری</th><th>نام</th><th>نقش</th><th>نوع حساب</th><th>نوع مشتری</th><th>خط</th><th>اعتبار (ریال)</th><th>ارسال‌شده</th><th>۲مرحله‌ای</th><th>وضعیت</th><th></th></tr>
    <?php if (!$vipOnly): // the system account (app/SystemAccount.php): shown here, managed on its own page ?>
      <tr>
        <td><?= e(SYSTEM_ACCOUNT_USERNAME) ?></td>
        <td><?= e(SYSTEM_ACCOUNT_NAME) ?></td>
        <td><span class="badge badge-user">سامانه</span></td>
        <td>—</td><td>—</td>
        <td class="msisdn"><?= e(system_account_line() ?? '—') ?></td>
        <td class="num"><?= to_persian_digits(number_format(wallet_balance(SYSTEM_ACCOUNT_ID)['available'])) ?></td>
        <td class="num">—</td><td>—</td>
        <td><span class="badge badge-ok">فعال</span></td>
        <td class="row-actions">
          <a class="icon-act" href="/admin/system-account" data-tip="اعتبار و خط ارسال" aria-label="اعتبار و خط ارسال <?= e(SYSTEM_ACCOUNT_NAME) ?>"><?= panel_icon('wallet') ?></a>
          <a class="icon-act" href="/reports.php?user_id=<?= e(SYSTEM_ACCOUNT_USERNAME) ?>" data-tip="پیام‌های ارسالی" aria-label="پیام‌های ارسالی <?= e(SYSTEM_ACCOUNT_NAME) ?>"><?= panel_icon('send') ?></a>
        </td>
      </tr>
    <?php endif; ?>
    <?php foreach ($listedUsers as $u): ?>
      <tr<?= (int)$u['is_vip'] === 1 ? ' class="row-vip"' : '' ?>>
        <td><?= e($u['username']) ?><?= (int)$u['is_vip'] === 1 ? ' ' . vip_badge() : '' ?></td>
        <td><?= e(trim($u['first_name'] . ' ' . $u['last_name'])) ?></td>
        <td><span class="badge badge-<?= $u['is_admin'] ? 'admin' : 'user' ?>"><?= $u['is_admin'] ? 'مدیر' : 'کاربر' ?></span></td>
        <td>
          <?php if ($u['account_type'] === null): ?>
            <span class="badge badge-off" title="این کاربر عضو هیچ سازمانی نیست">بدون سازمان</span>
          <?php else: ?>
            <span class="badge badge-<?= $u['account_type'] === 'legal' ? 'admin' : 'user' ?>"><?= e(profile_account_type_label($u['account_type'])) ?></span>
          <?php endif; ?>
        </td>
        <td><?= e($u['customer_label']) ?><?php if ($u['customer_parent'] !== null): ?> <span class="hint ltr">← <?= e($u['customer_parent']) ?></span><?php endif; ?></td>
        <td class="msisdn"><?= e(user_legacy_originator(['originator' => (string)$u['originator']]) ?? '—') ?></td>
        <td class="num"><?= to_persian_digits(number_format((float)$u['credit'])) ?></td>
        <td class="num"><?= to_persian_digits(number_format((int)$u['sent_count'])) ?></td>
        <td><span class="badge badge-<?= $u['twofa_enabled'] ? 'ok' : 'off' ?>"><?= $u['twofa_enabled'] ? 'فعال' : 'غیرفعال' ?></span></td>
        <td><span class="badge badge-<?= $u['status']['badge'] ?>"<?= $u['status']['hint'] !== '' ? ' title="' . e($u['status']['hint']) . '"' : '' ?>><?= e($u['status']['label']) ?></span></td>
        <td class="row-actions">
          <?php if (!$u['panel_access']): ?>
          <?php if (!$u['deleted']): ?>
          <form method="post" onsubmit="return confirm('حساب <?= e($u['username']) ?> دوباره فعال شود؟')">
            <?= csrf_field() ?>
            <input type="hidden" name="do" value="restore_access">
            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <button class="icon-act icon-act-primary" data-tip="فعال‌سازی دوباره" aria-label="فعال‌سازی دوباره <?= e($u['username']) ?>"><?= panel_icon('restore') ?></button>
          </form>
          <?php endif; ?>
          <?php else: ?>
          <a class="icon-act" href="/users.php?edit=<?= $u['id'] ?>" data-tip="ویرایش" aria-label="ویرایش <?= e($u['username']) ?>"><?= panel_icon('edit') ?></a>
          <a class="icon-act" href="/financial-log.php?user_id=<?= (int)$u['id'] ?>" data-tip="شارژ اعتبار" aria-label="شارژ اعتبار <?= e($u['username']) ?>"><?= panel_icon('wallet') ?></a>
          <?php $locked = array_intersect_key($limitsReached, array_flip(login_limit_buckets((int)$u['id'], (string)$u['username']))) !== []; ?>
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="do" value="login_limits_reset">
            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <button class="icon-act<?= $locked ? ' icon-act-danger' : '' ?>" data-tip="<?= $locked ? 'ورود قفل است — رفع قفل' : 'ریست محدودیت ورود' ?>" aria-label="ریست محدودیت ورود <?= e($u['username']) ?>"><?= panel_icon($locked ? 'lock' : 'unlock') ?></button>
          </form>
          <?php if (impersonation_target_refusal($u, (int)$me['id']) === null): ?>
            <a class="icon-act icon-act-primary" href="/impersonate.php?target=<?= (int)$u['id'] ?>&amp;from=list" data-tip="ورود به پنل مشتری" aria-label="ورود به پنل مشتری <?= e($u['username']) ?>"><?= panel_icon('login') ?></a>
          <?php endif; ?>
          <?php if ((int)$u['id'] !== (int)$me['id']): ?>
          <form method="post" onsubmit="return confirm('دسترسی داتیس رایان گستر ایرانیان برای <?= e($u['username']) ?> لغو شود؟')">
            <?= csrf_field() ?>
            <input type="hidden" name="do" value="revoke">
            <input type="hidden" name="id" value="<?= $u['id'] ?>">
            <button class="icon-act icon-act-danger" data-tip="لغو دسترسی" aria-label="لغو دسترسی <?= e($u['username']) ?>"><?= panel_icon('ban') ?></button>
          </form>
          <?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$panelUsers): ?><tr><td colspan="11" class="empty">هنوز حسابی وجود ندارد — از تب «ساخت حساب تازه» یا «دسترسی به حساب موجود» شروع کنید.</td></tr>
    <?php elseif (!$listedUsers): ?><tr><td colspan="11" class="empty">هنوز هیچ کاربری «مشتری ویژه» نشده است — از صفحه‌ی ویرایش هر کاربر تیک «مشتری ویژه» را بزنید.</td></tr><?php endif; ?>
  </table>
  </div>
</div>
</section>

<section class="tab-panel" data-panel="create" role="tabpanel">
<div class="card">
  <div class="card-head">
    <div>
      <h2>ساخت حساب تازه</h2>
      <p class="hint">همه‌ی مشخصات مشتری همین‌جا گرفته می‌شود: نوع حساب را «حقیقی» یا «حقوقی» انتخاب کنید؛ برای حساب حقوقی مشخصات شرکت هم نمایش داده می‌شود. پس از ساخت، دسترسی داتیس رایان گستر ایرانیان خودکار فعال می‌شود. کد کاربری (code) خودکار و یکتا تولید می‌شود.</p>
    </div>
  </div>
  <?php if (!$domains): ?>
    <div class="flash flash-error">هیچ دامنه‌ای (Domain) در سامانه‌ی مرکزی پیدا نشد — ساخت حساب تازه بدون دامنه ممکن نیست. یک دامنه باید ابتدا در سامانه‌ی مرکزی ساخته شود.</div>
  <?php else: ?>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="create_account">
    <?php
    $idf = ['mode' => 'create', 'account_type' => 'individual', 'user' => [], 'org' => [], 'address' => [], 'id' => 'new_account'];
    require __DIR__ . '/../app/views/customer_identity_fields.php';
    ?>
    <div class="form-section">
      <h3 class="subsection-title">اطلاعات ورود</h3>
      <div class="form-grid cols-4">
        <label>نام کاربری <span class="req">*</span> <input type="text" name="username" class="ltr" autocomplete="off" required></label>
        <label>رمز عبور <span class="req">*</span> <input type="password" name="password" autocomplete="new-password" required<?= password_policy_input_attrs('', 'username') ?>>
          <?= password_policy_hint_html() ?></label>
      </div>
    </div>
    <div class="form-section">
      <h3 class="subsection-title">تنظیمات حساب</h3>
      <div class="form-grid cols-4">
        <label>دامنه (Domain) <span class="req">*</span>
          <select name="domain_id" required>
            <?php foreach ($domains as $d): ?><option value="<?= $d['id'] ?>"><?= e($d['name']) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label>سقف ارسال روزانه <input type="number" name="daily_limit" value="1000" min="1"></label>
        <?php if (vip_available()): ?>
        <label class="check vip-check"><input type="checkbox" name="is_vip" value="1"> مشتری ویژه <span class="hint">(فقط برای مدیران دیده می‌شود)</span></label>
        <?php endif; ?>
      </div>
    </div>
    <div class="form-actions"><button class="btn btn-primary">ساخت حساب</button></div>
  </form>
  <?php endif; ?>
</div>
</section>

<section class="tab-panel" data-panel="grant" role="tabpanel">
<div class="card">
  <h2>دادن دسترسی به یک حساب موجود</h2>
  <form method="post" class="toolbar">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="grant">
    <label>نام کاربری <input type="text" name="username" required placeholder="نام کاربری موجود"></label>
    <button class="btn btn-primary">دادن دسترسی</button>
  </form>
  <p class="hint">اگر حساب از قبل در سامانه‌ی مرکزی وجود دارد (مثلاً از طریق ابزارهای دیگر ساخته شده)، به‌جای ساخت دوباره، فقط دسترسی داتیس رایان گستر ایرانیان را برایش فعال کنید.</p>
</div>
</section>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
