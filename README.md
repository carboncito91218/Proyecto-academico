## Cuentas y datos de demostración

Todas las personas siguientes son ficticias. La clave común de esta instalación se obtiene localmente del campo `demo_password` de `config/local.php`. Las contraseñas y sus hashes se mantienen fuera de `public/`.

| ID | Persona | Rol | Correo |
| --- | --- | --- | --- |
| s1 | Lucía Salazar Montes | Alumna | lucia.salazar@isur.edu.pe |
| s2 | Mateo Rivas León | Alumno | mateo.rivas@isur.edu.pe |
| s3 | Valeria Paredes Soto | Alumna | valeria.paredes@isur.edu.pe |
| s4 | Diego Cárdenas Ruiz | Alumno | diego.cardenas@isur.edu.pe |
| s5 | Camila Torres Vidal | Alumna | camila.torres@isur.edu.pe |
| s6 | Andrés Medina Flores | Alumno | andres.medina@isur.edu.pe |
| t1 | Elena Vargas Peña | Profesora | elena.vargas@isur.edu.pe |
| t2 | Javier Núñez Ramos | Profesor | javier.nunez@isur.edu.pe |
| t3 | Sofía Benavides Gil | Profesora | sofia.benavides@isur.edu.pe |


| Ruta | Responsabilidad |
| --- | --- |
| `app/Controllers` | Operaciones HTTP y snapshots autorizados. |
| `app/Models` | Conexión, consultas, catálogos, proveedor PostgreSQL y utilidades compartidas. |
| `app/Services` | Autenticación, reglas de rúbricas, propuestas y transacciones. |
| `app/Views` | Plantillas visuales PHP de la entrega del equipo. |
| `public` | Entradas web, login y recursos CSS/JavaScript/imágenes. |
| `config` y `bootstrap.php` | Configuración privada y carga de clases. |
| `database/migrations` | Evolución incremental del esquema. |
| `bin` | Diagnóstico, respaldo, migración y semilla explícita. |

## API e identidad

Las peticiones ordinarias requieren sesión. Los POST usan un objeto JSON y la cabecera `X-CSRF-Token`. Los códigos de error distinguen sesión ausente o credenciales inválidas (401), permisos/CSRF (403), recurso no disponible (404), conflicto de versión/regla (409), validación (422) y servicio no disponible (503).

| Método y operación | Finalidad |
| --- | --- |
| GET `api.php?op=loginToken` | Token CSRF público para el formulario de acceso. |
| POST `api.php?op=login` | Autentica `{email,password}` y establece sesión. |
| GET `api.php?op=session` | Perfil y CSRF de una sesión autenticada. |
| POST `api.php?op=logout` | Cierra la sesión autenticada. |
| GET `api.php?op=read` | Snapshot autorizado de rúbricas, propuestas y avisos. |
| GET `api.php?op=detail&id=UUID` | Detalle autorizado de rúbrica. |
| POST `api.php?op=saveRubric` | Crea, edita, extiende o elimina una rúbrica elegible. |
| POST `api.php?op=candidates` | Busca integrantes elegibles por rúbricas seleccionadas. |
| POST `api.php?op=saveProposal` | Guarda borrador, envía o corrige con versión de concurrencia. |
| POST `api.php?op=review` | Verifica criterios o decide sobre el vínculo propio del profesor. |
| POST `api.php?op=projectAction` | Retira un vínculo terminal con `action:'withdraw'`. |
| POST `api.php?op=readAlerts` | Marca avisos del destinatario actual como leídos. |

El autor y el rol proceden de la sesión y el proveedor. El antiguo endpoint `profile` y `dev-identity.php` quedan deshabilitados. Las sesiones del selector anterior se invalidan. Las cookies usan HttpOnly y SameSite Strict y activan Secure cuando PHP recibe HTTPS. Las cuentas sembradas tienen `solo_desarrollo` y son rechazadas en producción, incluso con una sesión anterior de desarrollo.

## Reglas conservadas y siguiente paso

Solo el líder edita y envía su propuesta. Se exige al menos una rúbrica para guardar borrador y dos para enviar, con equipo elegible, cobertura y sustentos. Cada profesor decide sobre su vínculo. Hay hasta dos observaciones; el reenvío conserva contador e historial y devuelve a pendiente los vínculos observados. Las aprobaciones anteriores conservan su versión revisada visible y los rechazos/caducidades permanecen terminales.

La segunda aprobación crea un proyecto pendiente. La reconsideración que lo dejaría con menos de dos aprobaciones sigue bloqueada por acuerdo del usuario. Se mantienen avisos de interacción y caducidad idempotente. El proyecto permanece pendiente hasta su confirmación. En el paso 4, las transiciones por fechas deberán actualizar el estado persistido y entregar un snapshot coherente.

Quedan para el paso 4 la confirmación, ejecución, evaluación, cancelación y seguimiento completo. El calendario completo, el asistente y la integración institucional continúan pendientes.
