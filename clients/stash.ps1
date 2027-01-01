<#
.SYNOPSIS
Creates a StashBin secret, and prints the link that reads it.

.DESCRIPTION
The secret is encrypted here, files and their names included: the server never
receives them, nor the key. This file stands on its own, so that it can be copied
anywhere. It needs nothing but PowerShell 7, or Windows PowerShell 5.1, which comes
with Windows, and .NET Framework 4.7.2, which comes with it since 2018. stash.php and
stash.py do the same.

In a terminal, the link comes with its QR code, for a phone to scan. A program that
reads the output, or a variable that takes it, gets the link alone: a password made
up here goes to the error output.

$env:STASHBIN_URL is the address of the instance, and $env:STASHBIN_TOKEN a token.
Without a token, STASHBIN_USER and STASHBIN_PASS name an account instead.

$env:STASHBIN_SECRET_PASS, when set, is a password of your own, which the reader will
have to type.
Passwords come from the environment because other programs can read the arguments
of a command.

.PARAMETER Expire
1h, 1d, 1w or 1m (unless the instance decides otherwise), or a date, a time and its
zone: 2027-01-31T18:00+01:00

.PARAMETER Burn
Destroyed as soon as it is read.

.PARAMETER Reads
Destroyed at the Nth reading, from 1 to 100.

.PARAMETER File
Attaches these files, up to 50 of them; the text may then be left out.

.PARAMETER Stdin
With -File, and started from another shell, sends the text of the standard input as
well.

.PARAMETER Generate
Makes up a password of that many characters, from 12 to 64, which the reader will have
to type, and gives it with the link.

.PARAMETER Json
Prints {"link", "delete_link"} rather than the link alone, and "password" when
it was made up.

.PARAMETER Encrypt
Sends nothing: prints the request for another program to send, and on the error
output the key, which goes after the # of the link.

.PARAMETER Help
Prints this.

.PARAMETER Text
The secret, from the pipeline. Several lines make one secret.

.EXAMPLE
.\stash.ps1 -Burn
Asks for the secret, which does not show.

.EXAMPLE
Get-Content -Raw -Encoding UTF8 notes.txt | .\stash.ps1 -Expire 1d -Reads 3

.EXAMPLE
.\stash.ps1 -File report.pdf, key.pem
#>
# Nothing but ASCII in this file: Windows PowerShell reads it in the encoding of
# the machine.
[CmdletBinding(PositionalBinding = $false)]
param(
    [string] $Expire,
    [switch] $Burn,
    [ValidateRange(1, 100)] [int] $Reads,
    [string[]] $File = @(),
    [switch] $Stdin,
    [ValidateRange(12, 64)] [int] $Generate,
    [switch] $Json,
    [switch] $Encrypt,
    [switch] $Help,
    [Parameter(ValueFromPipeline = $true)] [AllowEmptyString()] [string] $Text
)

