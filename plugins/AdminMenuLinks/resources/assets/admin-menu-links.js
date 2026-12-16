(() => {
  'use strict';

  const config = document.getElementById('plugin-admin-menu-links');
  if (!config) return;

  let entries;
  try {
    entries = JSON.parse(config.textContent);
  } catch {
    return;
  }
  if (!Array.isArray(entries)) return;

  const menus = new Map();
  for (const entry of entries) {
    if (!entry || typeof entry.route !== 'string' || typeof entry.url !== 'string') continue;
    try {
      const url = new URL(entry.url, window.location.origin);
      if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) continue;
      menus.set(entry.route.replace(/\/+$/, ''), {
        href: url.href,
        target: entry.target === '_blank' ? '_blank' : '_self',
        redirect: entry.redirect === true && url.origin === window.location.origin
      });
    } catch {
      // 无效地址保留原有管理端菜单行为。
    }
  }
  if (!menus.size) return;

  // 显式迁移的旧页面地址在当前标签页跳转，兼容刷新、书签和 SPA 内部导航。
  function redirectLegacyRoute() {
    if (!window.location.hash.startsWith('#/')) return;
    const pathname = new URL(window.location.hash.slice(1), window.location.origin).pathname.replace(/\/+$/, '');
    const menu = menus.get(pathname);
    if (menu?.redirect) window.location.replace(menu.href);
  }
  window.addEventListener('hashchange', redirectLegacyRoute);
  redirectLegacyRoute();

  const adapted = new WeakMap();

  function menuFor(anchor) {
    const previous = adapted.get(anchor);
    if (previous && anchor.href === previous.menu.href) return previous.menu;

    try {
      const url = new URL(anchor.getAttribute('href'), window.location.href);
      if (url.origin !== window.location.origin) return null;
      let pathname = url.hash.startsWith('#/')
        ? new URL(url.hash.slice(1), window.location.origin).pathname
        : url.pathname;
      const base = '/' + String(window.settings?.secure_path || '').replace(/^\/+|\/+$/g, '');
      if (base !== '/' && pathname.startsWith(base + '/plugins/')) pathname = pathname.slice(base.length);
      return menus.get(pathname.replace(/\/+$/, '')) || null;
    } catch {
      return null;
    }
  }

  function adaptAnchor(anchor) {
    const menu = menuFor(anchor);
    const previous = adapted.get(anchor);
    if (!menu) {
      if (previous) {
        // React 可能复用同一个节点显示普通菜单，撤销适配层添加的属性。
        if (anchor.getAttribute('target') === previous.menu.target) {
          if (previous.target === null) anchor.removeAttribute('target');
          else anchor.setAttribute('target', previous.target);
        }
        if (anchor.getAttribute('rel') === previous.appliedRel) {
          if (previous.rel === null) anchor.removeAttribute('rel');
          else anchor.setAttribute('rel', previous.rel);
        }
        adapted.delete(anchor);
      }
      return false;
    }

    const state = previous || { target: anchor.getAttribute('target'), rel: anchor.getAttribute('rel') };
    state.menu = menu;
    adapted.set(anchor, state);
    if (anchor.href !== menu.href) anchor.setAttribute('href', menu.href);
    if (anchor.target !== menu.target) anchor.setAttribute('target', menu.target);
    if (menu.target === '_blank') {
      anchor.relList.add('noopener', 'noreferrer');
    }
    state.appliedRel = anchor.getAttribute('rel');
    return true;
  }

  function scan(node) {
    if (!(node instanceof Element)) return;
    if (node.matches('a[href]')) adaptAnchor(node);
    node.querySelectorAll('a[href]').forEach(adaptAnchor);
  }

  // React 会异步生成和重建侧边栏；只观察链接及新增节点，不轮询页面。
  scan(document.body);
  new MutationObserver(records => {
    for (const record of records) {
      if (record.type === 'attributes') adaptAnchor(record.target);
      else record.addedNodes.forEach(scan);
    }
  }).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['href'] });

  function openNativeLink(event) {
    if (event.defaultPrevented) return;
    const anchor = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (anchor && adaptAnchor(anchor)) {
      // 阻止 SPA 把独立页面当作内部路由，保留浏览器原生点击、键盘和新窗口行为。
      event.stopPropagation();
    }
  }

  document.addEventListener('click', openNativeLink, true);
  document.addEventListener('auxclick', openNativeLink, true);
})();
