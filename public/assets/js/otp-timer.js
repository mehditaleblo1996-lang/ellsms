/* Countdowns of the two-step sign-in page (public/verify-2fa.php). The server gives the seconds left; here
   they become a deadline, so a phone that slept shows the right time when it wakes. Only a display:
   the server itself decides whether a code or a request is accepted. */
(function () {
  'use strict';
  var start = Date.now();
  var fa = function (s) { return s.replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); };
  var two = function (n) { return (n < 10 ? '0' : '') + n; };
  var clock = function (s) {
    var m = Math.floor(s / 60);
    return fa(s >= 3600 ? Math.floor(m / 60) + ':' + two(m % 60) + ':' + two(s % 60) : m + ':' + two(s % 60));
  };
  var items = [];

  document.querySelectorAll('[data-otp-timer]').forEach(function (el) {
    var total = +el.dataset.total, arc = el.querySelector('.otp-arc'), text = el.querySelector('[data-clock]');
    var lock = el.closest('[data-otp-lock]'), code = el.closest('[data-otp-code]');
    if (+el.dataset.left <= 0) return;
    items.push({ end: start + el.dataset.left * 1000, draw: function (left) {
      text.textContent = clock(left);
      arc.style.strokeDashoffset = 100 - 100 * left / total;
      el.classList.toggle('is-long', left >= 600);
      el.classList.toggle('is-hours', left >= 3600);
      if (!lock) {
        el.classList.toggle('is-warn', left <= 60 && left > 20);
        el.classList.toggle('is-last', left <= 20);
      }
    }, done: function () {
      if (lock) {
        lock.hidden = true;
        var flash = document.querySelector('.flash-error');
        if (flash) flash.hidden = true;
      } else if (code) {
        code.querySelector('.otp-live').hidden = true;
        code.querySelector('.otp-expired').textContent = 'زمان کد تمام شد. کد تازه بگیرید.';
      }
    } });
  });

  document.querySelectorAll('[data-otp-wait]').forEach(function (btn) {
    var text = btn.querySelector('[data-clock]');
    items.push({ end: start + btn.dataset.otpWait * 1000, draw: function (left) {
      if (text) text.textContent = clock(left);
    }, done: function () {
      btn.disabled = false;
      var wait = btn.querySelector('.otp-wait');
      if (wait) wait.remove();
    } });
  });

  function tick() {
    var now = Date.now();
    items = items.filter(function (item) {
      var left = Math.ceil((item.end - now) / 1000);
      if (left > 0) { item.draw(left); return true; }
      item.done();
      return false;
    });
    if (!items.length) clearInterval(timer);
  }
  var timer = setInterval(tick, 250);
  tick();
  document.addEventListener('visibilitychange', tick);
})();