begin {
    Set-StrictMode -Version 2
    $ErrorActionPreference = 'Stop'
    $Iterations = 600000
    $Local = '^http://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(/|\z)'
    $Lines = New-Object System.Collections.Generic.List[string]

    function ConvertTo-Base64Url([byte[]] $Bytes) {
        [Convert]::ToBase64String($Bytes).TrimEnd('=').Replace('+', '-').Replace('/', '_')
    }

    # ConvertTo-Json writes the same text differently from one version to the next.
    function ConvertTo-JsonString([string] $Value) {
        $escaped = [regex]::Replace($Value, '[\x00-\x1f"\\]', {
            param($found)
            switch ([int][char] $found.Value) {
                8 { '\b' } 9 { '\t' } 10 { '\n' } 12 { '\f' } 13 { '\r' } 34 { '\"' } 92 { '\\' }
                default { '\u{0:x4}' -f $_ }
            }
        })
        '"' + $escaped + '"'
    }

    # Strict: half a character would otherwise be replaced without a word.
    function ConvertTo-Utf8([string] $Value) {
        try {
            , (New-Object Text.UTF8Encoding $false, $true).GetBytes($Value)
        } catch {
            throw 'This is not text that can be written in UTF-8.'
        }
    }

    function Read-StandardInput {
        $all = New-Object IO.MemoryStream
        [Console]::OpenStandardInput().CopyTo($all)
        try {
            # Windows puts a mark before the text, which nobody sees and a password
            # would keep.
            (New-Object Text.UTF8Encoding $false, $true).GetString($all.ToArray()) -replace '^\uFEFF', ''
        } catch {
            throw 'What comes from the standard input is not UTF-8 text.'
        }
    }

    # In a loop that reads a list, what is there is the rest of the list, and not for
    # whoever receives this file.
    function Assert-NothingWaiting {
        $one = New-Object byte[] 1
        $reading = [Console]::OpenStandardInput().ReadAsync($one, 0, 1)
        if (-not $reading.Wait(5000)) {
            [Console]::Error.WriteLine('Waiting for the standard input to end. To leave it out: < /dev/null')
        }
        if ($reading.Result -gt 0) { throw 'There is something on the standard input: -Stdin sends it as the text, < /dev/null leaves it out.' }
    }

    # One line, unseen: the rest of a paste would be dropped without a word, which is
    # most of a private key.
    function Read-Secret {
        $typed = Read-Host -Prompt 'Secret' -AsSecureString
        Start-Sleep -Milliseconds 200
        $more = $false
        # Not every host has a keyboard to ask about, and a terminal also sends answers of
        # its own, which are no text.
        try {
            while ([Console]::KeyAvailable) {
                $key = [Console]::ReadKey($true)
                if ($key.Key -eq 'Enter' -or -not [char]::IsControl($key.KeyChar)) { $more = $true }
            }
        } catch { }
        if ($more) { throw 'Only one line can be typed or pasted here. For more, use -File, or: Get-Content -Raw file | .\stash.ps1' }
        (New-Object Management.Automation.PSCredential 'x', $typed).GetNetworkCredential().Password
    }

    function Get-RandomBytes([int] $Count) {
        $bytes = New-Object byte[] $Count
        $source = [Security.Cryptography.RandomNumberGenerator]::Create()
        $source.GetBytes($bytes)
        $source.Dispose()
        , $bytes
    }

    # AES-256-GCM, the 16-byte tag at the end. .NET has it since PowerShell 7;
    # before, it is asked of Windows itself (CNG).
    function Protect-Bytes([byte[]] $Key, [byte[]] $Iv, [byte[]] $Content, [byte[]] $Associated) {
        $sealed = New-Object byte[] ($Content.Length + 16)
        $tag = New-Object byte[] 16
        $type = 'System.Security.Cryptography.AesGcm' -as [type]
        if ($null -ne $type) {
            $cipher = New-Object byte[] $Content.Length
            # The size of the tag is asked for since .NET 8.
            $sized = $type.GetConstructor([type[]] @([byte[]], [int]))
            $aes = if ($null -ne $sized) { $type::new($Key, 16) } else { $type::new($Key) }
            $aes.Encrypt($Iv, $Content, $cipher, $tag, $Associated)
            $aes.Dispose()
        } else {
            if ($null -eq ('StashBin.Gcm' -as [type])) {
                Add-Type -TypeDefinition @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Text;

namespace StashBin {
    public static class Gcm {
        [StructLayout(LayoutKind.Sequential)]
        struct Info {
            public int cbSize;
            public int dwInfoVersion;
            public IntPtr pbNonce;
            public int cbNonce;
            public IntPtr pbAuthData;
            public int cbAuthData;
            public IntPtr pbTag;
            public int cbTag;
            public IntPtr pbMacContext;
            public int cbMacContext;
            public int cbAAD;
            public long cbData;
            public int dwFlags;
        }

        [DllImport("bcrypt.dll", CharSet = CharSet.Unicode)]
        static extern int BCryptOpenAlgorithmProvider(out IntPtr algorithm, string id, string implementation, int flags);
        [DllImport("bcrypt.dll")]
        static extern int BCryptCloseAlgorithmProvider(IntPtr algorithm, int flags);
        [DllImport("bcrypt.dll", CharSet = CharSet.Unicode)]
        static extern int BCryptSetProperty(IntPtr target, string name, byte[] value, int size, int flags);
        [DllImport("bcrypt.dll")]
        static extern int BCryptGenerateSymmetricKey(IntPtr algorithm, out IntPtr key, IntPtr buffer, int bufferSize, byte[] secret, int secretSize, int flags);
        [DllImport("bcrypt.dll")]
        static extern int BCryptDestroyKey(IntPtr key);
        [DllImport("bcrypt.dll")]
        static extern int BCryptEncrypt(IntPtr key, byte[] input, int inputSize, ref Info info, IntPtr iv, int ivSize, byte[] output, int outputSize, out int written, int flags);

        static void Check(int status) {
            if (status != 0) throw new Win32Exception("Windows could not encrypt (0x" + status.ToString("x8") + ").");
        }

        public static byte[] Encrypt(byte[] key, byte[] iv, byte[] content, byte[] associated, byte[] tag) {
            IntPtr algorithm = IntPtr.Zero, handle = IntPtr.Zero;
            GCHandle nonce = GCHandle.Alloc(iv, GCHandleType.Pinned);
            GCHandle extra = GCHandle.Alloc(associated, GCHandleType.Pinned);
            GCHandle mark = GCHandle.Alloc(tag, GCHandleType.Pinned);
            try {
                Check(BCryptOpenAlgorithmProvider(out algorithm, "AES", null, 0));
                byte[] mode = Encoding.Unicode.GetBytes("ChainingModeGCM\0");
                Check(BCryptSetProperty(algorithm, "ChainingMode", mode, mode.Length, 0));
                Check(BCryptGenerateSymmetricKey(algorithm, out handle, IntPtr.Zero, 0, key, key.Length, 0));
                Info info = new Info();
                info.cbSize = Marshal.SizeOf(typeof(Info));
                info.dwInfoVersion = 1;
                info.pbNonce = nonce.AddrOfPinnedObject();
                info.cbNonce = iv.Length;
                info.pbAuthData = extra.AddrOfPinnedObject();
                info.cbAuthData = associated.Length;
                info.pbTag = mark.AddrOfPinnedObject();
                info.cbTag = tag.Length;
                byte[] output = new byte[content.Length];
                int written;
                Check(BCryptEncrypt(handle, content, content.Length, ref info, IntPtr.Zero, 0, output, output.Length, out written, 0));
                if (written != content.Length) throw new Win32Exception("Windows encrypted only a part.");
                return output;
            } finally {
                if (handle != IntPtr.Zero) BCryptDestroyKey(handle);
                if (algorithm != IntPtr.Zero) BCryptCloseAlgorithmProvider(algorithm, 0);
                nonce.Free();
                extra.Free();
                mark.Free();
            }
        }
    }
}
'@
            }
            $cipher = [StashBin.Gcm]::Encrypt($Key, $Iv, $Content, $Associated, $tag)
        }
        [Buffer]::BlockCopy($cipher, 0, $sealed, 0, $cipher.Length)
        [Buffer]::BlockCopy($tag, 0, $sealed, $cipher.Length, 16)
        , $sealed
    }

    # What seal() does in public/assets/js/content.js: a header with the text and the
    # list of files, then their bytes. Always, even without a file: another format for
    # those would tell the server which secrets hold one. The random values are
    # arguments only so that a test can check the result byte for byte.
    function New-Payload([string] $Text, [object[]] $Files, [string] $Password, [byte[]] $UrlKey, [byte[]] $Salt, [byte[]] $Iv) {
        $list = @($Files | ForEach-Object { '{"name":' + (ConvertTo-JsonString $_.Name) + ',"size":' + $_.Bytes.Length + '}' }) -join ','
        $header = ConvertTo-Utf8 ('{"text":' + (ConvertTo-JsonString $Text) + ',"files":[' + $list + ']}')
        $length = [BitConverter]::GetBytes([int] $header.Length)
        if ([BitConverter]::IsLittleEndian) { [Array]::Reverse($length) }
        $content = New-Object IO.MemoryStream
        $content.Write($length, 0, 4)
        $content.Write($header, 0, $header.Length)
        foreach ($one in $Files) { $content.Write($one.Bytes, 0, $one.Bytes.Length) }

        if ($null -eq [Security.Cryptography.Rfc2898DeriveBytes].GetConstructor([type[]] @([byte[]], [byte[]], [int], [Security.Cryptography.HashAlgorithmName]))) {
            throw 'This needs .NET Framework 4.7.2 or later, or PowerShell 7.'
        }
        [byte[]] $secret = $UrlKey + (ConvertTo-Utf8 $Password)
        $derived = New-Object Security.Cryptography.Rfc2898DeriveBytes $secret, $Salt, $Iterations, ([Security.Cryptography.HashAlgorithmName]::SHA256)
        $sealed = Protect-Bytes $derived.GetBytes(32) $Iv $content.ToArray() ([Text.Encoding]::ASCII.GetBytes('stashbin:3'))
        '{"v":3,"iv":"' + (ConvertTo-Base64Url $Iv) + '","salt":"' + (ConvertTo-Base64Url $Salt) + '","iter":' + $Iterations +
            ',"pwd":' + [int] ($Password -ne '') + ',"ct":"' + (ConvertTo-Base64Url $sealed) + '"}'
    }

    # Shows the server that one holds the link, without saying its key: a damaged link
    # then destroys nothing.
    function Get-LinkProof([byte[]] $UrlKey) {
        $sha = [Security.Cryptography.SHA256]::Create()
        [byte[]] $both = [Text.Encoding]::ASCII.GetBytes('stashbin:link') + $UrlKey
        ConvertTo-Base64Url $sha.ComputeHash($both)
    }

    function Read-Attachment([string] $Path) {
        try {
            # .NET has a current folder of its own, which is not PowerShell's.
            $full = Convert-Path -LiteralPath $Path
            $bytes = [IO.File]::ReadAllBytes($full)
        } catch {
            throw "Could not read the file: $Path"
        }
        if ($bytes.Length -eq 0) { throw "This file is empty: $Path" }
        [pscustomobject] @{ Name = [IO.Path]::GetFileName($full); Bytes = $bytes }
    }

    # The lifetime asked for, as the API takes it. The zone is required, so that the
    # three clients read the same date the same way.
    function ConvertTo-Lifetime([string] $When) {
        if ($When -notmatch '^\d{4}-') { return '"expire":' + (ConvertTo-JsonString $When) }
        $at = [DateTimeOffset]::MinValue
        $culture = [Globalization.CultureInfo]::InvariantCulture
        if ($When -cnotmatch '^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?(Z|[+-]\d\d:\d\d)\z' -or
            -not [DateTimeOffset]::TryParse($When, $culture, [Globalization.DateTimeStyles]::None, [ref] $at)) {
            throw 'A date is written with its time and zone: -Expire 2027-01-31T18:00+01:00'
        }
        '"expire":"custom","expires_at":' + $at.ToUnixTimeSeconds()
    }

    function Send-Once([string] $Url, [string] $Authorization, [string] $Body) {
        # Windows PowerShell may still start with protocols that servers refuse.
        [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
        $bytes = [Text.Encoding]::UTF8.GetBytes($Body)
        $answer = $null
        try {
            $request = [Net.HttpWebRequest] [Net.WebRequest]::Create($Url)
            $request.Method = 'POST'
            $request.ContentType = 'application/json'
            $request.Headers['Authorization'] = $Authorization
            # What identifies us is for this address, not for wherever it might point.
            $request.AllowAutoRedirect = $false
            # A proxy has no business with this very machine, and would read the token there.
            if ($Url -match $Local) { $request.Proxy = $null }
            $request.Timeout = 120000
            $request.ContentLength = $bytes.Length
            $stream = $request.GetRequestStream()
            $stream.Write($bytes, 0, $bytes.Length)
            $stream.Close()
            $answer = $request.GetResponse()
        } catch {
            $cause = $_.Exception
            while ($cause -isnot [Net.WebException] -and $null -ne $cause.InnerException) { $cause = $cause.InnerException }
            if ($cause -is [Net.WebException]) { $answer = $cause.Response }
            if ($null -eq $answer) {
                while ($null -ne $cause.InnerException) { $cause = $cause.InnerException }
                throw "Could not reach ${Url}: $($cause.Message)"
            }
        }
        $reader = New-Object IO.StreamReader $answer.GetResponseStream(), ([Text.Encoding]::UTF8)
        $said = try { $reader.ReadToEnd() } catch { '' }
        $status = [int] $answer.StatusCode
        $to = $answer.Headers['Location']
        $answer.Close()
        try { $said = ConvertFrom-Json $said } catch { $said = $null }
        if ($status -ge 300 -and $status -lt 400) {
            $said = [pscustomobject] @{ error = "this address leads to $to, which STASHBIN_URL should name" }
        }
        [pscustomobject] @{ Status = $status; Answer = $said }
    }

    # Tries twice: thanks to idempotency_key, a secret whose link was lost on its
    # way is found again rather than created twice.
    function Send-Request([string] $Url, [string] $Authorization, [string] $Body) {
        try {
            $sent = Send-Once $Url $Authorization $Body
            if ($sent.Answer -is [pscustomobject] -or ($sent.Status -ge 300 -and $sent.Status -lt 500)) { return $sent }
        } catch { }
        Start-Sleep -Seconds 1
        Send-Once $Url $Authorization $Body
    }

    # In GF(256), modulo x^8 + x^4 + x^3 + x^2 + 1.
    function Get-Product([int] $A, [int] $B) {
        $product = 0
        while ($B -gt 0) {
            if ($B -band 1) { $product = $product -bxor $A }
            $A = ($A -shl 1) -bxor $(if ($A -band 0x80) { 0x11D } else { 0 })
            $B = $B -shr 1
        }
        $product
    }

    function Get-QrCorrection([int[]] $Block, [int] $Size) {
        $divisor = New-Object int[] ($Size + 1)
        $divisor[$Size - 1] = 1
        $root = 1
        for ($i = 0; $i -lt $Size; $i++) {
            for ($j = 0; $j -lt $Size; $j++) { $divisor[$j] = (Get-Product $divisor[$j] $root) -bxor $divisor[$j + 1] }
            $root = Get-Product $root 2
        }
        # Every product by each term, once: calling a function is slow here.
        $tables = New-Object int[][] $Size
        for ($j = 0; $j -lt $Size; $j++) {
            $table = New-Object int[] 256
            for ($power = 1; $power -lt 256; $power *= 2) {
                $table[$power] = Get-Product $divisor[$j] $power
                for ($low = 1; $low -lt $power; $low++) { $table[$power + $low] = $table[$power] -bxor $table[$low] }
            }
            $tables[$j] = $table
        }
        $rest = New-Object int[] ($Size + 1)
        foreach ($byte in $Block) {
            $factor = $byte -bxor $rest[0]
            for ($j = 0; $j -lt $Size; $j++) { $rest[$j] = $rest[$j + 1] -bxor $tables[$j][$factor] }
        }
        , $rest[0..($Size - 1)]
    }

    # The QR code of a text, two rows to a line, or nothing if it is too long.
    #
    # A smaller version of public/assets/js/qr.js: the lowest level of correction, for
    # the code to fit a terminal, and always the same mask, which the random part of a
    # link makes as good as another.
    function Get-QrLines([string] $Value) {
        # By version, starting at 1, at level L: bytes of data, bytes of correction in
        # each block, blocks, and where the small marks are.
        $versions = @(
            @(19, 7, 1, @()), @(34, 10, 1, @(6, 18)), @(55, 15, 1, @(6, 22)), @(80, 20, 1, @(6, 26)), @(108, 26, 1, @(6, 30)),
            @(136, 18, 2, @(6, 34)), @(156, 20, 2, @(6, 22, 38)), @(194, 24, 2, @(6, 24, 42)), @(232, 30, 2, @(6, 26, 46)), @(274, 18, 4, @(6, 28, 50))
        )
        $versionBits = @{ 7 = 0x07C94; 8 = 0x085BC; 9 = 0x09A99; 10 = 0x0A4D3 }
        $formatBits = 0x77C4 # level L, mask 0

        $data = ConvertTo-Utf8 $Value
        $version = 1
        while ($version -le 10 -and $data.Length + $(if ($version -lt 10) { 2 } else { 3 }) -gt $versions[$version - 1][0]) { $version++ }
        if ($version -gt 10) { return }
        $room, $correction, $count, $marks = $versions[$version - 1]

        $binary = { param($number, $width) [Convert]::ToString([int] $number, 2).PadLeft($width, '0') }
        $bits = New-Object Text.StringBuilder
        [void] $bits.Append('0100').Append((& $binary $data.Length $(if ($version -lt 10) { 8 } else { 16 })))
        foreach ($byte in $data) { [void] $bits.Append((& $binary $byte 8)) }
        $written = $bits.Append('0000').ToString()
        $filled = New-Object System.Collections.Generic.List[int]
        for ($i = 0; $i -lt $written.Length; $i += 8) { $filled.Add([Convert]::ToInt32($written.Substring($i, 8), 2)) }
        for ($i = 0; $filled.Count -lt $room; $i++) { $filled.Add($(if ($i % 2) { 0x11 } else { 0xEC })) }

        $blocks = New-Object System.Collections.Generic.List[int[]]
        $checks = New-Object System.Collections.Generic.List[int[]]
        $start = 0
        for ($i = 0; $i -lt $count; $i++) {
            $length = [Math]::Floor($room / $count) + [int] ($i -ge $count - $room % $count)
            $blocks.Add($filled.GetRange($start, $length).ToArray())
            $checks.Add((Get-QrCorrection $blocks[$i] $correction))
            $start += $length
        }
        $sent = New-Object Text.StringBuilder
        foreach ($rows in $blocks, $checks) {
            for ($i = 0; $i -lt $rows[$count - 1].Length; $i++) {
                foreach ($row in $rows) { if ($i -lt $row.Length) { [void] $sent.Append((& $binary $row[$i] 8)) } }
            }
        }
        $stream = $sent.ToString()

        # Nothing drawn yet: -1. The margin is there from the start.
        $size = $version * 4 + 17
        $grid = New-Object 'int[,]' ($size + 9), ($size + 9)
        for ($y = 0; $y -lt $size; $y++) { for ($x = 0; $x -lt $size; $x++) { $grid[($y + 4), ($x + 4)] = -1 } }
        $square = {
            param($cx, $cy, $reach, $light)
            for ($dy = - $reach; $dy -le $reach; $dy++) {
                for ($dx = - $reach; $dx -le $reach; $dx++) {
                    $ring = [Math]::Max([Math]::Abs($dx), [Math]::Abs($dy))
                    $grid[($cy + $dy + 4), ($cx + $dx + 4)] = [int] ($light -notcontains $ring)
                }
            }
        }
        for ($i = 0; $i -lt $size; $i++) {
            $grid[($i + 4), 10] = 1 - $i % 2
            $grid[10, ($i + 4)] = 1 - $i % 2
        }
        & $square 3 3 4 @(2, 4)
        & $square ($size - 4) 3 4 @(2, 4)
        & $square 3 ($size - 4) 4 @(2, 4)
        foreach ($cx in $marks) {
            foreach ($cy in $marks) {
                # The three corners that already hold a larger mark.
                if (-not (($cx -eq 6 -and ($cy -eq 6 -or $cy -eq $marks[-1])) -or ($cx -eq $marks[-1] -and $cy -eq 6))) { & $square $cx $cy 2 @(1) }
            }
        }
        for ($i = 0; $i -lt 15; $i++) {
            $dark = ($formatBits -shr $i) -band 1
            if ($i -lt 8) {
                $grid[($i + [int] ($i -ge 6) + 4), 12] = $dark
                $grid[12, ($size + 3 - $i)] = $dark
            } else {
                $grid[12, ($(if ($i -eq 8) { 7 } else { 14 - $i }) + 4)] = $dark
                $grid[($size - 11 + $i), 12] = $dark
            }
        }
        $grid[($size - 4), 12] = 1
        if ($versionBits.ContainsKey($version)) {
            for ($i = 0; $i -lt 18; $i++) {
                $far = $size - 7 + $i % 3
                $near = [Math]::Floor($i / 3) + 4
                $grid[$near, $far] = $grid[$far, $near] = ($versionBits[$version] -shr $i) -band 1
            }
        }

        $used = 0
        for ($right = $size - 1; $right -ge 1; $right -= 2) {
            if ($right -eq 6) { $right = 5 }
            for ($step = 0; $step -lt $size; $step++) {
                $y = if (($right + 1) -band 2) { $step } else { $size - 1 - $step }
                foreach ($x in $right, ($right - 1)) {
                    if ($grid[($y + 4), ($x + 4)] -eq -1) {
                        $dark = [int] ($used -lt $stream.Length -and $stream[$used] -eq '1')
                        $grid[($y + 4), ($x + 4)] = $dark -bxor (1 - ($x + $y) % 2)
                        $used++
                    }
                }
            }
        }

        $shapes = ' ', [string] [char] 0x2580, [string] [char] 0x2584, [string] [char] 0x2588
        for ($y = 0; $y -lt $size + 8; $y += 2) {
            $line = New-Object Text.StringBuilder
            for ($x = 0; $x -lt $size + 8; $x++) {
                # Apart: PowerShell 5.1 cannot read a comma index inside a method call.
                $shape = $grid[$y, $x] + 2 * $grid[($y + 1), $x]
                [void] $line.Append($shapes[$shape])
            }
            $line.ToString()
        }
    }

    # On the screen, never in what a variable or another program receives. Black on
    # white whatever the colours of the terminal, or phones would not read it.
    function Show-Code([string] $Link) {
        if ([Console]::IsOutputRedirected) { return }
        $lines = @(Get-QrLines $Link)
        $columns = try { $Host.UI.RawUI.WindowSize.Width } catch { 0 }
        if ($columns -le 0) { $columns = 80 }
        if ($lines.Count -eq 0 -or $lines[0].Length -gt $columns) { return }
        Write-Host ''
        foreach ($line in $lines) { Write-Host $line -ForegroundColor Black -BackgroundColor White }
    }

    function Get-Setting([string] $Name) {
        $value = [Environment]::GetEnvironmentVariable($Name)
        if ($null -eq $value) { '' } else { $value }
    }

    # What newPassword() does in public/assets/js/password.js. Without what is mistaken
    # for something else: i, l, o, 0, 1 and the capitals alike.
    function New-Password([int] $Size) {
        $kinds = 'abcdefghjkmnpqrstuvwxyz', 'ABCDEFGHJKMNPQRSTUVWXYZ', '23456789'
        $all = -join $kinds
        do {
            $made = ''
            while ($made.Length -lt $Size) {
                $byte = (Get-RandomBytes 1)[0]
                # The bytes past the last full turn would favour the first characters.
                if ($byte -lt 256 - 256 % $all.Length) { $made += $all[$byte % $all.Length] }
            }
            $missing = @($kinds | Where-Object { $made.IndexOfAny($_.ToCharArray()) -lt 0 })
        } while ($missing.Count -gt 0)
        $made
    }

    function Get-Field($Answer, [string] $Name) {
        if ($Answer -is [pscustomobject] -and $Answer.PSObject.Properties[$Name]) { $Answer.$Name }
    }
}

process {
    if ($PSBoundParameters.ContainsKey('Text')) { $Lines.Add($Text) }
}

end {
    # Left by whatever ran before, it would say that this failed.
    $global:LASTEXITCODE = 0
    if ($Help) {
        Get-Help $PSCommandPath -Detailed
        return
    }
    try {
        $fields = @()
        if ($PSBoundParameters.ContainsKey('Expire')) { $fields += ConvertTo-Lifetime $Expire }
        if ($Burn) { $fields += '"burn":true' }
        if ($PSBoundParameters.ContainsKey('Reads')) { $fields += '"max_reads":' + $Reads }

        $url = (Get-Setting 'STASHBIN_URL').Trim().TrimEnd('/')
        if (-not $Encrypt -and $url -notmatch '^https://' -and $url -notmatch $Local) {
            throw 'STASHBIN_URL must be an https:// address: a password is sent there.'
        }
        $token = (Get-Setting 'STASHBIN_TOKEN').Trim()
        if ($token -match '[^!-~]') { throw 'STASHBIN_TOKEN holds a character that no token has.' }
        $authorization = if ($token -ne '') { "Bearer $token" } else {
            'Basic ' + [Convert]::ToBase64String((ConvertTo-Utf8 ((Get-Setting 'STASHBIN_USER') + ':' + (Get-Setting 'STASHBIN_PASS'))))
        }

        $password = Get-Setting 'STASHBIN_SECRET_PASS'
        $generated = $null
        if ($PSBoundParameters.ContainsKey('Generate')) {
            if ($password -ne '') { throw 'Either -Generate or STASHBIN_SECRET_PASS: a secret has one password.' }
            if ($Encrypt) { throw '-Encrypt takes the password from STASHBIN_SECRET_PASS, not from -Generate.' }
            $password = $generated = New-Password $Generate
        }

        if ($File.Count -gt 50) { throw 'Too many files: 50 at most.' }
        $files = @($File | ForEach-Object { Read-Attachment $_ })
        $secret = $Lines -join "`n"
        if ($Lines.Count -eq 0 -and [Console]::IsInputRedirected) {
            # Started from another shell, which has a pipeline of its own.
            if ($files.Count -eq 0 -or $Stdin) { $secret = Read-StandardInput } else { Assert-NothingWaiting }
        } elseif ($Lines.Count -eq 0 -and $files.Count -eq 0) {
            # Typed here rather than in the command, it stays out of the history.
            $secret = Read-Secret
        }
        if ($secret -eq '' -and $files.Count -eq 0) { throw 'The secret comes from the pipeline: "text" | .\stash.ps1' }

        $urlKey = Get-RandomBytes 32
        $fields += '"idempotency_key":' + (ConvertTo-JsonString (ConvertTo-Base64Url (Get-RandomBytes 16)))
        $fields += '"link_proof":' + (ConvertTo-JsonString (Get-LinkProof $urlKey))
        $fields += '"payload":' + (New-Payload $secret $files $password $urlKey (Get-RandomBytes 16) (Get-RandomBytes 12))
        $body = '{' + ($fields -join ',') + '}'
        if ($Encrypt) {
            $body
            [Console]::Error.WriteLine((ConvertTo-Base64Url $urlKey))
            return
        }

        $sent = Send-Request "$url/api.php" $authorization $body
        $id = Get-Field $sent.Answer 'id'
        $deleteToken = Get-Field $sent.Answer 'delete_token'
        if ($sent.Status -ne 201 -or $null -eq $id -or $null -eq $deleteToken) {
            $why = Get-Field $sent.Answer 'error'
            if ($null -eq $why) { $why = 'not an answer from StashBin' }
            throw "Refused (HTTP $($sent.Status)): $why"
        }
        $link = "$url/view.php?id=$id#" + (ConvertTo-Base64Url $urlKey)
        if ($Json) {
            $more = ''
            if ($generated) { $more += ',"password":' + (ConvertTo-JsonString $generated) }
            '{"link":' + (ConvertTo-JsonString $link) + ',"delete_link":' + (ConvertTo-JsonString "$url/delete.php?id=$id#$deleteToken") + $more + '}'
        } else {
            $link
            if ($generated) { [Console]::Error.WriteLine("Password, to send another way than the link: $generated") }
            Show-Code $link
        }
    } catch {
        [Console]::Error.WriteLine($_.Exception.Message)
        exit 1
    }
}
