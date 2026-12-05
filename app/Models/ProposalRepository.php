<?php
declare(strict_types = 1);
namespace App\Models;
use PDO;
final class ProposalRepository
{
    public function __construct(private PDO $pdo) {}

    public function query(string $sql, array $parameters = []): \PDOStatement
    {
        $query = $this->pdo->prepare($sql);
        $query->execute($parameters);
        return $query;
    }

    public function get(string $id, bool $lock = false): array
    {
        $row = $this->query('SELECT p.*,ep.codigo AS estado,e.lider_id FROM propuestas p JOIN estados_propuesta ep ON ep.id=p.estado_id JOIN equipos e ON e.id=p.equipo_id WHERE p.id=?' . ($lock ? ' FOR UPDATE OF p' : ''), [$id])->fetch();
        if (!$row) throw new RuleViolation('Propuesta inexistente.', 404);
        $project = $this->query('SELECT p.*,ep.codigo AS estado FROM proyectos p JOIN estados_proyecto ep ON ep.id=p.estado_id WHERE p.propuesta_id=?', [$id])->fetch();
        $proposal = [
            'id' => $row['id'], 'teamId' => $row['equipo_id'], 'leader' => $row['lider_id'], 
            'title' => $row['titulo'] ?? '', 'description' => $row['descripcion'] ?? '', 
            'status' => $row['estado'], 'draft' => $row['estado'] === 'BORRADOR', 
            'sent' => $row['enviada_at'] ? (new \DateTimeImmutable($row['enviada_at']))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d') : null, 
            'version' => (int)$row['version'], 'contentVersion' => (int)$row['version_contenido'], 
            'born' => (bool)$project, 'projectId' => $project['id'] ?? null, 
            'projectStatus' => $project['estado'] ?? 'PENDIENTE_INICIO', 
            'confirmed' => $project['confirmado_at'] ?? null, 
            'members' => $this->query('SELECT alumno_id FROM equipo_integrantes WHERE equipo_id=? ORDER BY alumno_id', [$row['equipo_id']])->fetchAll(PDO::FETCH_COLUMN), 
            'relations' => [], 'deliverables' => [], 
        ];
        foreach ($this->query('SELECT pr.*,d.codigo AS decision FROM propuesta_rubrica pr JOIN decisiones_rubrica d ON d.id=pr.decision_id WHERE pr.propuesta_id=? ORDER BY pr.id', [$id])->fetchAll() as $link) {
            $relation = [
                'id' => $link['id'], 'rubric' => $link['rubrica_id'], 'decision' => $link['decision'], 
                'feedback' => $link['feedback'] ?? '', 'observations' => (int)$link['observaciones'], 
                'expiryReason' => $link['motivo_caducidad'], 'start' => $link['inicio'], 'end' => $link['fin'], 
                'deliverables' => array_map(fn($d) => ['id' => $d['id'], 'name' => $d['nombre'], 'date' => $d['fecha']],
                    $this->query('SELECT id,nombre,fecha FROM propuesta_entregables WHERE vinculo_id=? ORDER BY orden', [$link['id']])->fetchAll()), 
                'withdrawn' => $link['retirada_at'] !== null, 'reviewedVersion' => $link['version_revisada'] === null ? null : (int)$link['version_revisada'], 
                'evidence' => [], 'verification' => [], 'history' => [], 
            ];
            foreach ($this->query('SELECT * FROM verificaciones_criterio WHERE vinculo_id=?', [$link['id']])->fetchAll() as $evidence) {
                $relation['evidence'][$evidence['criterio_id']] = $evidence['sustento'] ?? '';
                $relation['verification'][$evidence['criterio_id']] = $evidence['resultado'] ?? '';
            }
            foreach ($this->query("SELECT * FROM historial WHERE entidad='propuesta_rubrica' AND entidad_id=? ORDER BY fecha,version,id", [$link['id']])->fetchAll() as $history) {
                $data = json_decode($history['datos'], true, 512, JSON_THROW_ON_ERROR);
                $relation['history'][] = ['label' => $history['accion'], 'date' => (new \DateTimeImmutable($history['fecha']))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d'), 'note' => $data['note'] ?? '', 
                    'author' => $history['autor_id'], 'version' => (int)$history['version']];
            }
            $proposal['relations'][] = $relation;
            foreach ($relation['deliverables'] as $deliverable) $proposal['deliverables'][] = [
                'id' => $deliverable['id'], 'rubric' => $link['rubrica_id'], 'title' => $deliverable['name'], 'date' => $deliverable['date'], 
            ];
        }
        return $proposal;
    }

