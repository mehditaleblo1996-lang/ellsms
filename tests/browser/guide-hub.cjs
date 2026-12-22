/* Read-only public guide smoke test. Run with ELLSMS_GUIDE_URL for a deployed test/staging instance. */
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

(async () => {
  const url = process.env.ELLSMS_GUIDE_URL || 'http://127.0.0.1:8080/guide.php';
  const launch = process.env.CHROMIUM_EXECUTABLE ? { executablePath: process.env.CHROMIUM_EXECUTABLE } : {};
  const browser = await chromium.launch(launch);
  try {
    for (const width of [390, 768, 1080, 1440]) {
      const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.goto(url, { waitUntil: 'domcontentloaded' });
      await page.evaluate(() => document.fonts.ready);
      const all = await page.locator('.guide-item[data-guide-category]').count();
      assert(all >= 23, 'All original articles must remain available');
      assert.equal(await page.locator('.guide-links a').count(), 0, 'Guests never see authenticated-only action links');
      const count = () => page.locator('.guide-item:not([hidden])').count();
      for (const [group, expected] of [['start', 3], ['send', 8], ['advanced', 4], ['reports', 3], ['api', 1], ['support', 4]]) {
        await page.locator('.guide-sidebar [data-guide-group="' + group + '"]').click();
        assert.equal(await count(), expected, group);
      }
      await page.locator('.guide-sidebar [data-guide-group=all]').click();
      assert.equal(await count(), all);
      await page.locator('.guide-journey-step[href="#guide-profile-kyc"]').click();
      assert.equal(await page.locator('#guide-profile-kyc').getAttribute('open'), '');
      await page.locator('#guideSearch').fill('احراز هويت');
      assert(await page.locator('#guide-profile-kyc').isVisible(), 'Arabic/Persian normalization failed');
      await page.locator('#guideSearch').fill('لغو11');
      assert(await page.locator('#guide-optout-suffix').isVisible(), 'Digit normalization failed');
      await page.locator('#guideSearch').fill('zz-no-match-9901');
      assert.equal(await count(), 0);
      assert(await page.locator('#guideEmpty').isVisible());
      await page.locator('#guideReset').click();
      assert.equal(await count(), all);
      const deepLink = new URL(url); deepLink.hash = 'guide-ai-secretary';
      await page.goto(deepLink.href, { waitUntil: 'domcontentloaded' });
      assert.equal(await page.locator('#guide-ai-secretary').getAttribute('open'), '');
      assert.equal(await page.locator('.guide-art-trace').evaluate(s => s.getAnimations({subtree:true}).length), 0);
      assert.equal(await page.locator('.guide-shell').evaluate(el => el.scrollWidth > el.clientWidth + 1), false);
      assert.deepEqual(errors, []);
      await page.close();
      console.log('guide smoke passed at ' + width + 'px');
    }
  } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
