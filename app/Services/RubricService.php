<?php
declare(strict_types=1);
namespace App\Services;
use App\Models\AcademicProvider;
use App\Models\Id;
use App\Models\RuleViolation;
use App\Models\RubricRepository;
use PDO;
use PDOException;
final class RubricService
{
    private RubricRepository $repository;
    public function __construct(private PDO $pdo, private AcademicProvider $academic)
    {
        $this->repository = new RubricRepository($pdo);
    }
    public function list(array $actor, string $today, ?string $course = null): array
    {
        $rubrics = $this->repository->list($actor, $today, $this->academic->period()['caducidad'], $course);
        if ($actor['role'] !== 'alumno') return $rubrics;
        // El alumno solo ve rúbricas de los cursos donde está matriculado en este periodo.
        $enrolled = $this->academic->enrollment($actor['id']);
        return array_values(array_filter($rubrics, fn($rubric) => in_array($rubric['course'], $enrolled, true)));
    }
    public function detail(array $actor, string $id, string $today): array
    {
        if (!Id::valid($id)) throw new RuleViolation('ID de rúbrica inválido.');
        $rubric = $this->repository->get($id);
        if (!$rubric) throw new RuleViolation('Rúbrica inexistente.', 404);
        if ($actor['role'] === 'profesor' && $rubric['teacher'] !== $actor['id']) throw new RuleViolation('Rúbrica ajena a este profesor.', 403);
        if ($actor['role'] === 'alumno' && !in_array($rubric['course'], $this->academic->enrollment($actor['id']), true)) throw new RuleViolation('Rúbrica de un curso en el que no estás matriculado.', 404);
        if ($actor['role'] === 'alumno' && ($rubric['deadline'] < $today || $today >= $this->academic->period()['caducidad'])) throw new RuleViolation('La rúbrica tiene la recepción cerrada.', 404);
        return $rubric;
    }
    public function save(array $actor, array $input): string
    {
        if ($actor['role'] !== 'profesor') throw new RuleViolation('Solo un profesor puede gestionar rúbricas.', 403);
        $id = $input['id'] ?? null;
        if ($id !== null && !Id::valid($id)) throw new RuleViolation('ID de rúbrica inválido.');
        // Savepoint permite también pruebas revertidas dentro de una transacción externa.
        $nested = $this->pdo->inTransaction();
        if ($nested) $this->pdo->exec('SAVEPOINT rubric_save');
        else $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('SELECT pg_advisory_xact_lock(784262)');
            $before = $id === null ? null : $this->repository->get($id, true);
            if ($id !== null && !$before) throw new RuleViolation('Rúbrica inexistente.', 404);
            if ($before && $before['teacher'] !== $actor['id']) throw new RuleViolation('Rúbrica ajena a este profesor.', 403);
            if ($before && ($input['version'] ?? null) !== $before['version']) throw new RuleViolation('La rúbrica cambió. Actualiza el catálogo antes de guardar.', 409);
            if (($input['remove'] ?? false) === true) {
                if (!$before) throw new RuleViolation('Indica la rúbrica que deseas eliminar.');
                if ($before['received']) throw new RuleViolation('La rúbrica ya recibió propuestas enviadas y no puede eliminarse.', 409);
                $this->repository->detachDrafts($before,$actor);
                $this->repository->delete($id);
                $deleted = $before;
                $deleted['version']++;
                $this->repository->record($actor,$deleted,'ELIMINADA',$before);
            } else {
                $rubric = $this->validate($input, $before, $actor);
                $rubric['id'] = $id ?? Id::new();
                $rubric['teacher'] = $actor['id'];
                $rubric['version'] = ($before['version'] ?? 0) + 1;
                $this->repository->save($rubric, $before === null);
                $this->repository->record($actor,$rubric,$before ? 'ACTUALIZADA' : 'CREADA',$before);
                $id = $rubric['id'];
            }
            if ($nested) $this->pdo->exec('RELEASE SAVEPOINT rubric_save');
            else $this->pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($nested) { $this->pdo->exec('ROLLBACK TO SAVEPOINT rubric_save'); $this->pdo->exec('RELEASE SAVEPOINT rubric_save'); }
            elseif ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof PDOException && $e->getCode() === '23503') throw new RuleViolation('Hay borradores o referencias vinculadas. Se conservan sus datos. Resuelve esos vínculos antes de eliminar la rúbrica o criterios.',409);
            throw $e;
        }
    }
    private function validate(array $input, ?array $before, array $actor): array
    {
        $values = [];
        foreach (['title','course','deadline'] as $key) {
            $value = $input[$key] ?? null;
            if (!is_string($value) || trim($value) === '') throw new RuleViolation('Completa título, curso y plazo.');
            $values[$key] = trim($value);
        }
        $description = $input['description'] ?? '';
        if (!is_string($description)) throw new RuleViolation('Descripción inválida.');
        $values['description'] = trim($description);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $values['deadline']);
        if (!$date || $date->format('Y-m-d') !== $values['deadline']) throw new RuleViolation('Fecha de recepción inválida.');
        if (!in_array($values['course'],array_column($this->academic->courses(),'id'),true)) throw new RuleViolation('Curso externo inexistente.');
        if (!$this->academic->teaches($actor['id'], $values['course'])) throw new RuleViolation('Solo puedes crear rúbricas y entregables de los cursos que dictas este periodo.', 403);
        $criteria = $input['criteria'] ?? null;
        if (!is_array($criteria) || !array_is_list($criteria) || !$criteria) throw new RuleViolation('Incluye al menos un criterio.');
        if ($before && $before['received']) {
            // Los NULL históricos se conservan: extender el plazo no completa ni altera criterios.
            foreach (['title','description','course'] as $key) {
                if ($values[$key] !== $before[$key]) throw new RuleViolation('Contenido bloqueado por propuestas enviadas. Solo puedes extender el plazo.',409);
            }
            if ($criteria !== $before['criteria']) throw new RuleViolation('Los criterios están bloqueados por propuestas enviadas.',409);
            if ($values['deadline'] <= $before['deadline']) throw new RuleViolation('El nuevo plazo debe ser posterior al vigente.',409);
            $values['criteria'] = $before['criteria'];
            return $values;
        }
        $known = array_column($before['criteria'] ?? [], 'id');
        $used = [];
        $total = 0;
        $values['criteria'] = [];
        foreach ($criteria as $order => $row) {
            if (!is_array($row)) throw new RuleViolation('Criterio inválido.');
            foreach (['name','description'] as $field) {
                if (!is_string($row[$field] ?? null) || trim($row[$field]) === '') throw new RuleViolation('Completa nombre y descripción de cada criterio.');
            }
            $score = $row['maxScore'] ?? null;
            if ((!is_string($score) && !is_int($score) && !is_float($score)) ||
                !preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,3})?$/D', (string)$score)) {
                throw new RuleViolation('El puntaje debe ser un número positivo con hasta tres decimales.');
            }
            if ((float)$score > 20) throw new RuleViolation('Cada criterio admite como máximo 20 puntos.');
            $parts = explode('.', (string)$score);
            $units = (int)$parts[0] * 1000 + (int)str_pad($parts[1] ?? '',3,'0');
            if ($units <= 0) throw new RuleViolation('El puntaje debe ser mayor que cero.');
            $total += $units;
            if ($total > 20000) throw new RuleViolation('El puntaje total no puede superar 20 puntos.');
            $id = $row['id'] ?? null;
            if ($id !== null && (!is_string($id) || !in_array($id,$known,true) || isset($used[$id]))) {
                throw new RuleViolation('ID de criterio repetido o ajeno a esta rúbrica.');
            }
            $id ??= Id::new();
            $used[$id] = true;
            $values['criteria'][] = ['id'=>$id,'name'=>trim($row['name']),'description'=>trim($row['description']),
                'maxScore'=>sprintf('%d.%03d',intdiv($units,1000),$units%1000),'order'=>$order];
        }
        return $values;
    }
}
