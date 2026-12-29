// Reads a QR code off the screen, with a reader that is not ours.
import jsQR from 'jsqr';
import { PNG } from 'pngjs';

export const decode = (pixels, width, height) => (jsQR.default ?? jsQR)(new Uint8ClampedArray(pixels), width, height)?.data ?? null;

/** What a camera pointed at the screen would read. */
export async function scan(p) {
  const { data, width, height } = PNG.sync.read(await p.locator('#qr-image').screenshot());
  return decode(data, width, height);
}
