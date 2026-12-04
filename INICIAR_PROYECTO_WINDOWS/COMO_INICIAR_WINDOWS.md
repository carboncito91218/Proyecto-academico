# Ejecutar el proyecto en Windows

Este paquete contiene el lanzador, no el proyecto entero. Usa la version del proyecto que incluye `bin/seed.php`, login y criterios (el ZIP que acabas de compartir). No necesitas Python, XAMPP ni pgAdmin para arrancarlo.

## Primera vez

1. Descomprime tu proyecto en Windows. Copia `iniciar-windows.ps1` dentro de su **raiz**, al lado de `bootstrap.php`, `README.md` y las carpetas `app`, `bin`, `config`, `public`.
2. Abre **Windows PowerShell como administrador** (menu Inicio, busca PowerShell, clic derecho, Ejecutar como administrador).
3. Entra a la carpeta. Cambia la ruta por la que tengas realmente:

```powershell
cd 'C:\Users\Manuel\Documents\ProyectoAcademicoDesarrollo (2)'
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\iniciar-windows.ps1 -Preparar
```

Ese comando permite ejecutar este script en el proceso que abre; no cambia permanentemente la politica de ejecucion del equipo. Si una politica de la organizacion lo impide, el administrador del equipo debe resolverla.

Preparado para Windows 10/11 de 64 bits (x64). El script instala PHP 8.4 y PostgreSQL 17 **solo si no los encuentra**, ademas del runtime Visual C++ x64 si falta. Descarga mediante WinGet; necesitas internet y App Installer actualizado desde Microsoft Store. Acepta las licencias de los paquetes durante la instalacion automatica. Puede pedir confirmacion de administrador de Windows.

Si falta PostgreSQL, abre su asistente. Conserva PostgreSQL Server y Command Line Tools, usa el puerto `5432` y define una contrasena para el administrador **postgres**. Recuerdala: el script te la pedira despues. No es necesario ejecutar Stack Builder ni instalar sus complementos. Si ya tienes un servicio PostgreSQL instalado, lo reutiliza; no crea una segunda instancia.

Si no hay `config/local.php`, el script pregunta nombre de BD, usuario de aplicacion y puerto (puedes aceptar los valores propuestos), clave para `proyecto_app` y la clave de `postgres`. Crea el rol y la base si faltan. Si el rol ya existe, introduce su clave actual: no se restablece automaticamente. Esas claves se escriben de forma oculta al pedirlas y no se incluyen en argumentos de procesos. La clave de postgres no se guarda en la configuracion del proyecto.

Luego muestra propuestas de ID de periodo y fechas. Puedes aceptar los valores con Enter o definirlos: inicio < caducidad <= limite de notas, y plazo de rubricas entre inicio y caducidad. Se usa un periodo de demostracion elegido al instalar, no se prorroga automaticamente en cada arranque.

Finalmente ejecuta las migraciones y, si falta el periodo o no hay rubricas, carga la semilla real del proyecto. Si hay una BD con tablas y migraciones pendientes, primero ejecuta su respaldo `bin/backup.php`. Conserva los datos existentes; no limpia propuestas ni reinicia contrasenas al arrancar.

