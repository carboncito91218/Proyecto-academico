<?php
declare(strict_types=1);
namespace App\Models;
use PDO;
final class ProjectRepository
{
    public function __construct(private PDO $pdo) {}

    private function query(string $sql, array $parameters = []): \PDOStatement
    {
        $query = $this->pdo->prepare($sql);
        $query->execute($parameters);
        return $query;
    }

    private function moment(?string $value): ?string
    {
        return $value === null ? null : (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(DATE_ATOM);
    }

    public function get(string $id, bool $lock = false): array
    {
        $row = $this->query('SELECT p.*,e.codigo AS estado,pp.titulo,pp.descripcion,pp.equipo_id,q.lider_id FROM proyectos p JOIN estados_proyecto e ON e.id=p.estado_id JOIN propuestas pp ON pp.id=p.propuesta_id JOIN equipos q ON q.id=pp.equipo_id WHERE p.id=?' . ($lock ? ' FOR UPDATE OF p' : ''), [$id])->fetch();
        if (!$row) throw new RuleViolation('Proyecto inexistente.', 404);
        $rubrics = new RubricRepository($this->pdo);
        $project = [
            'id' => $row['id'], 'proposalId' => $row['propuesta_id'], 'title' => $row['titulo'] ?? '', 'description' => $row['descripcion'] ?? '',
            'status' => $row['estado'], 'confirmed' => $row['confirmado_at'] !== null, 'confirmedAt' => $this->moment($row['confirmado_at']),
            'confirmedBy' => $row['confirmado_por'], 'version' => (int)$row['version'],
            'cancelReason' => $row['cancelado_motivo'], 'canceledBy' => $row['cancelado_por'], 'canceledAt' => $this->moment($row['cancelado_at']),
            'leader' => $row['lider_id'],
            'members' => $this->query('SELECT alumno_id FROM equipo_integrantes WHERE equipo_id=? ORDER BY alumno_id', [$row['equipo_id']])->fetchAll(PDO::FETCH_COLUMN),
            'rubrics' => [], 'startDate' => null, 'endDate' => null,
        ];
        foreach ($this->query('SELECT x.*,r.titulo,r.curso_id,r.profesor_id FROM proyecto_rubrica x JOIN rubricas r ON r.id=x.rubrica_id WHERE x.proyecto_id=? ORDER BY r.titulo,r.id', [$id])->fetchAll() as $link) {
            $project['rubrics'][] = [
                'rubricId' => $link['rubrica_id'], 'title' => $link['titulo'], 'courseId' => $link['curso_id'], 'teacherId' => $link['profesor_id'],
                'startDate' => $link['inicio'], 'endDate' => $link['fin'], 'evaluated' => (bool)$link['evaluada'],
                'evaluatedAt' => $this->moment($link['evaluada_at']), 'evaluatedBy' => $link['evaluada_por'],
                'criteria' => $rubrics->get($link['rubrica_id'])['criteria'] ?? [],
                'deliverables' => array_map(fn($d) => $d + ['files' => $this->files($d['id'])], $this->query('SELECT id,nombre AS name,fecha AS date FROM entregables WHERE proyecto_id=? AND rubrica_id=? ORDER BY fecha,nombre,id', [$id, $link['rubrica_id']])->fetchAll()),
            ];
        }
        $starts = array_filter(array_column($project['rubrics'], 'startDate'));
        $ends = array_filter(array_column($project['rubrics'], 'endDate'));
        $project['startDate'] = $starts ? min($starts) : null;
        $project['endDate'] = $ends ? max($ends) : null;
        return $project;
    }

    public function idForProposal(string $proposal): ?string
    {
        return $this->query('SELECT id FROM proyectos WHERE propuesta_id=?', [$proposal])->fetchColumn() ?: null;
    }

    public function visibleIds(array $actor): array
    {
        if ($actor['role'] === 'profesor') {
            return $this->query('SELECT DISTINCT x.proyecto_id FROM proyecto_rubrica x JOIN rubricas r ON r.id=x.rubrica_id WHERE r.profesor_id=? ORDER BY x.proyecto_id', [$actor['id']])->fetchAll(PDO::FETCH_COLUMN);
        }
        return $this->query('SELECT p.id FROM proyectos p JOIN propuestas pp ON pp.id=p.propuesta_id JOIN equipo_integrantes i ON i.equipo_id=pp.equipo_id WHERE i.alumno_id=? ORDER BY p.id', [$actor['id']])->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Proyectos confirmados que todavía pueden avanzar por fecha. */
    public function advancingIds(): array
    {
        return $this->query("SELECT p.id FROM proyectos p JOIN estados_proyecto e ON e.id=p.estado_id WHERE p.confirmado_at IS NOT NULL AND e.codigo IN ('PENDIENTE_INICIO','EN_EJECUCION') ORDER BY p.id")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Antes de confirmar: incorpora una rúbrica aprobada con sus fechas y sus entregables previstos sin pisar ajustes previos. */
    public function materialize(string $project, string $proposal, array $link): void
    {
        $inserted = $this->query('INSERT INTO proyecto_rubrica(proyecto_id,propuesta_id,rubrica_id,inicio,fin) VALUES (?,?,?,?,?) ON CONFLICT DO NOTHING RETURNING rubrica_id', [$project, $proposal, $link['rubric'], $link['start'], $link['end']])->fetchColumn();
        if (!$inserted) return;
        foreach ($link['deliverables'] as $item) {
            $this->query('INSERT INTO entregables(id,proyecto_id,rubrica_id,nombre,fecha) VALUES (?,?,?,?,?) ON CONFLICT(id) DO NOTHING', [$item['id'], $project, $link['rubric'], $item['name'], $item['date']]);
        }
    }

    /**
     * Una nueva aprobación del mismo profesor antes de confirmar redefine las fechas y los entregables de su aprobación.
     * Los entregables añadidos después desde el seguimiento se conservan. No se quita un entregable que ya tiene archivos.
     */
    public function syncApproval(string $project, array $link, array $previousIds): void
    {
        // Una primera aprobación posterior al nacimiento se incorpora en recalculate().
        if (!$this->query('SELECT 1 FROM proyecto_rubrica WHERE proyecto_id=? AND rubrica_id=?', [$project, $link['rubric']])->fetchColumn()) return;
        $ids = array_column($link['deliverables'], 'id');
        $dropped = array_values(array_diff($previousIds, $ids));
        if ($dropped && $this->query('SELECT 1 FROM entregable_archivos WHERE entregable_id = ANY(?::uuid[]) LIMIT 1', ['{' . implode(',', $dropped) . '}'])->fetchColumn()) {
            throw new RuleViolation('No se puede quitar un entregable que ya tiene archivos entregados.', 409);
        }
        if ($dropped) $this->query('DELETE FROM entregables WHERE proyecto_id=? AND id = ANY(?::uuid[])', [$project, '{' . implode(',', $dropped) . '}']);
        $outside = $this->query('SELECT count(*) FROM entregables WHERE proyecto_id=? AND rubrica_id=? AND NOT (id = ANY(?::uuid[])) AND (fecha<? OR fecha>?)', [$project, $link['rubric'], '{' . implode(',', $ids) . '}', $link['start'], $link['end']])->fetchColumn();
        if ($outside) throw new RuleViolation('Las nuevas fechas deben incluir los entregables ya programados en el proyecto.', 409);
        $this->query('UPDATE proyecto_rubrica SET inicio=?,fin=? WHERE proyecto_id=? AND rubrica_id=?', [$link['start'], $link['end'], $project, $link['rubric']]);
        foreach ($link['deliverables'] as $item) {
            $this->query('INSERT INTO entregables(id,proyecto_id,rubrica_id,nombre,fecha) VALUES (?,?,?,?,?) ON CONFLICT(id) DO UPDATE SET nombre=EXCLUDED.nombre,fecha=EXCLUDED.fecha', [$item['id'], $project, $link['rubric'], $item['name'], $item['date']]);
        }
    }

    public function remove(string $project, string $rubric): void
    {
        $this->query('DELETE FROM entregables WHERE proyecto_id=? AND rubrica_id=?', [$project, $rubric]);
        $this->query('DELETE FROM proyecto_rubrica WHERE proyecto_id=? AND rubrica_id=?', [$project, $rubric]);
    }

    public function bump(array &$project): void
    {
        $project['version']++;
        $this->query('UPDATE proyectos SET version=? WHERE id=?', [$project['version'], $project['id']]);
    }

    public function status(string $id, string $code): void
    {
        $this->query('UPDATE proyectos SET estado_id=(SELECT id FROM estados_proyecto WHERE codigo=?) WHERE id=?', [$code, $id]);
    }

    public function confirm(string $id, string $actor): void
    {
        $this->query('UPDATE proyectos SET confirmado_at=now(),confirmado_por=? WHERE id=?', [$actor, $id]);
    }

    public function cancel(string $id, string $actor, string $reason): void
    {
        $this->query("UPDATE proyectos SET estado_id=(SELECT id FROM estados_proyecto WHERE codigo='CANCELADO'),cancelado_at=now(),cancelado_por=?,cancelado_motivo=? WHERE id=?", [$actor, $reason, $id]);
    }

    // Conserva los entregables existentes (y sus archivos). El servicio impide quitar los que tienen archivos.
    public function schedule(string $project, string $rubric, string $start, string $end, array $deliverables): void
    {
        $this->query('UPDATE proyecto_rubrica SET inicio=?,fin=? WHERE proyecto_id=? AND rubrica_id=?', [$start, $end, $project, $rubric]);
        $keep = '{' . implode(',', array_column($deliverables, 'id')) . '}';
        $this->query('DELETE FROM entregables WHERE proyecto_id=? AND rubrica_id=? AND NOT (id = ANY(?::uuid[]))', [$project, $rubric, $keep]);
        foreach ($deliverables as $item) {
            $this->query('INSERT INTO entregables(id,proyecto_id,rubrica_id,nombre,fecha) VALUES (?,?,?,?,?) ON CONFLICT(id) DO UPDATE SET nombre=EXCLUDED.nombre,fecha=EXCLUDED.fecha', [$item['id'], $project, $rubric, $item['name'], $item['date']]);
        }
    }

    private function files(string $deliverable): array
    {
        $rows = $this->query('SELECT id,nombre,tamano,subido_por,subido_at FROM entregable_archivos WHERE entregable_id=? ORDER BY subido_at,id', [$deliverable])->fetchAll();
        return array_map(fn($f) => ['id' => $f['id'], 'name' => $f['nombre'], 'size' => (int)$f['tamano'], 'uploadedBy' => $f['subido_por'], 'uploadedAt' => $this->moment($f['subido_at'])], $rows);
    }

    public function addFile(string $deliverable, string $name, string $content, string $author): string
    {
        $id = Id::new();
        $query = $this->pdo->prepare('INSERT INTO entregable_archivos(id,entregable_id,nombre,tamano,contenido,subido_por) VALUES (?,?,?,?,?,?)');
        $query->bindValue(1, $id);
        $query->bindValue(2, $deliverable);
        $query->bindValue(3, $name);
        $query->bindValue(4, strlen($content), PDO::PARAM_INT);
        $query->bindValue(5, $content, PDO::PARAM_LOB);
        $query->bindValue(6, $author);
        $query->execute();
        return $id;
    }

    public function file(string $id): array
    {
        $row = $this->query('SELECT f.nombre,f.contenido,e.proyecto_id,e.rubrica_id FROM entregable_archivos f JOIN entregables e ON e.id=f.entregable_id WHERE f.id=?', [$id])->fetch();
        if (!$row) throw new RuleViolation('Archivo inexistente.', 404);
        // PDO entrega el bytea como flujo; se lee completo (máximo 20 MB por entregable).
        $row['contenido'] = is_resource($row['contenido']) ? stream_get_contents($row['contenido']) : $row['contenido'];
        return $row;
    }

    public function evaluate(string $project, string $rubric, string $actor): void
    {
        $this->query('UPDATE proyecto_rubrica SET evaluada=true,evaluada_at=now(),evaluada_por=? WHERE proyecto_id=? AND rubrica_id=?', [$actor, $project, $rubric]);
    }

    public function history(string $actor, array $project, string $action, array $data): void
    {
        $this->query("INSERT INTO historial(id,entidad,entidad_id,autor_id,version,accion,datos) VALUES (?,'proyecto',?,?,?,?,?)",
            [Id::new(), $project['id'], $actor, $project['version'], $action, json_encode($data, JSON_THROW_ON_ERROR)]);
    }

    public function notice(array $project, string $key, string $title, string $detail, array $recipients, ?string $rubric = null): void
    {
        $id = Id::new();
        $reference = json_encode(['pid' => $project['proposalId'], 'rid' => $rubric, 'project' => $project['id']], JSON_THROW_ON_ERROR);
        $insert = $this->query("INSERT INTO notificaciones(id,clave_deduplicacion,origen,referencia,titulo,detalle) VALUES (?,?,'INTERACCION',?,?,?) ON CONFLICT(clave_deduplicacion) DO NOTHING RETURNING id",
            [$id, $key, $reference, $title, $detail]);
        if (!$insert->fetchColumn()) return;
        foreach (array_unique($recipients) as $recipient) $this->query('INSERT INTO notificacion_destinatarios(notificacion_id,usuario_id) VALUES (?,?)', [$id, $recipient]);
    }
}
