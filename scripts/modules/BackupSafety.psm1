#Requires -Version 5.1

function Assert-NonEmptyFile {
    [CmdletBinding()]
    param([Parameter(Mandatory)] [string]$Path, [string]$Label = "File")

    if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) { throw "$Label tidak ditemukan: $Path" }
    $file = Get-Item -LiteralPath $Path
    if ($file.Length -le 0) { throw "$Label kosong: $Path" }
    return $file
}

function Assert-EncryptedBackupFile {
    [CmdletBinding()]
    param([Parameter(Mandatory)] [string]$Path)

    $file = Assert-NonEmptyFile -Path $Path -Label "Artifact terenkripsi"
    if ($file.Length -le 32) { throw "Artifact terenkripsi terlalu kecil untuk payload AES yang valid: $Path" }
    return $file
}

function Get-VerifiedBackupDirectory {
    [CmdletBinding()]
    param([Parameter(Mandatory)] [string]$Path)

    $manifestPath = Join-Path $Path "manifest.json"
    if (-not (Test-Path -LiteralPath $manifestPath -PathType Leaf)) { return $null }
    try { $manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json } catch { return $null }
    if ($manifest.verification_result -ne "VERIFIED") { return $null }
    if ([string]::IsNullOrWhiteSpace([string]$manifest.database_name)) { return $null }
    if ([long]$manifest.dump_byte_size -le 0) { return $null }
    if ([string]$manifest.dump_sha256 -notmatch '^[a-fA-F0-9]{64}$') { return $null }
    if ([string]::IsNullOrWhiteSpace([string]$manifest.encrypted_filename)) { return $null }

    $encryptedPath = Join-Path $Path ([string]$manifest.encrypted_filename)
    try { $encrypted = Assert-EncryptedBackupFile -Path $encryptedPath } catch { return $null }
    if ($encrypted.Length -ne [long]$manifest.encrypted_byte_size) { return $null }
    try { $verifiedAt = [DateTimeOffset]::Parse([string]$manifest.timestamp) } catch { return $null }

    return [pscustomobject]@{
        Path = (Resolve-Path -LiteralPath $Path).Path
        ManifestPath = $manifestPath
        Manifest = $manifest
        VerifiedAt = $verifiedAt
    }
}

function Get-VerifiedBackupDirectories {
    [CmdletBinding()]
    param([Parameter(Mandatory)] [string]$BackupRoot)

    if (-not (Test-Path -LiteralPath $BackupRoot -PathType Container)) { return @() }
    return @(Get-ChildItem -LiteralPath $BackupRoot -Directory | ForEach-Object {
        Get-VerifiedBackupDirectory -Path $_.FullName
    } | Where-Object { $null -ne $_ } | Sort-Object VerifiedAt -Descending)
}

function Invoke-VerifiedBackupRetention {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory)] [string]$BackupRoot,
        [Parameter(Mandatory)] [string]$CurrentBackupPath,
        [Parameter(Mandatory)] [int]$RetentionDays,
        [DateTimeOffset]$Now = [DateTimeOffset]::Now
    )

    if (-not (Get-VerifiedBackupDirectory -Path $CurrentBackupPath)) { throw "Retensi ditolak: backup saat ini belum VERIFIED." }
    $current = (Resolve-Path -LiteralPath $CurrentBackupPath).Path
    $prior = @(Get-VerifiedBackupDirectories -BackupRoot $BackupRoot | Where-Object { $_.Path -ne $current })
    $preserve = if ($prior.Count -gt 0) { $prior[0].Path } else { $null }
    $cutoff = $Now.AddDays(-$RetentionDays)
    $deleted = @()

    foreach ($backup in $prior) {
        if ($backup.Path -eq $preserve -or $backup.VerifiedAt -ge $cutoff) { continue }
        Remove-Item -LiteralPath $backup.Path -Recurse -Force
        $deleted += $backup.Path
    }
    return $deleted
}

Export-ModuleMember -Function Assert-NonEmptyFile, Assert-EncryptedBackupFile, Get-VerifiedBackupDirectory, Get-VerifiedBackupDirectories, Invoke-VerifiedBackupRetention
