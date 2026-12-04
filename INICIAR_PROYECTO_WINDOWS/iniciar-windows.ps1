#Requires -Version 5.1
[CmdletBinding()]
param(
    [switch]$Preparar,
    [switch]$Configurar,
    [ValidateRange(1024,65535)][int]$PuertoWeb = 8000,
    [string]$RutaPhp = '',
    [string]$ServicioPostgres = ''
)

$ErrorActionPreference = 'Stop'
$OutputEncoding = New-Object System.Text.UTF8Encoding($false)
$root = $PSScriptRoot
$utf8 = New-Object System.Text.UTF8Encoding($false)
$tempPhp = $null

function Require-Admin {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)
    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Para instalar programas o iniciar el servicio, abre PowerShell como administrador y repite el comando.'
    }
}

function Find-Php {
    if ($RutaPhp) {
        if (-not (Test-Path -LiteralPath $RutaPhp -PathType Leaf)) { throw 'No existe -RutaPhp.' }
        return (Resolve-Path -LiteralPath $RutaPhp).Path
    }
    $command = Get-Command php.exe -ErrorAction SilentlyContinue
    if ($command) { return $command.Source }
    $candidates = @(
        "$env:LOCALAPPDATA\Microsoft\WinGet\Links\php.exe",
        "$env:ProgramFiles\WinGet\Links\php.exe",
        'C:\php\php.exe', 'C:\xampp\php\php.exe'
    )
    foreach ($candidate in $candidates) {
        if (Test-Path -LiteralPath $candidate -PathType Leaf) { return $candidate }
    }
    foreach ($base in @("$env:LOCALAPPDATA\Microsoft\WinGet\Packages", "$env:ProgramFiles\WinGet\Packages")) {
        if (-not (Test-Path -LiteralPath $base)) { continue }
        foreach ($package in @(Get-ChildItem -LiteralPath $base -Directory -Filter 'PHP.PHP*')) {
            $exe = Get-ChildItem -LiteralPath $package.FullName -Recurse -Filter php.exe -File | Select-Object -First 1
            if ($exe) { return $exe.FullName }
        }
    }
    return $null
}

function Install-Package([string]$Id, [switch]$Interactive) {
    Require-Admin
    if (-not (Get-Command winget.exe -ErrorAction SilentlyContinue)) {
        throw 'Falta WinGet. Instala o actualiza App Installer (Instalador de aplicacion) desde Microsoft Store y repite.'
    }
    $arguments = @('install','--id',$Id,'--exact','--source','winget','--accept-source-agreements','--accept-package-agreements')
    if ($Interactive) { $arguments += '--interactive' } else { $arguments += '--silent' }
    & winget.exe @arguments
    if ($LASTEXITCODE -ne 0) { throw "WinGet no completo $Id. Revisa su mensaje y repite -Preparar." }
}

function Ask([string]$Label, [string]$Default) {
    $answer = Read-Host "$Label [$Default]"
    if ([string]::IsNullOrWhiteSpace($answer)) { return $Default }
    return $answer.Trim()
}

function Read-Secret([string]$Label) {
    $secure = Read-Host $Label -AsSecureString
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
    try { $value = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) }
    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
    if ($value.Length -eq 0) { throw 'La clave no puede estar vacia.' }
    return $value
}

function Invoke-PhpTask([string]$Action, [hashtable]$Data = @{}) {
    $Data.action = $Action
    $Data.root = $root
    # Datos privados por stdin; nunca se incluyen contrasenas en argumentos de procesos.
    $payload = ConvertTo-Json -InputObject $Data -Depth 8 -Compress
    $lines = @($payload | & $script:php @script:phpArgs $tempPhp)
    if ($LASTEXITCODE -ne 0) { throw 'La preparacion PHP se detuvo. Revisa el mensaje anterior.' }
    return (($lines -join "`n") | ConvertFrom-Json)
}

