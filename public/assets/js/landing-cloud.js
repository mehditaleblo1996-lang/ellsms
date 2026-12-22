/* Cloud showcase animation is conceptual, local and user-controlled. */
(() => {
  const panel = document.querySelector('[data-cloud-motion]');
  if (!panel) return;
  const toggle = panel.querySelector('[data-cloud-toggle]');
  const label = panel.querySelector('[data-cloud-toggle-label]');
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
  let userPaused = false;
  function sync() {
    const paused = userPaused || reduced.matches;
    panel.classList.toggle('is-user-paused', paused);
    panel.classList.toggle('is-hold', paused || document.hidden);
    toggle.setAttribute('aria-pressed', String(paused));
    toggle.setAttribute('aria-label', paused ? 'ادامه حرکت در نمایش خدمات ابری' : 'توقف حرکت در نمایش خدمات ابری');
    toggle.disabled = reduced.matches;
    label.textContent = reduced.matches ? 'حرکت غیرفعال' : paused ? 'ادامه حرکت' : 'توقف حرکت';
  }
  toggle.addEventListener('click', () => {userPaused = !userPaused;sync();});
  document.addEventListener('visibilitychange', sync);
  if (reduced.addEventListener) reduced.addEventListener('change', sync);
  else reduced.addListener(sync);
  sync();
})();
