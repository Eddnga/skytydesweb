(function () {
  'use strict';
  var $ = function (s, c) { return (c || document).querySelector(s); };
  var $$ = function (s, c) { return Array.prototype.slice.call((c || document).querySelectorAll(s)); };

  // header style on scroll
  var nav = $('.nav');
  var onScroll = function () { if (nav) nav.classList.toggle('scrolled', window.scrollY > 40); };
  window.addEventListener('scroll', onScroll, { passive: true }); onScroll();

  // mobile menu
  var burger = $('.burger'), drawer = $('#drawer');
  var setMenu = function (open) {
    document.body.classList.toggle('menu-open', open);
    if (burger) burger.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (drawer) drawer.setAttribute('aria-hidden', open ? 'false' : 'true');
    if (open && drawer) { var x = $('.drawer-x', drawer); if (x) x.focus(); }
  };
  if (burger) burger.addEventListener('click', function () { setMenu(!document.body.classList.contains('menu-open')); });
  $$('[data-close-menu]').forEach(function (el) { el.addEventListener('click', function () { setMenu(false); }); });
  $$('#drawer a, #menu a').forEach(function (a) { a.addEventListener('click', function () { setMenu(false); }); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setMenu(false); });
  window.addEventListener('resize', function () { if (window.innerWidth > 900) setMenu(false); });

  // newsletter form: proves a real browser filled it in (bots posting directly skip this)
  $$('.join-form').forEach(function (f) {
    var mark = function () {
      var ts = f.querySelector('[name=ts]'), js = f.querySelector('[data-human]');
      if (ts && js) js.value = 'ok-' + ts.value.slice(0, 10);
    };
    ['focusin', 'input', 'pointerdown', 'keydown'].forEach(function (ev) { f.addEventListener(ev, mark, { once: true }); });
  });

  // gallery strip: endless auto-scroll
  $$('.strip').forEach(function (strip) {
    var items = $$('a', strip);
    if (items.length < 3) return;
    var track = document.createElement('div');
    track.className = 'strip-track';
    items.forEach(function (a) { track.appendChild(a); });
    items.forEach(function (a) {
      var c = a.cloneNode(true);
      c.setAttribute('aria-hidden', 'true'); c.tabIndex = -1;
      var img = c.querySelector('img'); if (img) { img.alt = ''; img.loading = 'eager'; }
      track.appendChild(c);
    });
    $$('img', track).forEach(function (img) { img.loading = 'eager'; });
    strip.appendChild(track);
    strip.classList.add('auto');
    track.style.setProperty('--dur', (items.length * 6) + 's');
    strip.addEventListener('touchstart', function () { strip.classList.add('paused'); }, { passive: true });
    strip.addEventListener('touchend', function () { setTimeout(function () { strip.classList.remove('paused'); }, 1500); }, { passive: true });
  });

  // hero slider
  var hero = $('[data-slider]');
  if (hero) {
    var slides = $$('.slide', hero), bars = $$('.bar', hero), count = $('.count b', hero), i = 0, timer;
    var go = function (n) {
      slides[i].classList.remove('on'); if (bars[i]) bars[i].classList.remove('on');
      i = (n + slides.length) % slides.length;
      slides[i].classList.add('on');
      if (bars[i]) { bars[i].classList.remove('on'); void bars[i].offsetWidth; bars[i].classList.add('on'); }
      if (count) count.textContent = (i < 9 ? '0' : '') + (i + 1);
      clearTimeout(timer); timer = setTimeout(function () { go(i + 1); }, 7000);
    };
    bars.forEach(function (b, n) { b.addEventListener('click', function () { go(n); }); });
    if (slides.length > 1) timer = setTimeout(function () { go(1); }, 7000);
  }

  // reveal on scroll
  var revealEls = $$('.sec-head, .tcard, .dcard, .scard, .rgrid .rcard, .pcard, .why-item, .drow, .itin li, .ccard, .intro-grid > *');
  if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); } });
    }, { rootMargin: '0px 0px -60px 0px' });
    revealEls.forEach(function (el, n) { el.classList.add('reveal'); el.style.transitionDelay = (n % 3) * 0.08 + 's'; io.observe(el); });
  }

  // WhatsApp booking sheet
  var sheet = $('#waSheet'), form = $('#waForm');
  $$('[data-wa]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      if (!sheet || typeof sheet.showModal !== 'function') return; // fall back to the plain link
      e.preventDefault();
      // (form.elements.item is a built-in method, so look the fields up by name)
      var set = function (n, v) { var el = form.querySelector('[name="' + n + '"]'); if (el) el.value = v; };
      set('src', a.dataset.src || 'general');
      set('id', a.dataset.id || '0');
      set('item', a.dataset.item || '');
      set('page', location.pathname);
      var item = $('#waItem');
      item.textContent = (['tour', 'destination', 'service', 'offer'].indexOf(a.dataset.src) > -1) ? a.dataset.item : '';
      item.hidden = !item.textContent;
      document.body.classList.remove('menu-open');
      sheet.showModal();
      setTimeout(function () { form.elements.name.focus(); }, 50);
    });
  });
  if (sheet) {
    $$('[data-close]', sheet).forEach(function (b) { b.addEventListener('click', function () { sheet.close(); }); });
    sheet.addEventListener('click', function (e) { if (e.target === sheet) sheet.close(); });
    form.addEventListener('submit', function () {
      // open WhatsApp in this tab; the server logs the lead and redirects
      setTimeout(function () { sheet.close(); }, 600);
    });
  }

  // gallery filter
  var filter = $('[data-filter]');
  if (filter) filter.addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    $$('button', filter).forEach(function (x) { x.classList.toggle('on', x === b); });
    $$('.gitem').forEach(function (g) { g.classList.toggle('hide', !!b.dataset.cat && g.dataset.cat !== b.dataset.cat); });
  });

  // lightbox
  var lb = $('#lightbox');
  if (lb) {
    var items = $$('[data-lightbox]'), cur = 0, img = $('img', lb), cap = $('figcaption', lb);
    var show = function (n) {
      var vis = items.filter(function (x) { return !x.classList.contains('hide'); });
      if (!vis.length) return;
      cur = (n + vis.length) % vis.length;
      img.src = vis[cur].getAttribute('href'); img.alt = vis[cur].dataset.caption || '';
      cap.textContent = vis[cur].dataset.caption || '';
      lb.hidden = false; document.body.style.overflow = 'hidden';
    };
    var close = function () { lb.hidden = true; document.body.style.overflow = ''; };
    items.forEach(function (a) {
      a.addEventListener('click', function (e) {
        e.preventDefault();
        var vis = items.filter(function (x) { return !x.classList.contains('hide'); });
        show(vis.indexOf(a));
      });
    });
    $('.lb-x', lb).addEventListener('click', close);
    $('.lb-prev', lb).addEventListener('click', function () { show(cur - 1); });
    $('.lb-next', lb).addEventListener('click', function () { show(cur + 1); });
    lb.addEventListener('click', function (e) { if (e.target === lb) close(); });
    document.addEventListener('keydown', function (e) {
      if (lb.hidden) return;
      if (e.key === 'Escape') close();
      if (e.key === 'ArrowLeft') show(cur - 1);
      if (e.key === 'ArrowRight') show(cur + 1);
    });
  }
  // review carousels
  $$('[data-rslider]').forEach(function (sl) {
    var track = $('.rtrack', sl), prev = $('.rprev', sl), next = $('.rnext', sl), timer;
    var step = function () { var c = $('.rcard', track); return c ? c.getBoundingClientRect().width + 24 : 320; };
    var go = function (dir) {
      var max = track.scrollWidth - track.clientWidth - 4;
      if (dir > 0 && track.scrollLeft >= max) track.scrollTo({ left: 0, behavior: 'smooth' });
      else if (dir < 0 && track.scrollLeft <= 4) track.scrollTo({ left: track.scrollWidth, behavior: 'smooth' });
      else track.scrollBy({ left: dir * step(), behavior: 'smooth' });
    };
    if (prev) prev.addEventListener('click', function () { go(-1); restart(); });
    if (next) next.addEventListener('click', function () { go(1); restart(); });
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var restart = function () { clearInterval(timer); if (!reduce && track.scrollWidth > track.clientWidth + 10) timer = setInterval(function () { go(1); }, 6000); };
    sl.addEventListener('mouseenter', function () { clearInterval(timer); });
    sl.addEventListener('mouseleave', restart);
    track.addEventListener('touchstart', function () { clearInterval(timer); }, { passive: true });
    restart();
  });
  // read more on long reviews
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-more]'); if (!b) return;
    var q = b.previousElementSibling; q.classList.toggle('clamp');
    b.textContent = q.classList.contains('clamp') ? 'Read more' : 'Show less';
  });
  // write-a-review pop-up
  var rw = document.getElementById('write');
  if (rw && typeof rw.showModal === 'function') {
    $$('[data-review-open]').forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); rw.showModal(); }); });
    $$('[data-close]', rw).forEach(function (b) { b.addEventListener('click', function () { rw.close(); }); });
    rw.addEventListener('click', function (e) { if (e.target === rw) rw.close(); });
    if (rw.hasAttribute('data-autoopen')) rw.showModal();
  }
})();
