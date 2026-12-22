/* Guide filtering and motion. No network calls, storage or account changes. */
(() => {
  const hub = document.querySelector('[data-guide-hub]');
  if (!hub) return;
  const input = hub.querySelector('#guideSearch');
  const form = hub.querySelector('#guideSearchForm');
  const clear = hub.querySelector('#guideSearchClear');
  const reset = hub.querySelector('#guideReset');
  const articleTitle = hub.querySelector('#guide-articles-title');
  const articleRegion = hub.querySelector('#guide-articles');
  const count = hub.querySelector('#guideResultCount');
  const empty = hub.querySelector('#guideEmpty');
  const overview = hub.querySelector('#guide-overview');
  const sidebar = hub.querySelector('.guide-sidebar');
  const links = [...hub.querySelectorAll('[data-guide-group]')];
  const items = [...hub.querySelectorAll('.guide-item[data-guide-category]')];
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const normalize = value => String(value).normalize('NFKC').toLowerCase()
    .replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/[\u064b-\u065f\u0670]/g, '')
    .replace(/[\u200b-\u200f]/g, ' ').replace(/[۰-۹]/g, c => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c)))
    .replace(/[٠-٩]/g, c => String('٠١٢٣٤٥٦٧٨٩'.indexOf(c))).replace(/\s+/g, ' ').trim();
  const indexed = items.map(item => ({item, text: normalize(item.textContent), group: item.dataset.guideCategory}));
  const fa = new Intl.NumberFormat('fa-IR');
  let group = 'all';
  function apply() {
    const terms = normalize(input.value).split(' ').filter(Boolean);
    let shown = 0, match = null;
    indexed.forEach(({item, text, group: key}) => {
      const visible = (group === 'all' || group === key) && terms.every(term => text.includes(term));
      item.hidden = !visible;
      if (visible) { shown++; match = item; }
    });
    if (terms.length && shown === 1 && match) match.open = true;
    const active = sidebar.querySelector('[data-guide-group="' + group + '"]');
    links.forEach(l => {
      if (l === active) l.setAttribute('aria-current', 'true');
      else l.removeAttribute('aria-current');
    });
    overview.hidden = group !== 'all' || terms.length > 0;
    articleTitle.textContent = terms.length ? 'نتایج جستجو' : group === 'all' ? 'همه راهنماها' : active.textContent.trim();
    count.textContent = fa.format(shown) + ' مطلب';
    clear.hidden = input.value.length === 0;
    empty.hidden = shown !== 0;
  }
  function scrollToElement(el, focusEl) {
    el.scrollIntoView({block:'start', behavior: motion.matches ? 'auto' : 'smooth'});
    if (focusEl) focusEl.focus({preventScroll:true});
  }
  function choose(key) {
    if (!sidebar.querySelector('[data-guide-group="' + key + '"]')) return;
    group = key; input.value = ''; apply();
    scrollToElement(key === 'all' ? overview : articleRegion);
  }
  links.forEach(link => link.addEventListener('click', event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) return;
    event.preventDefault(); choose(link.dataset.guideGroup);
    const hash = group === 'all' ? '#guide-overview' : '#guide-articles';
    if (location.hash !== hash) history.replaceState(null,'',hash);
  }));
  function doSearch() {
    group = 'all'; apply();
  }
  input.addEventListener('input', doSearch);
  input.addEventListener('search', doSearch);
  form.addEventListener('submit', event => {
    event.preventDefault(); doSearch(); scrollToElement(articleRegion);
  });
  clear.addEventListener('click', () => { input.value = ''; doSearch(); input.focus(); });
  reset.addEventListener('click', () => { input.value = ''; group = 'all'; apply(); input.focus(); });
  function revealHash(focus) {
    let id;
    try { id = decodeURIComponent(location.hash.slice(1)); } catch (_) { return; }
    const target = document.getElementById(id);
    if (!target || !items.includes(target)) return;
    group = 'all'; input.value = ''; apply(); target.open = true;
    requestAnimationFrame(() => scrollToElement(target, focus ? target.querySelector('summary') : null));
  }
  hub.querySelectorAll('a[href^="#guide-"]').forEach(link => {
    const id = link.getAttribute('href').slice(1);
    if (!items.some(item => item.id === id)) return;
    link.addEventListener('click', event => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) return;
      event.preventDefault();
      if (location.hash !== '#' + id) history.pushState(null, '', '#' + id);
      revealHash(true);
    });
  });
  window.addEventListener('hashchange', () => revealHash(false));
  window.addEventListener('popstate', () => revealHash(false));
  const panelTop = document.body.classList.contains('panel') ? document.querySelector('.topbar') : null;
  if (panelTop) {
    const syncHeader = () => {
      const r = panelTop.getBoundingClientRect();
      hub.style.setProperty('--guide-header-offset', (r.height ? Math.ceil(r.height + 16) : 5) + 'px');
    };
    syncHeader();
    if ('ResizeObserver' in window) new ResizeObserver(syncHeader).observe(panelTop);
    window.addEventListener('resize', syncHeader);
  }
  apply(); revealHash(false);
  const art = hub.querySelector('[data-guide-motion]');
  let visible = false;
  function motionState() {
    art.classList.toggle('is-live', visible && !document.hidden && !motion.matches);
  }
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(entries => {visible = entries[0].isIntersecting; motionState();}, {threshold:.1});
    observer.observe(art);
  }
  document.addEventListener('visibilitychange', motionState);
  if (motion.addEventListener) motion.addEventListener('change', motionState);
})();
