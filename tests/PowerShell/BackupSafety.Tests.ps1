$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot "..\..")).Path
$modulePath = Join-Path $repoRoot "scripts\modules\BackupSafety.psm1"
$backupScript = Join-Path $repoRoot "scripts\backup.ps1"
$restoreScript = Join-Path $repoRoot "scripts\restore-drill.ps1"
Import-Module $modulePath -Force

function New-VerifiedBackupFixture {
    param([string]$Root, [string]$Name, [DateTimeOffset]$Timestamp)

    $directory = New-Item -ItemType Directory -Path (Join-Path $Root $Name) -Force
    $encrypted = Join-Path $directory.FullName "db_test.dump.enc"
    [IO.File]::WriteAllBytes($encrypted, [byte[]](1..64))
    @{
        timestamp = $Timestamp.ToString("o")
        database_name = "awareness_testing"
        dump_filename = "db_test.dump"
        dump_byte_size = 48
        dump_sha256 = ("a" * 64)
        encrypted_filename = "db_test.dump.enc"
        encrypted_byte_size = 64
        verification_result = "VERIFIED"
    } | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $directory.FullName "manifest.json") -Encoding UTF8
    return $directory.FullName
}

function New-BackupTestProject {
    param([string]$Root, [string]$Key = $("0" * 64))

    New-Item -ItemType Directory -Path (Join-Path $Root "scripts\modules") -Force | Out-Null
    New-Item -ItemType Directory -Path (Join-Path $Root "docs\ops") -Force | Out-Null
    Copy-Item -LiteralPath (Join-Path $repoRoot "scripts\modules\Crypto.psm1") -Destination (Join-Path $Root "scripts\modules\Crypto.psm1")
    Copy-Item -LiteralPath (Join-Path $repoRoot "scripts\modules\Alert.psm1") -Destination (Join-Path $Root "scripts\modules\Alert.psm1")
    Copy-Item -LiteralPath $modulePath -Destination (Join-Path $Root "scripts\modules\BackupSafety.psm1")
    @"
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=awareness_testing
DB_OWNER_USERNAME=backup_test
DB_OWNER_PASSWORD=test
BACKUP_ENCRYPTION_KEY=$Key
"@ | Set-Content -LiteralPath (Join-Path $Root ".env")
    Set-Content -LiteralPath (Join-Path $Root "docs\ops\BACKUP-LOG.md") -Value "# Test"
}

function New-PgDumpStub {
    param([string]$Path, [ValidateSet("success", "zero", "failure", "require-rls", "rls-denial")] [string]$Mode)

    $body = @(
        "@echo off",
        "set outfile=",
        "set rls_enabled=",
        ":loop",
        'if %1x==x goto done',
        'if %1==-f set outfile=%2',
        'if %1==--enable-row-security set rls_enabled=1',
        "shift",
        "goto loop",
        ":done"
    )
    if ($Mode -eq "require-rls") {
        $body += 'if not defined rls_enabled exit /b 8'
        $body += 'echo FAKE_RLS_AWARE_CUSTOM_DUMP_WITH_NONEMPTY_PAYLOAD > %outfile%'
        $body += "exit /b 0"
    } elseif ($Mode -eq "rls-denial") {
        $body += 'if not defined rls_enabled exit /b 8'
        $body += 'echo ERROR: query would be affected by row-level security policy 1>&2'
        $body += "exit /b 9"
    } elseif ($Mode -eq "failure") {
        $body += "exit /b 9"
    } elseif ($Mode -eq "zero") {
        $body += 'type nul > %outfile%'
        $body += "exit /b 0"
    } else {
        $body += 'echo FAKE_CUSTOM_DUMP_WITH_NONEMPTY_PAYLOAD_FOR_TESTING > %outfile%'
        $body += "exit /b 0"
    }
    $body | Set-Content -LiteralPath $Path -Encoding ASCII
}

function New-PgRestoreStub {
    param([string]$Path, [int]$ExitCode = 0)
    @("@echo off", "exit /b $ExitCode") | Set-Content -LiteralPath $Path -Encoding ASCII
}

