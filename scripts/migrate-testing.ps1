param([string]$ProjectRoot = "C:\Users\budii\awareness-lab")

$databaseEnvironment = @{
    APP_ENV = "testing"
    DB_DATABASE = "awareness_testing"
    DB_OWNER_DATABASE = "awareness_testing"
    DB_CTF_AUTHORING_USERNAME = "awareness_ctf_authoring"
    DB_CTF_AUTHORING_PASSWORD = "CtfAuthoringTest!123"
    DB_CTF_GRADER_USERNAME = "awareness_ctf_grader"
    DB_CTF_GRADER_PASSWORD = "CtfGraderTest!123"
}
$previousEnvironment = @{}

foreach ($name in $databaseEnvironment.Keys) {
    $previousEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, "Process")
    [Environment]::SetEnvironmentVariable($name, $databaseEnvironment[$name], "Process")
}

Push-Location $ProjectRoot
try {
    php artisan db:safety-check --expected=awareness_testing
    if ($LASTEXITCODE -ne 0) { throw "Database safety check refused the testing migration." }

    php artisan ctf:provision-db-roles
    if ($LASTEXITCODE -ne 0) { throw "CTF database role provisioning failed with exit code $LASTEXITCODE." }

    php artisan migrate --database=pgsql_owner --force
    if ($LASTEXITCODE -ne 0) { throw "Testing migration failed with exit code $LASTEXITCODE." }
} finally {
    Pop-Location
    foreach ($name in $databaseEnvironment.Keys) {
        [Environment]::SetEnvironmentVariable($name, $previousEnvironment[$name], "Process")
    }
}
