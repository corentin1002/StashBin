#!/usr/bin/env python3
"""Creates a StashBin secret, and prints the link that reads it.

  export STASHBIN_URL=https://stash.example.com
  read -rs STASHBIN_TOKEN; export STASHBIN_TOKEN # asks for it, out of the history
  python3 stash.py --burn                        # asks for the secret, unseen
  printf %s "$secret" | python3 stash.py [--expire=1d] [--burn] [--reads=3] [--json]
  python3 stash.py --file=report.pdf [--file=key.pem]
  printf %s "$secret" | python3 stash.py --encrypt [--expire=1d] > secret.json

  --expire=WHEN  1h, 1d, 1w or 1m (unless the instance decides otherwise), or
                 a date, a time and its zone: 2027-01-31T18:00+01:00
  --burn         destroyed as soon as it is read
  --reads=N      destroyed at the Nth reading, from 1 to 100
  --file=PATH    attaches this file, up to 50 of them; no text is then read
  --stdin        with --file, sends the text of the standard input as well
  --generate=N   makes up a password of N characters, from 12 to 64, which the reader
                 will have to type, and gives it with the link
  --json         prints {"link", "delete_link"} rather than the link alone, and
                 "password" when it was made up
  --encrypt      sends nothing: prints the request for curl to send, and on
                 the error output the key, which goes after the # of the link
  --help         prints this

In a terminal, the link comes with its QR code, for a phone to scan. A program
that reads the output gets the link alone: a password made up here goes to the
error output.

Without a token, STASHBIN_USER and STASHBIN_PASS name an account instead.

STASHBIN_SECRET_PASS, when set, is a password of your own, which the reader will have
to type.
Passwords come from the environment because any user of the machine can read
the arguments of a command.

The secret is encrypted here, files and their names included: the server never
receives them, nor the key. This file stands on its own, so that it can be
copied anywhere. It needs Python 3.8 or later, and nothing else on Linux, where
it uses the OpenSSL library of the system. Elsewhere it needs one package,
cryptography: Python has no AES-GCM of its own. stash.php and stash.ps1 do the
same.
"""
import sys

if sys.version_info < (3, 8):
    sys.exit("This needs Python 3.8 or later.")

import argparse
import base64
import ctypes
import ctypes.util
import datetime
import getpass
import hashlib
import http.client
import json
import os
import re
import secrets
import select
import shutil
import threading
import time
import urllib.error
import urllib.request

ITERATIONS = 600000


class Failure(Exception):
    """Something to tell the person, without a trace."""


def base64url(data):
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode()


def openssl_library():
    """The OpenSSL library of the system, or None."""
    # macOS kills a program that loads its own copy, so it is not even tried.
    if sys.platform == "darwin":
        return None
    for name in (ctypes.util.find_library("crypto"), "libcrypto.so.3", "libcrypto.so.1.1"):
        try:
            library = ctypes.CDLL(name) if name else None
            if library and library.EVP_aes_256_gcm:
                return library
        except (OSError, AttributeError):
            pass
    return None


def seal_with_openssl(library, key, iv, content, bound):
    """AES-256-GCM, by the functions behind the openssl command, which refuses it."""
    pointer, number, data = ctypes.c_void_p, ctypes.c_int, ctypes.c_char_p
    # Without these, a 64-bit address would be cut to 32 bits.
    library.EVP_aes_256_gcm.restype = library.EVP_CIPHER_CTX_new.restype = pointer
    library.EVP_CIPHER_CTX_free.argtypes = [pointer]
    library.EVP_CIPHER_CTX_free.restype = None
    library.EVP_EncryptInit_ex.argtypes = [pointer, pointer, pointer, data, data]
    library.EVP_EncryptUpdate.argtypes = [pointer, pointer, pointer, data, number]
    library.EVP_EncryptFinal_ex.argtypes = [pointer, pointer, pointer]
    library.EVP_CIPHER_CTX_ctrl.argtypes = [pointer, number, number, pointer]
    get_tag = 0x10  # EVP_CTRL_GCM_GET_TAG

    sealed, tag, written = ctypes.create_string_buffer(len(content)), ctypes.create_string_buffer(16), number()
    context = library.EVP_CIPHER_CTX_new()
    try:
        done = (
            context
            and library.EVP_EncryptInit_ex(context, library.EVP_aes_256_gcm(), None, key, iv) == 1
            and library.EVP_EncryptUpdate(context, None, ctypes.byref(written), bound, len(bound)) == 1
            and library.EVP_EncryptUpdate(context, sealed, ctypes.byref(written), content, len(content)) == 1
            and written.value == len(content)
            and library.EVP_EncryptFinal_ex(context, tag, ctypes.byref(written)) == 1
            and library.EVP_CIPHER_CTX_ctrl(context, get_tag, 16, tag) == 1
        )
    finally:
        library.EVP_CIPHER_CTX_free(context)
    if not done:
        raise Failure("The OpenSSL library of this system could not encrypt.")
    return sealed.raw + tag.raw


