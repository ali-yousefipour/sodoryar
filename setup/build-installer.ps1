param(
    [string]$Configuration = 'Release',
    [string]$OutputDirectory = (Join-Path $PSScriptRoot 'artifacts')
)

$ErrorActionPreference = 'Stop'
$manifestPath = Join-Path $PSScriptRoot '..\extension\taxiranico\manifest.json'
$manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
$version = [string]$manifest.version
if ($version -notmatch '^\d+\.\d+\.\d+$') { throw "Invalid extension version: $version" }

$project = Join-Path $PSScriptRoot 'TaxiranicoInstaller.wixproj'
dotnet build $project --configuration $Configuration "-p:ExtensionVersion=$version"
if ($LASTEXITCODE -ne 0) { throw "WiX build failed with exit code $LASTEXITCODE" }

$builtMsi = Join-Path $PSScriptRoot "bin\x86\$Configuration\taxiranico-extension-installer.msi"
if (-not (Test-Path -LiteralPath $builtMsi -PathType Leaf)) { throw "WiX did not produce the expected MSI: $builtMsi" }
New-Item -ItemType Directory -Force -Path $OutputDirectory | Out-Null
$target = Join-Path $OutputDirectory "taxiranico-extension-$version.msi"
Copy-Item -LiteralPath $builtMsi -Destination $target -Force
Write-Output $target
