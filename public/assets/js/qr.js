// Draws a QR code (ISO/IEC 18004) without the text leaving the browser: a link
// carries the key of its secret, so no server may draw it. Imports nothing and
// does not touch the page.
//
// Bytes only, at error correction level M, up to version 20: 666 bytes. Beyond,
// a phone has trouble reading the code off a screen.

// By version, starting at 1.
const CORRECTION_PER_BLOCK = [10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26];
const BLOCKS = [1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16];

const MASKS = [
  (x, y) => (x + y) % 2,
  (x, y) => y % 2,
  (x, y) => x % 3,
  (x, y) => (x + y) % 3,
  (x, y) => (Math.floor(x / 3) + Math.floor(y / 2)) % 2,
  (x, y) => ((x * y) % 2) + ((x * y) % 3),
  (x, y) => (((x * y) % 2) + ((x * y) % 3)) % 2,
  (x, y) => (((x + y) % 2) + ((x * y) % 3)) % 2,
];

const bit = (value, rank) => ((value >>> rank) & 1) === 1;

/** Bytes the code holds, correction included. */
function capacity(version) {
  let modules = (16 * version + 128) * version + 64;
  if (version >= 2) {
    const marks = Math.floor(version / 7) + 2;
    modules -= (25 * marks - 10) * marks - 55;
    if (version >= 7) modules -= 36;
  }
  return Math.floor(modules / 8);
}

const dataCapacity = (version) => capacity(version) - CORRECTION_PER_BLOCK[version - 1] * BLOCKS[version - 1];
const lengthBits = (version) => (version < 10 ? 8 : 16);

/** The text as the code's data bytes: mode, length, text, padding. */
function dataBytes(bytes, version) {
  let bits = '0100' + bytes.length.toString(2).padStart(lengthBits(version), '0');
  for (const byte of bytes) bits += byte.toString(2).padStart(8, '0');
  const room = dataCapacity(version) * 8;
  bits += '0'.repeat(Math.min(4, room - bits.length));
  bits += '0'.repeat((8 - (bits.length % 8)) % 8);
  const data = bits.match(/.{8}/g).map((byte) => parseInt(byte, 2));
  for (let pad = 0xec; data.length < room / 8; pad ^= 0xec ^ 0x11) data.push(pad);
  return data;
}

// Multiplication in GF(256), modulo x^8 + x^4 + x^3 + x^2 + 1.
function multiply(a, b) {
  let product = 0;
  for (let i = 7; i >= 0; i--) product = (product << 1) ^ ((product >>> 7) * 0x11d) ^ (bit(b, i) ? a : 0);
  return product;
}

/** The Reed-Solomon divisor of that degree, its leading 1 left out. */
function divisor(degree) {
  const terms = new Array(degree).fill(0);
  terms[degree - 1] = 1;
  for (let i = 0, root = 1; i < degree; i++, root = multiply(root, 2)) {
    for (let j = 0; j < degree; j++) terms[j] = multiply(terms[j], root) ^ (terms[j + 1] ?? 0);
  }
  return terms;
}

function correction(block, by) {
  const rest = new Array(by.length).fill(0);
  for (const byte of block) {
    const factor = byte ^ rest.shift();
    rest.push(0);
    by.forEach((term, i) => { rest[i] ^= multiply(term, factor); });
  }
  return rest;
}

/** Data and correction, cut into blocks and interleaved. */
function codewords(data, version) {
  const count = BLOCKS[version - 1];
  const by = divisor(CORRECTION_PER_BLOCK[version - 1]);
  // The last blocks are one byte longer when the data does not divide evenly.
  const short = count - (data.length % count);
  const blocks = [];
  for (let i = 0, from = 0; i < count; i++) {
    const to = from + Math.floor(data.length / count) + (i < short ? 0 : 1);
    blocks.push(data.slice(from, to));
    from = to;
  }
  const interleave = (rows) => rows.at(-1).flatMap((_, i) => rows.filter((row) => i < row.length).map((row) => row[i]));
  return [...interleave(blocks), ...interleave(blocks.map((block) => correction(block, by)))];
}

function alignmentCentres(version, size) {
  if (version === 1) return [];
  const count = Math.floor(version / 7) + 2;
  const step = Math.ceil((version * 4 + 4) / (count * 2 - 2)) * 2;
  const others = Array.from({ length: count - 1 }, (_, i) => size - 7 - i * step);
  return [6, ...others.reverse()];
}

