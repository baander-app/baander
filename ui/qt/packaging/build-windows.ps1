# Builds a portable Windows ZIP (and an optional Inno Setup installer) from an
# existing MSYS2/MinGW client build and native media prefix.
[CmdletBinding()]
param(
    [string]$BuildDir = "",
    [string]$App = "",
    [string]$MediaPrefix = "",
    [string]$OutputDir = "",
    [string]$Version = $(if ($env:BAANDER_VERSION) { $env:BAANDER_VERSION } else { "0.1.0" }),
    [string]$Arch = "x64",
    [string]$Windeployqt = "",
    [switch]$Installer,
    [string]$InnoSetupCompiler = ""
)

$ErrorActionPreference = "Stop"

function Fail([string]$Message) {
    Write-Error "build-windows.ps1: $Message" -ErrorAction Continue
    exit 1
}

function Resolve-UserPath([string]$PathValue) {
    if ([System.IO.Path]::IsPathRooted($PathValue)) {
        return [System.IO.Path]::GetFullPath($PathValue)
    }
    return [System.IO.Path]::GetFullPath((Join-Path (Get-Location).Path $PathValue))
}

$repoRoot = [System.IO.Path]::GetFullPath((Join-Path $PSScriptRoot "..\..\.."))
if ([string]::IsNullOrWhiteSpace($BuildDir)) { $BuildDir = Join-Path $repoRoot "ui\qt\build" }
if ([string]::IsNullOrWhiteSpace($OutputDir)) { $OutputDir = Join-Path $repoRoot "ui\qt\build\release" }
if ([string]::IsNullOrWhiteSpace($MediaPrefix)) {
    if ($env:BAANDER_QT_MEDIA_PREFIX) { $MediaPrefix = $env:BAANDER_QT_MEDIA_PREFIX }
    else { $MediaPrefix = Join-Path $BuildDir "qt-media" }
}

$BuildDir = Resolve-UserPath $BuildDir
$MediaPrefix = Resolve-UserPath $MediaPrefix
$OutputDir = Resolve-UserPath $OutputDir

if ($Version -notmatch '^[0-9][A-Za-z0-9._+~-]*$') { Fail "invalid version: $Version" }
$numericVersion = "0.1.0"
if ($Version -match '^([0-9]+\.[0-9]+\.[0-9]+)') { $numericVersion = $Matches[1] }
if (-not (Test-Path -LiteralPath $MediaPrefix -PathType Container)) {
    Fail "media prefix $MediaPrefix is not a directory"
}
$mediaBin = Join-Path $MediaPrefix "bin"
if (-not (Test-Path -LiteralPath $mediaBin -PathType Container)) {
    Fail "media prefix has no bin directory: $mediaBin"
}
$mpvDll = Get-ChildItem -LiteralPath $mediaBin -Filter "libmpv*.dll" -File -ErrorAction SilentlyContinue | Select-Object -First 1
if (-not $mpvDll) { Fail "no libmpv*.dll found under $mediaBin" }

$provenance = Join-Path $MediaPrefix "share\baander-qt-media\provenance.txt"
if (-not (Test-Path -LiteralPath $provenance -PathType Leaf)) {
    Fail "missing media prefix provenance $provenance"
}
$provenanceText = Get-Content -LiteralPath $provenance -Raw -ErrorAction Stop
if (($provenanceText -notmatch '(?i)lgpl') -or ($provenanceText -notmatch '(?i)apache')) {
    Fail "media prefix provenance does not record LGPL/Apache-2.0 terms"
}
if ($provenanceText -match '(?i)--enable-(gpl|nonfree)|--enable-libfdk-aac|libfdk_aac') {
    Fail "refusing a media prefix with GPL/non-free FFmpeg provenance"
}

