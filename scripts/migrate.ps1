param([string]$ProjectRoot = "C:\Users\budii\awareness-lab")

Push-Location $ProjectRoot
try {
    php artisan migrate --database=pgsql_owner --force
    if ($LASTEXITCODE -ne 0) { throw "Migration gagal dengan exit code $LASTEXITCODE." }
} finally {
    Pop-Location
}