function Invoke-Project([string]$File, [string[]]$Arguments = @()) {
    & $script:php @script:phpArgs (Join-Path $root $File) @Arguments
    if ($LASTEXITCODE -ne 0) { throw "Fallo $File. No se inicia la web hasta resolverlo." }
}

try {
    if ($env:OS -ne 'Windows_NT') { throw 'Este archivo es solo para Windows.' }
    foreach ($file in @('bootstrap.php','public/index.php','config/local.example.php','bin/check-db.php','bin/migrate.php','bin/seed.php')) {
        if (-not (Test-Path -LiteralPath (Join-Path $root $file))) {
            throw "Copia iniciar-windows.ps1 en la raiz del proyecto, al lado de bootstrap.php. Falta $file."
        }
    }
    if ($Configurar -and -not $Preparar) { throw 'Usa -Configurar junto con -Preparar.' }
    if ($Preparar) {
        $runtime = Get-ItemProperty -LiteralPath 'HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64' -ErrorAction SilentlyContinue
        if (-not $runtime -or $runtime.Installed -ne 1) { Install-Package 'Microsoft.VCRedist.2015+.x64' }
    }
    $script:php = Find-Php
    if (-not $script:php) {
        if (-not $Preparar) { throw 'Falta PHP. Ejecuta primero .\iniciar-windows.ps1 -Preparar como administrador.' }
        Install-Package 'PHP.PHP.8.4'
        $script:php = Find-Php
        if (-not $script:php) { throw 'PHP instalado pero no localizado. Reabre PowerShell o usa -RutaPhp C:\ruta\php.exe.' }
    }
    $script:phpArgs = @()
    & $script:php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);'
    if ($LASTEXITCODE -ne 0) { throw 'El proyecto requiere PHP 8.1 o posterior.' }
    $phpDirectory = Split-Path -Parent $script:php
    $env:Path = "$phpDirectory;$env:Path"
    $driver = & $script:php -r "echo extension_loaded('pdo_pgsql') ? 'yes' : 'no';"
    if ($driver -ne 'yes') {
        $extension = Join-Path $phpDirectory 'ext\php_pdo_pgsql.dll'
        if (-not (Test-Path -LiteralPath $extension)) { throw 'Esta distribucion PHP no incluye ext\php_pdo_pgsql.dll. Usa la instalacion PHP de WinGet o indica -RutaPhp.' }
        # Habilitar el controlador para este proceso, sin sobrescribir el php.ini de otras aplicaciones.
        $script:phpArgs = @('-d', ('extension_dir=' + (Join-Path $phpDirectory 'ext')), '-d', 'extension=pdo_pgsql')
        $driver = & $script:php @script:phpArgs -r "echo extension_loaded('pdo_pgsql') ? 'yes' : 'no';"
        if ($LASTEXITCODE -ne 0 -or $driver -ne 'yes') { throw 'PHP no pudo cargar PDO PostgreSQL. Revisa las dependencias DLL de tu instalacion.' }
    }
    $services = @(Get-Service -Name 'postgresql*' -ErrorAction SilentlyContinue)
    if ($services.Count -eq 0 -and $Preparar) {
        Write-Host 'Se abrira el instalador de PostgreSQL 17. Conserva servidor y herramientas CLI; puerto 5432.' -ForegroundColor Cyan
        Write-Host 'Define una clave para postgres y recuerdala. No hace falta Stack Builder.'
        Install-Package 'PostgreSQL.PostgreSQL.17' -Interactive
        $services = @(Get-Service -Name 'postgresql*' -ErrorAction SilentlyContinue)
    }
    if ($ServicioPostgres) {
        $service = Get-Service -Name $ServicioPostgres
    } elseif ($services.Count -eq 1) {
        $service = $services[0]
    } elseif ($services.Count -gt 1) {
        throw ('Hay varios servicios PostgreSQL. Elige con -ServicioPostgres. Nombres: ' + (($services | ForEach-Object Name) -join ', '))
    } else {
        throw 'No se encontro un servicio PostgreSQL. Usa -Preparar o inicia tu instancia instalada antes de continuar.'
    }
    if ($service.Status -ne 'Running') {
        Require-Admin
        Start-Service -Name $service.Name
        $service.WaitForStatus('Running', [TimeSpan]::FromSeconds(30))
    }
    # pg_dump solo se necesita si se van a aplicar migraciones pendientes sobre una BD existente.
    $postgresBase = Join-Path $env:ProgramFiles 'PostgreSQL'
    if (Test-Path -LiteralPath $postgresBase) {
        $pgDirectory = Get-ChildItem -LiteralPath $postgresBase -Directory |
            Where-Object { Test-Path -LiteralPath (Join-Path $_.FullName 'bin\pg_dump.exe') } |
            Sort-Object { try { [version]$_.Name } catch { [version]'0.0' } } -Descending | Select-Object -First 1
        if ($pgDirectory) { $env:Path = (Join-Path $pgDirectory.FullName 'bin') + ';' + $env:Path }
    }

    $tempPhp = Join-Path ([IO.Path]::GetTempPath()) ('academico-' + [guid]::NewGuid().ToString('N') + '.php')
    $phpCode = @'
