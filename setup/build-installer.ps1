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

$sidePanelManifest = Join-Path $extensionRoot 'manifest.sidepanel.json'
if (-not (Test-Path -LiteralPath $sidePanelManifest -PathType Leaf)) { throw 'Chrome side panel manifest is missing.' }
$sidePanelRoot = Join-Path $OutputDirectory 'sidepanel-extension'
if (Test-Path -LiteralPath $sidePanelRoot) { Remove-Item -LiteralPath $sidePanelRoot -Recurse -Force }
New-Item -ItemType Directory -Force -Path $sidePanelRoot | Out-Null
Copy-Item -Path (Join-Path $extensionRoot '*') -Destination $sidePanelRoot -Recurse -Force
Copy-Item -LiteralPath $sidePanelManifest -Destination (Join-Path $sidePanelRoot 'manifest.json') -Force
Remove-Item -LiteralPath (Join-Path $sidePanelRoot 'manifest.sidepanel.json') -Force
$sidePanelZip = Join-Path $OutputDirectory "taxiranico-extension-$version-sidepanel.zip"
if (Test-Path -LiteralPath $sidePanelZip) { Remove-Item -LiteralPath $sidePanelZip -Force }
Compress-Archive -Path (Join-Path $sidePanelRoot '*') -DestinationPath $sidePanelZip -CompressionLevel Optimal
$sidePanelListing = tar -tf $sidePanelZip
if ($LASTEXITCODE -ne 0 -or $sidePanelListing -notcontains 'manifest.json') { throw 'Chrome side panel ZIP is invalid or missing its root manifest.' }
$sidePanelPackedManifest = Join-Path $OutputDirectory 'sidepanel-manifest.json'
tar -xOf $sidePanelZip manifest.json | Set-Content -LiteralPath $sidePanelPackedManifest -Encoding utf8
$packed = Get-Content -LiteralPath $sidePanelPackedManifest -Raw | ConvertFrom-Json
if ($packed.minimum_chrome_version -ne '114' -or $packed.permissions -notcontains 'sidePanel' -or $packed.side_panel.default_path -ne 'panel.html') { throw 'Chrome side panel package manifest validation failed.' }
Remove-Item -LiteralPath $sidePanelPackedManifest -Force
$artifacts += $sidePanelZip

$artifacts | ForEach-Object { Write-Output $_ }
