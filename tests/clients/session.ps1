# clients/stash.ps1 as it is used from a PowerShell session. Played on Linux by
# tests/browser/clients.mjs, and on Windows by CI, under both PowerShell 7 and
# Windows PowerShell 5.1, which encrypts through Windows itself.
Set-StrictMode -Version 2
$ErrorActionPreference = 'Stop'
$root = Split-Path (Split-Path $PSScriptRoot)
$client = Join-Path $root 'clients/stash.ps1'

function Assert-Equal($Expected, $Actual, [string] $What) {
    if ("$Expected" -cne "$Actual") { throw "${What}: expected '$Expected', got '$Actual'" }
    "  ok  $What"
}

"PowerShell $($PSVersionTable.PSVersion)"

$vector = Get-Content -Raw -Encoding UTF8 (Join-Path $root 'tests/vector-files.json') | ConvertFrom-Json
$made = & (Join-Path $PSScriptRoot 'vector.ps1') | ConvertFrom-Json
foreach ($field in 'v', 'iv', 'salt', 'iter', 'pwd', 'ct') {
    Assert-Equal $vector.payload.$field $made.$field "same $field as the browser"
}
Assert-Equal $vector.linkProof $made.proof 'same proof of the link'

Assert-Equal 'same' (& (Join-Path $PSScriptRoot 'vector.ps1') -Qr) 'the QR code the other clients draw'

# A server that accepts five requests, keeps what it was sent, and hangs up on the
# third without an answer.
$seen = [Collections.ArrayList]::Synchronized((New-Object Collections.ArrayList))
# A port the system knows to be free: one drawn at random was taken now and then.
$probe = New-Object Net.Sockets.TcpListener ([Net.IPAddress]::Loopback, 0)
$probe.Start()
$port = $probe.LocalEndpoint.Port
$probe.Stop()
$listener = New-Object Net.HttpListener
$listener.Prefixes.Add("http://127.0.0.1:$port/")
$listener.Start()
$server = [powershell]::Create().AddScript({
    param($listener, $seen)
    foreach ($turn in 1..5) {
        $context = $listener.GetContext()
        $reader = New-Object IO.StreamReader $context.Request.InputStream
        [void] $seen.Add(@{ Authorization = $context.Request.Headers['Authorization']; Body = $reader.ReadToEnd() })
        if ($turn -eq 3) { $context.Response.Abort(); continue }
        $bytes = [Text.Encoding]::UTF8.GetBytes('{"id":"abcdefghijklmnop","delete_token":"t"}')
        $context.Response.StatusCode = 201
        $context.Response.OutputStream.Write($bytes, 0, $bytes.Length)
        $context.Response.Close()
    }
}).AddArgument($listener).AddArgument($seen)
$running = $server.BeginInvoke()

$folder = Join-Path ([IO.Path]::GetTempPath()) "stash-$port"
[void] (New-Item -ItemType Directory $folder)
try {
    $env:STASHBIN_URL = "http://127.0.0.1:$port"
    $env:STASHBIN_TOKEN = 'stash_session'
    $env:STASHBIN_SECRET_PASS = ''

    # What is encrypted: four bytes, the header, the files, and sixteen for the tag.
    $sealed = { param($body, $header, $files) [Math]::Ceiling((4 + [Text.Encoding]::UTF8.GetByteCount($header) + $files + 16) * 4 / 3) }
    $accent = [string] [char] 0xe9

    $global:LASTEXITCODE = 7
    $link = "$accent-1", 'l2' | & $client -Burn -Expire 1d
    Assert-Equal 0 $LASTEXITCODE 'an exit code of its own, not that of what ran before'
    Assert-Equal $true ($link -cmatch "^http://127\.0\.0\.1:$port/view\.php\?id=abcdefghijklmnop#[\w-]{43}\z") 'a link'
    Assert-Equal 'Bearer stash_session' $seen[0].Authorization 'the token'
    $body = $seen[0].Body | ConvertFrom-Json
    Assert-Equal 'True 1d' "$($body.burn) $($body.expire)" 'the options'
    Assert-Equal (& $sealed $body "{`"text`":`"$accent-1\nl2`",`"files`":[]}" 0) $body.payload.ct.Length 'the lines of the pipeline, as one text'

    # The current folder of the session, which .NET does not follow.
    Push-Location $folder
    [IO.File]::WriteAllBytes((Join-Path $folder 'a.bin'), [byte[]] (0, 255))
    [IO.File]::WriteAllBytes((Join-Path $folder 'b.bin'), [byte[]] (1, 2, 3))
    [void] ('x' | & $client -File a.bin, b.bin -Json)
    Pop-Location
    $body = $seen[1].Body | ConvertFrom-Json
    Assert-Equal (& $sealed $body '{"text":"x","files":[{"name":"a.bin","size":2},{"name":"b.bin","size":3}]}' 5) $body.payload.ct.Length 'two files at once'

    $link = 'x' | & $client
    Assert-Equal $true ($link -cmatch 'id=abcdefghijklmnop#') 'a link, although the first answer was lost'
    Assert-Equal 4 $seen.Count 'sent twice'
    Assert-Equal $seen[2].Body $seen[3].Body 'and the very same request, which creates one secret'
    Assert-Equal $true (($seen[3].Body | ConvertFrom-Json).idempotency_key -cmatch '^[\w-]{22}\z') 'with its key'

    $given = 'x' | & $client -Generate 20 -Json | ConvertFrom-Json
    Assert-Equal $true ($given.password -cmatch '^[a-zA-Z2-9]{20}\z') 'a password made up here'
    Assert-Equal 1 ($seen[4].Body | ConvertFrom-Json).payload.pwd 'which the secret has'

    $many = @(Join-Path $folder 'a.bin') * 51
    Assert-Equal '' (& $client -File $many -Encrypt) 'more than fifty files are refused'
    $env:STASHBIN_URL = 'http://example.org'
    Assert-Equal '' ('x' | & $client) 'no link when it fails'
    Assert-Equal 1 $LASTEXITCODE 'and an exit code'
} finally {
    $listener.Stop()
    $server.Dispose()
    Remove-Item -Recurse $folder
}
'Everything passes.'
exit 0
