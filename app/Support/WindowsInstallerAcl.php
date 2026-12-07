<?php

namespace App\Support;

/**
 * Installer-only Windows ACL inspection. A POSIX-style mode reported by PHP
 * cannot establish privacy on Windows.
 */
final class WindowsInstallerAcl
{
    public static function isPrivate(string $path, bool $directory): bool
    {
        if (! function_exists('proc_open') || ! preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            return false;
        }

        $systemRoot = getenv('SystemRoot');
        if (! is_string($systemRoot) || ! preg_match('/^[A-Za-z]:[\\\\\/]/', $systemRoot)) {
            return false;
        }
        $powershell = rtrim($systemRoot, '\\/').'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
        if (! is_file($powershell)) {
            return false;
        }

        $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
try {
    $sidType = [System.Security.Principal.SecurityIdentifier]
    $identity = [System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    $trusted = @($identity, 'S-1-5-18', 'S-1-5-32-544')
    $item = Get-Item -LiteralPath $env:UPI_INSTALLER_ACL_PATH -Force
    $directory = $env:UPI_INSTALLER_ACL_DIRECTORY -eq '1'
    if ($item.PSIsContainer -ne $directory) { exit 1 }

    function Test-PrivateItem($target) {
        if (($target.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) { return $false }
        $acl = Get-Acl -LiteralPath $target.FullName
        if (!$acl.AreAccessRulesCanonical -or $trusted -notcontains $acl.GetOwner($sidType).Value) { return $false }
        $raw = [System.Security.AccessControl.RawSecurityDescriptor]::new($acl.GetSecurityDescriptorBinaryForm(), 0)
        if ($null -eq $raw.DiscretionaryAcl) { return $false }
        $serviceAccess = $false
        foreach ($ace in $raw.DiscretionaryAcl) {
            if ($ace -isnot [System.Security.AccessControl.CommonAce] -or $ace.IsCallback) { return $false }
            if ($ace.AceType -eq [System.Security.AccessControl.AceType]::AccessAllowed) {
                if ($trusted -notcontains $ace.SecurityIdentifier.Value) { return $false }
                if ($ace.SecurityIdentifier.Value -eq $identity -and
                    ([int]$ace.AceFlags -band [int][System.Security.AccessControl.AceFlags]::InheritOnly) -eq 0 -and
                    $ace.AccessMask -ne 0) { $serviceAccess = $true }
            } elseif ($ace.AceType -ne [System.Security.AccessControl.AceType]::AccessDenied) {
                return $false
            }
        }

        return $serviceAccess
    }

    if (!(Test-PrivateItem $item)) { exit 1 }
    if (!$directory -and !(Test-PrivateItem $item.Directory)) { exit 1 }

    # Reject redirected paths, including junctions anywhere above the state.
    $ancestor = if ($directory) { $item.Parent } else { $item.Directory }
    while ($null -ne $ancestor) {
        if (($ancestor.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) { exit 1 }
        $ancestor = $ancestor.Parent
    }
    exit 0
} catch {
    exit 1
}
POWERSHELL;

        $process = @proc_open(
            [$powershell, '-NoLogo', '-NoProfile', '-NonInteractive', '-EncodedCommand',
                base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'))],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
            $pipes,
            null,
            [
                'SystemRoot' => $systemRoot,
                'UPI_INSTALLER_ACL_PATH' => $path,
                'UPI_INSTALLER_ACL_DIRECTORY' => $directory ? '1' : '0',
            ],
            ['bypass_shell' => true]
        );

        return is_resource($process) && proc_close($process) === 0;
    }
}
