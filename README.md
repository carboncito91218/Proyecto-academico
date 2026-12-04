## Cuentas y datos de demostración

Todas las personas siguientes son ficticias. La clave común de esta instalación se obtiene localmente del campo `demo_password` de `config/local.php`. Las contraseñas y sus hashes se mantienen fuera de `public/`.

| ID | Persona | Rol | Correo |
| --- | --- | --- | --- |
| s1 | Manuel Montesinos Mendiguri | Alumno | m.montesinos.mendiguri@isur.edu.pe |
| s2 | Sebastián Salinas Valero | Alumno | s.salinas.valero@isur.edu.pe |
| s3 | Jorge Pérez Tapia | Alumno | j.perez.tapia@isur.edu.pe |
| s4 | Maycol Coaquira De la Cruz | Alumno | m.coaquira.delacruz@isur.edu.pe |
| s5 | Santiago Mallea Ojeda | Alumno | s.mallea.ojeda@isur.edu.pe |
| s6 | Andrés Gonzales Valdivia | Alumno | a.gonzales.valdivia@isur.edu.pe |
| s7 | Facundo Ochoa Anco | Alumno | f.ochoa.anco@isur.edu.pe |
| s8 | Gabriel Quico Roque | Alumno | g.quico.roque@isur.edu.pe |
| s9 | Javier Ramírez Urquizo | Alumno | j.ramirez.urquizo@isur.edu.pe |
| s10 | Jhonny Pastor Espinoza | Alumno | j.pastor.espinoza@isur.edu.pe |
| t1 | Diego Ponce Cornejo | Profesor | d.ponce.cornejo@isur.edu.pe |
| t2 | Javier Colque | Profesor | j.colque@isur.edu.pe |
| t3 | Yessenia Rodríguez Zamora | Profesora | y.rodriguez.zamora@isur.edu.pe |
| t4 | José Pardo | Profesor | jpardo@isur.edu.pe |
| t5 | Luis Román Aguirre | Profesor | l.roman.aguirre@isur.edu.pe |
| t6 | Guido Núñez | Profesor | gnunez@isur.edu.pe |
| t7 | Nathalie Núñez Rodríguez | Profesora | n.nunez.rodriguez@isur.edu.pe |
| t8 | Juan Amado Cerpa | Profesor | j.amado.cerpa@isur.edu.pe |

Cada docente solo puede crear rúbricas y entregables de los cursos que dicta según `docencia_curso`. Cada alumno aparece en propuestas y proyectos solo de los cursos donde está matriculado. Para reemplazar la demostración en una base existente: `php bin/seed.php --reiniciar-demo` (borra personas, cursos, rúbricas, propuestas y proyectos; conserva periodos y carreras).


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
| POST `api.php?op=projectAction` | `withdraw` retira un vínculo terminal antes de confirmar. Con `{projectId, version}`: `confirm` (líder), `updateSchedule` con `rubricId,startDate,endDate,deliverables:[{name,date}]` (profesor de la rúbrica, solo en `PENDIENTE_INICIO`), `evaluate` con `rubricId` (profesor de la rúbrica, en `EN_EVALUACION`) y `cancel` con `reason` obligatorio (profesor participante, cancela el proyecto completo). |
| POST `api.php?op=readAlerts` | Marca avisos del destinatario actual como leídos. |

El autor y el rol proceden de la sesión y el proveedor. El antiguo endpoint `profile` y `dev-identity.php` quedan deshabilitados. Las sesiones del selector anterior se invalidan. Las cookies usan HttpOnly y SameSite Strict y activan Secure cuando PHP recibe HTTPS. Las cuentas sembradas tienen `solo_desarrollo` y son rechazadas en producción, incluso con una sesión anterior de desarrollo.

nstitucional continúan pendientes.
