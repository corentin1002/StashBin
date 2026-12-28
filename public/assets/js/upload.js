// Sends a request while saying how far it has got, which fetch() cannot do. It
// answers and fails exactly as request() in i18n.js.
import { t } from './i18n.js';

/** @param progress called with the share already sent, from 0 to 1 */
export function upload(url, headers, body, progress) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    const fail = (error, code) => reject(Object.assign(new Error(error), { code }));
    const lost = () => fail(t('network_error'), 'network');
    xhr.upload.addEventListener('loadstart', () => progress(0));
    xhr.upload.addEventListener('progress', (ev) => {
      if (ev.lengthComputable) progress(ev.loaded / ev.total);
    });
    xhr.addEventListener('error', lost);
    xhr.addEventListener('abort', lost);
    xhr.addEventListener('load', () => {
      let data = null;
      try {
        data = JSON.parse(xhr.responseText);
      } catch {
        // Not an answer of the API: a server that refuses the size, for one.
      }
      if (data !== null && xhr.status >= 200 && xhr.status < 300) resolve(data);
      else if (data?.code) fail(data.error, data.code);
      // The web server has a limit of its own, and answers before the API does.
      else if (xhr.status === 413) fail(t('refused_size'), 'refused_size');
      else lost();
    });
    xhr.open('POST', url);
    for (const [name, value] of Object.entries(headers)) xhr.setRequestHeader(name, value);
    xhr.send(body);
  });
}
