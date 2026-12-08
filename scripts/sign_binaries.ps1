param(
    [string]$Version = "",
    [string]$PfxPassword = $env:XG_PFX_PASSWORD,
    [string]$TimestampServer = $(if ($env:XG_TIMESTAMP_SERVER) { $env:XG_TIMESTAMP_SERVER } else { "http://timestamp.digicert.com" }),
    [switch]$NoTimestamp,
    [string]$Thumbprint = $env:XG_SIGN_THUMBPRINT,
    [string]$PfxPath = $env:XG_SIGN_PFX
)

$ErrorActionPreference = "Stop"
Import-Module Microsoft.PowerShell.Security -ErrorAction SilentlyContinue
Import-Module Microsoft.PowerShell.Utility -ErrorAction SilentlyContinue

$repoRoot = Split-Path -Parent $PSScriptRoot
$brandingDir = Join-Path $repoRoot "misc\branding"
$installersDir = Join-Path $repoRoot "misc\installers\windows"
$releaseDir = Join-Path $repoRoot "agent\build-windows\Release"

function Get-PfxSecurePassword {
    param([string]$Plain, [string]$Prompt)
    if ($Plain) {
        return ConvertTo-SecureString -String $Plain -Force -AsPlainText
    }
    if ([Environment]::UserInteractive) {
        return Read-Host -Prompt $Prompt -AsSecureString
    }
    throw "XG_PFX_PASSWORD environment variable or -PfxPassword parameter is required in non-interactive mode."
}

$cert = $null
$usedExternalCert = $false