    public function visible(array $actor): array
    {
        if ($actor['role'] === 'profesor') {
            $ids = $this->query("SELECT DISTINCT p.id FROM propuestas p JOIN propuesta_rubrica pr ON pr.propuesta_id=p.id JOIN rubricas r ON r.id=pr.rubrica_id WHERE p.enviada_at IS NOT NULL AND r.profesor_id=? ORDER BY p.id", [$actor['id']]);
        } else {
            $ids = $this->query('SELECT p.id FROM propuestas p JOIN equipo_integrantes i ON i.equipo_id=p.equipo_id WHERE i.alumno_id=? ORDER BY p.id', [$actor['id']]);
        }
        return array_map(fn($id) => $this->get($id), $ids->fetchAll(PDO::FETCH_COLUMN));
    }

    public function members(string $team, array $members): void
    {
        $this->query('DELETE FROM equipo_integrantes WHERE equipo_id=?', [$team]);
        foreach ($members as $id) $this->query('INSERT INTO equipo_integrantes(equipo_id,alumno_id) VALUES (?,?)', [$team, $id]);
    }

    public function create(string $id, string $team, string $leader): void
    {
        $this->query('INSERT INTO equipos(id,lider_id) VALUES (?,?)', [$team, $leader]);
        $this->query("INSERT INTO propuestas(id,equipo_id,estado_id) VALUES (?,?,(SELECT id FROM estados_propuesta WHERE codigo='BORRADOR'))", [$id, $team]);
    }

    public function saveContent(array $proposal, bool $send): void
    {
        $this->query("UPDATE propuestas SET titulo=?,descripcion=?,version=?,version_contenido=?,enviada_at=CASE WHEN ? THEN coalesce(enviada_at,now()) ELSE enviada_at END,estado_id=CASE WHEN ? AND estado_id=(SELECT id FROM estados_propuesta WHERE codigo='BORRADOR') THEN (SELECT id FROM estados_propuesta WHERE codigo='ENVIADA') ELSE estado_id END WHERE id=?", 
            [$proposal['title'], $proposal['description'], $proposal['version'], $proposal['contentVersion'], $send ? 'true' : 'false', $send ? 'true' : 'false', $proposal['id']]);
        $this->members($proposal['teamId'], $proposal['members']);
    }

    public function addLink(string $proposal, string $rubric): string
    {
        $id = Id::new();
        $this->query("INSERT INTO propuesta_rubrica(id,propuesta_id,rubrica_id,decision_id) VALUES (?,?,?,(SELECT id FROM decisiones_rubrica WHERE codigo='PENDIENTE'))", [$id, $proposal, $rubric]);
        return $id;
    }

    public function removeDraftLink(string $id): void
    {
        $this->query('DELETE FROM verificaciones_criterio WHERE vinculo_id=?', [$id]);
        $this->query('DELETE FROM propuesta_rubrica WHERE id=?', [$id]);
    }

    public function evidence(array $link, string $criterion, string $text, bool $clear): void
    {
        $this->query('INSERT INTO verificaciones_criterio(vinculo_id,rubrica_id,criterio_id,sustento) VALUES (?,?,?,?) ON CONFLICT(vinculo_id,criterio_id) DO UPDATE SET sustento=EXCLUDED.sustento,resultado=CASE WHEN ? THEN NULL ELSE verificaciones_criterio.resultado END',
            [$link['id'], $link['rubric'], $criterion, $text, $clear ? 'true' : 'false']);
    }

