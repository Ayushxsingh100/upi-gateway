param(
    [switch]$Offline,
    [string]$ComposerCache,
    [string]$NpmCache
)

$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../../..')).Path
$lab = Join-Path $repo '.local-snapshot/phase-01'
$tools = Join-Path $lab 'tools'
$work = Join-Path $lab 'worktree'
[void][IO.Directory]::CreateDirectory($tools)
if ((Get-Item -LiteralPath $lab).Attributes -band [IO.FileAttributes]::ReparsePoint) {
    throw 'The lab directory must not be a link.'
}
function Restore-VerifiedArtifact($Url, $File, $Hash) {
    if (!(Test-Path -LiteralPath $File)) {
        if ($Offline) { throw 'Required portable tool archive is unavailable offline.' }
        curl.exe --fail --silent --show-error --location --compressed --max-time 90 -o $File $Url
        if ($LASTEXITCODE -ne 0) { throw 'Download failed. Check the local artifact before retrying.' }
    }
    if ((Get-FileHash -LiteralPath $File).Hash -ine $Hash) { throw 'Downloaded artifact SHA-256 mismatch.' }
}
$phpZip = Join-Path $tools 'php-8.4.28.zip'
$composer = Join-Path $tools 'composer.phar'
Restore-VerifiedArtifact 'https://www.php.net/~windows/releases/php-8.4.28-nts-Win32-vs17-x64.zip' $phpZip 'c1f9280588b7b6ad7b518969022f0b0175f106fab9d0639ad0e4ce7cd47ac1ed'
Restore-VerifiedArtifact 'https://getcomposer.org/download/2.11.3/composer.phar' $composer '04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec'
$phpDir = Join-Path $tools 'php'
$php = Join-Path $phpDir 'php.exe'
if (!(Test-Path -LiteralPath $php)) {
    Expand-Archive -LiteralPath $phpZip -DestinationPath $phpDir
}
$ini = @(('extension_dir="'+(Join-Path $phpDir 'ext')+'"'), 'date.timezone=UTC', 'memory_limit=512M')
$ini += ('curl','fileinfo','intl','mbstring','mysqli','openssl','pdo_mysql','pdo_sqlite','sockets','zip' | ForEach-Object { 'extension='+$_ })
[IO.File]::WriteAllLines((Join-Path $phpDir 'php.ini'), [string[]]$ini, [Text.UTF8Encoding]::new($false))
$index = @(git -C $repo ls-files --stage)
if ($LASTEXITCODE -ne 0 -or !$index.Count -or @($index -notmatch '^100644 [0-9a-f]+ 0\s').Count) {
    throw 'A reviewed Git index with regular source files and no unresolved merges is required.'
}
if ($index -match '\t(?:\.env(?:$|\.(?!example$))|vendor/|node_modules/|audit/|\.local-snapshot/)') {
    throw 'The reviewed Git index contains a disallowed runtime or private path.'
}
$marker = Join-Path $work '.phase01-index'
$indexText = ($index -join "`n") + "`n"
if (!(Test-Path -LiteralPath $work)) {
    [void][IO.Directory]::CreateDirectory($work)
    $prefix = $work.Replace('\', '/') + '/'
    git -C $repo -c core.autocrlf=false checkout-index --all "--prefix=$prefix"
    if ($LASTEXITCODE -ne 0) { throw 'Reviewed files could not be exported to the lab.' }
    [IO.File]::WriteAllText($marker, $indexText, [Text.UTF8Encoding]::new($false))
}
if ((Get-Item -LiteralPath $work).Attributes -band [IO.FileAttributes]::ReparsePoint) {
    throw 'The isolated worktree must not be a link.'
}
if (!(Test-Path -LiteralPath $marker) -or [IO.File]::ReadAllText($marker) -cne $indexText) {
    throw 'The lab was created from a different index. Move the existing lab worktree aside before provisioning again.'
}
if (Test-Path -LiteralPath (Join-Path $work '.env')) { throw 'Unexpected environment file in isolated worktree.' }
$env:COMPOSER_HOME = Join-Path $lab 'composer-home'
$env:COMPOSER_CACHE_DIR = if ($ComposerCache) { (Resolve-Path -LiteralPath $ComposerCache).Path } else { Join-Path $lab 'composer-cache' }
$env:COMPOSER_AUTH = '{}'
$env:npm_config_cache = if ($NpmCache) { (Resolve-Path -LiteralPath $NpmCache).Path } else { Join-Path $lab 'npm-cache' }
$env:npm_config_userconfig = Join-Path $lab 'npm-empty-userconfig'
$env:npm_config_globalconfig = Join-Path $lab 'npm-empty-globalconfig'
Push-Location -LiteralPath $work
try {
    if ($Offline) { $env:COMPOSER_DISABLE_NETWORK = '1' }
    & $php $composer install --no-interaction --no-scripts --no-plugins --prefer-dist --no-progress
    if ($LASTEXITCODE -ne 0) { throw 'Composer lock installation failed.' }
    $npmArgs = @('ci', '--ignore-scripts', '--no-audit', '--no-fund', '--registry=https://registry.npmjs.org')
    if ($Offline) { $npmArgs += '--offline' }
    npm.cmd @npmArgs
    if ($LASTEXITCODE -ne 0) { throw 'npm lock installation failed.' }
} finally {
    Pop-Location
}
