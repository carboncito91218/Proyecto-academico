<?php
declare(strict_types=1);
namespace App\Services;
use App\Models\{AcademicProvider, Id, RuleViolation, Transaction, ProjectRepository, ProposalRepository};
use PDO;
final class ProjectService
{
    private ProjectRepository $projects;
    private ProposalRepository $proposals;
    private const OPEN = ['PENDIENTE_INICIO', 'EN_EJECUCION', 'EN_EVALUACION'];
    public const MAX_FILES = 5;
    /** Máximo de entregables por rúbrica, tanto al aprobar como al ajustar el seguimiento. */
    public const MAX_DELIVERABLES = 15;
    public const MAX_BYTES = 20 * 1024 * 1024;

    public function __construct(private PDO $pdo, private AcademicProvider $academic, private ?\Closure $clock = null)
    {
        $this->projects = new ProjectRepository($pdo);
        $this->proposals = new ProposalRepository($pdo);
    }

    /** Fecha civil de negocio (America/Lima según config). */
    public function today(): string
    {
        return $this->clock ? ($this->clock)() : (new \DateTimeImmutable())->format('Y-m-d');
    }

    private function id(mixed $id, string $label): string
    {
        if (!Id::valid($id)) throw new RuleViolation('Identificador de ' . $label . ' inválido.');
        return $id;
    }