Describe "Backup safety artifact contract" {
    It "rejects a zero-byte dump" {
        $file = Join-Path $TestDrive "zero.dump"
        [IO.File]::WriteAllBytes($file, [byte[]]@())
        { Assert-NonEmptyFile -Path $file -Label "Database dump" } | Should Throw
    }

    It "rejects an invalid encrypted artifact or manifest" {
        $directory = New-Item -ItemType Directory -Path (Join-Path $TestDrive "invalid")
        [IO.File]::WriteAllBytes((Join-Path $directory.FullName "db.dump.enc"), [byte[]](1..16))
        @{ verification_result = "VERIFIED" } | ConvertTo-Json | Set-Content (Join-Path $directory.FullName "manifest.json")
        (Get-VerifiedBackupDirectory -Path $directory.FullName) | Should BeNullOrEmpty
    }

    It "recognizes a complete verified manifest" {
        $path = New-VerifiedBackupFixture -Root $TestDrive -Name "verified" -Timestamp ([DateTimeOffset]::Now)
        (Get-VerifiedBackupDirectory -Path $path).Manifest.verification_result | Should Be "VERIFIED"
    }
}

Describe "Backup execution and retention" {
    It "passes --enable-row-security and verifies a permitted RLS-aware dump" {
        $project = Join-Path $TestDrive "project-rls-success"
        $root = Join-Path $TestDrive "backups-rls-success"
        New-BackupTestProject -Root $project
        New-Item -ItemType Directory -Path $root | Out-Null
        $pgDump = Join-Path $TestDrive "pg_dump_require_rls.cmd"
        $pgRestore = Join-Path $TestDrive "pg_restore_rls_ok.cmd"
        New-PgDumpStub -Path $pgDump -Mode require-rls
        New-PgRestoreStub -Path $pgRestore

        & powershell.exe -NoProfile -File $backupScript -ProjectRoot $project -BackupRoot $root -PgDumpPath $pgDump -PgRestorePath $pgRestore | Out-Null
        $LASTEXITCODE | Should Be 0
        @(Get-VerifiedBackupDirectories -BackupRoot $root).Count | Should Be 1
    }

    It "fails closed when an RLS-aware dump is denied and does not run retention" {
        $project = Join-Path $TestDrive "project-rls-denied"
        $root = Join-Path $TestDrive "backups-rls-denied"
        New-BackupTestProject -Root $project
        New-Item -ItemType Directory -Path $root | Out-Null
        $knownGood = New-VerifiedBackupFixture -Root $root -Name "known-good" -Timestamp ([DateTimeOffset]::Now.AddDays(-30))
        $pgDump = Join-Path $TestDrive "pg_dump_rls_denied.cmd"
        $pgRestore = Join-Path $TestDrive "pg_restore_rls_unused.cmd"
        New-PgDumpStub -Path $pgDump -Mode rls-denial
        New-PgRestoreStub -Path $pgRestore

        & powershell.exe -NoProfile -File $backupScript -ProjectRoot $project -BackupRoot $root -PgDumpPath $pgDump -PgRestorePath $pgRestore | Out-Null
        $LASTEXITCODE | Should Be 1
        (Test-Path -LiteralPath $knownGood) | Should Be $true
        @(Get-ChildItem -LiteralPath $root -Directory).Count | Should Be 1
    }

    It "fails and cleans up when pg_dump exits nonzero" {
        $project = Join-Path $TestDrive "project-fail"
        $root = Join-Path $TestDrive "backups-fail"
        New-BackupTestProject -Root $project
        New-Item -ItemType Directory -Path $root | Out-Null
        $knownGood = New-VerifiedBackupFixture -Root $root -Name "known-good" -Timestamp ([DateTimeOffset]::Now.AddDays(-30))
        $pgDump = Join-Path $TestDrive "pg_dump_fail.cmd"
        $pgRestore = Join-Path $TestDrive "pg_restore_ok.cmd"
        New-PgDumpStub -Path $pgDump -Mode failure
        New-PgRestoreStub -Path $pgRestore

        & powershell.exe -NoProfile -File $backupScript -ProjectRoot $project -BackupRoot $root -PgDumpPath $pgDump -PgRestorePath $pgRestore | Out-Null
        $LASTEXITCODE | Should Be 1
        (Test-Path -LiteralPath $knownGood) | Should Be $true
        @(Get-ChildItem -LiteralPath $root -Directory).Count | Should Be 1
    }

    It "fails and cleans up a zero-byte dump without running retention" {
        $project = Join-Path $TestDrive "project-zero"
        $root = Join-Path $TestDrive "backups-zero"
        New-BackupTestProject -Root $project
        New-Item -ItemType Directory -Path $root | Out-Null
        $knownGood = New-VerifiedBackupFixture -Root $root -Name "known-good" -Timestamp ([DateTimeOffset]::Now.AddDays(-30))
        $pgDump = Join-Path $TestDrive "pg_dump_zero.cmd"
        $pgRestore = Join-Path $TestDrive "pg_restore_unused.cmd"
        New-PgDumpStub -Path $pgDump -Mode zero
        New-PgRestoreStub -Path $pgRestore

        & powershell.exe -NoProfile -File $backupScript -ProjectRoot $project -BackupRoot $root -PgDumpPath $pgDump -PgRestorePath $pgRestore | Out-Null
        $LASTEXITCODE | Should Be 1
        (Test-Path -LiteralPath $knownGood) | Should Be $true
        @(Get-ChildItem -LiteralPath $root -Directory).Count | Should Be 1
    }

    It "fails when pg_restore list validation fails" {
        $project = Join-Path $TestDrive "project-invalid"
        $root = Join-Path $TestDrive "backups-invalid"
        New-BackupTestProject -Root $project
        New-Item -ItemType Directory -Path $root | Out-Null
        $pgDump = Join-Path $TestDrive "pg_dump_ok.cmd"
        $pgRestore = Join-Path $TestDrive "pg_restore_fail.cmd"
        New-PgDumpStub -Path $pgDump -Mode success
        New-PgRestoreStub -Path $pgRestore -ExitCode 4

        & powershell.exe -NoProfile -File $backupScript -ProjectRoot $project -BackupRoot $root -PgDumpPath $pgDump -PgRestorePath $pgRestore | Out-Null
        $LASTEXITCODE | Should Be 1
        @(Get-ChildItem -LiteralPath $root -Directory).Count | Should Be 0
    }

    It "fails when encryption cannot produce an artifact" {
        $project = Join-Path $TestDrive "project-encryption"
        $root = Join-Path $TestDrive "backups-encryption"
        New-BackupTestProject -Root $project -Key "invalid"
        New-Item -ItemType Directory -Path $root | Out-Null
        $pgDump = Join-Path $TestDrive "pg_dump_encrypt.cmd"
        $pgRestore = Join-Path $TestDrive "pg_restore_encrypt.cmd"
        New-PgDumpStub -Path $pgDump -Mode success
        New-PgRestoreStub -Path $pgRestore

        & powershell.exe -NoProfile -File $backupScript -ProjectRoot $project -BackupRoot $root -PgDumpPath $pgDump -PgRestorePath $pgRestore | Out-Null
        $LASTEXITCODE | Should Be 1
        @(Get-ChildItem -LiteralPath $root -Directory).Count | Should Be 0
    }

    It "creates a verified backup and preserves the newest prior verified backup" {
        $project = Join-Path $TestDrive "project-success"
        $root = Join-Path $TestDrive "backups-success"
        New-BackupTestProject -Root $project
        New-Item -ItemType Directory -Path $root | Out-Null
        $newestPrior = New-VerifiedBackupFixture -Root $root -Name "prior-newest" -Timestamp ([DateTimeOffset]::Now.AddDays(-30))
        $oldestPrior = New-VerifiedBackupFixture -Root $root -Name "prior-oldest" -Timestamp ([DateTimeOffset]::Now.AddDays(-60))
        $pgDump = Join-Path $TestDrive "pg_dump_success.cmd"
        $pgRestore = Join-Path $TestDrive "pg_restore_success.cmd"
        New-PgDumpStub -Path $pgDump -Mode success
        New-PgRestoreStub -Path $pgRestore

        & powershell.exe -NoProfile -File $backupScript -ProjectRoot $project -BackupRoot $root -RetentionDays 14 -PgDumpPath $pgDump -PgRestorePath $pgRestore | Out-Null
        $LASTEXITCODE | Should Be 0
        (Test-Path -LiteralPath $newestPrior) | Should Be $true
        (Test-Path -LiteralPath $oldestPrior) | Should Be $false
        @(Get-VerifiedBackupDirectories -BackupRoot $root).Count | Should Be 2
        (Get-Content -LiteralPath (Join-Path $root "ALERTS.log") -Raw) | Should Match "VERIFIED BACKUP SUCCESS"
    }
}

Describe "Restore drill target guard" {
    It "rejects awareness_dev before loading tools or decrypting artifacts" {
        $output = & powershell.exe -NoProfile -File $restoreScript -ProjectRoot $TestDrive -BackupRoot $TestDrive -TestDb awareness_dev 2>&1
        $LASTEXITCODE | Should Be 1
        ($output -join "`n") | Should Match "Target restore drill tidak disposable: awareness_dev"
    }
}
