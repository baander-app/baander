# Starts the client from a finished ZIP and from a finished installer, as on a computer without MSYS2, and prints which of
# its parts work. The app keeps its settings and keys apart from those of the user.
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$Zip,
    [Parameter(Mandatory = $true)][string]$Setup,
    # A folder with Mesa's opengl32.dll, for a machine without a graphics card. It lies beside the copies that are
    # started here and never in a package.
    [string]$SoftwareRenderer = ""
)

$ErrorActionPreference = "Stop"

function Fail([string]$Message) {
    Write-Error "check-start-windows.ps1: $Message" -ErrorAction Continue
    exit 1
}

$workDir = Join-Path ([System.IO.Path]::GetTempPath()) ("baander-start-" + [guid]::NewGuid().ToString("N"))
New-Item -ItemType Directory -Path $workDir | Out-Null

# What a program finds on a computer that has only Windows.
$env:PATH = "$env:SystemRoot\System32;$env:SystemRoot"
$env:QSG_INFO = "1"
# Without a console the app speaks to the debugger alone.
$env:QT_FORCE_STDERR_LOGGING = "1"
if ($SoftwareRenderer) {
    $env:PATH += ";$SoftwareRenderer"
    $env:GALLIUM_DRIVER = "llvmpipe"
}

function Test-Start([string]$Folder, [string]$Label) {
    $program = Get-ChildItem -LiteralPath $Folder -Recurse -File -Filter "baander.exe" | Select-Object -First 1
    if (-not $program) { Fail "no baander.exe in the $Label" }
    if ($SoftwareRenderer) {
        foreach ($library in @("opengl32.dll", "libgallium_wgl.dll")) {
            Copy-Item -LiteralPath (Join-Path $SoftwareRenderer $library) -Destination $program.DirectoryName
        }
    }
    $report = Join-Path $workDir "$Label.txt"
    $errors = Join-Path $workDir "$Label.log"
    $process = Start-Process -FilePath $program.FullName -ArgumentList @("--check-start", "`"$report`"") -PassThru `
        -WorkingDirectory $workDir -RedirectStandardError $errors
    # Without the handle the exit code is lost.
    $null = $process.Handle
    $ended = $process.WaitForExit(120000)
    if (-not $ended) {
        $process.Kill()
        $process.WaitForExit()
    }
    Write-Output "== $Label"
    if (Test-Path -LiteralPath $errors) { Get-Content -LiteralPath $errors -Encoding UTF8 }
    if (Test-Path -LiteralPath $report) { Get-Content -LiteralPath $report -Encoding UTF8 }
    if (-not $ended) { Fail "the app of the $Label did not end its check" }
    if ($process.ExitCode -ne 0) { Fail ("the app of the $Label ended its check with 0x{0:X8}" -f $process.ExitCode) }
}

Expand-Archive -LiteralPath $Zip -DestinationPath (Join-Path $workDir "zip")
Test-Start (Join-Path $workDir "zip") "ZIP"

# The folder that the installer proposes has this name too, with its letter outside of ASCII.
$installed = Join-Path $workDir ("B" + [char]0xE5 + "nder")
$installation = Start-Process -FilePath $Setup -PassThru -Wait `
    -ArgumentList @("/VERYSILENT", "/SUPPRESSMSGBOXES", "/NORESTART", "/CURRENTUSER", "/DIR=`"$installed`"")
if ($installation.ExitCode -ne 0) { Fail "the installer ended with $($installation.ExitCode)" }
Test-Start $installed "installer"
Start-Process -FilePath (Join-Path $installed "unins000.exe") -ArgumentList @("/VERYSILENT", "/NORESTART") -Wait

Remove-Item -LiteralPath $workDir -Recurse -Force -ErrorAction SilentlyContinue