    private function date(mixed $value, string $label): string
    {
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value) throw new RuleViolation('Fecha inválida en ' . $label . '.');
        return $value;
    }

    /** Caracteres UTF-8 sin depender de la extensión mbstring. */
    private function length(string $text): int
    {
        return (int)preg_match_all('/./su', $text);
    }

    private function version(array $project, int $expected): void
    {
        if ($expected !== $project['version']) throw new RuleViolation('El proyecto cambió. Recarga la pantalla y revisa los cambios antes de continuar.', 409);
    }

    private function teachers(array $project): array
    {
        return array_values(array_unique(array_column($project['rubrics'], 'teacherId')));
    }

    private function name(string $id): string
    {
        try { return $this->academic->identity($id)['name']; }
        catch (\RuntimeException) { return $id; }
    }

    /** Proyecto bloqueado y con las transiciones por fecha ya aplicadas. */
    private function load(string $id): array
    {
        return $this->advance($this->projects->get($this->id($id, 'proyecto'), true));
    }

    private function ownRubric(array $actor, array $project, mixed $rubricId): array
    {
        $rubricId = $this->id($rubricId, 'rúbrica');
        foreach ($project['rubrics'] as $rubric) {
            if ($rubric['rubricId'] !== $rubricId) continue;
            if ($rubric['teacherId'] !== $actor['id']) throw new RuleViolation('Esta rúbrica pertenece a otro profesor.', 403);
            return $rubric;
        }
        throw new RuleViolation('La rúbrica no participa en este proyecto.', 404);
    }

    /** Motivos que impiden confirmar el inicio, con integrante o rúbrica concretos. */
    private function blockers(array $proposal): array
    {
        $blockers = [];
        $active = array_filter($proposal['relations'], fn($r) => !$r['withdrawn']);
        $approved = array_filter($active, fn($r) => $r['decision'] === 'APROBADA');
        $rubrics = [];
        foreach ($active as $link) {
            $row = $this->pdo->prepare('SELECT titulo,curso_id FROM rubricas WHERE id=?');
            $row->execute([$link['rubric']]);
            $rubrics[$link['rubric']] = $row->fetch();
            $title = $rubrics[$link['rubric']]['titulo'];
            if ($link['decision'] === 'PENDIENTE') $blockers[] = '«' . $title . '» sigue pendiente de respuesta del profesor.';
            if ($link['decision'] === 'OBSERVADA') $blockers[] = '«' . $title . '» está observada: el líder debe corregir y reenviar.';
        }
        if (count($approved) < 2) $blockers[] = 'Se necesitan al menos dos rúbricas aprobadas.';
        $courses = [];
        foreach ($approved as $link) $courses[$link['rubric']] = $rubrics[$link['rubric']]['curso_id'];
        $enrolled = [];
        foreach ($proposal['members'] as $member) {
            try { $enrolled[$member] = $this->academic->student($member)['courseIds']; }
            catch (\RuntimeException) { $enrolled[$member] = []; }
            if (!array_intersect($enrolled[$member], $courses)) $blockers[] = '«' . $this->name($member) . '» ya no tiene matrícula vigente en ningún curso de las rúbricas aprobadas.';
        }
        foreach ($courses as $rubric => $course) {
            $covered = array_filter($enrolled, fn($list) => in_array($course, $list, true));
            if (!$covered) $blockers[] = '«' . $rubrics[$rubric]['titulo'] . '» no tiene integrantes matriculados en su curso.';
        }
        return $blockers;
    }

    /** Transiciones automáticas por fecha de un proyecto ya bloqueado dentro de la transacción. */
    private function advance(array $project): array
    {
        if (!$project['confirmed'] || !in_array($project['status'], ['PENDIENTE_INICIO', 'EN_EJECUCION'], true)) return $project;
        $today = $this->today();
        $next = null;
        // EN_EVALUACION prevalece si también se alcanzó la fecha de inicio.
        if ($project['endDate'] !== null && $today >= $project['endDate']) $next = 'EN_EVALUACION';
        elseif ($project['status'] === 'PENDIENTE_INICIO' && $project['startDate'] !== null && $today >= $project['startDate']) $next = 'EN_EJECUCION';
        if ($next === null) return $project;
        $before = $project['status'];
        $this->projects->bump($project);
        $this->projects->status($project['id'], $next);
        $this->projects->history('sistema', $project, $next, ['before' => $before, 'after' => $next, 'date' => $today, 'startDate' => $project['startDate'], 'endDate' => $project['endDate']]);
        $recipients = array_merge($project['members'], $this->teachers($project));
        if ($next === 'EN_EJECUCION') {
            $this->projects->notice($project, 'project-state:' . $project['id'] . ':EN_EJECUCION', 'Proyecto en ejecución', $project['title'] . ' · Inicio ' . $project['startDate'], $recipients);
        } else {
            $this->projects->notice($project, 'project-state:' . $project['id'] . ':EN_EVALUACION', 'Proyecto en evaluación', $project['title'] . ' · Cada profesor debe marcar su rúbrica como evaluada.', $recipients);
        }
        return $this->projects->get($project['id']);
    }

    public function syncProjectStates(): void
    {
        Transaction::run($this->pdo, function() {
            foreach ($this->projects->advancingIds() as $id) $this->advance($this->projects->get($id, true));
        });
    }

    public function confirmProjectStart(array $actor, string $projectId, int $expectedVersion): string
    {
        if ($actor['role'] !== 'alumno') throw new RuleViolation('Solo el líder del equipo confirma el inicio.', 403);
        return Transaction::run($this->pdo, function() use($actor, $projectId, $expectedVersion) {
            $project = $this->load($projectId);
            if ($actor['id'] !== $project['leader']) throw new RuleViolation('Solo el líder del equipo confirma el inicio.', 403);
            if ($project['confirmed']) throw new RuleViolation('El inicio del proyecto ya fue confirmado.', 409);
            if ($project['status'] !== 'PENDIENTE_INICIO') throw new RuleViolation('El proyecto no admite confirmación en su estado actual.', 409);
            $this->version($project, $expectedVersion);
            $proposal = $this->proposals->get($project['proposalId'], true);
            $blockers = $this->blockers($proposal);
            if ($blockers) throw new RuleViolation('No se puede confirmar el inicio. ' . implode(' ', $blockers), 409);
            // Incorpora las aprobadas que falten y excluye definitivamente rechazadas y caducadas.
            $this->proposals->recalculate($proposal['id']);
            $this->proposals->bump($proposal);
            $this->projects->confirm($project['id'], $actor['id']);
            $this->projects->bump($project);
            $excluded = array_values(array_map(fn($r) => ['rubric' => $r['rubric'], 'decision' => $r['decision']],
                array_filter($proposal['relations'], fn($r) => !$r['withdrawn'] && in_array($r['decision'], ['RECHAZADA', 'CADUCADA'], true))));
            $this->projects->history($actor['id'], $project, 'Inicio confirmado', ['excluded' => $excluded, 'members' => $proposal['members']]);
            $project = $this->projects->get($project['id']);
            $this->projects->notice($project, 'project-confirm:' . $project['id'], 'Inicio del proyecto confirmado',
                $project['title'] . ' · Comienza el ' . $project['startDate'] . ' y termina el ' . $project['endDate'] . '.', array_merge($project['members'], $this->teachers($project)));
            $this->advance($project);
            return $project['id'];
        });
    }

    public function updateProjectRubricSchedule(array $actor, string $projectId, string $rubricId, array $input, int $expectedVersion): string
    {
        if ($actor['role'] !== 'profesor') throw new RuleViolation('Solo el profesor de la rúbrica ajusta sus fechas.', 403);
        return Transaction::run($this->pdo, function() use($actor, $projectId, $rubricId, $input, $expectedVersion) {
            $project = $this->load($projectId);
            $rubric = $this->ownRubric($actor, $project, $rubricId);
            if ($project['status'] !== 'PENDIENTE_INICIO') throw new RuleViolation('Las fechas y entregables quedan bloqueados desde que el proyecto entra en ejecución.', 409);
            $this->version($project, $expectedVersion);
            $start = $this->date($input['startDate'] ?? null, 'inicio');
            $end = $this->date($input['endDate'] ?? null, 'fin');
            if ($end < $start) throw new RuleViolation('La fecha de fin debe ser igual o posterior al inicio.');
            $items = $input['deliverables'] ?? [];
            if (!is_array($items) || !array_is_list($items)) throw new RuleViolation('Los entregables deben enviarse como lista.');
            if (count($items) > self::MAX_DELIVERABLES) throw new RuleViolation('Registra como máximo ' . self::MAX_DELIVERABLES . ' entregables por rúbrica.');
            $known = array_column($rubric['deliverables'], 'id');
            $deliverables = [];
            foreach ($items as $item) {
                if (!is_array($item) || !is_string($item['name'] ?? null)) throw new RuleViolation('Cada entregable necesita nombre y fecha.');
                $name = trim($item['name']);
                if ($name === '' || $this->length($name) > 120) throw new RuleViolation('El nombre de cada entregable es obligatorio y admite hasta 120 caracteres.');
                $date = $this->date($item['date'] ?? null, 'entregable «' . $name . '»');
                if ($date < $start || $date > $end) throw new RuleViolation('El entregable «' . $name . '» debe estar entre el inicio y el fin de la rúbrica.');
                $id = $item['id'] ?? null;
                $id = is_string($id) && in_array($id, $known, true) && !isset($deliverables[$id]) ? $id : Id::new();
                $deliverables[$id] = ['id' => $id, 'name' => $name, 'date' => $date];
            }
            foreach ($rubric['deliverables'] as $known) {
                if ($known['files'] && !isset($deliverables[$known['id']])) throw new RuleViolation('No se puede quitar «' . $known['name'] . '» porque ya tiene archivos entregados.', 409);
            }
            $this->projects->bump($project);
            $this->projects->schedule($project['id'], $rubric['rubricId'], $start, $end, array_values($deliverables));
            $after = ['startDate' => $start, 'endDate' => $end, 'deliverables' => array_values($deliverables)];
            $this->projects->history($actor['id'], $project, 'Fechas y entregables actualizados', ['rubric' => $rubric['rubricId'],
                'before' => ['startDate' => $rubric['startDate'], 'endDate' => $rubric['endDate'], 'deliverables' => $rubric['deliverables']], 'after' => $after]);
            $others = array_diff($this->teachers($project), [$actor['id']]);
            $this->projects->notice($project, 'project-schedule:' . $project['id'] . ':' . $rubric['rubricId'] . ':' . $project['version'], 'Fechas del proyecto actualizadas',
                '«' . $rubric['title'] . '» · ' . $start . ' a ' . $end . ' · ' . count($deliverables) . ' entregable(s).', array_merge($project['members'], $others), $rubric['rubricId']);
            $this->advance($this->projects->get($project['id']));
            return $project['id'];
        });
    }

    /** El equipo entrega un archivo en un entregable: máximo 5 archivos y 20 MB en conjunto por entregable. */
    public function addDeliverableFile(array $actor, string $projectId, string $deliverableId, int $expectedVersion, array $file): string
    {
        if ($actor['role'] !== 'alumno') throw new RuleViolation('Solo los integrantes del equipo entregan archivos.', 403);
        return Transaction::run($this->pdo, function() use($actor, $projectId, $deliverableId, $expectedVersion, $file) {
            $project = $this->load($projectId);
            if (!in_array($actor['id'], $project['members'], true)) throw new RuleViolation('Solo los integrantes del equipo pueden entregar archivos.', 403);
            if (!$project['confirmed'] || !in_array($project['status'], ['EN_EJECUCION', 'EN_EVALUACION'], true)) throw new RuleViolation('Los archivos se entregan cuando el proyecto está en ejecución o evaluación.', 409);
            $this->version($project, $expectedVersion);
            [$rubric, $deliverable] = $this->deliverableOf($project, $this->id($deliverableId, 'entregable'));
            $name = $this->fileName($file['name'] ?? '');
            $content = $file['content'] ?? '';
            if (!is_string($content) || $content === '') throw new RuleViolation('El archivo está vacío.', 422);
            $size = strlen($content);
            if (count($deliverable['files']) >= self::MAX_FILES) throw new RuleViolation('Cada entregable admite como máximo ' . self::MAX_FILES . ' archivos.', 422);
            $used = array_sum(array_column($deliverable['files'], 'size'));
            if ($used + $size > self::MAX_BYTES) throw new RuleViolation('Los archivos de este entregable no pueden superar 20 MB en conjunto. Quedan ' . $this->megabytes(self::MAX_BYTES - $used) . ' MB.', 422);
            $this->projects->bump($project);
            $fileId = $this->projects->addFile($deliverable['id'], $name, $content, $actor['id']);
            $this->projects->history($actor['id'], $project, 'Archivo entregado', ['deliverable' => $deliverable['id'], 'file' => $name, 'size' => $size]);
            $this->projects->notice($project, 'project-file:' . $fileId, 'Archivo entregado', $deliverable['name'] . ' · ' . $name . ' (' . $this->megabytes($size) . ' MB)', [$rubric['teacherId']], $rubric['rubricId']);
            return $project['id'];
        });
    }

    /** Descarga: integrantes del equipo y profesores del proyecto. */
    public function deliverableFile(array $actor, string $fileId): array
    {
        $file = $this->projects->file($this->id($fileId, 'archivo'));
        $project = $this->projects->get($file['proyecto_id']);
        if (!in_array($actor['id'], $project['members'], true) && !in_array($actor['id'], $this->teachers($project), true)) throw new RuleViolation('No tienes acceso a este archivo.', 403);
        return $file;
    }

    private function deliverableOf(array $project, string $id): array
    {
        foreach ($project['rubrics'] as $rubric) {
            foreach ($rubric['deliverables'] as $deliverable) {
                if ($deliverable['id'] === $id) return [$rubric, $deliverable];
            }
        }
        throw new RuleViolation('El entregable no pertenece a este proyecto.', 404);
    }

    private function fileName(mixed $raw): string
    {
        $name = is_string($raw) ? trim(basename(str_replace('\\', '/', $raw))) : '';
        if ($name === '' || $this->length($name) > 255) throw new RuleViolation('Nombre de archivo inválido.', 422);
        return $name;
    }

    private function megabytes(int $bytes): string
    {
        return number_format($bytes / 1048576, 1, '.', '');
    }

    public function evaluateProjectRubric(array $actor, string $projectId, string $rubricId, int $expectedVersion): string
    {
        if ($actor['role'] !== 'profesor') throw new RuleViolation('Solo el profesor de la rúbrica la marca como evaluada.', 403);
        return Transaction::run($this->pdo, function() use($actor, $projectId, $rubricId, $expectedVersion) {
            $project = $this->load($projectId);
            $rubric = $this->ownRubric($actor, $project, $rubricId);
            if ($project['status'] !== 'EN_EVALUACION') throw new RuleViolation('La rúbrica se marca como evaluada solo cuando el proyecto está en evaluación.', 409);
            if ($rubric['evaluated']) throw new RuleViolation('Ya marcaste esta rúbrica como evaluada.', 409);
            $this->version($project, $expectedVersion);
            $this->projects->bump($project);
            $this->projects->evaluate($project['id'], $rubric['rubricId'], $actor['id']);
            $this->projects->history($actor['id'], $project, 'Rúbrica evaluada', ['rubric' => $rubric['rubricId']]);
            $this->projects->notice($project, 'project-evaluated:' . $project['id'] . ':' . $rubric['rubricId'], 'Rúbrica evaluada',
                '«' . $rubric['title'] . '» · ' . $project['title'], $project['members'], $rubric['rubricId']);
            $project = $this->projects->get($project['id']);
            if (array_filter($project['rubrics'], fn($r) => !$r['evaluated'])) return $project['id'];
            $this->projects->bump($project);
            $this->projects->status($project['id'], 'FINALIZADO');
            $this->projects->history('sistema', $project, 'FINALIZADO', ['before' => 'EN_EVALUACION', 'after' => 'FINALIZADO']);
            $this->projects->notice($project, 'project-finished:' . $project['id'], 'Proyecto finalizado',
                $project['title'] . ' · Todas las rúbricas fueron evaluadas.', array_merge($project['members'], $this->teachers($project)));
            return $project['id'];
        });
    }

    public function cancelProjectExceptionally(array $actor, string $projectId, string $reason, int $expectedVersion): string
    {
        if ($actor['role'] !== 'profesor') throw new RuleViolation('Solo un profesor participante puede cancelar el proyecto.', 403);
        return Transaction::run($this->pdo, function() use($actor, $projectId, $reason, $expectedVersion) {
            $project = $this->load($projectId);
            if (!in_array($actor['id'], $this->teachers($project), true)) throw new RuleViolation('Solo un profesor participante puede cancelar el proyecto.', 403);
            if (!in_array($project['status'], self::OPEN, true)) throw new RuleViolation('Un proyecto finalizado o cancelado no puede cancelarse.', 409);
            $reason = trim($reason);
            if ($reason === '') throw new RuleViolation('Escribe el motivo de la cancelación excepcional.');
            if ($this->length($reason) > 2000) throw new RuleViolation('El motivo admite hasta 2000 caracteres.');
            $this->version($project, $expectedVersion);
            $proposal = $this->proposals->get($project['proposalId'], true);
            $this->proposals->bump($proposal);
            $before = $project['status'];
            $this->projects->bump($project);
            $this->projects->cancel($project['id'], $actor['id'], $reason);
            $this->projects->history($actor['id'], $project, 'CANCELADO', ['before' => $before, 'reason' => $reason]);
            $this->projects->notice($project, 'project-cancel:' . $project['id'], 'Proyecto cancelado excepcionalmente',
                $project['title'] . ' · Motivo: ' . $reason . ' · Registrado por ' . $this->name($actor['id']) . '.',
                array_merge($project['members'], array_diff($this->teachers($project), [$actor['id']])));
            return $project['id'];
        });
    }

    /** Proyectos autorizados para el snapshot, con nombres y participantes derivados por matrícula. */
    public function snapshot(array $actor): array
    {
        $courses = array_column($this->academic->courses(), 'name', 'id');
        $list = [];
        foreach ($this->projects->visibleIds($actor) as $id) {
            $project = $this->projects->get($id);
            $enrolled = [];
            foreach ($project['members'] as $member) {
                try { $enrolled[$member] = $this->academic->student($member)['courseIds']; }
                catch (\RuntimeException) { $enrolled[$member] = []; }
            }
            $projectCourses = array_column($project['rubrics'], 'courseId');
            foreach ($project['rubrics'] as &$rubric) {
                $rubric['courseName'] = $courses[$rubric['courseId']] ?? $rubric['courseId'];
                $rubric['teacherName'] = $this->name($rubric['teacherId']);
                $rubric['assignedStudents'] = array_values(array_map(fn($m) => ['id' => $m, 'name' => $this->name($m)],
                    array_keys(array_filter($enrolled, fn($list) => in_array($rubric['courseId'], $list, true)))));
            }
            unset($rubric);
            $project['team'] = ['leader' => $project['leader'], 'members' => array_map(fn($m) => ['id' => $m, 'name' => $this->name($m), 'leader' => $m === $project['leader'],
                'courses' => array_values(array_map(fn($c) => ['id' => $c, 'name' => $courses[$c] ?? $c], array_intersect($enrolled[$m], $projectCourses)))], $project['members'])];
            $project['canceledByName'] = $project['canceledBy'] ? $this->name($project['canceledBy']) : null;
            $pending = !$project['confirmed'] && $project['status'] === 'PENDIENTE_INICIO';
            $project['confirmBlockers'] = $pending ? $this->blockers($this->proposals->get($project['proposalId'])) : [];
            $project['canConfirm'] = $pending && !$project['confirmBlockers'] && $actor['role'] === 'alumno' && $actor['id'] === $project['leader'];
            unset($project['leader'], $project['members']);
            $list[] = $project;
        }
        return $list;
    }
}
