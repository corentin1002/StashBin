// Fetches an answer of the API while saying how far it has got. It answers and
// fails exactly as request() in i18n.js.
import { t } from './i18n.js';

/** @param progress called with the share already received, from 0 to 1 */
export async function receive(url, options, progress) {
  let data;
  try {
    const res = await fetch(url, options);
    // Not Content-Length, which a server that compresses changes or removes.
    const total = Number(res.headers.get('X-Body-Size'));
    const pieces = [];
    let received = 0;
    for (const reader = res.body.getReader(); ;) {
      const { done, value } = await reader.read();
      if (done) break;
      pieces.push(value);
      received += value.length;
      if (total > 0) progress(received / total);
    }
    data = JSON.parse(await new Blob(pieces).text());
    if (res.ok) return data;
    if (!data.code) throw new Error('not an answer of the API');
  } catch {
    data = { code: 'network', error: t('network_error') };
  }
  throw Object.assign(new Error(data.error), { code: data.code });
}