def seal(key, iv, content, bound):
    try:
        from cryptography.hazmat.primitives.ciphers.aead import AESGCM
    except ImportError:
        library = openssl_library()
        if library is None:
            raise Failure(
                "Nothing here can encrypt: install the Python package \"cryptography\" with one of:\n"
                "  apt install python3-cryptography\n"
                "  dnf install python3-cryptography\n"
                "  python3 -m pip install cryptography"
            ) from None
        return seal_with_openssl(library, key, iv, content, bound)
    return AESGCM(key).encrypt(iv, content, bound)


def encrypt(text, files, password, url_key, salt, iv):
    """What seal() does in public/assets/js/content.js: a header with the text and
    the list of files, then their bytes. Always, even without a file: another
    format for those would tell the server which secrets hold one. The random
    values are arguments only so that a test can check the result byte for byte.
    """
    listed = [{"name": name, "size": len(data)} for name, data in files]
    header = json.dumps({"text": text, "files": listed}, ensure_ascii=False, separators=(",", ":")).encode()
    content = b"".join([len(header).to_bytes(4, "big"), header] + [data for _, data in files])
    key = hashlib.pbkdf2_hmac("sha256", url_key + password.encode(), salt, ITERATIONS, 32)
    return {
        "v": 3,
        "iv": base64url(iv),
        "salt": base64url(salt),
        "iter": ITERATIONS,
        "pwd": 1 if password else 0,
        "ct": base64url(seal(key, iv, content, b"stashbin:3")),
    }


def link_proof(url_key):
    """Shows the server that one holds the link, without saying its key: a damaged
    link then destroys nothing."""
    return base64url(hashlib.sha256(b"stashbin:link" + url_key).digest())


def attach(path):
    try:
        with open(path, "rb") as file:
            data = file.read()
    except OSError:
        raise Failure(f"Could not read the file: {path!a}") from None
    if not data:
        raise Failure(f"This file is empty: {path!a}")
    name = os.path.basename(path)
    try:
        name.encode()
    except UnicodeEncodeError:
        raise Failure(f"The name of this file is not UTF-8: {path!a}") from None
    return name, data


def lifetime(when):
    """The lifetime asked for, as the API takes it. The zone is required, so that
    the three clients read the same date the same way."""
    if not re.match(r"\d{4}-", when):
        return {"expire": when}
    try:
        if not re.fullmatch(r"\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?(Z|[+-]\d\d:\d\d)", when, re.ASCII):
            raise ValueError
        at = datetime.datetime.fromisoformat(when.replace("Z", "+00:00"))
    except ValueError:
        raise Failure("A date is written with its time and zone: --expire=2027-01-31T18:00+01:00") from None
    return {"expire": "custom", "expires_at": int(at.timestamp())}


class Stay(urllib.request.HTTPRedirectHandler):
    """What identifies us is for this address, not for wherever it might point."""

    def redirect_request(self, *_):
        return None


LOCAL = re.compile(r"http://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(/|$)", re.IGNORECASE)


def send_once(url, authorization, body):
    # A proxy has no business with this very machine, and would read the token there.
    handlers = [Stay, urllib.request.ProxyHandler({})] if LOCAL.match(url) else [Stay]
    try:
        request = urllib.request.Request(url, json.dumps(body).encode(), {
            "Content-Type": "application/json",
            "Authorization": authorization,
        })
        with urllib.request.build_opener(*handlers).open(request, timeout=120) as answer:
            status, raw = answer.status, answer.read()
    except urllib.error.HTTPError as error:
        if 300 <= error.code < 400:
            return error.code, {"error": f"this address leads to {error.headers.get('Location')}, which STASHBIN_URL should name"}
        status, raw = error.code, error.read()
    except (OSError, ValueError, http.client.HTTPException) as error:
        raise Failure(f"Could not reach {url}: {getattr(error, 'reason', error)}") from None
    try:
        answer = json.loads(raw)
    except ValueError:
        answer = None
    return status, answer if isinstance(answer, dict) else {}


