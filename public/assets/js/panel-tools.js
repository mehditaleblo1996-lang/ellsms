/*
 * Panel tools shared by every panel page: the theme (light / dark / system), the command palette
 * (Ctrl+K or «/») and the dashboard chart's 7 / 30 day switch. Everything is local: the palette lists
 * the links already in this page's menu, so it never offers a page the account may not open.
 */
(function () {
  'use strict';
  var root = document.documentElement;
  var THEME = 'ellsms.theme';
  function read(key) { try { return localStorage.getItem(key); } catch (_) { return null; } }
  function write(key, value) { try { localStorage.setItem(key, value); } catch (_) {} }

  /* ---- Theme ---- */
  var systemDark = window.matchMedia('(prefers-color-scheme: dark)');
  var toggle = document.getElementById('themeToggle');
  var choices = document.getElementById('themeSwitch');
  function applyTheme() {
    var choice = read(THEME) || 'light';
    if (choice === 'dark' || (choice === 'system' && systemDark.matches)) root.dataset.theme = 'dark';
    else delete root.dataset.theme;
    if (choices) choices.querySelectorAll('[data-theme-choice]').forEach(function (button) {
      button.setAttribute('aria-pressed', String(button.dataset.themeChoice === choice));
    });
  }
  function setTheme(choice) { write(THEME, choice); applyTheme(); }
  function flipTheme() { setTheme(root.dataset.theme === 'dark' ? 'light' : 'dark'); }
  if (toggle) { toggle.hidden = false; toggle.addEventListener('click', flipTheme); }
  if (choices) {
    choices.hidden = false;
    choices.addEventListener('click', function (event) {
      var button = event.target.closest('[data-theme-choice]');
      if (button) setTheme(button.dataset.themeChoice);
    });
  }
  systemDark.addEventListener('change', applyTheme);
  window.addEventListener('storage', function (event) { if (event.key === THEME) applyTheme(); });
  applyTheme();

  /* ---- Dashboard chart: 7 / 30 days without leaving the page (plain links without script) ---- */
  document.addEventListener('click', function (event) {
    var link = event.target.closest('[data-dash-days]');
    if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.button) return;
    var box = link.closest('[data-dash-insight]');
    if (!box || box.getAttribute('aria-busy') === 'true') { event.preventDefault(); return; }
    event.preventDefault();
    box.setAttribute('aria-busy', 'true');
    var days = link.dataset.dashDays;
    fetch('/index.php?_part=chart&days=' + days, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (response) {
        if (!response.ok || response.headers.get('X-Lazy-Part') !== 'chart') throw new Error('not the part');
        return response.text();
      })
      .then(function (html) {
        var holder = document.createElement('div');
        holder.innerHTML = html;
        var fresh = holder.querySelector('[data-dash-insight]');
        if (!fresh) throw new Error('not the part');
        box.replaceWith(fresh);
        // The page's own refresh (while a bulk job is sending) then keeps the chosen range.
        history.replaceState(null, '', location.pathname + '?days=' + days);
        var active = fresh.querySelector('[data-dash-days="' + days + '"]');
        if (active) active.focus({ preventScroll: true });
      })
      .catch(function () { location.href = link.href; });
  });

  /* ---- Command palette ---- */
  var opener = document.getElementById('paletteOpen');
  var nav = document.getElementById('panelNav');
  if (!opener || !nav || !window.HTMLDialogElement) return;
  var ICONS = {
    search: '<circle cx="10.5" cy="10.5" r="7.5"/><path d="m16 16 5 5"/>',
    close: '<path d="m6 6 12 12M6 18 18 6"/>',
    bookmark: '<path d="M6 3h12v18l-6-4-6 4V3Z"/>',
    theme: '<path d="M20 14.5A8.5 8.5 0 0 1 9.5 4 8.5 8.5 0 1 0 20 14.5Z"/>',
    menu: '<path d="M4 7h16M4 12h16M4 17h16"/>',
  };
  function svg(name) {
    return '<svg class="ui-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICONS[name] + '</svg>';
  }
  function latin(value) {
    return value.replace(/[۰-۹]/g, function (d) { return d.charCodeAt(0) - 1776; }).replace(/[٠-٩]/g, function (d) { return d.charCodeAt(0) - 1632; });
  }
  // Persian/Arabic forms of ی and ک, digits, and optional spaces should find the same item.
  function normalize(value) {
    return latin(value.toLocaleLowerCase('fa')).replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/آ/g, 'ا').replace(/[\s\u200c\u200f]+/g, '');
  }

  var pages = [];
  nav.querySelectorAll('.nav-group').forEach(function (group) {
    var label = group.querySelector('.nav-label > span:not(.nav-group-icon)').textContent.trim();
    group.querySelectorAll('a.nav-item').forEach(function (link) {
      var text = link.querySelector('.nav-text').textContent.trim();
      pages.push({ group: 'صفحه‌ها', text: text, note: label, icon: link.querySelector('.nav-icon').innerHTML, href: link.getAttribute('href'), key: normalize(text), groupKey: normalize(label) });
    });
  });
  var reports = pages.find(function (page) { return page.href === '/reports.php'; });
  function action(text, icon, run, words) {
    return { group: 'کارها', text: text, icon: svg(icon), run: run, key: normalize(text + ' ' + (words || '')), groupKey: '' };
  }
  function actions() {
    var list = [action(root.dataset.theme === 'dark' ? 'روشن کردن ظاهر پنل' : 'تیره کردن ظاهر پنل', 'theme', flipTheme, 'تم حالت شب dark light theme')];
    if (window.matchMedia('(min-width: 1101px)').matches) {
      list.push(action(root.classList.contains('nav-collapsed') ? 'نمایش منوی کناری' : 'پنهان کردن منوی کناری', 'menu', function () { document.getElementById('menuToggle').click(); }, 'sidebar'));
    }
    return list;
  }
  function bookmarks() {
    var topbar = document.querySelector('.topbar');
    var list;
    try { list = JSON.parse(read('ellsms.bookmarks.' + (topbar.dataset.scope || '')) || '[]'); } catch (_) { list = []; }
    return (Array.isArray(list) ? list : []).filter(function (item) {
      return item && typeof item.url === 'string' && /^\/(?!\/)/.test(item.url) && typeof item.title === 'string';
    }).map(function (item) { return { group: 'نشانک‌ها', text: item.title, icon: svg('bookmark'), href: item.url, key: normalize(item.title), groupKey: '' }; });
  }
  function searches(raw) {
    if (!reports) return [];
    var text = raw.trim();
    var digits = latin(text).replace(/[\s+\-()]/g, '');
    if (/^\d{5,15}$/.test(digits)) {
      return [{ group: 'جست‌وجو', text: 'پیام‌های ارسال‌شده به ' + text, note: 'گزارش ارسال', icon: svg('search'), href: '/reports.php?dest=' + encodeURIComponent(digits.replace(/^0(?=9)/, '98')) }];
    }
    if (text.length < 3) return [];
    return [{ group: 'جست‌وجو', text: 'جست‌وجوی «' + text + '» در متن پیام‌ها', note: 'گزارش ارسال', icon: svg('search'), href: '/reports.php?q=' + encodeURIComponent(text) }];
  }

  var dialog, input, list, status, shown = [], selected = 0;
  function build() {
    dialog = document.createElement('dialog');
    dialog.className = 'palette';
    dialog.setAttribute('aria-label', 'جست‌وجوی سریع');
    dialog.innerHTML = '<div class="palette-head">' + svg('search')
      + '<input type="search" role="combobox" aria-expanded="true" aria-controls="paletteList" aria-autocomplete="list" aria-label="نام صفحه، شماره یا متن پیام" placeholder="نام صفحه، شماره یا متن پیام…" autocomplete="off" enterkeyhint="go">'
      + '<button type="button" class="palette-close" aria-label="بستن">' + svg('close') + '</button></div>'
      + '<div class="palette-list" id="paletteList" role="listbox" aria-label="نتیجه‌ها"></div>'
      + '<span class="sr-only" role="status"></span>'
      + '<div class="palette-foot" aria-hidden="true"><span><kbd>↑</kbd> <kbd>↓</kbd> انتخاب</span><span><kbd>Enter</kbd> باز کردن</span><span><kbd>Esc</kbd> بستن</span></div>';
    document.body.appendChild(dialog);
    input = dialog.querySelector('input');
    list = dialog.querySelector('.palette-list');
    status = dialog.querySelector('[role=status]');
    dialog.querySelector('.palette-close').addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
    input.addEventListener('input', render);
    input.addEventListener('keydown', function (event) {
      if (event.isComposing) return;
      // In a search field the browser's first Escape only clears the text; here it closes.
      if (event.key === 'Escape') { event.preventDefault(); dialog.close(); return; }
      var step = { ArrowDown: 1, ArrowUp: -1 }[event.key];
      if (step) { event.preventDefault(); if (shown.length) select((selected + step + shown.length) % shown.length, true); }
      if (event.key === 'Enter') { event.preventDefault(); if (shown[selected]) go(shown[selected], event.ctrlKey || event.metaKey); }
    });
    list.addEventListener('click', function (event) {
      var option = event.target.closest('[role=option]');
      if (option) go(shown[Number(option.dataset.index)], event.ctrlKey || event.metaKey);
    });
    list.addEventListener('mousemove', function (event) {
      var option = event.target.closest('[role=option]');
      if (option && Number(option.dataset.index) !== selected) select(Number(option.dataset.index), false);
    });
  }
  function go(item, newTab) {
    dialog.close();
    if (item.run) item.run();
    else if (newTab) window.open(item.href, '_blank', 'noopener');
    else location.href = item.href;
  }
  function select(index, scroll) {
    selected = index;
    list.querySelectorAll('[role=option]').forEach(function (option, i) {
      option.setAttribute('aria-selected', String(i === index));
      if (i === index) {
        input.setAttribute('aria-activedescendant', option.id);
        if (scroll) option.scrollIntoView({ block: 'nearest' });
      }
    });
  }
  function rank(item, query) {
    if (item.key.indexOf(query) === 0) return 0;
    if (item.key.includes(query)) return 1;
    return item.groupKey && item.groupKey.includes(query) ? 2 : -1;
  }
  function render() {
    var query = normalize(input.value);
    var all = bookmarks().concat(query ? pages.concat(actions()) : actions().concat(pages));
    if (query) {
      all = all.map(function (item) { return { item: item, rank: rank(item, query) }; })
        .filter(function (entry) { return entry.rank >= 0; })
        .sort(function (a, b) { return a.rank - b.rank; })
        .map(function (entry) { return entry.item; });
      // Keep each heading once: groups in the order of their best match.
      var order = [];
      all.forEach(function (item) { if (!order.includes(item.group)) order.push(item.group); });
      all.sort(function (a, b) { return order.indexOf(a.group) - order.indexOf(b.group); });
      all = all.concat(searches(input.value));
    }
    shown = all;
    list.replaceChildren();
    input.removeAttribute('aria-activedescendant');
    var group = '';
    shown.forEach(function (item, i) {
      if (item.group !== group) {
        group = item.group;
        var heading = document.createElement('div');
        heading.className = 'palette-group';
        heading.setAttribute('role', 'presentation');
        heading.textContent = group;
        list.appendChild(heading);
      }
      var option = document.createElement('div');
      option.className = 'palette-item';
      option.id = 'paletteItem' + i;
      option.dataset.index = i;
      option.setAttribute('role', 'option');
      option.innerHTML = item.icon; // this page's own menu icons or the constants above
      var text = document.createElement('span');
      text.textContent = item.text;
      option.appendChild(text);
      if (item.note) { var note = document.createElement('small'); note.textContent = item.note; option.appendChild(note); }
      list.appendChild(option);
    });
    if (!shown.length) {
      var empty = document.createElement('div');
      empty.className = 'palette-empty';
      empty.textContent = 'چیزی پیدا نشد؛ عبارت دیگری بنویسید.';
      list.appendChild(empty);
    }
    status.textContent = query ? shown.length.toLocaleString('fa-IR') + ' نتیجه' : '';
    list.scrollTop = 0;
    if (shown.length) select(0, false);
  }
  function open() {
    if (!dialog) build();
    if (dialog.open) return;
    input.value = '';
    render();
    dialog.showModal();
    input.focus();
  }
  opener.hidden = false;
  opener.addEventListener('click', open);
  document.addEventListener('keydown', function (event) {
    // event.code: on a Persian keyboard layout the K key types «ن».
    if ((event.ctrlKey || event.metaKey) && !event.shiftKey && !event.altKey && event.code === 'KeyK') {
      event.preventDefault();
      if (dialog && dialog.open) dialog.close(); else if (!document.querySelector('dialog[open], .modal-overlay.is-open')) open();
      return;
    }
    if (event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey
      && !event.target.closest('input, textarea, select, [contenteditable]') && !document.querySelector('dialog[open], .modal-overlay.is-open')) {
      event.preventDefault();
      open();
    }
  });
})();