<?php
declare(strict_types=1);
try {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $root = $input['root'];
    $config = require $root . '/bootstrap.php';
    $action = $input['action'];
    if ($action === 'configure') {
        $db = $input['database'];
        if (!preg_match('/^[a-z_][a-z0-9_]*$/D', $db['name']) || !preg_match('/^[a-z_][a-z0-9_]*$/D', $db['user'])) throw new RuntimeException('Usa nombres de base/usuario con letras minusculas, numeros y guion bajo.');
        $port = filter_var($db['port'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
        if (!$port) throw new RuntimeException('Puerto PostgreSQL invalido.');
        $db['port'] = $port;
        $admin = new PDO('pgsql:host=127.0.0.1;port='.$port.';dbname=postgres;connect_timeout=5', $input['admin_user'], $input['admin_password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $exists = $admin->prepare('SELECT 1 FROM pg_roles WHERE rolname=?'); $exists->execute([$db['user']]);
        if (!$exists->fetchColumn()) $admin->exec('CREATE ROLE "'.$db['user'].'" LOGIN PASSWORD '.$admin->quote($db['password']));
        // Si el rol ya existe NO se cambia su contrasena.
        $exists = $admin->prepare('SELECT 1 FROM pg_database WHERE datname=?'); $exists->execute([$db['name']]);
        if (!$exists->fetchColumn()) $admin->exec('CREATE DATABASE "'.$db['name'].'" OWNER "'.$db['user'].'" ENCODING \'UTF8\' TEMPLATE template0');
        App\Models\Connection::open($db);
        $config = ['environment'=>'development','timezone'=>'America/Lima','academic_period'=>$input['period'],'demo_password'=>$input['demo_password'],'database'=>$db];
        $path = $root.'/config/local.php';
        if (is_file($path)) {
            $backup = tempnam(sys_get_temp_dir(), 'academico-config-');
            if ($backup === false || !copy($path, $backup)) throw new RuntimeException('No se pudo respaldar config/local.php.');
            // Solo se devuelve la ruta; nunca se imprime el contenido privado.
        }
        if (file_put_contents($path, "<?php\nreturn ".var_export($config,true).";\n", LOCK_EX) === false) throw new RuntimeException('No se pudo escribir config/local.php.');
        echo json_encode(['ok'=>true,'backup'=>$backup ?? null]); exit;
    }
    if ($action === 'inspect') {
        if ($config['environment'] !== 'development') throw new RuntimeException('Este lanzador de demo requiere environment=development en config/local.php.');
        $pdo = App\Models\Connection::open($config['database']);
        $applied = $pdo->query("SELECT to_regclass('public.schema_migrations')")->fetchColumn();
        $known = $applied ? $pdo->query('SELECT name,checksum FROM schema_migrations')->fetchAll(PDO::FETCH_KEY_PAIR) : [];
        $pending = false;
        foreach (glob($root.'/database/migrations/*.sql') as $file) {
            $name = basename($file);
            if (!isset($known[$name])) { $pending = true; continue; }
            if (hash_file('sha256',$file) !== $known[$name]) throw new RuntimeException('Migracion aplicada modificada: '.$name.'. Conserva los bytes originales.');
        }
        $tables = (int)$pdo->query("SELECT count(*) FROM pg_tables WHERE schemaname='public'")->fetchColumn();
        $periodTable = $pdo->query("SELECT to_regclass('public.periodos_academicos')")->fetchColumn();
        $period = null;
        if ($periodTable) { $q=$pdo->prepare('SELECT inicio,caducidad,limite_notas FROM periodos_academicos WHERE id=?'); $q->execute([$config['academic_period']]); $period=$q->fetch(PDO::FETCH_ASSOC) ?: null; }
        $q = $pdo->query("SELECT to_regclass('public.rubricas')");
        $rubrics = $q->fetchColumn() ? (int)$pdo->query('SELECT count(*) FROM rubricas')->fetchColumn() : 0;
        echo json_encode(['pending'=>$pending,'tables'=>$tables,'period_id'=>$config['academic_period'],'period'=>$period,'rubrics'=>$rubrics]); exit;
    }
    throw new RuntimeException('Operacion desconocida.');
} catch (Throwable $e) {
    fwrite(STDERR, $e instanceof PDOException ? 'No se pudo conectar o preparar la base (SQLSTATE '.$e->getCode().'). Revisa servicio, puerto, usuario, clave y permisos.' . PHP_EOL : $e->getMessage().PHP_EOL);
    exit(1);
}
'@
    [IO.File]::WriteAllText($tempPhp, $phpCode, $utf8)

    $localConfig = Join-Path $root 'config\local.php'
    $freshConfig = (-not (Test-Path -LiteralPath $localConfig)) -or $Configurar
    $seedDates = $null
    if ($freshConfig) {
        if (-not $Preparar) { throw 'Falta config/local.php. Ejecuta -Preparar.' }
        Write-Host 'Configuracion de esta PC Windows (no de Fedora).' -ForegroundColor Cyan
        $dbName = Ask 'Nombre de la base' 'proyecto_academico'
        $dbUser = Ask 'Usuario de la aplicacion' 'proyecto_app'
        $dbPort = Ask 'Puerto PostgreSQL' '5432'
        $dbPassword = Read-Secret 'Clave para proyecto_app (si ya existe, su clave actual)'
        $adminUser = Ask 'Administrador PostgreSQL' 'postgres'
        $adminPassword = Read-Secret 'Clave de postgres (la del instalador)'
        $period = Ask 'ID del periodo de demostracion' ('demo-windows-' + (Get-Date -Format yyyyMMdd))
        $seedDates = @{
            start = Ask 'Inicio del periodo (AAAA-MM-DD)' ((Get-Date).AddDays(-7).ToString('yyyy-MM-dd'))
            expiry = Ask 'Caducidad (AAAA-MM-DD)' ((Get-Date).AddDays(120).ToString('yyyy-MM-dd'))
            grades = Ask 'Limite de notas (AAAA-MM-DD)' ((Get-Date).AddDays(134).ToString('yyyy-MM-dd'))
            deadline = Ask 'Plazo inicial de rubricas (AAAA-MM-DD)' ((Get-Date).AddDays(100).ToString('yyyy-MM-dd'))
        }
        # Este periodo se elige explicitamente en la instalacion; no se prorroga en cada inicio.
        $configured = Invoke-PhpTask 'configure' @{
            database = @{host='127.0.0.1'; port=$dbPort; name=$dbName; user=$dbUser; password=$dbPassword}
            admin_user=$adminUser; admin_password=$adminPassword; period=$period; demo_password='12345'
        }
        $dbPassword = $null; $adminPassword = $null
        if ($configured.backup) { Write-Host ('Configuracion anterior respaldada en: ' + $configured.backup) }
    }
    $state = Invoke-PhpTask 'inspect'
    if ($state.pending) {
        if ($state.tables -gt 0) { Invoke-Project 'bin/backup.php' }
        Invoke-Project 'bin/migrate.php'
    }
    if ($Preparar -and (-not $state.period -or $state.rubrics -eq 0)) {
        if (-not $seedDates) {
            if ($state.period) {
                $seedDates = @{start=$state.period.inicio; expiry=$state.period.caducidad; grades=$state.period.limite_notas; deadline=(Ask 'Plazo de nuevas rubricas (AAAA-MM-DD)' ((Get-Date).AddDays(7).ToString('yyyy-MM-dd')))}
            } else {
                Write-Host ('Preparar periodo ' + $state.period_id + '. Las fechas existentes no se modifican.')
                $seedDates = @{
                    start=Ask 'Inicio (AAAA-MM-DD)' ((Get-Date).AddDays(-7).ToString('yyyy-MM-dd'))
                    expiry=Ask 'Caducidad (AAAA-MM-DD)' ((Get-Date).AddDays(120).ToString('yyyy-MM-dd'))
                    grades=Ask 'Limite de notas (AAAA-MM-DD)' ((Get-Date).AddDays(134).ToString('yyyy-MM-dd'))
                    deadline=Ask 'Plazo rubricas (AAAA-MM-DD)' ((Get-Date).AddDays(100).ToString('yyyy-MM-dd'))
                }
            }
        }
        $seedArgs = @(('--period=' + $state.period_id), ('--start=' + $seedDates.start), ('--expiry=' + $seedDates.expiry), ('--grades=' + $seedDates.grades), ('--deadline=' + $seedDates.deadline))
        Invoke-Project 'bin/seed.php' $seedArgs
        $state = Invoke-PhpTask 'inspect'
    }
    if (-not $state.period) { throw 'No hay datos para el periodo configurado. Ejecuta -Preparar para cargarlos.' }
    Invoke-Project 'bin/check-db.php'
    if ([DateTime]::ParseExact($state.period.caducidad,'yyyy-MM-dd',$null) -le (Get-Date).Date) {
        Write-Warning 'El periodo ya caduco. La web abre, pero no admite nuevas propuestas/revisiones. Las fechas NO se ampliaron.'
    }
    $listener = New-Object Net.Sockets.TcpListener([Net.IPAddress]::Loopback,$PuertoWeb)
    try { $listener.Start() } catch { throw "Puerto web $PuertoWeb ocupado. Usa -PuertoWeb 8001." } finally { $listener.Stop() }
    $url = 'http://127.0.0.1:' + $PuertoWeb
    Write-Host "`nProyecto preparado: $url" -ForegroundColor Green
    Write-Host 'Cuentas de ejemplo: m.montesinos.mendiguri@isur.edu.pe / d.ponce.cornejo@isur.edu.pe'
    Write-Host 'En instalacion nueva: clave demo 12345. En una configuracion existente se conserva su clave.'
    Write-Host 'Abre esa URL en el navegador. Deja esta ventana abierta. Ctrl+C detiene el servidor PHP.'
    # Subidas de entregables: hasta 20 MB por entregable; PHP por defecto admite solo 8 MB por peticion.
    & $script:php @script:phpArgs -d 'post_max_size=25M' -d 'upload_max_filesize=25M' -S ('127.0.0.1:' + $PuertoWeb) -t (Join-Path $root 'public')
    if ($LASTEXITCODE -ne 0) { throw 'El servidor PHP termino con error.' }
} catch {
    Write-Host ('ERROR: ' + $_.Exception.Message) -ForegroundColor Red
    exit 1
} finally {
    if ($tempPhp -and (Test-Path -LiteralPath $tempPhp)) { Remove-Item -LiteralPath $tempPhp -Force }
}
