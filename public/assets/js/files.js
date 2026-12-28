// Files on their way in and out of the page.
import { t } from './i18n.js';

export function humanBytes(bytes) {
  const units = t('byte_units').split(' ');
  let rank = 0;
  let size = bytes;
  while (size >= 1024 && rank < units.length - 1) {
    size /= 1024;
    rank += 1;
  }
  // Rounded down: a limit must not announce more than it lets through.
  const shown = Math.floor(size * 10) / 10;
  return `${shown.toLocaleString(document.documentElement.lang)} ${units[rank]}`;
}

// Always as bytes of no particular type, under a name: opened in place, a page
// or an image with a script would run as if StashBin had written it.
export function saveFile({ name, bytes }) {
  const url = URL.createObjectURL(new Blob([bytes], { type: 'application/octet-stream' }));
  const link = document.createElement('a');
  link.href = url;
  link.download = name;
  link.click();
  // The browser may still be asking where to put it.
  setTimeout(() => URL.revokeObjectURL(url), 600000);
}
