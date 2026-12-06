<?php

declare(strict_types=1);

function phase21PrivateDirectory(string $path, bool $broadAccess = false): void
{
    if (! mkdir($path, 0700, true)) {
        throw new RuntimeException('Fixture directory could not be created.');
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        if ($broadAccess) {
            chmod($path, 0777);
        }
        return;
    }

    $root = getenv('SystemRoot');
    if (! $root || ! function_exists('proc_open')) {
        throw new RuntimeException('Windows ACL fixture requires a local PowerShell process.');
    }
    $script = <<<'PS'
$ErrorActionPreference = 'Stop'
try {
    $acl = New-Object System.Security.AccessControl.DirectorySecurity
    $user = [Security.Principal.WindowsIdentity]::GetCurrent().User
    $acl.SetOwner($user)
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($sid in @($user, [Security.Principal.SecurityIdentifier]'S-1-5-18', [Security.Principal.SecurityIdentifier]'S-1-5-32-544')) {
        $rule = [System.Security.AccessControl.FileSystemAccessRule]::new(
            $sid, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow'
        )
        $acl.AddAccessRule($rule)
    }
    if ($env:UPI_PHASE21_ACL_BROAD -eq '1') {
        $everyone = [Security.Principal.SecurityIdentifier]'S-1-1-0'
        $acl.AddAccessRule([System.Security.AccessControl.FileSystemAccessRule]::new(
            $everyone, 'Read', 'ContainerInherit,ObjectInherit', 'None', 'Allow'
        ))
    }
    Set-Acl -LiteralPath $env:UPI_PHASE21_ACL_FIXTURE -AclObject $acl
    exit 0
} catch {
    [Console]::Error.WriteLine($_.Exception.Message)
    exit 1
}
PS;
    $process = proc_open(
        [$root.'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe', '-NoProfile', '-NonInteractive',
            '-EncodedCommand', base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'))],
        [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['SystemRoot' => $root, 'UPI_PHASE21_ACL_FIXTURE' => $path, 'UPI_PHASE21_ACL_BROAD' => $broadAccess ? '1' : '0'],
        ['bypass_shell' => true]
    );
    if (! is_resource($process)) {
        throw new RuntimeException('Unable to start the ACL fixture process.');
    }
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Windows ACL fixture could not be secured. '.$error);
    }
}
