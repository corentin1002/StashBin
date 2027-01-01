# Has clients/stash.ps1 encrypt tests/vector-files.json, and prints the payload, with
# the proof of the link. With -Qr, has it draw tests/vector-qr.json, and says whether
# it is the same.
# Its functions are taken out of the file: running it would send something.
param([switch] $Qr)
Set-StrictMode -Version 2
$ErrorActionPreference = 'Stop'
$root = Split-Path (Split-Path $PSScriptRoot)

$problems = $null
$tree = [Management.Automation.Language.Parser]::ParseFile((Join-Path $root 'clients/stash.ps1'), [ref] $null, [ref] $problems)
if ($problems) { throw ($problems | ForEach-Object { "line $($_.Extent.StartLineNumber): $($_.Message)" } | Out-String) }
$isFunction = { param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst] }
foreach ($function in $tree.FindAll($isFunction, $true)) { . ([scriptblock]::Create($function.Extent.Text)) }
$Iterations = 600000

if ($Qr) {
    foreach ($code in Get-Content -Raw -Encoding UTF8 (Join-Path $root 'tests/vector-qr.json') | ConvertFrom-Json | ForEach-Object { $_ }) {
        if ((@(Get-QrLines $code.text) -join "`n") -cne (@($code.lines) -join "`n")) { throw "Another QR code for $($code.text)" }
    }
    if (@(Get-QrLines ('x' * 272)).Count -ne 0) { throw 'A QR code for a text too long' }
    return 'same'
}

function ConvertFrom-Base64Url([string] $Value) {
    , [Convert]::FromBase64String($Value.Replace('-', '+').Replace('_', '/') + ('=' * ((4 - $Value.Length % 4) % 4)))
}

$vector = Get-Content -Raw -Encoding UTF8 (Join-Path $root 'tests/vector-files.json') | ConvertFrom-Json
$files = @($vector.files | ForEach-Object { [pscustomobject] @{ Name = $_.name; Bytes = [Convert]::FromBase64String($_.base64) } })
$made = New-Payload $vector.text $files $vector.password (ConvertFrom-Base64Url $vector.urlKey) `
    (ConvertFrom-Base64Url $vector.payload.salt) (ConvertFrom-Base64Url $vector.payload.iv)
$made.TrimEnd('}') + ',"proof":"' + (Get-LinkProof (ConvertFrom-Base64Url $vector.urlKey)) + '"}'
