param(
    [Parameter(Mandatory = $true)] [string] $Server,
    [Parameter(Mandatory = $true)] [string] $Token,
    [string] $DownloadUrl = '__DOWNLOAD_URL__'
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$asset = 'gatekin-windows-x64.exe'

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run PowerShell as Administrator.'
}
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

$work = Join-Path $env:TEMP ('gatekin-' + [guid]::NewGuid())
New-Item -ItemType Directory -Path $work | Out-Null
try {
    $exe = Join-Path $work 'gatekin.exe'
    $sums = Join-Path $work 'SHA256SUMS'
    Write-Host 'Downloading the Gatekin agent...'
    Invoke-WebRequest -UseBasicParsing -Uri "$DownloadUrl/$asset" -OutFile $exe
    Invoke-WebRequest -UseBasicParsing -Uri "$DownloadUrl/SHA256SUMS" -OutFile $sums

    $expected = Get-Content $sums | Where-Object { $_ -match [regex]::Escape($asset) + '$' } | ForEach-Object { ($_ -split '\s+')[0] } | Select-Object -First 1
    $actual = (Get-FileHash -Algorithm SHA256 $exe).Hash
    if (-not $expected -or $expected.ToLower() -ne $actual.ToLower()) {
        throw 'The download does not match its checksum. Nothing was installed.'
    }

    Unblock-File $exe
    & $exe install --server $Server --token $Token
    if ($LASTEXITCODE -ne 0) { throw "Install failed with exit code $LASTEXITCODE." }
}
finally {
    Remove-Item -Recurse -Force $work -ErrorAction SilentlyContinue
}