    public function verify(string $link, string $criterion, ?string $result): void
    {
        $this->query('UPDATE verificaciones_criterio SET resultado=? WHERE vinculo_id=? AND criterio_id=?', [$result, $link, $criterion]);
    }

    public function updateLink(array $link): void
    {
        $this->query('UPDATE propuesta_rubrica SET decision_id=(SELECT id FROM decisiones_rubrica WHERE codigo=?),feedback=?,observaciones=?,motivo_caducidad=?,inicio=?,fin=?,version_revisada=?,decidida_at=now() WHERE id=?', 
            [$link['decision'], $link['feedback'], $link['observations'], $link['expiryReason'], $link['start'], $link['end'], $link['reviewedVersion'], $link['id']]);
    }

    /** Reemplaza los entregables definidos al aprobar este vínculo (lista vacía si no está aprobado). */
    public function deliverables(string $link, array $items): void
    {
        $this->query('DELETE FROM propuesta_entregables WHERE vinculo_id=?', [$link]);
        foreach (array_values($items) as $order => $item) {
            $this->query('INSERT INTO propuesta_entregables(id,vinculo_id,nombre,fecha,orden) VALUES (?,?,?,?,?)', [$item['id'], $link, $item['name'], $item['date'], $order]);
        }
    }

    public function withdraw(string $id): void
    {
        $this->query('UPDATE propuesta_rubrica SET retirada_at=now() WHERE id=?', [$id]);
    }

    public function bump(array &$proposal): void
    {
        $proposal['version']++;
        $this->query('UPDATE propuestas SET version=? WHERE id=?', [$proposal['version'], $proposal['id']]);
    }

    public function recalculate(string $id): void
    {
        $proposal = $this->get($id);
        if ($proposal['draft']) return;
        // Blindaje del paso 4: un proyecto confirmado o cerrado ya no se recalcula desde la propuesta.
        if ($proposal['born'] && ($proposal['confirmed'] || $proposal['projectStatus'] !== 'PENDIENTE_INICIO')) return;
        $active = array_filter($proposal['relations'], fn($r) => !$r['withdrawn']);
        $approved = array_filter($active, fn($r) => $r['decision'] === 'APROBADA');
        $terminal = array_filter($active, fn($r) => in_array($r['decision'], ['RECHAZADA', 'CADUCADA'], true));
        $answered = array_filter($active, fn($r) => $r['decision'] !== 'PENDIENTE' || array_filter($r['history'], fn($h) => in_array($h['label'], ['Corrección reenviada', 'OBSERVADA', 'APROBADA', 'RECHAZADA', 'CADUCADA'], true)));
        $state = $answered ? 'EN_REVISION' : 'ENVIADA';
        if (count($active) - count($terminal) < 2) $state = 'RECHAZADA';
        if (count($approved) >= 2) $state = 'APROBADA';
        $this->query('UPDATE propuestas SET estado_id=(SELECT id FROM estados_propuesta WHERE codigo=?) WHERE id=?', [$state, $id]);
        if (count($approved) < 2) return;
        $this->query("INSERT INTO proyectos(id,propuesta_id,estado_id) VALUES (?,?,(SELECT id FROM estados_proyecto WHERE codigo='PENDIENTE_INICIO')) ON CONFLICT(propuesta_id) DO NOTHING", [Id::new(), $id]);
        $projects = new ProjectRepository($this->pdo);
        $project = $projects->idForProposal($id);
        // Solo participan las rúbricas aprobadas. Los ajustes de fechas y entregables ya hechos se conservan.
        foreach ($proposal['relations'] as $link) {
            if (!$link['withdrawn'] && $link['decision'] === 'APROBADA') $projects->materialize($project, $id, $link);
            else $projects->remove($project, $link['rubric']);
        }
    }

