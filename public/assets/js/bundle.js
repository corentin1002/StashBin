// What our own pages encrypt: a text, a file, or both, in a single ciphertext.
// The server cannot tell which: neither the name of a file nor the fact that
// there is one is readable from outside. Nothing here touches the page.
//
// Before encryption: four bytes, big-endian, for the length of a JSON header,
// that header, {"text": "…"} with a "name" when there is a file, and the bytes
// of the file. No type is kept: a file is only ever handed over as a download,
// so what its author says it is would serve nobody but an attacker.
//
// Whoever wrote the link may have written this by hand. Everything read back is
// therefore checked, and the name of the file most of all.
import { PBKDF2_ITERATIONS, b64decode, b64encode, deriveKey } from './crypto.js';

const VERSION = 2;

// Authenticated with the ciphertext, so that the server cannot have one format
// read as the other.
const CONTEXT = new TextEncoder().encode('stashbin:2');

function pack({ text, file }) {
  const header = new TextEncoder().encode(JSON.stringify(file ? { text, name: file.name } : { text }));
  const body = file ? file.bytes : new Uint8Array(0);
  const packed = new Uint8Array(4 + header.length + body.length);
  new DataView(packed.buffer).setUint32(0, header.length);
  packed.set(header, 4);
  packed.set(body, 4 + header.length);
  return packed;
}

function unpack(packed) {
  if (packed.length < 4) throw new Error('no header');
  const length = new DataView(packed.buffer, packed.byteOffset, packed.byteLength).getUint32(0);
  if (length > packed.length - 4) throw new Error('header cut short');
  const header = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(packed.subarray(4, 4 + length)));
  const bytes = packed.slice(4 + length);
  if (typeof header?.text !== 'string') throw new Error('no text');
  if (header.name === undefined) {
    if (bytes.length > 0) throw new Error('a file without a name');
    return { text: header.text, file: null };
  }
  if (typeof header.name !== 'string') throw new Error('not a name');
  return { text: header.text, file: { name: safeName(header.name), bytes } };
}

// How long the request will be, for a page to refuse what is too large before
// spending time on it. The rest of the request takes less than 1 KiB.
export function requestSize(content) {
  return Math.ceil((pack(content).length + 16) * 4 / 3) + 1024;
}

// @param content {text, file}, file being {name, bytes} or null
export async function seal(content, password) {
  const urlKey = crypto.getRandomValues(new Uint8Array(32));
  const salt = crypto.getRandomValues(new Uint8Array(16));
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const key = await deriveKey(urlKey, password, salt, PBKDF2_ITERATIONS);
  const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: CONTEXT }, key, pack(content));
  return {
    urlKey: b64encode(urlKey),
    payload: {
      v: VERSION,
      iv: b64encode(iv),
      salt: b64encode(salt),
      iter: PBKDF2_ITERATIONS,
      pwd: password ? 1 : 0,
      ct: b64encode(ct),
    },
  };
}

// Fails with the code "damaged" when the key and the password are right but what
// they open makes no sense, which asking for them again would not change.
export async function open(payload, urlKeyStr, password) {
  const key = await deriveKey(b64decode(urlKeyStr), password, b64decode(payload.salt), payload.iter);
  const plain = await crypto.subtle.decrypt(
    { name: 'AES-GCM', iv: b64decode(payload.iv), additionalData: CONTEXT },
    key,
    b64decode(payload.ct)
  );
  try {
    return unpack(new Uint8Array(plain));
  } catch (err) {
    throw Object.assign(err, { code: 'damaged' });
  }
}

// --- Names --------------------------------------------------------------------

// Characters that show nothing, or reverse the ones that follow: with one of
// them, "invoice" + reversed "fdp.exe" reads as "invoiceexe.pdf". The last ones
// are letters that look like a space.
const UNSEEN = /[\p{C}\p{Zl}\p{Zp}\u034F\u115F\u1160\u17B4\u17B5\u2800\u3164\uFE00-\uFE0F\uFFA0]/gu;

// Names Windows gives to devices, whatever follows the first dot.
const DEVICE = /^(con|prn|aux|nul|conin\$|conout\$|com[0-9¹²³]|lpt[0-9¹²³])\s*(\.|$)/i;

const LONGEST = 120;

// A name fit to be shown and to save a file under: no folder, nothing invisible,
// and its real extension in sight.
export function safeName(name) {
  let safe = name.normalize('NFC')
    .replace(UNSEEN, '')
    .replace(/[/\\:*?"<>|]/g, '_')
    // A long gap pushes the extension out of sight.
    .replace(/\s+/gu, ' ')
    .trim()
    // Windows drops them, which would uncover another extension.
    .replace(/[. ]+$/, '');
  if (DEVICE.test(safe)) safe = `_${safe}`;
  const letters = [...safe];
  if (letters.length > LONGEST) safe = `${letters.slice(0, LONGEST - 31).join('')}…${letters.slice(-30).join('')}`;
  return safe || 'file';
}

// What runs, installs or configures something once opened, or holds macros. Not
// a filter, since an archive hides anything: it decides how firm the warning is.
const RISKY = new Set((
  'exe com scr pif cpl msi msp mst msix msixbundle appx appxbundle appinstaller application appref-ms gadget dll ocx sys drv '
  + 'bat cmd ps1 ps1xml psm1 psd1 vb vbs vbe js jse mjs ws wsf wsh wsc sct hta msc inf reg rgs scf lnk url website '
  + 'library-ms search-ms searchconnector-ms settingcontent-ms theme themepack diagcab chm hlp rdp job '
  + 'jar jnlp class py pyw pyz rb pl php sh bash zsh fish csh ksh run bin out elf desktop appimage deb rpm flatpakref snap '
  + 'app dmg pkg mpkg command tool terminal scpt scptd applescript osx workflow action webloc inetloc fileloc mobileconfig apk aab ipa '
  + 'iso img vhd vhdx udf '
  + 'htm html xhtml xht mht mhtml shtml svg svgz xml xsl '
  + 'doc docm dot dotm xls xlsm xlsb xlt xltm xla xlam xll xlw slk iqy ppt pptm pot potm pps ppsm ppa ppam sldm one onepkg '
  + 'mdb accdb accde ade adp mde odm rtf pub'
).split(' '));

export function isRisky(name) {
  const dot = name.lastIndexOf('.');
  return dot !== -1 && RISKY.has(name.slice(dot + 1).toLowerCase());
}