if ($PfxPath) {
    if (-not (Test-Path -LiteralPath $PfxPath)) {
        throw "Code-signing PFX not found: $PfxPath"
    }
    [Console]::WriteLine("==> Loading code-signing certificate from PFX: $PfxPath")
    $pwd = Get-PfxSecurePassword -Plain $PfxPassword -Prompt "Enter password for $PfxPath"
    $cert = New-Object System.Security.Cryptography.X509Certificates.X509Certificate2
    $cert.Import((Resolve-Path -LiteralPath $PfxPath).Path, $pwd, [System.Security.Cryptography.X509Certificates.X509KeyStorageFlags]::DefaultKeySet)
    $usedExternalCert = $true
} elseif ($Thumbprint) {
    $normThumb = ($Thumbprint -replace '\s', '').ToUpperInvariant()
    [Console]::WriteLine("==> Looking up code-signing certificate by thumbprint: $normThumb")
    $cert = Get-ChildItem -Path Cert:\CurrentUser\My, Cert:\LocalMachine\My -CodeSigningCert -ErrorAction SilentlyContinue |
        Where-Object { $_.Thumbprint.ToUpperInvariant() -eq $normThumb } |
        Select-Object -First 1
    if (-not $cert) {
        throw "No code-signing certificate with thumbprint '$normThumb' found in CurrentUser\My or LocalMachine\My."
    }
    $usedExternalCert = $true
} else {
    [Console]::WriteLine("==> Finding or creating self-signed Xerophyte Labs Code Signing Certificate...")
    $cert = Get-ChildItem -Path Cert:\CurrentUser\My -CodeSigningCert -ErrorAction SilentlyContinue |
        Where-Object { $_.Subject -like "*Xerophyte Labs*" } |
        Select-Object -First 1

    if (-not $cert) {
        [Console]::WriteLine("==> Generating new self-signed Code Signing Certificate for 'Xerophyte Labs'...")
        $cert = New-SelfSignedCertificate `
            -Type CodeSigningCert `
            -Subject "CN=Xerophyte Labs, O=Xerophyte Labs, OU=Academic Security, C=BD" `
            -CertStoreLocation "Cert:\CurrentUser\My" `
            -NotAfter (Get-Date).AddYears(10) `
            -KeyExportPolicy Exportable `
            -KeyLength 2048 `
            -HashAlgorithm SHA256
    }

    # Export public CER & private PFX for lab GPO distribution
    Export-Certificate -Cert $cert -FilePath "$brandingDir\XerophyteLabs-CodeSigning.cer" -Force | Out-Null
    Copy-Item "$brandingDir\XerophyteLabs-CodeSigning.cer" "$installersDir\XerophyteLabs-CodeSigning.cer" -Force

    $pwd = Get-PfxSecurePassword -Plain $PfxPassword -Prompt "Enter code-signing PFX export password"
    Export-PfxCertificate -Cert $cert -FilePath "$brandingDir\XerophyteLabs-CodeSigning.pfx" -Password $pwd -Force | Out-Null

    # Import into current user's TrustedPublisher store (silent, non-interactive)
    [Console]::WriteLine("==> Registering in TrustedPublisher store...")
    & certutil.exe -addstore -user -f "TrustedPublisher" "$brandingDir\XerophyteLabs-CodeSigning.cer" | Out-Null
}

$isSelfSigned = ($cert.Subject -eq $cert.Issuer)
[Console]::WriteLine("Certificate: " + $cert.Subject)
[Console]::WriteLine("Issuer:      " + $cert.Issuer)
[Console]::WriteLine("Thumbprint:  " + $cert.Thumbprint)
if ($isSelfSigned) {
    [Console]::WriteLine("[WARN] Using a self-signed certificate. Student PCs will trigger SmartScreen on browser downloads unless deployed without MOTW (GPO/Intune/WinRM/Unblock-File) and trusted via lab GPO, or signed with a publicly trusted OV/EV / Azure Trusted Signing cert.")
}

# List of files to sign (dynamically resolved relative to repo root)
$targets = @(
    (Join-Path $releaseDir "xephyguard-agent.exe"),
    (Join-Path $releaseDir "xephyguard-helper.exe")
)
$setupPattern = if ($Version) { "XephyGuard-Setup-$Version.exe" } else { "XephyGuard-Setup*.exe" }
$setupTargets = Get-ChildItem -Path $installersDir -Filter $setupPattern -File -ErrorAction SilentlyContinue
foreach ($s in $setupTargets) {
    $targets += $s.FullName
}

$useTimestamp = (-not $NoTimestamp) -and (-not [string]::IsNullOrWhiteSpace($TimestampServer))
if ($useTimestamp) {
    [Console]::WriteLine("==> Signing binaries with Authenticode + RFC 3161 timestamp ($TimestampServer)...")
} else {
    [Console]::WriteLine("[WARN] Signing binaries WITHOUT a timestamp server (-NoTimestamp). Signatures will fail verification after certificate expiry.")
}

$signedCount = 0
$failedCount = 0
foreach ($target in $targets) {
    if (-not (Test-Path -LiteralPath $target)) { continue }
    $signParams = @{
        FilePath      = $target
        Certificate   = $cert
        HashAlgorithm = "SHA256"
    }
    if ($useTimestamp) {
        $signParams["TimestampServer"] = $TimestampServer
    }
    $sig = Set-AuthenticodeSignature @signParams
    $leaf = Split-Path $target -Leaf
    $tsOk = (-not $useTimestamp) -or ($null -ne $sig.TimeStamperCertificate)
    $sigOk = ($sig.Status -eq "Valid") -or ($isSelfSigned -and $sig.Status -eq "UnknownError" -and $null -ne $sig.SignerCertificate -and $tsOk)
    [Console]::WriteLine("Signed: $leaf -> Status: $($sig.Status)" + $(if ($sig.TimeStamperCertificate) { " (timestamped)" } else { "" }))
    if (-not $sigOk) {
        [Console]::Error.WriteLine("[ERROR] Signing failed for ${leaf}: $($sig.StatusMessage)")
        if ($useTimestamp -and -not $tsOk) {
            [Console]::Error.WriteLine("        Timestamping failed against $TimestampServer (use -NoTimestamp only for air-gapped dev builds).")
        }
        $failedCount++
    } else {
        $signedCount++
    }
}

if ($signedCount -eq 0) {
    [Console]::Error.WriteLine("[ERROR] No binaries found to sign under $releaseDir or $installersDir.")
    exit 1
}
if ($failedCount -gt 0) {
    exit 1
}

[Console]::WriteLine("==> Signed $signedCount binary file(s) successfully.")