$appExe = ""
if (-not [string]::IsNullOrWhiteSpace($App)) {
    $appExe = Resolve-UserPath $App
    if (-not (Test-Path -LiteralPath $appExe -PathType Leaf)) { Fail "--App does not name a file: $appExe" }
} else {
    if (-not (Test-Path -LiteralPath $BuildDir -PathType Container)) {
        Fail "build directory $BuildDir does not exist"
    }
    $candidates = @(
        (Join-Path $BuildDir "baander.exe"),
        (Join-Path $BuildDir "bin\baander.exe"),
        (Join-Path $BuildDir "src\app\baander.exe"),
        (Join-Path $BuildDir "src\app\Release\baander.exe"),
        (Join-Path $BuildDir "Release\bin\baander.exe"),
        (Join-Path $BuildDir "Release\src\app\baander.exe")
    )
    foreach ($candidate in $candidates) {
        if (Test-Path -LiteralPath $candidate -PathType Leaf) { $appExe = $candidate; break }
    }
    if ([string]::IsNullOrWhiteSpace($appExe)) {
        $found = Get-ChildItem -LiteralPath $BuildDir -Filter "baander.exe" -File -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($found) { $appExe = $found.FullName }
    }
    if ([string]::IsNullOrWhiteSpace($appExe)) { Fail "no baander.exe found under $BuildDir; pass -App" }
}

$windeployqtPath = $Windeployqt
if ([string]::IsNullOrWhiteSpace($windeployqtPath)) {
    foreach ($name in @("windeployqt6.exe", "windeployqt.exe")) {
        $command = Get-Command $name -ErrorAction SilentlyContinue
        if ($command) { $windeployqtPath = $command.Source; break }
    }
}
if ([string]::IsNullOrWhiteSpace($windeployqtPath)) {
    foreach ($root in @($env:QT_ROOT_DIR, $env:QTDIR, $env:Qt6_DIR)) {
        if ([string]::IsNullOrWhiteSpace($root)) { continue }
        foreach ($name in @("windeployqt6.exe", "windeployqt.exe")) {
            $candidate = Join-Path (Join-Path $root "bin") $name
            if (Test-Path -LiteralPath $candidate -PathType Leaf) { $windeployqtPath = $candidate; break }
        }
        if (-not [string]::IsNullOrWhiteSpace($windeployqtPath)) { break }
    }
}
if ([string]::IsNullOrWhiteSpace($windeployqtPath) -or -not (Test-Path -LiteralPath $windeployqtPath -PathType Leaf)) {
    Fail "windeployqt not found; add Qt's bin directory to PATH or pass -Windeployqt"
}

New-Item -ItemType Directory -Path $OutputDir -Force | Out-Null
$stageName = "baander-$Version-windows-$Arch"
$stageDir = Join-Path $OutputDir $stageName
if (Test-Path -LiteralPath $stageDir) { Remove-Item -LiteralPath $stageDir -Recurse -Force }
New-Item -ItemType Directory -Path $stageDir -Force | Out-Null
$stageExe = Join-Path $stageDir "baander.exe"
Copy-Item -LiteralPath $appExe -Destination $stageExe -Force
# The app loads the browser view for books with the first book.
$bookModule = Join-Path (Split-Path -Parent $appExe) "baander-book-view.dll"
if (-not (Test-Path -LiteralPath $bookModule -PathType Leaf)) {
    Fail "no browser view for books at $bookModule; build the target book_view_module"
}
$stageBookModule = Join-Path $stageDir "baander-book-view.dll"
Copy-Item -LiteralPath $bookModule -Destination $stageBookModule -Force

$qmlDir = Join-Path $repoRoot "ui\qt\qml"
$bookQmlDir = Join-Path $repoRoot "ui\qt\src\books"
# MSYS2 builds Qt WebEngine with its own ICU library, and windeployqt gives up without the data file of Qt's. What belongs
# to the browser follows below.
$deployArgs = @("--release", "--compiler-runtime", "--no-translations", "--no-webenginecore",
    # Qt WebEngine links the module for positions, which the app does not use. One of its plugins wants a serial port.
    "--skip-plugin-types", "position,qmltooling", "--qmldir", $qmlDir, "--qmldir", $bookQmlDir, "--dir", $stageDir, $stageExe, $stageBookModule)
& $windeployqtPath @deployArgs
if ($LASTEXITCODE -ne 0) { Fail "windeployqt failed with exit status $LASTEXITCODE" }

