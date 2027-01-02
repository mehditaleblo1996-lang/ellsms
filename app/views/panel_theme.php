<?php
/**
 * Shared by the panel's two chromes (header.php, reseller_header.php): the light / dark / system theme
 * and the command palette's opener. The choices live in this browser only (localStorage) and are
 * applied by an inline script in <head>, before anything is painted, so a page never flashes in the
 * wrong theme or with a sidebar that was folded away.
 */

/** <head>: the dark stylesheet (screen only — paper is always light) and the early script. */
function panel_theme_head(bool $inMobileApp = false): string
{
    if ($inMobileApp) return ''; // the Android app has its own, light, look around the page
    return '<link rel="stylesheet" href="' . e(asset_url('/assets/css/panel-dark.css')) . '" media="screen">' . "\n"
        . '<script>(function(d){try{var t=localStorage.getItem("ellsms.theme");'
        . 'if(t==="system")t=matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light";'
        . 'if(t==="dark")d.dataset.theme="dark";'
        . 'if(localStorage.getItem("ellsms.navCollapsed")==="1")d.classList.add("nav-collapsed");'
        . '}catch(e){}})(document.documentElement)</script>' . "\n"
        . '<script src="' . e(asset_url('/assets/js/panel-tools.js')) . '" defer></script>' . "\n";
}

/** Topbar: opens the command palette. Shown by panel-tools.js, which builds the palette. */
function panel_search_button(): string
{
    return '<button type="button" class="palette-open" id="paletteOpen" aria-haspopup="dialog" aria-keyshortcuts="Control+K" title="جست‌وجوی سریع (Ctrl+K)" aria-label="جست‌وجوی سریع" hidden>'
        . panel_icon('search') . '<span>رفتن به صفحه یا جست‌وجو…</span><kbd dir="ltr">Ctrl K</kbd></button>';
}

/** Topbar: one click between light and dark. */
function panel_theme_button(): string
{
    return '<button type="button" class="icon-button" id="themeToggle" title="حالت تیره / روشن" aria-label="حالت تیره / روشن" hidden>'
        . '<span class="when-light">' . panel_icon('moon') . '</span><span class="when-dark">' . panel_icon('sun') . '</span></button>';
}

/** Account menu: روشن / تیره / خودکار. */
function panel_theme_switch(): string
{
    $html = '<div class="theme-switch" id="themeSwitch" role="group" aria-label="ظاهر پنل" hidden>';
    foreach (['light' => ['روشن', 'sun'], 'dark' => ['تیره', 'moon'], 'system' => ['خودکار', 'monitor']] as $value => [$label, $icon]) {
        $html .= '<button type="button" data-theme-choice="' . $value . '" aria-pressed="false">' . panel_icon($icon) . '<span>' . $label . '</span></button>';
    }
    return $html . '</div>';
}