function drawFormat(set, size, mask) {
  // Level M is 00: the mask is all there is to say.
  let rest = mask;
  for (let i = 0; i < 10; i++) rest = (rest << 1) ^ ((rest >>> 9) * 0x537);
  const format = ((mask << 10) | rest) ^ 0x5412;
  for (let i = 0; i < 15; i++) {
    // Around the first corner, stepping over the timing lines…
    if (i < 8) set(8, i < 6 ? i : i + 1, bit(format, i));
    else set(i === 8 ? 7 : 14 - i, 8, bit(format, i));
    // …and again, shared between the two others.
    if (i < 8) set(size - 1 - i, 8, bit(format, i));
    else set(8, size - 15 + i, bit(format, i));
  }
  set(8, size - 8, true);
}

/** Everything whose place does not depend on the text. */
function drawPatterns(set, size, version) {
  for (let i = 0; i < size; i++) {
    set(6, i, i % 2 === 0);
    set(i, 6, i % 2 === 0);
  }
  for (const [cx, cy] of [[3, 3], [size - 4, 3], [3, size - 4]]) {
    for (let dy = -4; dy <= 4; dy++) {
      for (let dx = -4; dx <= 4; dx++) {
        const ring = Math.max(Math.abs(dx), Math.abs(dy));
        set(cx + dx, cy + dy, ring !== 2 && ring !== 4);
      }
    }
  }
  const centres = alignmentCentres(version, size);
  const last = centres.length - 1;
  centres.forEach((cx, i) => centres.forEach((cy, j) => {
    // The three corners that already hold a larger mark.
    if ((i === 0 && j === 0) || (i === 0 && j === last) || (i === last && j === 0)) return;
    for (let dy = -2; dy <= 2; dy++) {
      for (let dx = -2; dx <= 2; dx++) set(cx + dx, cy + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
    }
  }));
  if (version >= 7) {
    let rest = version;
    for (let i = 0; i < 12; i++) rest = (rest << 1) ^ ((rest >>> 11) * 0x1f25);
    const written = (version << 12) | rest;
    for (let i = 0; i < 18; i++) {
      const [far, near] = [size - 11 + (i % 3), Math.floor(i / 3)];
      set(far, near, bit(written, i));
      set(near, far, bit(written, i));
    }
  }
}

/** In pairs of columns from the right, up then down, around the patterns. */
function drawData(modules, reserved, bytes) {
  const size = modules.length;
  let next = 0;
  for (let right = size - 1; right >= 1; right -= 2) {
    if (right === 6) right = 5;
    const upwards = ((right + 1) & 2) === 0;
    for (let step = 0; step < size; step++) {
      const y = upwards ? size - 1 - step : step;
      for (const x of [right, right - 1]) {
        if (reserved[y][x]) continue;
        if (next < bytes.length * 8) modules[y][x] = bit(bytes[next >>> 3], 7 - (next & 7));
        next++;
      }
    }
  }
}

/** What makes a code hard to read, as the standard counts it. */
function penalty(modules) {
  const size = modules.length;
  const rows = modules.map((row) => row.map(Number).join(''));
  const columns = modules.map((_, x) => rows.map((row) => row[x]).join(''));
  let score = 0;
  for (const line of [...rows, ...columns]) {
    for (const [run] of line.matchAll(/0{5,}|1{5,}/g)) score += run.length - 2;
    score += 40 * [...line.matchAll(/(?=10111010000|00001011101)/g)].length;
  }
  for (let y = 1; y < size; y++) {
    for (let x = 1; x < size; x++) {
      const colour = modules[y][x];
      if (colour === modules[y][x - 1] && colour === modules[y - 1][x] && colour === modules[y - 1][x - 1]) score += 3;
    }
  }
  const dark = rows.join('').replaceAll('0', '').length / (size * size);
  return score + 10 * Math.floor(Math.abs(dark - 0.5) * 20);
}

/** The code as rows of booleans, true for a dark module, or null when the text
 *  is too long for one. */
export function qrModules(text) {
  const bytes = new TextEncoder().encode(text);
  const version = BLOCKS.findIndex((_, i) => 4 + lengthBits(i + 1) + bytes.length * 8 <= dataCapacity(i + 1) * 8) + 1;
  if (version === 0) return null;

  const size = version * 4 + 17;
  const grid = () => Array.from({ length: size }, () => new Array(size).fill(false));
  const [drawn, reserved] = [grid(), grid()];
  const set = (x, y, dark) => {
    if (x < 0 || y < 0 || x >= size || y >= size) return;
    drawn[y][x] = dark;
    reserved[y][x] = true;
  };
  drawPatterns(set, size, version);
  drawFormat(set, size, 0);
  drawData(drawn, reserved, codewords(dataBytes(bytes, version), version));

  let best = null;
  MASKS.forEach((mask, rank) => {
    const modules = drawn.map((row, y) => row.map((dark, x) => (reserved[y][x] ? dark : dark !== (mask(x, y) === 0))));
    drawFormat((x, y, dark) => { modules[y][x] = dark; }, size, rank);
    const score = penalty(modules);
    if (best === null || score < best.score) best = { modules, score };
  });
  return best.modules;
}
