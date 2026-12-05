# Starts the POS on this computer for development/testing.
#   PHP API  -> http://127.0.0.1:8000 (uses app/config.php and your local MySQL)
#   Website  -> http://localhost:3000  (open this in the browser)
# Run from the project folder:  powershell -ExecutionPolicy Bypass -File scripts\start-dev.ps1
# Stop with Ctrl+C (also closes the PHP window).

$root = Split-Path -Parent $PSScriptRoot
$php = "C:\xampp\php\php.exe"

if (-not (Test-Path "$root\app\config.php")) {
    Write-Host "Missing app\config.php - copy app\config.example.php and fill it in." -ForegroundColor Red
    exit 1
}

$api = Start-Process -FilePath $php -ArgumentList "-S", "127.0.0.1:8000", "api/index.php" -WorkingDirectory $root -PassThru -WindowStyle Minimized
Write-Host "PHP API running (process $($api.Id)). Website starting at http://localhost:3000 ..." -ForegroundColor Green
try {
    Set-Location "$root\frontend"
    npm run dev
}
finally {
    Stop-Process -Id $api.Id -ErrorAction SilentlyContinue
}