def send(url, authorization, body):
    """Tries twice: thanks to idempotency_key, a secret whose link was lost on
    its way is found again rather than created twice."""
    try:
        status, answer = send_once(url, authorization, body)
        if answer or 300 <= status < 500:
            return status, answer
    except Failure:
        pass
    time.sleep(1)
    return send_once(url, authorization, body)


# By version of QR code, starting at 1, at error correction level L: bytes of data,
# bytes of correction in each block, blocks, and where the small marks are.
QR = [
    (19, 7, 1, []), (34, 10, 1, [6, 18]), (55, 15, 1, [6, 22]), (80, 20, 1, [6, 26]), (108, 26, 1, [6, 30]),
    (136, 18, 2, [6, 34]), (156, 20, 2, [6, 22, 38]), (194, 24, 2, [6, 24, 42]), (232, 30, 2, [6, 26, 46]), (274, 18, 4, [6, 28, 50]),
]
QR_VERSION = {7: 0x07C94, 8: 0x085BC, 9: 0x09A99, 10: 0x0A4D3}
QR_FORMAT = 0x77C4  # level L, mask 0


def multiply(a, b):
    """In GF(256), modulo x^8 + x^4 + x^3 + x^2 + 1."""
    product = 0
    while b:
        product ^= a if b & 1 else 0
        a = (a << 1) ^ (0x11D if a & 0x80 else 0)
        b >>= 1
    return product


def qr_correction(block, size):
    divisor, root = [0] * (size - 1) + [1], 1
    for _ in range(size):
        divisor = [multiply(term, root) ^ after for term, after in zip(divisor, divisor[1:] + [0])]
        root = multiply(root, 2)
    rest = [0] * size
    for byte in block:
        factor = byte ^ rest[0]
        rest = [term ^ multiply(by, factor) for term, by in zip(rest[1:] + [0], divisor)]
    return rest


def qr_lines(text):
    """The QR code of a text, two rows to a line, or nothing if it is too long.

    A smaller version of public/assets/js/qr.js: the lowest level of correction,
    for the code to fit a terminal, and always the same mask, which the random
    part of a link makes as good as another."""
    data = text.encode()
    version = next((v for v, (room, *_) in enumerate(QR, 1) if len(data) + (2 if v < 10 else 3) <= room), None)
    if version is None:
        return []
    room, correction, count, marks = QR[version - 1]
    bits = "0100" + format(len(data), "08b" if version < 10 else "016b") + "".join(format(b, "08b") for b in data) + "0000"
    filled = [int(bits[i:i + 8], 2) for i in range(0, len(bits), 8)]
    filled += [(0xEC, 0x11)[i % 2] for i in range(room - len(filled))]
    blocks, start = [], 0
    for i in range(count):
        end = start + room // count + (1 if i >= count - room % count else 0)
        blocks.append(filled[start:end])
        start = end
    checks = [qr_correction(block, correction) for block in blocks]
    sent = [row[i] for rows in (blocks, checks) for i in range(len(rows[-1])) for row in rows if i < len(row)]

    size = version * 4 + 17
    grid = {}

    def put(x, y, dark):
        if 0 <= x < size and 0 <= y < size:
            grid[x, y] = bool(dark)

    for i in range(size):
        put(6, i, i % 2 == 0)
        put(i, 6, i % 2 == 0)
    for cx, cy in ((3, 3), (size - 4, 3), (3, size - 4)):
        for dx in range(-4, 5):
            for dy in range(-4, 5):
                put(cx + dx, cy + dy, max(abs(dx), abs(dy)) not in (2, 4))
    for cx in marks:
        for cy in marks:
            if (cx, cy) not in ((6, 6), (6, marks[-1]), (marks[-1], 6)):
                for dx in range(-2, 3):
                    for dy in range(-2, 3):
                        put(cx + dx, cy + dy, max(abs(dx), abs(dy)) != 1)
    for i in range(15):
        dark = QR_FORMAT >> i & 1
        put(8 if i < 8 else (7 if i == 8 else 14 - i), (i if i < 6 else i + 1) if i < 8 else 8, dark)
        put(size - 1 - i if i < 8 else 8, 8 if i < 8 else size - 15 + i, dark)
    put(8, size - 8, True)
    for i in range(18 if version in QR_VERSION else 0):
        far, near, dark = size - 11 + i % 3, i // 3, QR_VERSION[version] >> i & 1
        put(far, near, dark)
        put(near, far, dark)

    stream = "".join(format(byte, "08b") for byte in sent)
    used = 0
    for right in [*range(size - 1, 6, -2), 5, 3, 1]:
        for step in range(size):
            y = size - 1 - step if (right + 1) & 2 == 0 else step
            for x in (right, right - 1):
                if (x, y) not in grid:
                    dark = stream[used:used + 1] == "1"
                    grid[x, y] = dark != ((x + y) % 2 == 0)
                    used += 1

    # Four empty modules all around, which readers need.
    shapes = {(False, False): " ", (True, False): "\u2580", (False, True): "\u2584", (True, True): "\u2588"}
    around = range(-4, size + 4)
    return ["".join(shapes[grid.get((x, y), False), grid.get((x, y + 1), False)] for x in around) for y in around[::2]]


