<?php
declare(strict_types=1);
namespace App\Models;
use PDO;
use App\Models\Id;
final class RubricRepository
{
    private const SELECT = "SELECT r.*,
        coalesce((SELECT jsonb_agg(jsonb_build_object('id',c.id,'name',c.nombre,'description',c.descripcion,'maxScore',c.puntaje_maximo::text,'order',c.orden) ORDER BY c.orden)
            FROM criterios c WHERE c.rubrica_id=r.id),'[]'::jsonb) AS criteria,
        EXISTS(SELECT 1 FROM propuesta_rubrica pr JOIN propuestas p ON p.id=pr.propuesta_id JOIN estados_propuesta ep ON ep.id=p.estado_id
            WHERE pr.rubrica_id=r.id AND (p.enviada_at IS NOT NULL OR ep.codigo <> 'BORRADOR')) AS received
        FROM rubricas r";

    public function __construct(private PDO $pdo) {}

    public function list(array $actor, string $today, string $expiry, ?string $course = null): array
    {
        $params = [];
        if ($actor['role'] === 'profesor') {
            $where = 'r.profesor_id = ?';
            $params[] = $actor['id'];
        } else {
            $where = 'r.plazo_recepcion >= ? AND CAST(? AS date) < CAST(? AS date)';
            $params = [$today, $today, $expiry];
        }
        if ($course !== null) {
            $where .= ' AND r.curso_id = ?';
            $params[] = $course;
        }
        $q = $this->pdo->prepare(self::SELECT . ' WHERE ' . $where . ' ORDER BY r.titulo, r.id');
        $q->execute($params);
        return array_map($this->normalize(...), $q->fetchAll());
    }

    public function get(string $id, bool $lock = false): ?array
    {
        if ($lock) {
            // Consulta separada para leer vínculos con un snapshot posterior a cualquier espera por el bloqueo.
            $q = $this->pdo->prepare('SELECT id FROM rubricas WHERE id=? FOR UPDATE');
            $q->execute([$id]);
        }
        $q = $this->pdo->prepare(self::SELECT . ' WHERE r.id = ?');
        $q->execute([$id]);
        $row = $q->fetch();
        return $row ? $this->normalize($row) : null;
    }

    private function normalize(array $row): array
    {
        $criteria = json_decode($row['criteria'],true,512,JSON_THROW_ON_ERROR);
        return [
            'id' => $row['id'], 'teacher' => $row['profesor_id'], 'course' => $row['curso_id'],
            'title' => $row['titulo'], 'description' => $row['descripcion'], 'deadline' => $row['plazo_recepcion'],
            'criteria' => $criteria,
            'received' => (bool)$row['received'], 'version' => (int)$row['version'],
        ];
    }

    public function save(array $rubric, bool $create): void
    {
        if ($create) {
            $q = $this->pdo->prepare('INSERT INTO rubricas(id,profesor_id,curso_id,titulo,descripcion,plazo_recepcion,version) VALUES (?,?,?,?,?,?,?)');
            $q->execute([$rubric['id'],$rubric['teacher'],$rubric['course'],$rubric['title'],$rubric['description'],$rubric['deadline'],$rubric['version']]);
        } else {
            $q = $this->pdo->prepare('UPDATE rubricas SET curso_id=?,titulo=?,descripcion=?,plazo_recepcion=?,version=? WHERE id=?');
            $q->execute([$rubric['course'],$rubric['title'],$rubric['description'],$rubric['deadline'],$rubric['version'],$rubric['id']]);
        }
        if (!$create) $this->archiveRemovedCriteria($rubric);
        // Reordenar conserva IDs y evita colisiones temporales de UNIQUE(rubrica_id,orden).
        $q = $this->pdo->prepare('UPDATE criterios SET orden=orden+(SELECT coalesce(max(orden),0)+1 FROM criterios WHERE rubrica_id=?) WHERE rubrica_id=?');
        $q->execute([$rubric['id'],$rubric['id']]);
        $q = $this->pdo->prepare('DELETE FROM criterios WHERE rubrica_id=? AND id NOT IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb))::uuid)');
        $q->execute([$rubric['id'],json_encode(array_column($rubric['criteria'],'id'))]);
        $q = $this->pdo->prepare('INSERT INTO criterios(id,rubrica_id,nombre,descripcion,puntaje_maximo,orden) VALUES (?,?,?,?,?,?) ON CONFLICT(id) DO UPDATE SET nombre=EXCLUDED.nombre,descripcion=EXCLUDED.descripcion,puntaje_maximo=EXCLUDED.puntaje_maximo,orden=EXCLUDED.orden');
        foreach ($rubric['criteria'] as $order => $criterion) {
            $q->execute([$criterion['id'],$rubric['id'],$criterion['name'],$criterion['description'],$criterion['maxScore'],$order]);
        }
    }

