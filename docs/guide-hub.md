# Guide hub (`/guide.php`)

The guide keeps its existing 23 built-in articles, IDs, detailed Persian instructions,
active admin-managed articles (`ellsms_guide_articles`), and the action-link permission
check. Guest visitors get the existing public header/footer; a signed-in visitor gets
the existing panel header/footer and only then sees each article's panel links.
`guide-admin.php` and the database schema have not changed.

## Design and behavior

- The landing-style hero uses the approved conceptual illustration (cropped from the
  approved design; no screenshot UI text is embedded). The two locally hosted WebP
  versions are 480 and 772 pixels wide. The SVG path follows the three original light
  markers, and the light effect runs only when the art is visible; it stops when the
  document is hidden or the OS requests reduced motion. The static visual is complete
  without JavaScript.
- The four onboarding cards point to authenticated/guest-readable guide articles, not
  actions that create accounts or send SMS. The six categories group all existing
  articles, with a seventh category for active custom articles when present.
- Category links filter the article list; the overview is hidden while filtering. The
  in-page search matches all words in titles, summaries and article instructions,
  normalizes Arabic/Persian ي/ی and ك/ک and numerals, and has a visible clear button,
  result count and empty state. A single hit opens automatically.
- Original deep links such as `/guide.php#guide-ai-secretary`, all original IDs and
  authenticated article links are preserved. A deep link resets the filter, opens
  the correct article, and scrolls it into view. Search never posts or stores user data.
- The user guide uses only a page-specific stylesheet and script; no global or
  sign-in font/UX changes are required.

## Verification

Syntax:

```sh
php -l public/guide.php
php -l app/views/public_header.php
node --check public/assets/js/guide.js
```

Public browser smoke test (requires Playwright and a test/staging web server):

```sh
ELLSMS_GUIDE_URL=http://127.0.0.1:8080/guide.php node tests/browser/guide-hub.cjs
```

The implementation was also exercised using the actual guest and authenticated PHP
templates against an isolated fixture with an escaped custom article, no live
credentials or application state. All 23 built-in articles and the fixture article
remain available; authenticated links shown only under an authenticated fixture.
No production API or SMS calls are involved.
