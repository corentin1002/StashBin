// The files added to a new secret, before they are encrypted.
import { MOST_FILES, contentLimit, requestSize } from './content.js';
import { setText, show } from './dom.js';
import { humanBytes } from './files.js';
import { t } from './i18n.js';

// Offered by the script, so that a page served with an older one never shows a
// field whose files would be left out without a word.
const secret = document.getElementById('secret');
const fileInput = document.getElementById('file');
const fileAdd = document.getElementById('file-add');
export const maxSize = Number(fileInput.dataset.max);
show('file-field');
show('either');

// Kept here rather than in the field, which forgets the previous ones every time
// it is used: files are often in several folders.
let chosen = [];
let changed = sync;

export const chosenFiles = () => [...chosen];

export const tooLarge = () => t('file_too_large', { max: humanBytes(contentLimit(maxSize)) });

// Told as soon as they are picked, not once the rest is filled in.
function sync() {
  secret.required = chosen.length === 0;
  secret.setCustomValidity('');
  const total = chosen.reduce((sum, file) => sum + file.size, 0);
  setText('file-limit', t(chosen.length === 0 ? 'file_limit' : 'file_used', {
    used: humanBytes(total), max: humanBytes(contentLimit(maxSize)),
  }));
  document.getElementById('files').replaceChildren(...chosen.map((file, rank) => {
    const row = document.getElementById('file-row').content.cloneNode(true);
    const [name, remove] = [row.querySelector('.file-name'), row.querySelector('.file-remove')];
    name.textContent = file.name;
    row.querySelector('.file-size').textContent = humanBytes(file.size);
    name.id = `file-name-${rank}`;
    remove.id = `file-remove-${rank}`;
    remove.setAttribute('aria-labelledby', `${remove.id} ${name.id}`);
    remove.addEventListener('click', () => {
      chosen = chosen.filter((other) => other !== file);
      changed();
      // The button that had the keyboard is gone.
      fileAdd.focus();
    });
    return row;
  }));
  let problem = '';
  const empty = chosen.find((file) => file.size === 0);
  if (chosen.length > MOST_FILES) problem = t('file_too_many', { max: MOST_FILES });
  else if (empty) problem = t('file_empty', { name: empty.name });
  // Before reading them: several gigabytes would freeze the page.
  else if (chosen.length > 0 && requestSize({ text: '', files: chosen }) > maxSize) problem = tooLarge();
  setText('file-error', problem);
  document.getElementById('file-error').classList.toggle('hidden', problem === '');
  return problem;
}

function add(files) {
  const same = (a, b) => a.name === b.name && a.size === b.size && a.lastModified === b.lastModified;
  for (const file of files) {
    if (!chosen.some((other) => same(file, other))) chosen.push(file);
  }
  changed();
}

export async function readFiles() {
  const files = [];
  for (const file of chosen) {
    let bytes;
    try {
      bytes = new Uint8Array(await file.arrayBuffer());
    } catch {
      // Moved, changed or deleted since it was picked, or a folder.
      throw new Error(t('file_unreadable', { name: file.name }));
    }
    // Some browsers read what the file holds now, not when it was picked.
    if (bytes.length === 0) throw new Error(t('file_empty', { name: file.name }));
    files.push({ name: file.name, bytes, size: bytes.length });
  }
  return files;
}

/** Has `then` called every time files are added or taken back. */
export function whenFilesChange(then) {
  changed = () => { sync(); then(); };
}

export function forgetFiles() {
  chosen = [];
  changed();
}

/** What is wrong with them, or '' when they can be sent; the keyboard goes there. */
export function filesProblem() {
  const problem = sync();
  if (problem !== '') fileAdd.focus();
  return problem;
}

fileAdd.addEventListener('click', () => fileInput.click());
fileInput.addEventListener('change', () => {
  add(fileInput.files);
  // Emptied so that a file taken back can be picked again.
  fileInput.value = '';
});

// Dropped anywhere on the page: left to itself, the browser would open the file in
// its place, and lose what was typed.
const form = document.getElementById('create-form');
const taking = (ev) => ev.dataTransfer?.types.includes('Files');
window.addEventListener('dragover', (ev) => {
  if (!taking(ev)) return;
  ev.preventDefault();
  form.classList.add('dropping');
});
window.addEventListener('dragleave', (ev) => {
  if (ev.relatedTarget === null) form.classList.remove('dropping');
});
window.addEventListener('drop', (ev) => {
  if (!taking(ev)) return;
  ev.preventDefault();
  form.classList.remove('dropping');
  // Not while it is being sent, nor once it is.
  if (!form.inert && !form.classList.contains('hidden')) add(ev.dataTransfer.files);
});
sync();
