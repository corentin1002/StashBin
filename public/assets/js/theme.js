// The light and dark menu of the top bar. Its links work by loading the page
// again; here the colours change in place, so that nothing on it is lost.

const menu = document.getElementById('themes');
menu?.classList.remove('hidden');

for (const a of menu?.querySelectorAll('a') ?? []) {
  // For a link opened in another tab: see languages.js.
  a.hash = window.location.hash;
  a.addEventListener('click', (ev) => {
    if (ev.ctrlKey || ev.metaKey || ev.shiftKey) return;
    ev.preventDefault();
    apply(a);
  });
}

function apply(chosen) {
  const { theme } = chosen.dataset;
  // The same rule as scheme_media() in src/theme.php.
  for (const el of document.querySelectorAll('[data-scheme]')) {
    const { scheme } = el.dataset;
    if (theme === 'auto') el.media = `screen and (prefers-color-scheme: ${scheme})`;
    else el.media = theme === scheme ? 'screen' : 'not all';
  }
  for (const a of menu.querySelectorAll('a')) a.removeAttribute('aria-current');
  chosen.setAttribute('aria-current', 'true');
  const summary = menu.querySelector('summary');
  summary.title = `${menu.dataset.label}, ${chosen.textContent}`;
  summary.setAttribute('aria-label', summary.title);
  menu.open = false;
  summary.focus();
  // The cookie is out of reach of scripts, like the others: the server sets it,
  // from a page that asking for changes nothing else. Offline, the choice lasts
  // as long as the page.
  fetch(`about.php?theme=${theme}`, { keepalive: true }).catch(() => {});
}