    private function archiveRemovedCriteria(array $rubric): void
    {
        $kept = json_encode(array_column($rubric['criteria'],'id'),JSON_THROW_ON_ERROR);
        $q = $this->pdo->prepare('SELECT v.*,pr.propuesta_id,to_jsonb(c) AS criterio FROM verificaciones_criterio v JOIN criterios c ON c.id=v.criterio_id JOIN propuesta_rubrica pr ON pr.id=v.vinculo_id WHERE v.rubrica_id=? AND v.criterio_id NOT IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb))::uuid) ORDER BY pr.propuesta_id,c.orden');
        $q->execute([$rubric['id'],$kept]);
        $affected = [];
        foreach ($q->fetchAll() as $row) {
            $row['criterio'] = json_decode($row['criterio'],true,512,JSON_THROW_ON_ERROR);
            $affected[$row['propuesta_id']][] = $row;
        }
        foreach ($affected as $id => $rows) {
            $q = $this->pdo->prepare("UPDATE propuestas SET version=version+1 WHERE id=? AND enviada_at IS NULL AND estado_id=(SELECT id FROM estados_propuesta WHERE codigo='BORRADOR') RETURNING version");
            $q->execute([$id]);
            $version = $q->fetchColumn();
            if ($version === false) throw new RuleViolation('Los criterios recibieron propuestas enviadas y no se pueden retirar.',409);
            $q = $this->pdo->prepare("INSERT INTO historial(id,entidad,entidad_id,autor_id,version,accion,datos) VALUES (?,'propuesta',?,?,?,'CRITERIOS_RETIRADOS',?)");
            $q->execute([Id::new(),$id,$rubric['teacher'],$version,json_encode(['rubrica'=>$rubric['id'],'verificaciones'=>$rows],JSON_THROW_ON_ERROR)]);
        }
        $q = $this->pdo->prepare('DELETE FROM verificaciones_criterio WHERE rubrica_id=? AND criterio_id NOT IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb))::uuid)');
        $q->execute([$rubric['id'],$kept]);
    }

    public function detachDrafts(array $rubric, array $actor): void
    {
        $q = $this->pdo->prepare('SELECT p.*,ep.codigo AS estado FROM propuestas p JOIN estados_propuesta ep ON ep.id=p.estado_id JOIN propuesta_rubrica pr ON pr.propuesta_id=p.id WHERE pr.rubrica_id=? ORDER BY p.id FOR UPDATE OF p,pr');
        $q->execute([$rubric['id']]);
        foreach ($q->fetchAll() as $proposal) {
            if ($proposal['enviada_at'] !== null || $proposal['estado'] !== 'BORRADOR') {
                throw new \App\Models\RuleViolation('La rúbrica recibió una propuesta enviada y no puede eliminarse.',409);
            }
            $link = $this->pdo->prepare('SELECT pr.*,d.codigo AS decision FROM propuesta_rubrica pr JOIN decisiones_rubrica d ON d.id=pr.decision_id WHERE propuesta_id=? AND rubrica_id=?');
            $link->execute([$proposal['id'],$rubric['id']]);
            $relation = $link->fetch();
            $evidence = $this->pdo->prepare('SELECT * FROM verificaciones_criterio WHERE vinculo_id=?');
            $evidence->execute([$relation['id']]);
            $history = $this->pdo->prepare("INSERT INTO historial(id,entidad,entidad_id,autor_id,version,accion,datos) VALUES (?,'propuesta',?,?,?,'RUBRICA_ELIMINADA',?)");
            $history->execute([Id::new(),$proposal['id'],$actor['id'],(int)$proposal['version']+1,
                json_encode(['before'=>$proposal,'rubrica'=>$rubric,'vinculo'=>$relation,'verificaciones'=>$evidence->fetchAll()],JSON_THROW_ON_ERROR)]);
            $remove = $this->pdo->prepare('DELETE FROM verificaciones_criterio WHERE vinculo_id=?');
            $remove->execute([$relation['id']]);
            $remove = $this->pdo->prepare('DELETE FROM propuesta_rubrica WHERE id=?');
            $remove->execute([$relation['id']]);
            $update = $this->pdo->prepare('UPDATE propuestas SET version=version+1 WHERE id=?');
            $update->execute([$proposal['id']]);
        }
    }

    public function delete(string $id): void
    {
        $q = $this->pdo->prepare('DELETE FROM rubricas WHERE id=?');
        $q->execute([$id]);
    }

    public function record(array $actor, array $rubric, string $action, ?array $before): void
    {
        $q = $this->pdo->prepare("INSERT INTO historial(id,entidad,entidad_id,autor_id,version,accion,datos) VALUES (?,'rubrica',?,?,?,?,?)");
        $q->execute([Id::new(),$rubric['id'],$actor['id'],$rubric['version'],$action,json_encode(['before'=>$before,'after'=>$action === 'ELIMINADA' ? null : $rubric], JSON_THROW_ON_ERROR)]);
    }
}
