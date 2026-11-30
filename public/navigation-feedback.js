(() => {
  const loading = document.getElementById('navigation-loading');
  let loadingTimer;
  const invitation = document.getElementById('guest-signup-dialog');
  const closeMenus = () => {
    document.body.classList.remove('nav-open');
    document.querySelectorAll('.nav-dropdown').forEach(menu => { menu.classList.remove('open'); menu.classList.add('menu-dismissed'); });
    document.querySelectorAll('.nav-toggle, .nav-dropdown-toggle').forEach(button => button.setAttribute('aria-expanded', 'false'));
  };
  const mainMenu = document.getElementById('main-navigation');
  let menuSwipe = null;
  document.addEventListener('click', event => {
    if (document.body.classList.contains('nav-open') && !event.target.closest('#main-navigation, .nav-toggle')) closeMenus();
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && document.body.classList.contains('nav-open')) closeMenus();
  });
  mainMenu?.addEventListener('touchstart', event => {
    menuSwipe = null;
    if (!document.body.classList.contains('nav-open') || event.touches.length !== 1) return;
    // Let an upward gesture scroll until the menu reaches its bottom.
    if (mainMenu.scrollTop + mainMenu.clientHeight < mainMenu.scrollHeight - 2) return;
    const touch = event.touches[0];
    menuSwipe = {id: touch.identifier, x: touch.clientX, y: touch.clientY, time: Date.now()};
  }, {passive: true});
  mainMenu?.addEventListener('touchmove', event => {
    if (event.touches.length !== 1) menuSwipe = null;
  }, {passive: true});
  mainMenu?.addEventListener('touchcancel', () => { menuSwipe = null; }, {passive: true});
  mainMenu?.addEventListener('touchend', event => {
    const start = menuSwipe; menuSwipe = null;
    if (!start || event.touches.length || event.changedTouches.length !== 1) return;
    const touch = event.changedTouches[0], dx = touch.clientX - start.x, dy = touch.clientY - start.y;
    if (touch.identifier === start.id && Date.now() - start.time <= 650 && dy <= -60 && -dy > Math.abs(dx) * 2) closeMenus();
  }, {passive: true});
  const reset = () => {
    clearTimeout(loadingTimer);
    if (loading) loading.hidden = true;
  };
  const isNavigation = (event, link) => {
    if (!link || event.button !== 0 || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return false;
    // Clicking an image-viewer trigger inside a link is a local modal action, not page navigation.
    // In particular, the league logo lives inside the header's Overview link.
    if (event.target.closest('.brand-logo, [data-team-icon-viewer]')) return false;
    if (link.hasAttribute('download')) return false;
    if (link.getAttribute('href') === '#') return false;
    if (!link.closest('.site-header, .mobile-primary-nav, #guest-signup-dialog, .recap-home-link') && !/^\/teams\/(?:current\/)?[A-Za-z0-9-]+\/?$/.test(new URL(link.href, location.href).pathname)) return false;
    if (link.target && link.target !== '_self') return false;
    const url = new URL(link.href, location.href);
    if (!['http:', 'https:'].includes(url.protocol) || url.origin !== location.origin) return false;
    if (url.pathname === location.pathname && url.search === location.search && url.hash) return false;
    return true;
  };
  document.addEventListener('click', event => {
    const link = event.target.closest('a[href]');
    if (!isNavigation(event, link)) return;
    closeMenus();
    // A link handled by the current page should not show a progress indicator.
    if (event.defaultPrevented || !loading) return;
    if (invitation?.open) invitation.close();
    reset();
    // Feedback belongs to the outgoing page only. The new page renders
    // immediately, even while images or deferred scripts are still loading.
    loadingTimer = setTimeout(() => { loading.hidden = false; }, 250);
  });
  document.querySelectorAll('.nav-dropdown').forEach(menu => menu.addEventListener('pointerleave', () => menu.classList.remove('menu-dismissed')));
  window.addEventListener('pageshow', event => { if (event.persisted) { closeMenus(); reset(); } });
  window.addEventListener('pagehide', reset);

  window.navigateToTeam=(url,label)=>{
    const link=document.createElement('a');link.href=url;link.dataset.loadingLabel=label;
    document.body.appendChild(link);link.click();link.remove();
  };
  // Use the actual menu links so My Team follows the user's saved team.
  const primaryNav = document.querySelector('.mobile-primary-nav');
  let swipe = null;
  const blockedSwipe = target => {
    if (document.body.classList.contains('nav-open') || document.querySelector('dialog[open]')) return true;
    if (target.closest('input,textarea,select,button,a,[contenteditable],dialog,[role="dialog"],.communication-panel,[data-panel-resize],.mobile-primary-nav')) return true;
    for (let element = target; element && element !== document.body; element = element.parentElement) {
      const style = getComputedStyle(element);
      if (element.scrollWidth > element.clientWidth + 2 && ['auto','scroll'].includes(style.overflowX)) return true;
    }
    return false;
  };
  document.addEventListener('touchstart', event => {
    swipe = null;
    if (!primaryNav || getComputedStyle(primaryNav).display === 'none' || event.touches.length !== 1 || blockedSwipe(event.target)) return;
    const touch = event.touches[0];
    // Leave screen-edge gestures to the browser and operating system.
    if (touch.clientX < 24 || touch.clientX > window.innerWidth - 24) return;
    swipe = {x:touch.clientX,y:touch.clientY,time:Date.now()};
  }, {passive:true});
  document.addEventListener('touchmove', event => {
    if (!swipe) return;
    if (event.touches.length !== 1 || Math.abs(event.touches[0].clientY - swipe.y) > 35) swipe = null;
  }, {passive:true});
  document.addEventListener('touchcancel', () => {swipe = null;}, {passive:true});
  document.addEventListener('touchend', event => {
    const start = swipe; swipe = null;
    if (!start || event.touches.length || event.changedTouches.length !== 1 || blockedSwipe(event.target)) return;
    const touch = event.changedTouches[0], dx = touch.clientX - start.x, dy = touch.clientY - start.y;
    if (Date.now() - start.time > 650 || Math.abs(dx) < 75 || Math.abs(dx) < Math.abs(dy) * 2.5 || Math.abs(dy) > 35) return;
    const links = [...primaryNav.querySelectorAll('a[href]')];
    const current = links.findIndex(link => new URL(link.href, location.href).pathname.replace(/\/$/,'') === location.pathname.replace(/\/$/,''));
    if (current < 0) return;
    const next = links[(current + (dx < 0 ? 1 : -1) + links.length) % links.length];
    if (next) next.click();
  }, {passive:true});
  if (!invitation) return;
  document.querySelectorAll('[data-dismiss-signup]').forEach(button => button.addEventListener('click', () => invitation.close()));
  // Browsing stays optional. Do not reopen the invitation on every page change.
  let seen = false;
  try { seen = sessionStorage.getItem('ecfhl-signup-invitation') === 'seen'; } catch (_) {}
  if (!seen) {
    invitation.showModal();
    try { sessionStorage.setItem('ecfhl-signup-invitation', 'seen'); } catch (_) {}
  }
})();
