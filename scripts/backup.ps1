param(
    [string]$ProjectRoot = "C:\Users\budii\awareness-lab",
    [string]$BackupRoot = "C:\backups\awareness",
    [int]$RetentionDays = 14,
    [string]$PgDumpPath = "",
    [string]$PgRestorePath = ""
)

$ErrorActionPreference = "Stop"
$timestamp = Get-Date -Format "yyyy-MM-dd_HH-mm-ss"
New-Item -ItemType Directory -Force -Path $BackupRoot | Out-Null
$backupDir = Join-Path $BackupRoot $timestamp
New-Item -ItemType Directory -Path $backupDir | Out-Null
$logEntries = @("## Backup $timestamp (encrypted)")
$exitCode = 0
$verified = $false
$dumpPlain = $null
$verificationPlain = $null

try {
    Import-Module (Join-Path $ProjectRoot "scripts\modules\Crypto.psm1") -Force
    Import-Module (Join-Path $ProjectRoot "scripts\modules\Alert.psm1") -Force
    Import-Module (Join-Path $ProjectRoot "scripts\modules\BackupSafety.psm1") -Force

    $pgDump = $PgDumpPath
    if (-not $pgDump) { $pgDump = (Get-Command pg_dump -ErrorAction SilentlyContinue).Source }
    if (-not $pgDump) {
        $candidate = Get-ChildItem "C:\Program Files\PostgreSQL\*\bin\pg_dump.exe" -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($candidate) { $pgDump = $candidate.FullName }
    }
    if (-not $pgDump) { throw "pg_dump tidak ditemukan" }

    $pgRestore = $PgRestorePath
    if (-not $pgRestore) { $pgRestore = Join-Path (Split-Path $pgDump) "pg_restore.exe" }
    if (-not (Test-Path -LiteralPath $pgRestore -PathType Leaf)) { throw "pg_restore tidak ditemukan: $pgRestore" }

    $envFile = Join-Path $ProjectRoot ".env"
    $lines = (Get-Content -LiteralPath $envFile -Raw) -split "`r?`n" | ForEach-Object { $_.Trim() }
    $kv = @{}
    foreach ($line in $lines) {
        if ($line -match "^([A-Z0-9_]+)=(.*)$") { $kv[$Matches[1]] = $Matches[2] }
    }

    $databaseName = [string]$kv["DB_DATABASE"]
    if ([string]::IsNullOrWhiteSpace($databaseName)) { throw "DB_DATABASE kosong" }
    $keyHex = $kv["BACKUP_ENCRYPTION_KEY"]
    if (-not $keyHex) { throw "BACKUP_ENCRYPTION_KEY tidak ada di .env (fail closed)" }
    $backupUser = if ($kv["BACKUP_DB_USERNAME"]) { $kv["BACKUP_DB_USERNAME"] } else { $kv["DB_OWNER_USERNAME"] }
    $backupPass = if ($kv["BACKUP_DB_PASSWORD"]) { $kv["BACKUP_DB_PASSWORD"] } else { $kv["DB_OWNER_PASSWORD"] }
    if (-not $backupUser) { throw "Backup database user tidak dikonfigurasi" }

    $dumpPlain = Join-Path $backupDir ("db_" + $databaseName + ".dump")
    try {
        $env:PGPASSWORD = $backupPass
        $dumpOutput = & $pgDump -h $kv["DB_HOST"] -p $kv["DB_PORT"] -U $backupUser -Fc --no-owner --no-privileges --enable-row-security $databaseName -f $dumpPlain 2>&1
        $dumpExitCode = $LASTEXITCODE
    } finally {
        Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
    }
    if ($dumpExitCode -ne 0) { throw "pg_dump exit $dumpExitCode : $($dumpOutput -join ' | ')" }

    $dumpFile = Assert-NonEmptyFile -Path $dumpPlain -Label "Database dump"
    $verifyOutput = & $pgRestore --list $dumpPlain 2>&1
    $verifyExitCode = $LASTEXITCODE
    if ($verifyExitCode -ne 0) { throw "pg_restore --list gagal: $($verifyOutput -join ' | ')" }
    $dumpHash = (Get-FileHash -LiteralPath $dumpPlain -Algorithm SHA256).Hash.ToLowerInvariant()

    $envPlain = Join-Path $backupDir ".env"
    Copy-Item -LiteralPath $envFile -Destination $envPlain -Force
    $zipPlain = $null
    $storagePath = Join-Path $ProjectRoot "storage\app"
    if (Test-Path -LiteralPath $storagePath -PathType Container) {
        $storageFiles = @(Get-ChildItem -LiteralPath $storagePath -Force)
        if ($storageFiles.Count -gt 0) {
            $zipPlain = Join-Path $backupDir "storage.zip"
            Compress-Archive -Path (Join-Path $storagePath "*") -DestinationPath $zipPlain -Force
        }
    }

    $dumpEncrypted = "$dumpPlain.enc"
    Protect-Backup -InputFile $dumpPlain -OutputFile $dumpEncrypted -KeyHex $keyHex
    $encryptedDump = Assert-EncryptedBackupFile -Path $dumpEncrypted
    Remove-Item -LiteralPath $dumpPlain -Force
    $dumpPlain = $null

    $verificationPlain = Join-Path ([IO.Path]::GetTempPath()) ("backup_verify_" + [guid]::NewGuid().ToString("N") + ".dump")
    Unprotect-Backup -InputFile $encryptedDump.FullName -OutputFile $verificationPlain -KeyHex $keyHex
    $verificationFile = Assert-NonEmptyFile -Path $verificationPlain -Label "Decrypted verification dump"
    if ($verificationFile.Length -ne $dumpFile.Length) { throw "Ukuran dump berubah setelah enkripsi" }
    $verificationHash = (Get-FileHash -LiteralPath $verificationPlain -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($verificationHash -ne $dumpHash) { throw "SHA-256 dump berubah setelah enkripsi" }
    $encryptedVerifyOutput = & $pgRestore --list $verificationPlain 2>&1
    if ($LASTEXITCODE -ne 0) { throw "pg_restore --list gagal setelah decrypt: $($encryptedVerifyOutput -join ' | ')" }
    Remove-Item -LiteralPath $verificationPlain -Force
    $verificationPlain = $null

    Protect-Backup -InputFile $envPlain -OutputFile "$envPlain.enc" -KeyHex $keyHex
    Assert-EncryptedBackupFile -Path "$envPlain.enc" | Out-Null
    Remove-Item -LiteralPath $envPlain -Force

    if ($zipPlain) {
        Protect-Backup -InputFile $zipPlain -OutputFile "$zipPlain.enc" -KeyHex $keyHex
        Assert-EncryptedBackupFile -Path "$zipPlain.enc" | Out-Null
        Remove-Item -LiteralPath $zipPlain -Force
    }

    $manifest = [ordered]@{
        timestamp = [DateTimeOffset]::Now.ToString("o")
        database_name = $databaseName
        dump_filename = $dumpFile.Name
        dump_byte_size = $dumpFile.Length
        dump_sha256 = $dumpHash
        encrypted_filename = $encryptedDump.Name
        encrypted_byte_size = $encryptedDump.Length
        verification_result = "VERIFIED"
    }
    $manifestTemp = Join-Path $backupDir "manifest.json.tmp"
    $manifestPath = Join-Path $backupDir "manifest.json"
    $manifest | ConvertTo-Json | Set-Content -LiteralPath $manifestTemp -Encoding UTF8
    Move-Item -LiteralPath $manifestTemp -Destination $manifestPath
    if (-not (Get-VerifiedBackupDirectory -Path $backupDir)) { throw "Manifest backup gagal divalidasi" }

    $verified = $true
    $deleted = @(Invoke-VerifiedBackupRetention -BackupRoot $BackupRoot -CurrentBackupPath $backupDir -RetentionDays $RetentionDays)
    $logEntries += "- VERIFIED BACKUP SUCCESS"
    $logEntries += "- Database: $databaseName"
    $logEntries += "- Dump SHA-256: $dumpHash"
    $logEntries += "- Encrypted artifact: $($encryptedDump.Name) ($($encryptedDump.Length) bytes)"
    $logEntries += "- Retention deleted $($deleted.Count) verified backup(s); newest prior verified backup preserved"
} catch {
    $logEntries += "- VERIFIED BACKUP FAILURE: $($_.Exception.Message)"
    $exitCode = 1

    if ($dumpPlain -and (Test-Path -LiteralPath $dumpPlain)) {
        Remove-Item -LiteralPath $dumpPlain -Force -ErrorAction SilentlyContinue
    }
    if ($verificationPlain -and (Test-Path -LiteralPath $verificationPlain)) {
        Remove-Item -LiteralPath $verificationPlain -Force -ErrorAction SilentlyContinue
    }
    if (-not $verified -and (Test-Path -LiteralPath $backupDir)) {
        $rootPath = [IO.Path]::GetFullPath($BackupRoot).TrimEnd('\') + '\'
        $candidatePath = [IO.Path]::GetFullPath($backupDir)
        if (-not $candidatePath.StartsWith($rootPath, [StringComparison]::OrdinalIgnoreCase)) {
            throw "Cleanup ditolak di luar BackupRoot: $candidatePath"
        }
        Remove-Item -LiteralPath $candidatePath -Recurse -Force
    }
} finally {
    Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
    if ($verificationPlain -and (Test-Path -LiteralPath $verificationPlain)) {
        Remove-Item -LiteralPath $verificationPlain -Force -ErrorAction SilentlyContinue
    }
    $logFile = Join-Path $ProjectRoot "docs\ops\BACKUP-LOG.md"
    try {
        Add-Content -LiteralPath $logFile -Value (($logEntries -join "`n") + "`n")
    } catch {
        $logEntries += "- Backup log write failed: $($_.Exception.Message)"
        $exitCode = 1
    }

    $alertFile = Join-Path $BackupRoot "ALERTS.log"
    if (Get-Command Write-BackupEvent -ErrorAction SilentlyContinue) {
        if ($exitCode -eq 0) {
            Write-BackupEvent -Status Success -Message "VERIFIED BACKUP SUCCESS: $($logEntries -join ' | ')" -ExitCode 0 -AlertFile $alertFile
        } else {
            Write-BackupEvent -Status Failure -Message "VERIFIED BACKUP FAILURE: $($logEntries -join ' | ')" -ExitCode 1 -AlertFile $alertFile
        }
    } else {
        Add-Content -LiteralPath $alertFile -Value "[$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')] Failure : backup module initialization failed"
    }
    Write-Host ($logEntries -join "`n")
}

exit $exitCode
