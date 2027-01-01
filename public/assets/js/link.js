// What the server is told of a link.
import { b64decode, b64encode } from './crypto.js';

/** Shows the server that one holds the link, so that it gives nothing away and destroys
 *  nothing for a damaged one. It says nothing of the key: 256 random bits cannot be
 *  found back from this. Of the key alone, never of the password, which could be. */
export async function linkProof(urlKey) {
  const label = new TextEncoder().encode('stashbin:link');
  const key = b64decode(urlKey);
  const both = new Uint8Array(label.length + key.length);
  both.set(label);
  both.set(key, label.length);
  return b64encode(await crypto.subtle.digest('SHA-256', both));
}