$toolchainBin = Split-Path -Parent $windeployqtPath
$qtData = Join-Path (Split-Path -Parent $toolchainBin) "share\qt6"
$browserFiles = @(
    @{ Source = "bin\QtWebEngineProcess.exe"; Folder = "" },
    @{ Source = "resources\qtwebengine_*.pak"; Folder = "resources" },
    @{ Source = "resources\v8_context_snapshot.bin"; Folder = "resources" },
    @{ Source = "translations\qtwebengine_locales\en-US.pak"; Folder = "translations\qtwebengine_locales" }
)
foreach ($item in $browserFiles) {
    $files = Get-Item -Path (Join-Path $qtData $item.Source) -ErrorAction SilentlyContinue
    if (-not $files) { Fail "Qt WebEngine has no $($item.Source) in $qtData" }
    $target = Join-Path $stageDir $item.Folder
    New-Item -ItemType Directory -Path $target -Force | Out-Null
    Copy-Item -LiteralPath $files.FullName -Destination $target -Force
}
# MSYS2's Qt looks for its parts below share\qt6, and windeployqt lays them beside the app.
@("[Paths]", "Prefix = .", "Plugins = .", "QmlImports = qml", "Data = .", "Translations = translations", "LibraryExecutables = .") |
    Set-Content -LiteralPath (Join-Path $stageDir "qt.conf") -Encoding ASCII

foreach ($dll in (Get-ChildItem -LiteralPath $mediaBin -Filter "*.dll" -File)) {
    Copy-Item -LiteralPath $dll.FullName -Destination (Join-Path $stageDir $dll.Name) -Force
}
$deployedMpv = Get-ChildItem -LiteralPath $stageDir -Filter "libmpv*.dll" -File -ErrorAction SilentlyContinue | Select-Object -First 1
if (-not $deployedMpv) { Fail "media DLLs were not copied beside baander.exe" }
# Every program and library in the package is asked for what it loads at its start, until only Windows' own is left.
$objdump = Join-Path $toolchainBin "objdump.exe"
if (-not (Test-Path -LiteralPath $objdump -PathType Leaf)) { Fail "no objdump.exe beside $windeployqtPath" }

# A library in the system's folder is Windows' own when Microsoft made it. Visual C++'s runtime comes with other programs,
# and the Vulkan loader with a graphics driver, so a computer may lack both.
function Test-WindowsLibrary([string]$Name) {
    if ($Name -match '^(api|ext)-ms-') { return $true }
    if ($Name -match '^(vcruntime|msvcp|concrt|vulkan-)') { return $false }
    $library = Join-Path ([Environment]::SystemDirectory) $Name
    if (-not (Test-Path -LiteralPath $library -PathType Leaf)) { return $false }
    return (Get-Item -LiteralPath $library).VersionInfo.CompanyName -eq "Microsoft Corporation"
}

# Without the names for a debugger, which make up most of the program.
& (Join-Path $toolchainBin "strip.exe") --strip-all $stageExe $stageBookModule
if ($LASTEXITCODE -ne 0) { Fail "strip failed with exit status $LASTEXITCODE" }

$pending = New-Object System.Collections.Generic.Queue[string]
Get-ChildItem -LiteralPath $stageDir -Recurse -File | Where-Object { $_.Extension -in @(".dll", ".exe") } |
    ForEach-Object { $pending.Enqueue($_.FullName) }
