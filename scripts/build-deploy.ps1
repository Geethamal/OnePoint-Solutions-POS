# Builds the files to upload to cPanel.
# Run from the project folder:  powershell -ExecutionPolicy Bypass -File scripts\build-deploy.ps1
#
# Result (in dist\):
#   public_html.zip -> extract inside ~/public_html   (website + api folder)
#   pos-app.zip     -> extract into  ~/pos-app        (PHP code, OUTSIDE public_html)
# config.php is NEVER included: create it on the server from config.example.php.

$ErrorActionPreference = "Stop"
$root = Split-Path -Parent $PSScriptRoot
$dist = "$root\dist"

Write-Host "Running price/money tests..." -ForegroundColor Cyan
& "C:\xampp\php\php.exe" "$root\tests\pricing_test.php"
if ($LASTEXITCODE -ne 0) { throw "Tests failed - not building." }
& "C:\xampp\php\php.exe" "$root\tests\sheet_import_test.php"
if ($LASTEXITCODE -ne 0) { throw "Import tests failed - not building." }
& "C:\xampp\php\php.exe" "$root\tests\customer_test.php"
if ($LASTEXITCODE -ne 0) { throw "Customer tests failed - not building." }

Write-Host "Building website..." -ForegroundColor Cyan
Push-Location "$root\frontend"
npm run build
if ($LASTEXITCODE -ne 0) { Pop-Location; throw "Website build failed." }
Pop-Location

Write-Host "Fixing page prefetch file names (Windows build)..." -ForegroundColor Cyan
& "C:\xampp\php\php.exe" "$root\scripts\fix-prefetch-files.php" "$root\frontend\out"
if ($LASTEXITCODE -ne 0) { throw "Prefetch file fix failed - not packaging." }

Write-Host "Locking inline scripts (CSP fingerprints)..." -ForegroundColor Cyan
& "C:\xampp\php\php.exe" "$root\scripts\csp-hashes.php" "$root\frontend\out"
if ($LASTEXITCODE -ne 0) { throw "CSP check failed - not packaging." }

if (Test-Path $dist) { Remove-Item -Recurse -Force $dist }
New-Item -ItemType Directory -Force "$dist\public_html\api", "$dist\pos-app" | Out-Null

Copy-Item -Recurse "$root\frontend\out\*" "$dist\public_html\"
Copy-Item "$root\frontend\out\.htaccess" "$dist\public_html\" -ErrorAction SilentlyContinue
Copy-Item "$root\api\index.php", "$root\api\.htaccess" "$dist\public_html\api\"

Copy-Item "$root\app\*" "$dist\pos-app\" -Recurse -Exclude "config.php"
Copy-Item "$root\app\.htaccess" "$dist\pos-app\"
Remove-Item -Recurse -Force "$dist\pos-app\logs\*" -Exclude ".htaccess" -ErrorAction SilentlyContinue
Remove-Item -Recurse -Force "$dist\pos-app\sessions" -ErrorAction SilentlyContinue
if (Test-Path "$dist\pos-app\config.php") { throw "config.php must not be packaged!" }

# Zip with forward-slash paths so cPanel (Linux) recreates the folders correctly.
Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
function New-Zip([string]$folder, [string]$zipPath) {
    $zip = [IO.Compression.ZipFile]::Open($zipPath, [IO.Compression.ZipArchiveMode]::Create)
    try {
        Get-ChildItem -LiteralPath $folder -Recurse -File -Force | ForEach-Object {
            $name = $_.FullName.Substring($folder.Length + 1).Replace('\', '/')
            [IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $_.FullName, $name) | Out-Null
        }
    }
    finally { $zip.Dispose() }
}
New-Zip "$dist\public_html" "$dist\public_html.zip"
New-Zip "$dist\pos-app" "$dist\pos-app.zip"

Write-Host "Done. Upload dist\public_html.zip and dist\pos-app.zip (see docs\DEPLOY.md)." -ForegroundColor Green