**Si copiaste tambien `config/local.php` desde Fedora**, ese archivo contiene la configuracion de aquella instalacion. Para configurar expresamente la de Windows, usa en la primera preparacion:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\iniciar-windows.ps1 -Preparar -Configurar
```

La configuracion anterior se respalda en una ruta temporal privada que el script indica. Las fechas de un periodo ya existente no se alteran. Al elegir un periodo nuevo, se cargan datos para ese periodo sin borrar los anteriores. No subas configuraciones privadas o respaldos a GitHub.

## Abrir la web

Cuando muestre `Proyecto preparado`, abre:

http://127.0.0.1:8000/

En una instalacion nueva creada por este script:

| Rol | Correo | Clave demo |
| --- | --- | --- |
| Alumno | m.montesinos.mendiguri@isur.edu.pe | 12345 |
| Alumno | s.salinas.valero@isur.edu.pe | 12345 |
| Profesor BD | d.ponce.cornejo@isur.edu.pe | 12345 |
| Profesora Ingeniería de software | y.rodriguez.zamora@isur.edu.pe | 12345 |

Si reutilizas una BD existente, se conserva la clave que ya tenian sus usuarios. Cambiar `demo_password` en un archivo no cambia hashes existentes. Este lanzador no ejecuta `--reset-demo-password`.

Deja la ventana abierta mientras trabajas. **Ctrl+C** detiene el servidor web; PostgreSQL sigue como servicio.

## Las siguientes veces

Abre PowerShell en la raiz del proyecto y ejecuta:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\iniciar-windows.ps1
```

Usa los programas y la configuracion existentes, habilita PDO PostgreSQL para ese proceso PHP, comprueba el servicio y la conexion, aplica migraciones pendientes con respaldo si corresponde y levanta el servidor web. No vuelve a cargar datos de demostracion ni cambia contrasenas. Puedes usar PowerShell normal si el servicio PostgreSQL ya esta activo; si esta detenido, abre como administrador para iniciarlo.

## Si aparece un error

- **No se reconoce WinGet:** instala/actualiza App Installer desde Microsoft Store y reabre PowerShell. La descarga del proyecto no instala WinGet.
- **No encuentra PHP instalado en una ruta personalizada:** agrega `-RutaPhp 'C:\ruta\php.exe'` al comando. Tambien acepta una instalacion PHP existente como la de XAMPP si tiene version compatible y PDO PostgreSQL.
- **Hay varios servicios PostgreSQL:** el error lista sus nombres; elige el adecuado con `-ServicioPostgres 'postgresql-x64-17'`. Debe corresponder al puerto configurado.
- **El puerto 8000 esta ocupado:** agrega `-PuertoWeb 8001`; abre entonces http://127.0.0.1:8001/.
- **Usuario/clave de BD incorrectos:** usa `-Preparar -Configurar` para introducir la configuracion de Windows. No cambies pg_hba.conf a trust ni elimines tablas.
- **Periodo caducado:** la web puede abrir, pero las reglas no permiten nuevas propuestas. Para una nueva demostracion prepara explicitamente otro periodo con `-Preparar -Configurar`; no se alargan fechas previas.
- **Checksum de migracion distinto:** conserva los archivos SQL originales al transferirlos; cambiar CRLF/LF altera el checksum. El script se detiene en vez de desactivar esa comprobacion.

Los datos que se cargan son los de `bin/seed.php`. Este proceso reproduce la demo en Windows; no copia las propuestas ni otros datos que solo existan en tu servidor Fedora. Para trasladar exactamente aquella BD se requiere un respaldo y restauracion separados.

## Alcance de la verificacion

El lanzador se preparo leyendo los comandos y la configuracion del ZIP actual. Se verificaron la sintaxis PowerShell y el manejo de valores predeterminados, contrasenas Unicode, argumentos de semilla, rutas con espacios y datos privados por stdin. Esas comprobaciones no sustituyen su primera ejecucion en tu Windows: la instalacion de paquetes, el asistente de PostgreSQL y el servicio Windows deben verificarse alli. Un fallo detiene el arranque e indica el paso que requiere atencion.

Referencias oficiales para instalacion y ejecucion: [WinGet](https://learn.microsoft.com/en-us/windows/package-manager/winget/install), [PostgreSQL en Windows](https://www.enterprisedb.com/docs/dev-guides/deploy/windows), [PDO PHP](https://www.php.net/manual/en/pdo.installation.php) y [politicas de ejecucion PowerShell](https://learn.microsoft.com/en-us/powershell/module/microsoft.powershell.core/about/about_execution_policies).