$missing = @()
while ($pending.Count -gt 0) {
    $binary = $pending.Dequeue()
    $listing = & $objdump -p $binary
    if ($LASTEXITCODE -ne 0) { Fail "objdump cannot read $binary" }
    foreach ($line in ($listing | Select-String -Pattern '^\s*DLL Name: (\S+)')) {
        $name = $line.Matches[0].Groups[1].Value
        if (Test-Path -LiteralPath (Join-Path $stageDir $name) -PathType Leaf) { continue }
        if (Test-WindowsLibrary $name) { continue }
        $source = Join-Path $toolchainBin $name
        if (Test-Path -LiteralPath $source -PathType Leaf) {
            Copy-Item -LiteralPath $source -Destination (Join-Path $stageDir $name) -Force
            $pending.Enqueue((Join-Path $stageDir $name))
        } else {
            $missing += "$([System.IO.Path]::GetFileName($binary)) needs $name, which neither the package nor Windows has"
        }
    }
}
if ($missing.Count -gt 0) { Fail ($missing -join "; ") }
foreach ($software in @("opengl32.dll", "libgallium_wgl.dll")) {
    if (Test-Path -LiteralPath (Join-Path $stageDir $software) -PathType Leaf) {
        Fail "$software draws without the graphics card and does not belong in the package"
    }
}
# The app opens the first one by its name, when it unpacks its fonts, and has to find the others on any computer.
foreach ($library in @("libfreetype-6.dll", "SDL3.dll", "vulkan-1.dll")) {
    if (-not (Test-Path -LiteralPath (Join-Path $stageDir $library) -PathType Leaf)) { Fail "the package has no $library" }
}
foreach ($requiredQt in @("Qt6Core.dll", "Qt6Gui.dll", "Qt6Quick.dll", "Qt6QuickControls2.dll", "Qt6WebEngineCore.dll", "QtWebEngineProcess.exe")) {
    if (-not (Test-Path -LiteralPath (Join-Path $stageDir $requiredQt) -PathType Leaf)) {
        Fail "windeployqt did not copy $requiredQt"
    }
}

$licenseDir = Join-Path $stageDir "licenses"
New-Item -ItemType Directory -Path (Join-Path $licenseDir "libraries") -Force | Out-Null
$licenseFiles = @(
    @{ Source = (Join-Path $repoRoot "LICENSE.md"); Name = "LICENSE.md" },
    @{ Source = (Join-Path $repoRoot "THIRD_PARTY.md"); Name = "THIRD_PARTY.md" },
    @{ Source = (Join-Path $repoRoot "ui\qt\fonts\licenses\Geist-OFL.txt"); Name = "Geist-OFL.txt" },
    @{ Source = (Join-Path $repoRoot "ui\qt\fonts\licenses\Noto-OFL.txt"); Name = "Noto-OFL.txt" },
    @{ Source = (Join-Path $repoRoot "ui\qt\icons\Lucide-LICENSE.txt"); Name = "Lucide-LICENSE.txt" },
    @{ Source = (Join-Path $repoRoot "packages\baander-client-core\third_party\nlohmann\LICENSE.MIT"); Name = "nlohmann-json-LICENSE.txt" },
    @{ Source = (Join-Path $repoRoot "packages\baander-client-core\third_party\qrcodegen\NOTICE.md"); Name = "qrcodegen-NOTICE.md" },
    @{ Source = $provenance; Name = "qt-media-provenance.txt" }
)
foreach ($item in $licenseFiles) {
    if (Test-Path -LiteralPath $item.Source -PathType Leaf) {
        Copy-Item -LiteralPath $item.Source -Destination (Join-Path $licenseDir $item.Name) -Force
    }
}
foreach ($requiredLicense in @("LICENSE.md", "Geist-OFL.txt", "Noto-OFL.txt", "Lucide-LICENSE.txt", "nlohmann-json-LICENSE.txt", "qrcodegen-NOTICE.md", "qt-media-provenance.txt")) {
    if (-not (Test-Path -LiteralPath (Join-Path $licenseDir $requiredLicense) -PathType Leaf)) {
        Fail "missing license file $requiredLicense"
    }
}