def show_code(link):
    """Black on white whatever the colours of the terminal, or phones would not read it."""
    lines = qr_lines(link)
    if not lines or len(lines[0]) > (shutil.get_terminal_size().columns or 80):
        return
    try:
        print("\n" + "\n".join(f"\x1b[38;5;16;48;5;231m{line}\x1b[0m" for line in lines))
    except UnicodeEncodeError:
        pass


class Parser(argparse.ArgumentParser):
    def error(self, message):
        raise Failure(f"{message[:1].upper()}{message[1:]}. See --help.")

    def format_help(self):
        return __doc__


# Without what is mistaken for something else: i, l, o, 0, 1 and the capitals alike.
KINDS = ("abcdefghjkmnpqrstuvwxyz", "ABCDEFGHJKMNPQRSTUVWXYZ", "23456789")


def new_password(size):
    """What newPassword() does in public/assets/js/password.js."""
    while True:
        made = "".join(secrets.choice("".join(KINDS)) for _ in range(size))
        if all(set(made) & set(kind) for kind in KINDS):
            return made


def length_of_password(value):
    if not re.fullmatch(r"1[2-9]|[2-5][0-9]|6[0-4]", value):
        raise Failure("--generate takes a number of characters, from 12 to 64.")
    return int(value)


def number_of_reads(value):
    if not re.fullmatch(r"[1-9][0-9]?|100", value):
        raise Failure("--reads takes a whole number, from 1 to 100.")
    return int(value)


SEVERAL_LINES = "Only one line can be typed or pasted here. For more, use --file, or a pipe: python3 stash.py < file"


def ask_secret():
    """One line, unseen. getpass() would do, but drops what follows the first line
    of a paste without a word: most of a private key."""
    try:
        import termios
    except ImportError:
        import msvcrt

        typed = getpass.getpass("Secret: ")
        time.sleep(0.2)
        more = msvcrt.kbhit()
        while msvcrt.kbhit():
            msvcrt.getwch()
        if more:
            raise Failure(SEVERAL_LINES)
        return typed

    before = termios.tcgetattr(0)
    unseen = termios.tcgetattr(0)
    unseen[3] &= ~termios.ECHO
    # Not the error output, which may be a file that receives the key.
    with open("/dev/tty", "w") as screen:
        print("Secret: ", end="", file=screen, flush=True)
        try:
            termios.tcsetattr(0, termios.TCSAFLUSH, unseen)
            typed = os.read(0, 65536)
            # What is left, even without an end of line, can only be seen that way.
            unseen[3] &= ~termios.ICANON
            termios.tcsetattr(0, termios.TCSANOW, unseen)
            more = select.select([0], [], [], 0.2)[0]
        finally:
            # Drops the rest as well, which the shell would take for commands.
            termios.tcsetattr(0, termios.TCSAFLUSH, before)
            print(file=screen)
    # A terminal also cuts a line that is too long.
    if more or len(typed) >= (1023 if sys.platform == "darwin" else 4095):
        raise Failure(SEVERAL_LINES)
    return as_text(typed.rstrip(b"\n"))


def as_text(data):
    try:
        return data.decode()
    except UnicodeDecodeError:
        raise Failure("The secret is not UTF-8 text. To send it as it is, use --file.") from None


