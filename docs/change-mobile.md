# Changing an account's mobile number and e-mail («تغییر شماره موبایل»)

An account's mobile is where its sign-in codes (two-step sign-in) go, and its low-credit and subscription
alerts unless «موبایل اعلان» is set. A platform admin's number also gets new sign-up notices when
`registration_admin_mobiles` is empty. Sign-in is by username, and messages, credit and organizations hang on
the user id, so changing the number affects none of them.

Code: `app/MobileChange.php`; the write itself is `backend_update_user_mobile()` (`app/Backend/identity.php`).
No migration, environment variable, cron job or API route.

## Switching it on for users

«تنظیمات» ← «تغییر شماره موبایل» (`/settings.php#mobile-change`): one switch for the whole platform, setting
`mobile_change_enabled`, **off by default**, audited as `settings.mobile_change_update`. While it is off,
«حساب کاربری» shows a note to contact support instead of the form, for admins too, and a code already sent is
refused. A platform admin can still change any number, their own included, on `/users.php`.

## By the user — «حساب کاربری» ← «امنیت» (`/profile.php#security`)

The same for customers and admins:

1. The new number, typed twice. Iranian mobiles only (`0912…`, `98912…`, `+98912…`, Persian digits).
2. A 6-digit code is texted to the **current** number. It names the new number and is valid for 3 minutes.
3. With the right code the new number is saved at once.

The new number is not checked by SMS; typing it twice is the guard against a typo. If it is wrong anyway, an
admin corrects it as below.

| Rule | Value |
|---|---|
| Between two codes | 60 seconds |
| Codes asked for | the `twofa_resend_*` limit of «تنظیمات» (5 an hour), counted separately from sign-in |
| Wrong codes | 5 per request, and the `twofa_verify_*` limit (10 in 15 minutes) across requests |
| No valid current number | refused; an admin sets the number |
| Reseller / parent support session | blocked (`account.mobile`, [admin-impersonation.md](admin-impersonation.md)) |

The waiting request is kept in the user's session only. The SMS is sent and paid for by the system account
([system-account.md](system-account.md)), and is sent even when that account has no credit.

## By a platform admin — «کاربران» ← the user (`/users.php?edit=<id>`)

The pencil beside **«موبایل»** and **«ایمیل»** in the profile card opens a small form over the page and saves in
place, without reloading it (POST `do=mobile` / `do=email` with `value`; `ajax=1` answers JSON). Saved at once,
**without a code**, for any account including the admin's own. This is the way out for someone who lost their
SIM card. An e-mail address the central platform already has for another account is refused if its `email`
column is unique. Users cannot change their e-mail themselves.

## Both

- Sign-in codes already sent to the previous number stop working.
- **Who changed it** is recorded with the old and new value, in `ellsms_audit_log` and in «لاگ فعالیت‌ها»
  (`/logs.php`: who, IP, time; `before` and `after` under «جزئیات درخواست»): `mobile.change` (user),
  `user.mobile_change` and `user.email_change` (admin). Filter by «نوع رویداد» to list them.
- Two accounts may have the same number, as before.
- `user_` belongs to the central platform: anything else that reads `user_.mobile` sees the new number too, and
  the panel's database user needs `UPDATE` on it and on `email` (it already updates `password` and `currentcredit` there).
- In «گزارش ارسال» ← «پیامک‌های سامانه», the customer filter matches by the **current** number, so codes and
  alerts sent to the previous number are found there only without the filter.

## Tests

`tests/Integration/MobileChangeTest.php`, `MobileChangeHttpTest.php`, and
`SharedOtpTest::testAMobileChangeCodeGoesToTheCurrentNumberAndSavesTheNewOne` (the real SMS).
