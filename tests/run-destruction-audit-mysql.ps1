param([ValidateSet('audit','clean-schema')][string]$Suite = 'audit')
$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$mysqlBase = 'D:\laragon\bin\mysql\mysql-8.4.3-winx64'
$phpBinary = 'D:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe'
if (Get-NetTCPConnection -State Listen -LocalPort 33383 -ErrorAction SilentlyContinue) {
    throw 'Test port is occupied. Refusing to connect to an existing server.'
}
$dataRoot = Join-Path $projectRoot ('storage\audit-mysql-test-' + [Guid]::NewGuid().ToString('N'))
$parentRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot 'storage')) + [IO.Path]::DirectorySeparatorChar
if (-not ([IO.Path]::GetFullPath($dataRoot)).StartsWith($parentRoot, [StringComparison]::OrdinalIgnoreCase)) {
    throw 'Invalid isolated test directory'
}
New-Item -ItemType Directory -Path $dataRoot | Out-Null
$mysqlServer = Join-Path $mysqlBase 'bin\mysqld.exe'
$mysqlAdmin = Join-Path $mysqlBase 'bin\mysqladmin.exe'
$initial = Start-Process -FilePath $mysqlServer -ArgumentList @('--no-defaults','--initialize-insecure',"--basedir=$mysqlBase","--datadir=$dataRoot") -WindowStyle Hidden -PassThru -Wait
if ($initial.ExitCode -ne 0) { throw 'Isolated MySQL initialization failed; inspect test directory logs.' }
$server = $null
$previousTestDirectory = $env:VEGA_AUDIT_TEST_DATADIR
try {
    $server = Start-Process -FilePath $mysqlServer -ArgumentList @('--no-defaults',"--basedir=$mysqlBase","--datadir=$dataRoot",'--port=33383','--bind-address=127.0.0.1','--mysqlx=0','--skip-log-bin','--innodb-buffer-pool-size=64M',"--log-error=$dataRoot\server.err") -WindowStyle Hidden -PassThru
    $ready = $false
    for ($attempt = 0; $attempt -lt 100; $attempt++) {
        if ($server.HasExited) { throw 'Isolated MySQL server exited before readiness.' }
        if (Get-NetTCPConnection -State Listen -LocalPort 33383 -ErrorAction SilentlyContinue) { $ready = $true; break }
        Start-Sleep -Milliseconds 200
    }
    if (-not $ready) { throw 'Isolated MySQL did not start.' }
    $env:VEGA_AUDIT_TEST_DATADIR = $dataRoot
    # PHP verifies @@datadir before CREATE DATABASE. It never loads bd.php.
    $testFile = if ($Suite -eq 'clean-schema') { 'mysql-clean-schema.php' } else { 'destruction-audit.php' }
    & $phpBinary (Join-Path $PSScriptRoot $testFile) --mysql-isolated
    if ($LASTEXITCODE -ne 0) { throw 'MySQL audit tests failed.' }
} finally {
    $env:VEGA_AUDIT_TEST_DATADIR = $previousTestDirectory
    if ($null -ne $server -and -not $server.HasExited) {
        & $mysqlAdmin --no-defaults --host=127.0.0.1 --port=33383 --user=root shutdown
        if (-not $server.WaitForExit(5000)) { Stop-Process -Id $server.Id }
    }
    Write-Output ('Isolated test files retained at: ' + $dataRoot)
}
