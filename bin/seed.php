<?php
declare(strict_types=1);
$config = require dirname(__DIR__) . '/bootstrap.php';
use App\Models\{Connection,Transaction,RubricRepository};

// Datos de demostración tomados de «correos alumnos m montesinos.txt». Todas las personas son ficticias para el sistema.
// Matrícula equilibrada: cada alumno lleva 3 cursos; los cursos con rúbrica tienen al menos 2 alumnos para formar equipos.
$students = [
    ['s1','Manuel Montesinos Mendiguri','m.montesinos.mendiguri@isur.edu.pe','dsi',3,['c1','c4','c8']],
    ['s2','Sebastián Salinas Valero','s.salinas.valero@isur.edu.pe','dsi',3,['c1','c5','c11']],
    ['s3','Jorge Pérez Tapia','j.perez.tapia@isur.edu.pe','dsi',3,['c4','c13','c2']],
    ['s4','Maycol Coaquira De la Cruz','m.coaquira.delacruz@isur.edu.pe','dsi',3,['c1','c8','c12']],
    ['s5','Santiago Mallea Ojeda','s.mallea.ojeda@isur.edu.pe','dsi',3,['c5','c11','c3']],
    ['s6','Andrés Gonzales Valdivia','a.gonzales.valdivia@isur.edu.pe','dsi',3,['c4','c13','c7']],
    ['s7','Facundo Ochoa Anco','f.ochoa.anco@isur.edu.pe','dsi',3,['c8','c14','c10']],
    ['s8','Gabriel Quico Roque','g.quico.roque@isur.edu.pe','dsi',3,['c11','c6','c1']],
    ['s9','Javier Ramírez Urquizo','j.ramirez.urquizo@isur.edu.pe','dsi',3,['c13','c14','c9']],
    ['s10','Jhonny Pastor Espinoza','j.pastor.espinoza@isur.edu.pe','dsi',3,['c5','c12','c10']],
];
// Cada docente dicta solo los cursos indicados; solo puede crear rúbricas y entregables de ellos.
$teachers = [
    ['t1','Diego Ponce Cornejo','d.ponce.cornejo@isur.edu.pe',['c1']],
    ['t2','Javier Colque','j.colque@isur.edu.pe',['c2']],
    ['t3','Yessenia Rodríguez Zamora','y.rodriguez.zamora@isur.edu.pe',['c3','c4']],
    ['t4','José Pardo','jpardo@isur.edu.pe',['c5','c6','c7']],
    ['t5','Luis Román Aguirre','l.roman.aguirre@isur.edu.pe',['c8','c9']],
    ['t6','Guido Núñez','gnunez@isur.edu.pe',['c10']],
    ['t7','Nathalie Núñez Rodríguez','n.nunez.rodriguez@isur.edu.pe',['c11','c12']],
    ['t8','Juan Amado Cerpa','j.amado.cerpa@isur.edu.pe',['c13','c14']],
];
$courses = [
    ['c1','Base de datos relacional','dsi',3], ['c2','Fundamentos de la seguridad informática','dsi',4],
    ['c3','Herramientas y componentes de la ingeniería de software','dsi',2], ['c4','Ingeniería de software','dsi',3],
    ['c5','Ingeniería de software aplicada','dsi',4], ['c6','Lenguaje de programación orientada a objetos','dsi',2],
    ['c7','Lenguaje de programación en python','dsi',1], ['c8','Administración de servidores','dsi',4],
    ['c9','Desarrollo de soluciones cloud','dsi',5], ['c10','Lenguaje de programación en java','dsi',2],
    ['c11','Diseño funcional','dsi',3], ['c12','Análisis y diseño de sistemas con UML','dsi',3],
    ['c13','Arquitectura y desarrollo web','dsi',5], ['c14','Lenguaje de programación web','dsi',4],
];
function seedId(string $key): string
{
    $hex = substr(hash('sha256',$key),0,32);
    return substr($hex,0,8) . '-' . substr($hex,8,4) . '-5' . substr($hex,13,3) . '-a' . substr($hex,17,3) . '-' . substr($hex,20,12);
}
try {
    if ($config['environment'] !== 'development') throw new RuntimeException('La semilla de demostración requiere environment=development.');
    $options = getopt('', ['period:','start:','expiry:','grades:','deadline:','reset-demo-password','reiniciar-demo']);
    $period = $options['period'] ?? $config['academic_period'];
    $defaults = $period === '2026-2' ? ['start'=>'2026-08-17','expiry'=>'2026-12-21','grades'=>'2026-12-22','deadline'=>'2026-12-15'] : [];
    $dates = [];
    foreach (['start','expiry','grades','deadline'] as $field) {
        $value = $options[$field] ?? $defaults[$field] ?? '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if (!$date || $date->format('Y-m-d') !== $value) throw new RuntimeException('Indica --start, --expiry, --grades y --deadline con fechas válidas para el periodo elegido.');
        $dates[$field] = $value;
    }
    if (!($dates['start'] < $dates['expiry'] && $dates['expiry'] <= $dates['grades'] && $dates['deadline'] >= $dates['start'] && $dates['deadline'] < $dates['expiry'])) {
        throw new RuntimeException('Fechas incoherentes. El plazo debe quedar dentro del periodo y antes de su caducidad.');
    }
    $password = $config['demo_password'] ?? '';
    if (!is_string($password) || $password === '') throw new RuntimeException('Configura demo_password no vacía en config/local.php antes de ejecutar la semilla.');
    $pdo = Connection::open($config['database']);
    Transaction::run($pdo,function() use($pdo,$period,$dates,$students,$teachers,$courses,$password,$options) {
        $run = function(string $sql, array $parameters = []) use($pdo): PDOStatement {
            $query = $pdo->prepare($sql);
            $query->execute($parameters);
            return $query;
        };
        $stored = $run('SELECT inicio,caducidad,limite_notas FROM periodos_academicos WHERE id=?',[$period])->fetch();
        if ($stored && [$stored['inicio'],$stored['caducidad'],$stored['limite_notas']] !== [$dates['start'],$dates['expiry'],$dates['grades']]) {
            throw new RuntimeException('El periodo ya existe con otras fechas. Se conserva. Elige un nuevo ID de periodo para fechas nuevas.');
        }
        if (!$stored && $dates['expiry'] <= date('Y-m-d')) throw new RuntimeException('El periodo de demostración ha vencido. Elige explícitamente otro periodo y sus fechas.');
        // --reiniciar-demo borra personas, cursos, rúbricas, propuestas, proyectos y notificaciones (y sus dependencias).
        // Conserva periodos y carreras. Solo se usa para reemplazar la demostración.
        if (isset($options['reiniciar-demo'])) {
            $run('TRUNCATE personas, cursos, rubricas, propuestas, proyectos, notificaciones, historial, equipos CASCADE');
        }
        $run('INSERT INTO periodos_academicos(id,inicio,caducidad,limite_notas) VALUES (?,?,?,?) ON CONFLICT(id) DO NOTHING',[$period,$dates['start'],$dates['expiry'],$dates['grades']]);
        foreach (['dsi'=>'Desarrollo de Sistemas de Información','adm'=>'Administración'] as $id=>$name) {
            $run('INSERT INTO carreras(id,nombre) VALUES (?,?) ON CONFLICT(id) DO NOTHING',[$id,$name]);
        }
        foreach ($courses as $course) $run('INSERT INTO cursos(id,nombre,carrera_id,ciclo) VALUES (?,?,?,?) ON CONFLICT(id) DO NOTHING',$course);
        foreach ($students as [$id,$name,$email,$program,$cycle,$enrollment]) {
            $run("INSERT INTO personas(id,nombre,tipo,correo) VALUES (?,?,'alumno',?) ON CONFLICT(id) DO NOTHING",[$id,$name,$email]);
            $run('INSERT INTO alumnos(persona_id,carrera_id,ciclo) VALUES (?,?,?) ON CONFLICT(persona_id) DO NOTHING',[$id,$program,$cycle]);
            // Una matrícula ya preparada para este alumno/periodo se conserva completa.
            if (!$run('SELECT 1 FROM matriculas WHERE alumno_id=? AND periodo_id=? LIMIT 1',[$id,$period])->fetchColumn()) {
                foreach ($enrollment as $course) $run('INSERT INTO matriculas(alumno_id,curso_id,periodo_id) VALUES (?,?,?) ON CONFLICT DO NOTHING',[$id,$course,$period]);
            }
        }
        foreach ($teachers as [$id,$name,$email,$teaching]) {
            $run("INSERT INTO personas(id,nombre,tipo,correo) VALUES (?,?,'profesor',?) ON CONFLICT(id) DO NOTHING",[$id,$name,$email]);
            $run('INSERT INTO docentes(persona_id) VALUES (?) ON CONFLICT DO NOTHING',[$id]);
            if (!$run('SELECT 1 FROM docencia_curso WHERE docente_id=? AND periodo_id=? LIMIT 1',[$id,$period])->fetchColumn()) {
                foreach ($teaching as $course) $run('INSERT INTO docencia_curso(docente_id,curso_id,periodo_id) VALUES (?,?,?) ON CONFLICT DO NOTHING',[$id,$course,$period]);
            }
        }
        $missing = $run("SELECT id FROM (SELECT profesor_id AS id FROM rubricas UNION SELECT lider_id FROM equipos UNION SELECT alumno_id FROM equipo_integrantes UNION SELECT usuario_id FROM notificacion_destinatarios) refs WHERE NOT EXISTS(SELECT 1 FROM personas p WHERE p.id=refs.id)")->fetchAll(PDO::FETCH_COLUMN);
        $missingCourses = $run('SELECT DISTINCT curso_id FROM rubricas r WHERE NOT EXISTS(SELECT 1 FROM cursos c WHERE c.id=r.curso_id)')->fetchAll(PDO::FETCH_COLUMN);
        if ($missing || $missingCourses) throw new RuntimeException('Hay referencias académicas anteriores sin importar. Se conserva todo y se revierte la semilla. Completa las personas/cursos antes de continuar.');
        foreach (array_merge($students,$teachers) as $person) {
            [$id,$name,$email] = $person;
            if (!$run('SELECT 1 FROM accesos WHERE persona_id=?',[$id])->fetchColumn()) {
                $run('INSERT INTO accesos(persona_id,password_hash,solo_desarrollo) VALUES (?,?,true) ON CONFLICT DO NOTHING',[$id,password_hash($password,PASSWORD_DEFAULT)]);
            } elseif (isset($options['reset-demo-password'])) {
                // Rotación explícita, solo identidades conocidas de demo y restringidas a desarrollo.
                $run('UPDATE accesos a SET password_hash=? FROM personas p WHERE a.persona_id=p.id AND p.id=? AND p.correo=? AND a.solo_desarrollo=true',
                    [password_hash($password,PASSWORD_DEFAULT),$id,$email]);
            }
        }
        $repository = new RubricRepository($pdo);
        // Rúbricas de demostración listas al lanzar el proyecto. Cada una suma 20 puntos y la crea el docente que dicta el curso.
        $samples = [
            ['bd','t1','c1','Modelo de datos del proyecto','Modelo relacional consistente, integridad y consultas que sostengan el caso de uso.',[['Diseñar un esquema normalizado',10],['Aplicar restricciones y consultas verificables',10]]],
            ['seguridad','t2','c2','Análisis de seguridad del proyecto','Identificación de riesgos, controles aplicados y justificación de las medidas de protección.',[['Identificar riesgos y amenazas',10],['Proponer controles justificados',10]]],
            ['arquitectura','t3','c4','Arquitectura de la solución','Diseño de componentes, decisiones técnicas y documentación que sostenga la solución.',[['Definir componentes e interacciones',8],['Justificar decisiones técnicas',6],['Documentar la arquitectura',6]]],
            ['pruebas','t4','c5','Implementación y pruebas del proyecto','Implementación funcional con pruebas que demuestren su comportamiento.',[['Implementar las funciones principales',10],['Demostrar pruebas verificables',10]]],
            ['despliegue','t5','c8','Despliegue en servidor','Configuración y despliegue de la solución en un servidor con seguridad básica.',[['Configurar el servidor y servicios',10],['Aplicar seguridad básica y monitoreo',10]]],
            ['java','t6','c10','Aplicación en Java','Solución orientada a objetos en Java con estructura clara y pruebas básicas.',[['Diseñar clases y responsabilidades',10],['Implementar y probar la aplicación',10]]],
            ['diseno','t7','c11','Diseño funcional del sistema','Descripción de funciones, flujos y reglas de negocio del sistema.',[['Describir funciones y flujos',10],['Definir reglas de negocio',10]]],
            ['web','t8','c13','Aplicación web del campus','Diseño funcional, implementación y justificación técnica de una solución web.',[['Diseñar un flujo web accesible',10],['Implementar y justificar la solución',10]]],
        ];
        foreach ($samples as [$key,$teacher,$course,$title,$description,$criteria]) {
            $id = seedId('rubrica-demo|' . $period . '|' . $key);
            if ($repository->get($id)) continue;
            if ($dates['deadline'] < date('Y-m-d')) throw new RuntimeException('El plazo de las nuevas rúbricas de semilla ya venció. Indica --deadline explícitamente o prepara otro periodo.');
            $repository->save(['id'=>$id,'teacher'=>$teacher,'course'=>$course,'title'=>$title,'description'=>$description,'deadline'=>$dates['deadline'],
                'criteria'=>array_map(fn($item,$order)=>['id'=>seedId($id . '|' . $order),'name'=>$item[0],'description'=>'Demostración: explicar y justificar cómo se abordará «' . $item[0] . '».','maxScore'=>number_format((float)$item[1],3,'.',''),'order'=>$order],$criteria,array_keys($criteria)),'version'=>1],true);
            $repository->record(['id'=>$teacher],$repository->get($id),'SEMILLA',null);
        }
    });
    echo isset($options['reiniciar-demo'])
        ? 'Demostración reiniciada y semilla preparada para ' . $period . '. Se reemplazaron personas, cursos, rúbricas, propuestas y proyectos.' . PHP_EOL
        : 'Semilla preparada para ' . $period . '. Las cuentas, matrículas y rúbricas existentes se conservan.' . PHP_EOL;
    echo 'Consulta los correos de demostración en README.md y la clave en config/local.php, campo demo_password.' . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,$error instanceof PDOException ? 'No se pudo completar la semilla (SQLSTATE ' . $error->getCode() . '). Se revirtió la operación.' . PHP_EOL : $error->getMessage() . PHP_EOL);
    exit(1);
}
