// What our own pages encrypt: a text, files, or both, in a single ciphertext.
// The server cannot tell which: neither the name of a file nor the fact that
// there are any is readable from outside. Nothing here touches the page.
//
// Before encryption: four bytes, big-endian, for the length of a JSON header,
// that header, {"text": "…", "files": [{"name": "…", "size": n}]}, and the bytes
// of the files, one after the other. No type is kept: a file is only ever handed
// over as a download, so what its author says it is would serve nobody but an
// attacker.
//
// The format before this one, still read, held one file at most: {"text": "…"}
// with a "name" when there was one, and its bytes.
//
// Whoever wrote the link may have written this by hand. Everything read back is
// therefore checked, and the names of the files most of all.
import { PBKDF2_ITERATIONS, b64decode, b64encode, deriveKey } from './crypto.js';

const VERSION = 3;

// More would be a page of buttons rather than a secret.
export const MOST_FILES = 50;

// Authenticated with the ciphertext, so that the server cannot have one format
// read as the other.
const contextOf = (version) => new TextEncoder().encode(`stashbin:${version}`);

const headerOf = ({ text, files }) => new TextEncoder().encode(
  JSON.stringify({ text, files: files.map(({ name, size }) => ({ name, size })) })
);

function pack({ text, files }) {
  const header = headerOf({ text, files });
  const packed = new Uint8Array(files.reduce((sum, file) => sum + file.size, 4 + header.length));
  new DataView(packed.buffer).setUint32(0, header.length);
  packed.set(header, 4);
  let at = 4 + header.length;
  for (const file of files) {
    packed.set(file.bytes, at);
    at += file.size;
  }
  return packed;
}

function unpack(packed, version) {
  if (packed.length < 4) throw new Error('no header');
  const length = new DataView(packed.buffer, packed.byteOffset, packed.byteLength).getUint32(0);
  if (length > packed.length - 4) throw new Error('header cut short');
  const header = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(packed.subarray(4, 4 + length)));
  if (typeof header?.text !== 'string') throw new Error('no text');
  const body = packed.subarray(4 + length);
  let listed = header.files;
  if (version === 2) listed = header.name === undefined ? [] : [{ name: header.name, size: body.length }];
  if (!Array.isArray(listed) || listed.length > MOST_FILES) throw new Error('not a list of files');
  let at = 0;
  const files = listed.map((file) => {
    if (typeof file?.name !== 'string') throw new Error('not a name');
    if (!Number.isSafeInteger(file.size) || file.size < 0 || file.size > body.length - at) throw new Error('not a size');
    at += file.size;
    return { name: safeName(file.name), bytes: body.slice(at - file.size, at) };
  });
  if (at !== body.length) throw new Error('bytes of no file');
  return { text: header.text, files };
}

// What the length of the header and the tag of AES-GCM add, then what the rest
// of the request takes at most.
const ADDED = 4 + 16;
const AROUND = 1024;

// How long the request will be, for a page to refuse what is too large before
// reading it. A file is only asked for its name and its size.
export function requestSize({ text, files }) {
  const bytes = files.reduce((sum, file) => sum + file.size, headerOf({ text, files }).length);
  return Math.ceil((bytes + ADDED) * 4 / 3) + AROUND;
}

// The largest content such a request can hold.
export function contentLimit(requestMax) {
  return Math.max(0, Math.floor((requestMax - AROUND) * 3 / 4) - ADDED);
}

// @param content {text, files}, each file being {name, size, bytes}
export async function seal(content, password) {
  const urlKey = crypto.getRandomValues(new Uint8Array(32));
  const salt = crypto.getRandomValues(new Uint8Array(16));
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const key = await deriveKey(urlKey, password, salt, PBKDF2_ITERATIONS);
  const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: contextOf(VERSION) }, key, pack(content));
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
    { name: 'AES-GCM', iv: b64decode(payload.iv), additionalData: contextOf(payload.v) },
    key,
    b64decode(payload.ct)
  );
  try {
    return unpack(new Uint8Array(plain), payload.v);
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
  // Nobody reads further, and the patterns below take ages on a name of a million
  // characters, which somebody could write to freeze the page.
  const short = name.length > 2000 ? name.slice(0, 1000) + name.slice(-1000) : name;
  // In this order: Firefox shows half a character as \uFFFD once normalized.
  let safe = short.replace(UNSEEN, '')
    .normalize('NFC')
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