# The licences of the libraries that MSYS2 made, by package.
$pacman = Get-Command "pacman.exe" -ErrorAction SilentlyContinue
if (-not $pacman) { Fail "pacman.exe not found, which names the licences of the MSYS2 libraries; run this from an MSYS2 shell" }
$packages = @{}
foreach ($library in (Get-ChildItem -LiteralPath $stageDir -Recurse -File -Filter "*.dll")) {
    if (-not (Test-Path -LiteralPath (Join-Path $toolchainBin $library.Name) -PathType Leaf)) { continue }
    $owner = & $pacman.Source -Qo "/ucrt64/bin/$($library.Name)" 2>$null
    if ($LASTEXITCODE -ne 0 -or $owner -notmatch ' is owned by (\S+) (\S+)$') { Fail "no MSYS2 package owns $($library.Name), so its licence is unknown" }
    $packages[$Matches[1]] = $Matches[2]
}
foreach ($package in ($packages.Keys | Sort-Object)) {
    Add-Content -LiteralPath (Join-Path $licenseDir "libraries.txt") -Value "$package $($packages[$package])" -Encoding UTF8
    $texts = Join-Path (Split-Path -Parent $toolchainBin) ("share\licenses\" + ($package -replace '^mingw-w64-ucrt-x86_64-', ''))
    if (Test-Path -LiteralPath $texts -PathType Container) {
        Copy-Item -LiteralPath $texts -Destination (Join-Path $licenseDir "libraries\$package") -Recurse -Force
    }
}

$zipPath = Join-Path $OutputDir "$stageName.zip"
if (Test-Path -LiteralPath $zipPath) { Remove-Item -LiteralPath $zipPath -Force }
Compress-Archive -LiteralPath $stageDir -DestinationPath $zipPath -CompressionLevel Optimal
Write-Output "Built $zipPath"

if ($Installer) {
    $iscc = $InnoSetupCompiler
    if ([string]::IsNullOrWhiteSpace($iscc) -and $env:ISCC) { $iscc = $env:ISCC }
    if ([string]::IsNullOrWhiteSpace($iscc)) {
        foreach ($name in @("ISCC.exe", "iscc", "ISCC")) {
            $command = Get-Command $name -ErrorAction SilentlyContinue
            if ($command) { $iscc = $command.Source; break }
        }
    }
    if ([string]::IsNullOrWhiteSpace($iscc)) {
        foreach ($base in @($env:ProgramFiles, [Environment]::GetEnvironmentVariable("ProgramFiles(x86)"), $env:LOCALAPPDATA)) {
            if ([string]::IsNullOrWhiteSpace($base)) { continue }
            foreach ($versionDir in @("Inno Setup 6", "Inno Setup 7", "Programs\Inno Setup 6")) {
                $candidate = Join-Path (Join-Path $base $versionDir) "ISCC.exe"
                if (Test-Path -LiteralPath $candidate -PathType Leaf) { $iscc = $candidate; break }
            }
            if (-not [string]::IsNullOrWhiteSpace($iscc)) { break }
        }
    }
    if ([string]::IsNullOrWhiteSpace($iscc) -or -not (Test-Path -LiteralPath $iscc -PathType Leaf)) {
        Fail "Inno Setup compiler ISCC.exe not found; install Inno Setup or pass -InnoSetupCompiler"
    }
    $templatePath = Join-Path $PSScriptRoot "windows\installer.iss.in"
    if (-not (Test-Path -LiteralPath $templatePath -PathType Leaf)) {
        Fail "missing installer template $templatePath"
    }
    $scriptText = Get-Content -LiteralPath $templatePath -Raw -Encoding UTF8
    $iconPath = Join-Path $repoRoot "ui\qt\icons\app.baander.ico"
    $licensePath = Join-Path $licenseDir "LICENSE.md"
    $scriptText = $scriptText.Replace("@APP_VERSION@", $Version)
    $scriptText = $scriptText.Replace("@NUMERIC_VERSION@", $numericVersion)
    $scriptText = $scriptText.Replace("@ARCH@", $Arch)
    $scriptText = $scriptText.Replace("@STAGE_DIR@", $stageDir)
    $scriptText = $scriptText.Replace("@OUTPUT_DIR@", $OutputDir)
    $scriptText = $scriptText.Replace("@ICON_PATH@", $iconPath)
    $scriptText = $scriptText.Replace("@LICENSE_PATH@", $licensePath)
    $issPath = Join-Path $OutputDir "$stageName.iss"
    $utf8Bom = New-Object System.Text.UTF8Encoding($true)
    [System.IO.File]::WriteAllText($issPath, $scriptText, $utf8Bom)
    & $iscc "/Qp" $issPath
    if ($LASTEXITCODE -ne 0) { Fail "ISCC failed with exit status $LASTEXITCODE" }
    $installerPath = Join-Path $OutputDir "$stageName-setup.exe"
    if (-not (Test-Path -LiteralPath $installerPath -PathType Leaf)) {
        Fail "Inno Setup did not produce $installerPath"
    }
    Remove-Item -LiteralPath $issPath -Force
    Write-Output "Built $installerPath"
}
