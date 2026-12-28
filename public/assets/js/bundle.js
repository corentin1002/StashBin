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

const headerOf = ({ text, file }) => new TextEncoder().encode(JSON.stringify(file ? { text, name: file.name } : { text }));

function pack({ text, file }) {
  const header = headerOf({ text, file });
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

// What the length of the header and the tag of AES-GCM add, then what the rest
// of the request takes at most.
const ADDED = 4 + 16;
const AROUND = 1024;

// How long the request will be, for a page to refuse what is too large before
// reading it. A file is only asked for its name and its size.
export function requestSize({ text, file }) {
  return Math.ceil((headerOf({ text, file }).length + (file?.size ?? 0) + ADDED) * 4 / 3) + AROUND;
}

// The largest content such a request can hold.
export function contentLimit(requestMax) {
  return Math.max(0, Math.floor((requestMax - AROUND) * 3 / 4) - ADDED);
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
// them, "invoice" + reversed "fdp.exe" reads as "invoiceexe.pdf". The last one
// is a letter that looks like a space.
const UNSEEN = /[\p{C}\p{Zl}\p{Zp}\p{Default_Ignorable_Code_Point}\u2800]/gu;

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
  'exe com scr pif cpl msi msp mst msix msixbundle appx appxbundle appinstaller application appref-ms gadget dll ocx sys drv msu cab wsb '
  + 'bat cmd ps1 ps1xml ps2 psc1 psm1 psd1 vb vbs vbe js jse mjs ws wsf wsh wsc sct hta msc inf reg rgs scf lnk url website '
  + 'library-ms search-ms searchconnector-ms settingcontent-ms theme themepack diagcab chm hlp rdp job '
  + 'jar jnlp war class py pyc pyo pyw pyz pyzw ipynb rb pl php sh bash zsh fish csh ksh run bin out elf so dylib desktop appimage deb rpm flatpakref snap '
  + 'app dmg pkg mpkg command tool terminal scpt scptd applescript osx workflow action webloc inetloc fileloc mobileconfig shortcut prefpane kext saver apk aab ipa xpi crx '
  + 'iso img vhd vhdx udf '
  + 'htm html xhtml xht mht mhtml shtml shtm svg svgz xml xsl xslt '
  + 'doc docb docm dot dotm wbk xls xlsm xlsb xlt xltm xla xlam xll xlw slk iqy ppt pptm pot potm pps ppsm ppa ppam sldm one onepkg '
  + 'mdb accdb accde ade adp mde odm rtf pub vsdm vssm vstm sln csproj code-workspace'
).split(' '));

export function isRisky(name) {
  const dot = name.lastIndexOf('.');
  return dot !== -1 && RISKY.has(name.slice(dot + 1).toLowerCase());
}
