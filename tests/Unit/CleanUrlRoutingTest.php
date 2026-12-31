<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class CleanUrlRoutingTest extends TestCase
{
    private string $config;

    protected function setUp(): void
    {
        $path = dirname(__DIR__, 2) . '/docker/apache-clean-urls.conf';
        self::assertFileExists($path);
        $this->config = (string)file_get_contents($path);
    }

    public function testCriticalCompatibilityContractsRemainPresent(): void
    {
        self::assertStringContainsString('RewriteRule ^health/ready/?$ health-ready.php [L]', $this->config);
        self::assertStringContainsString('RewriteRule ^health/?$ health.php [L]', $this->config);
        self::assertStringContainsString('RewriteRule ^api/v1(/.*)?$ api/index.php [QSA,L]', $this->config);
        self::assertStringNotContainsString('url_send.html$ /', $this->config);
    }

    public function testLegacyRedirectsAreLimitedToGetAndHead(): void
    {
        self::assertStringContainsString('RewriteCond %{REQUEST_METHOD} ^(?:GET|HEAD)$', $this->config);
        self::assertStringContainsString('THE_REQUEST', $this->config);
        self::assertStringNotContainsString('RewriteCond %{REQUEST_METHOD} ^(?:POST', $this->config);
    }

    public function testCriticalCleanRoutesRewriteToExistingEntrypoints(): void
    {
        $routes = [
            'RewriteRule ^$ landing.php [QSA,L]',
            'RewriteRule ^dashboard/?$ index.php [QSA,L]',
            'RewriteRule ^login/?$ login.php [QSA,L]',
            'RewriteRule ^register/?$ register.php [QSA,L]',
            'RewriteRule ^messages/new/?$ new-send.php [QSA,L]',
            'RewriteRule ^messages/reports/?$ reports.php [QSA,L]',
            'RewriteRule ^contacts/?$ contacts.php [QSA,L]',
            'RewriteRule ^billing/?$ billing.php [QSA,L]',
            'RewriteRule ^developers/api-keys/?$ api-keys.php [QSA,L]',
            'RewriteRule ^admin/users/?$ users.php [QSA,L]',
            'RewriteRule ^admin/registrations/?$ registration-requests.php [QSA,L]',
            'RewriteRule ^admin/settings/?$ settings.php [QSA,L]',
            'RewriteRule ^payments/zarinpal/callback/?$ zarinpal-callback.php [QSA,L]',
            'RewriteRule ^payments/sep/callback/?$ sep-callback.php [QSA,L]',
            'RewriteRule ^mo/?$ mo.php [QSA,L]',
            'RewriteRule ^(?:delivery|dlr)/?$ delivery.php [QSA,L]',
        ];

        foreach ($routes as $route) {
            self::assertStringContainsString($route, $this->config, $route);
        }
    }

    public function testEveryRootPhpPageIsCoveredOrExplicitlyStable(): void
    {
        $publicDir = dirname(__DIR__, 2) . '/public';
        $files = glob($publicDir . '/*.php') ?: [];

        $stable = [
            'health.php',
            'health-ready.php',
            'zarinpal-callback.php',
            'sep-callback.php',
            // Same-site hop that auto-posts the buyer to Saman. Not a public canonical page.
            'sep-redirect.php',
            // Internal POST-only command endpoint. It immediately redirects back to a clean user URL
            // and is deliberately not given a public canonical GET route.
            'send-queue.php',
            'import-cancel.php',
            // POST-only JSON endpoint behind the send composer's live cost (app/LiveCostEstimate.php);
            // fetched by script, never navigated to.
            'send-estimate.php',
            // Pure implementation file for reports.php's own stable route (`require`d directly, no
            // wrapping) -- reports.php already owns the canonical /messages/reports URL.
            'reports-v2.php',
            // Telegram POSTs updates to the URL registered with setWebhook; it is not a page and is
            // never linked, so it keeps its one stable address.
            'telegram-webhook.php',
            // Apache's ErrorDocument target (docs/error-pages.md): never linked, shown at the failing URL.
            'error.php',
        ];

        $missing = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $stable, true)) {
                continue;
            }
            if (!str_contains($this->config, $name . ' [QSA,L]')) {
                $missing[] = $name;
            }
        }

        self::assertSame([], $missing, 'Root public PHP files missing a clean URL rewrite: ' . implode(', ', $missing));
    }

    /**
     * A clean route alone is not enough: the menu and many redirect() calls still use the .php URL,
     * so a page also needs the GET/HEAD 301 to its clean URL (this file) and the same mapping in the
     * Location-header rewrite of app/Support/AuditPrepend.php, or it stays on its .php address.
     */
    public function testEveryRoutedPageRedirectsItsPhpUrlAndItsLocationHeaders(): void
    {
        $prepend = (string)file_get_contents(dirname(__DIR__, 2) . '/app/Support/AuditPrepend.php');
        $exempt = [
            'health.php', 'health-ready.php', 'zarinpal-callback.php', 'sep-callback.php', 'sep-redirect.php', 'send-queue.php', 'import-cancel.php', 'send-estimate.php',
            'reports-v2.php', 'telegram-webhook.php',
            // SMS provider push callbacks (/mo, /delivery): called by the provider, never linked.
            'mo.php', 'delivery.php',
            // The Prometheus scrape endpoint: scraped at /metrics, never linked as metrics.php.
            'metrics.php',
            // The Android app's one-time web-view hand-off: opened only at /mobile/sso by the app.
            'mobile-sso.php',
            // The app's hop to the payment gateway: opened only at /mobile/pay by the app's web view.
            'mobile-pay.php',
            // Apache's ErrorDocument target: shown at the failing URL, never linked.
            'error.php',
        ];

        $missing = [];
        foreach (glob(dirname(__DIR__, 2) . '/public/*.php') ?: [] as $file) {
            $name = basename($file);
            if (in_array($name, $exempt, true)) {
                continue;
            }
            $base = substr($name, 0, -4);
            if (!str_contains($this->config, 'RewriteRule ^' . $base . '\\.php$ ')) {
                $missing[] = $name . ' (no 301 redirect)';
            }
            if (!str_contains($prepend, "'/" . $name . "' =>")) {
                $missing[] = $name . ' (not in the AuditPrepend Location map)';
            }
        }

        self::assertSame([], $missing, 'Pages left on their .php address: ' . implode(', ', $missing));
    }

    public function testSensitiveProviderCallbackIsNotCanonicallyRedirected(): void
    {
        self::assertStringNotContainsString('THE_REQUEST} \\s/+zarinpal-callback\\.php', $this->config);
        self::assertStringNotContainsString('THE_REQUEST} \\s/+sep-callback\\.php', $this->config);
        self::assertStringContainsString('RewriteRule ^payments/zarinpal/callback/?$ zarinpal-callback.php [QSA,L]', $this->config);
        self::assertStringContainsString('RewriteRule ^payments/sep/callback/?$ sep-callback.php [QSA,L]', $this->config);
    }
}
