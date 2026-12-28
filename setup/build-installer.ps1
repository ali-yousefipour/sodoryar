param(
    [string]$Configuration = 'Release',
    [string]$OutputDirectory = (Join-Path $PSScriptRoot 'artifacts')
)

$ErrorActionPreference = 'Stop'
$manifestPath = Join-Path $PSScriptRoot '..\extension\taxiranico\manifest.json'
$extensionRoot = Join-Path $PSScriptRoot '..\extension\taxiranico'
$manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
$version = [string]$manifest.version
if ($version -notmatch '^\d+\.\d+\.\d+$') { throw "Invalid extension version: $version" }

New-Item -ItemType Directory -Force -Path $OutputDirectory | Out-Null
$project = Join-Path $PSScriptRoot 'TaxiranicoInstaller.wixproj'
$artifacts = @()

foreach ($platform in @('x64', 'x86')) {
    dotnet build $project --configuration $Configuration "-p:Platform=$platform" "-p:InstallerPlatform=$platform" "-p:ExtensionVersion=$version"
    if ($LASTEXITCODE -ne 0) { throw "WiX $platform build failed with exit code $LASTEXITCODE" }

    $builtMsi = Join-Path $PSScriptRoot "bin\$platform\$Configuration\taxiranico-extension-installer-$platform.msi"
    if (-not (Test-Path -LiteralPath $builtMsi -PathType Leaf)) { throw "WiX did not produce the expected $platform MSI: $builtMsi" }

    $target = Join-Path $OutputDirectory "taxiranico-extension-$version-$platform.msi"
    Copy-Item -LiteralPath $builtMsi -Destination $target -Force
    $artifacts += $target
}

$zipTarget = Join-Path $OutputDirectory "taxiranico-extension-$version-manual.zip"
if (Test-Path -LiteralPath $zipTarget) { Remove-Item -LiteralPath $zipTarget -Force }
Compress-Archive -Path (Join-Path $extensionRoot '*') -DestinationPath $zipTarget -CompressionLevel Optimal
if (-not (Test-Path -LiteralPath $zipTarget -PathType Leaf)) { throw "Manual ZIP was not created: $zipTarget" }
$artifacts += $zipTarget

$artifacts | ForEach-Object { Write-Output $_ }
