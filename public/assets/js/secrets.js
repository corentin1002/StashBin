// The inventory: puts back the titles this browser keeps. The page is complete
// without them, each entry being named by its identifier.
import './common.js';
import { forgetTitle, keepTitles, titleOf } from './titles.js';

const { owner, complete } = document.getElementById('inventory').dataset;
const entries = [...document.querySelectorAll('article.secret')];

for (const entry of entries) {
  const id = entry.dataset.id;
  const title = titleOf(owner, id);
  if (title) {
    const name = document.createElement('span');
    name.className = 'title';
    name.textContent = title;
    entry.querySelector('.ident').before(name);
    entry.setAttribute('aria-label', `${title} (${id})`);
  }
  entry.querySelector('form').addEventListener('submit', (ev) => {
    if (ev.submitter?.value === 'forget') forgetTitle(owner, id);
  });
}

// A title goes with its entry, however that one left. Only a list that fits on
// one page tells which are left.
if (complete === '1') keepTitles(owner, entries.map((entry) => entry.dataset.id));