    public function expiredIds(): array
    {
        return $this->query("SELECT DISTINCT p.id FROM propuestas p JOIN propuesta_rubrica pr ON pr.propuesta_id=p.id JOIN decisiones_rubrica d ON d.id=pr.decision_id WHERE p.enviada_at IS NOT NULL AND pr.retirada_at IS NULL AND d.codigo IN ('PENDIENTE','OBSERVADA') ORDER BY p.id")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function readAlerts(string $user, array $ids): void
    {
        foreach ($ids as $id) {
            if (str_starts_with($id, 'cal:')) $this->readCalendarReminder($user, $id);
            else $this->query('UPDATE notificacion_destinatarios SET leida_at=coalesce(leida_at,now()) WHERE usuario_id=? AND notificacion_id=?', [$user, $id]);
        }
    }

    // Un recordatorio del calendario se guarda una sola vez (por su clave) y se marca leído para cada usuario que lo lee.
    private function readCalendarReminder(string $user, string $key): void
    {
        $this->query("INSERT INTO notificaciones(id,clave_deduplicacion,origen,referencia,titulo,detalle) VALUES (?,?,'CALENDARIO',?,'Próximo vencimiento',?) ON CONFLICT(clave_deduplicacion) DO NOTHING",
            [Id::new(), $key, $key, $key]);
        $id = $this->query('SELECT id FROM notificaciones WHERE clave_deduplicacion=?', [$key])->fetchColumn();
        $this->query('INSERT INTO notificacion_destinatarios(notificacion_id,usuario_id,leida_at) VALUES (?,?,now()) ON CONFLICT(notificacion_id,usuario_id) DO UPDATE SET leida_at=coalesce(notificacion_destinatarios.leida_at,now())',
            [$id, $user]);
    }

    public function history(array $actor, array $proposal, string $entity, string $id, string $action, array $data): void
    {
        $this->query('INSERT INTO historial(id,entidad,entidad_id,autor_id,version,accion,datos) VALUES (?,?,?,?,?,?,?)', 
            [Id::new(), $entity, $id, $actor['id'], $proposal['version'], $action, json_encode($data, JSON_THROW_ON_ERROR)]);
    }

    public function notice(array $proposal, array $link, string $event, string $title, array $recipients): void
    {
        $key = $event . ':' . $link['id'] . ':' . $proposal['version'];
        if ($event === 'expiry') $key = $event . ':' . $link['id'];
        $id = Id::new();
        $insert = $this->query("INSERT INTO notificaciones(id,clave_deduplicacion,origen,referencia,titulo,detalle) VALUES (?,?,'INTERACCION',?,?,?) ON CONFLICT(clave_deduplicacion) DO NOTHING RETURNING id", 
            [$id, $key, json_encode(['pid' => $proposal['id'], 'rid' => $link['rubric']]), $title, $proposal['title']]);
        if (!$insert->fetchColumn()) return;
        foreach (array_unique($recipients) as $recipient) $this->query('INSERT INTO notificacion_destinatarios(notificacion_id,usuario_id) VALUES (?,?)', [$id, $recipient]);
    }

    public function alerts(string $user): array
    {
        $alerts = [];
        $read = [];
        foreach ($this->query('SELECT n.*,d.leida_at FROM notificaciones n JOIN notificacion_destinatarios d ON d.notificacion_id=n.id WHERE d.usuario_id=? ORDER BY n.creada_at,n.id', [$user])->fetchAll() as $row) {
            // Los recordatorios del calendario los calcula la interfaz; aquí solo se informa cuáles ya se leyeron.
            if ($row['origen'] === 'CALENDARIO') {
                if ($row['leida_at'] !== null) $read[] = $row['clave_deduplicacion'];
                continue;
            }
            $reference = json_decode($row['referencia'], true);
            if (!is_array($reference)) continue;
            $alerts[] = ['key' => $row['id'], 'pid' => $reference['pid'], 'rid' => $reference['rid'], 'project' => $reference['project'] ?? null, 'title' => $row['titulo'], 'detail' => $row['detalle'], 'to' => [$user]];
            if ($row['leida_at'] !== null) $read[] = $row['id'];
        }
        return ['activity' => $alerts, 'readAlerts' => [$user => $read]];
    }
}