def read_text(files, wanted):
    # None when it is closed.
    if sys.stdin is None:
        return ""
    if sys.stdin.isatty():
        # Typed here rather than in the command, it stays out of the shell's history.
        return "" if files else ask_secret()
    if wanted or not files:
        # Windows puts a mark before the text, which nobody sees and a password would keep.
        text = as_text(sys.stdin.buffer.read())
        return text[1:] if text[:1] == "\ufeff" else text
    # In a loop that reads a list, what is there is the rest of the list, and not for
    # whoever receives this file.
    notice = threading.Timer(5, print, ["Waiting for the standard input to end. To leave it out: < /dev/null"], {"file": sys.stderr})
    notice.daemon = True
    notice.start()
    try:
        if sys.stdin.buffer.read(1):
            raise Failure("There is something on the standard input: --stdin sends it as the text, < /dev/null leaves it out.")
    finally:
        notice.cancel()
    return ""


def main(arguments):
    parser = Parser(allow_abbrev=False)
    parser.add_argument("--expire")
    parser.add_argument("--burn", action="store_true")
    parser.add_argument("--reads", type=number_of_reads)
    parser.add_argument("--file", action="append", default=[])
    parser.add_argument("--stdin", action="store_true")
    parser.add_argument("--generate", type=length_of_password)
    parser.add_argument("--json", action="store_true")
    parser.add_argument("--encrypt", action="store_true")
    options = parser.parse_args(arguments)

    body = {} if options.expire is None else lifetime(options.expire)
    if options.burn:
        body["burn"] = True
    if options.reads is not None:
        body["max_reads"] = options.reads

    for name in ("STASHBIN_USER", "STASHBIN_PASS", "STASHBIN_SECRET_PASS"):
        try:
            os.environ.get(name, "").encode()
        except UnicodeEncodeError:
            raise Failure(f"{name} is not UTF-8 text.") from None
    url = os.environ.get("STASHBIN_URL", "").strip().rstrip("/")
    if not options.encrypt and not LOCAL.match(url) and not url.lower().startswith("https://"):
        raise Failure("STASHBIN_URL must be an https:// address: a password is sent there.")

    token = os.environ.get("STASHBIN_TOKEN", "").strip()
    if re.search(r"[^!-~]", token):
        raise Failure("STASHBIN_TOKEN holds a character that no token has.")
    account = f"{os.environ.get('STASHBIN_USER', '')}:{os.environ.get('STASHBIN_PASS', '')}"
    authorization = f"Bearer {token}" if token else "Basic " + base64.b64encode(account.encode()).decode()

    password = os.environ.get("STASHBIN_SECRET_PASS", "")
    if options.generate and password:
        raise Failure("Either --generate or STASHBIN_SECRET_PASS: a secret has one password.")
    if options.generate and options.encrypt:
        raise Failure("--encrypt takes the password from STASHBIN_SECRET_PASS, not from --generate.")
    if options.generate:
        password = new_password(options.generate)

    if len(options.file) > 50:
        raise Failure("Too many files: 50 at most.")
    files = [attach(path) for path in options.file]
    text = read_text(files, options.stdin)
    if not text and not files:
        raise Failure("The secret is read from standard input, as UTF-8 text.")

    url_key = os.urandom(32)
    body["idempotency_key"] = base64url(os.urandom(16))
    body["link_proof"] = link_proof(url_key)
    body["payload"] = encrypt(text, files, password, url_key, os.urandom(16), os.urandom(12))
    if options.encrypt:
        print(json.dumps(body))
        print(base64url(url_key), file=sys.stderr)
        return

    status, answer = send(f"{url}/api.php", authorization, body)
    if status != 201 or "id" not in answer or "delete_token" not in answer:
        raise Failure(f"Refused (HTTP {status}): {answer.get('error', 'not an answer from StashBin')}")
    link = f"{url}/view.php?id={answer['id']}#{base64url(url_key)}"
    delete_link = f"{url}/delete.php?id={answer['id']}#{answer['delete_token']}"
    made_up = {"password": password} if options.generate else {}
    try:
        print(json.dumps({"link": link, "delete_link": delete_link, **made_up}) if options.json else link, flush=True)
    except OSError as error:
        # Or Python tries again on its way out.
        os.dup2(os.open(os.devnull, os.O_WRONLY), 1)
        raise Failure(f"The secret is created, but its link could not be written ({error.strerror}): {link}") from None
    if not options.json:
        if made_up:
            print(f"Password, to send another way than the link: {password}", file=sys.stderr)
    if not options.json and sys.stdout.isatty():
        show_code(link)


if __name__ == "__main__":
    try:
        main(sys.argv[1:])
    except Failure as failure:
        print(failure, file=sys.stderr)
        sys.exit(1)
    except KeyboardInterrupt:
        sys.exit(130)
