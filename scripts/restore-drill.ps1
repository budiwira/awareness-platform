param(
    [string]$ProjectRoot = "C:\Users\budii\awareness-lab",
    [string]$BackupRoot = "C:\backups\awareness",
    [string]$TestDb = "awareness_restore_test"
)

$ErrorActionPreference = "Stop"
$exitCode = 0
$tempDump = $null
$createdDatabase = $false

try {
    if ($TestDb -eq "awareness_dev" -or $TestDb -notmatch '^awareness_restore_(test|drill_[a-z0-9_]+)$') {
        throw "Target restore drill tidak disposable: $TestDb"
    }

    Import-Module (Join-Path $ProjectRoot "scripts\modules\Crypto.psm1") -Force
    Import-Module (Join-Path $ProjectRoot "scripts\modules\BackupSafety.psm1") -Force

    $pgDump = (Get-Command pg_dump -ErrorAction SilentlyContinue).Source
    if (-not $pgDump) {
        $candidate = Get-ChildItem "C:\Program Files\PostgreSQL\*\bin\pg_dump.exe" -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($candidate) { $pgDump = $candidate.FullName }
    }
    if (-not $pgDump) { throw "pg_dump tidak ditemukan" }
    $pgBin = Split-Path $pgDump
    $psql = Join-Path $pgBin "psql.exe"
    $pgRestore = Join-Path $pgBin "pg_restore.exe"
    if (-not (Test-Path -LiteralPath $psql) -or -not (Test-Path -LiteralPath $pgRestore)) {
        throw "psql/pg_restore tidak ditemukan di $pgBin"
    }

    $lines = (Get-Content -LiteralPath (Join-Path $ProjectRoot ".env") -Raw) -split "`r?`n" | ForEach-Object { $_.Trim() }
    $kv = @{}
    foreach ($line in $lines) {
        if ($line -match "^([A-Z0-9_]+)=(.*)$") { $kv[$Matches[1]] = $Matches[2] }
    }
    $keyHex = $kv["BACKUP_ENCRYPTION_KEY"]
    if (-not $keyHex) { throw "BACKUP_ENCRYPTION_KEY tidak ada di .env" }
    $ownerUser = $kv["DB_OWNER_USERNAME"]
    $ownerPass = $kv["DB_OWNER_PASSWORD"]
    if (-not $ownerUser) { throw "DB_OWNER_USERNAME tidak dikonfigurasi" }
    $env:PGPASSWORD = $ownerPass
    $connection = @("-h", $kv["DB_HOST"], "-p", $kv["DB_PORT"], "-U", $ownerUser)

    function Invoke-Sql([string]$Database, [string]$Sql) {
        $result = & $psql @connection -d $Database -t -A -v ON_ERROR_STOP=1 -c $Sql 2>&1
        if ($LASTEXITCODE -ne 0) { throw "psql gagal di $Database : $($result -join ' | ')" }
        return $result
    }

    $verifiedBackups = @(Get-VerifiedBackupDirectories -BackupRoot $BackupRoot)
    if ($verifiedBackups.Count -eq 0) { throw "Tidak ada backup VERIFIED di $BackupRoot" }
    $backup = $verifiedBackups[0]
    $manifest = $backup.Manifest
    $dumpEncrypted = Join-Path $backup.Path ([string]$manifest.encrypted_filename)
    Write-Host "Drill memakai VERIFIED backup: $($backup.Path)"

    $tempDump = Join-Path ([IO.Path]::GetTempPath()) ("drill_" + [guid]::NewGuid().ToString("N") + ".dump")
    Unprotect-Backup -InputFile $dumpEncrypted -OutputFile $tempDump -KeyHex $keyHex
    $plain = Assert-NonEmptyFile -Path $tempDump -Label "Decrypted dump"
    if ($plain.Length -ne [long]$manifest.dump_byte_size) { throw "Ukuran decrypted dump tidak cocok dengan manifest" }
    $actualHash = (Get-FileHash -LiteralPath $tempDump -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($actualHash -ne ([string]$manifest.dump_sha256).ToLowerInvariant()) { throw "SHA-256 decrypted dump tidak cocok dengan manifest" }

    $listOutput = & $pgRestore --list $tempDump 2>&1
    if ($LASTEXITCODE -ne 0) { throw "pg_restore --list gagal: $($listOutput -join ' | ')" }

    Invoke-Sql "postgres" "DROP DATABASE IF EXISTS `"$TestDb`";" | Out-Null
    Invoke-Sql "postgres" "CREATE DATABASE `"$TestDb`";" | Out-Null
    $createdDatabase = $true
    $restoreOutput = & $pgRestore @connection -d $TestDb --no-owner --no-privileges $tempDump 2>&1
    if ($LASTEXITCODE -ne 0) { throw "pg_restore gagal: $($restoreOutput -join ' | ')" }

    $migrationCount = [int](Invoke-Sql $TestDb 'SELECT count(*) FROM migrations;')
    if ($migrationCount -le 0) { throw "Validasi minimal gagal: tabel migrations kosong" }
    $tableCount = [int](Invoke-Sql $TestDb "SELECT count(*) FROM pg_stat_user_tables;")
    if ($tableCount -le 0) { throw "Validasi minimal gagal: tidak ada tabel aplikasi" }
    Write-Host "RESTORE DRILL VERIFIED: $migrationCount migration rows, $tableCount application tables"
} catch {
    Write-Host "DRILL GAGAL: $($_.Exception.Message)"
    $exitCode = 1
} finally {
    if ($tempDump -and (Test-Path -LiteralPath $tempDump)) {
        Remove-Item -LiteralPath $tempDump -Force
        Write-Host "Temp dump dihapus."
    }
    if ($createdDatabase) {
        try {
            Invoke-Sql "postgres" "DROP DATABASE IF EXISTS `"$TestDb`";" | Out-Null
            Write-Host "Database drill dihapus."
        } catch {
            Write-Host "Cleanup database drill gagal: $($_.Exception.Message)"
            $exitCode = 1
        }
    }
    Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
}

exit $exitCode
