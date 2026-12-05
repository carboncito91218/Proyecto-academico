<?php
declare(strict_types = 1);
namespace App\Services;
use App\Models\{AcademicProvider, Id, RuleViolation, Transaction, ProjectRepository, ProposalRepository, RubricRepository};
use PDO;
final class ProposalService
{
    private ProposalRepository $proposals;
    private RubricRepository $rubrics;
    public function __construct(private PDO $pdo, private AcademicProvider $academic, private ?\Closure $clock = null)
    {
        $this->proposals = new ProposalRepository($pdo);
        $this->rubrics = new RubricRepository($pdo);
    }
    public function today(): string
    {
        return $this->clock ? ($this->clock)() : (new \DateTimeImmutable())->format('Y-m-d');
    }

    private function periodOpen(): void
    {
        if ($this->today() >= $this->academic->period()['caducidad']) throw new RuleViolation('El periodo de revisión ya caducó.', 409);
    }
    private function id(mixed $id): string
    {
        if (!Id::valid($id)) throw new RuleViolation('Identificador inválido.');
        return $id;
    }
    private function ids(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values)) throw new RuleViolation('La selección debe ser una lista.');
        foreach ($values as $id) $this->id($id);
        if (count(array_unique($values)) !== count($values)) throw new RuleViolation('No repitas rúbricas en la selección.');
        return $values;
    }
    private function text(array $input, string $field): string
    {
        $value = $input[$field] ?? '';
        if (!is_string($value)) throw new RuleViolation('Texto inválido en ' . $field . '.');
        return trim($value);
    }
    private function version(array $proposal, array $input): void
    {
        if (($input['version'] ?? null) !== $proposal['version']) throw new RuleViolation('La propuesta cambió. Recarga la pantalla y revisa los cambios antes de continuar.', 409);
    }
    private function closedProject(array $proposal): bool
    {
        return $proposal['born'] && ($proposal['confirmed'] || $proposal['projectStatus'] !== 'PENDIENTE_INICIO');
    }
    private function editable(array $proposal): void
    {
        if ($this->closedProject($proposal) || $proposal['status'] === 'RECHAZADA') throw new RuleViolation('La propuesta está cerrada para modificaciones.', 409);
    }
    private function leader(array $actor, array $proposal): void
    {
        if ($actor['role'] !== 'alumno' || $actor['id'] !== $proposal['leader']) throw new RuleViolation('Solo el líder puede modificar esta propuesta.', 403);
    }
    private function student(string $id): array
    {
        try { return $this->academic->student($id); }
        catch (\RuntimeException $e) { throw new RuleViolation('Alumno externo inexistente.'); }
    }
    private function applicable(array $student, array $leader, array $rubrics): bool
    {
        return $student['program'] === $leader['program'] && (bool)array_intersect($student['courseIds'], array_column($rubrics, 'course'));
    }
    private function team(string $leaderId, array $requested, array $rubrics, array $previous = [], bool $prune = false): array
    {
        if (!array_is_list($requested)) throw new RuleViolation('Integrantes inválidos.');
        $leader = $this->student($leaderId);
        if (!$this->applicable($leader, $leader, $rubrics)) throw new RuleViolation('El líder necesita matrícula en al menos un curso elegido.');
        foreach ($requested as $id) if (!is_string($id)) throw new RuleViolation('Integrante inválido.');
        $members = [];
        $removed = [];
        foreach (array_unique(array_merge([$leaderId], $requested)) as $id) {
            if (!is_string($id)) throw new RuleViolation('Integrante inválido.');
            $student = $this->student($id);
            if (!$this->applicable($student, $leader, $rubrics)) {
                if (!$prune || !in_array($id, $previous, true)) throw new RuleViolation('Cada integrante debe pertenecer a la misma carrera y cursar un curso aplicable.');
                $removed[] = $student['name'];
            } else $members[] = $id;
        }
        return [$members, $removed];
    }
    private function coverage(array $members, array $rubrics): void
    {
        $courses = [];
        foreach ($members as $id) $courses = array_merge($courses, $this->student($id)['courseIds']);
        foreach ($rubrics as $rubric) {
            if (!in_array($rubric['course'], $courses, true)) throw new RuleViolation('Falta un integrante matriculado para «' . $rubric['title'] . '».');
        }
    }
    /**
     * Una propuesta enviada solo se reenvía para corregir lo que un profesor marcó como «No cumple».
     * Título, descripción, equipo y los criterios que cumplen quedan fijos.
     */
    private function onlyObserved(array $before, array $input): void
    {
        $observed = array_filter($before['relations'], fn($r) => !$r['withdrawn'] && $r['decision'] === 'OBSERVADA');
        if (!$observed) throw new RuleViolation('Una propuesta enviada solo se modifica para corregir los criterios que un profesor marcó como «No cumple».', 409);
        if ($this->text($input, 'title') !== $before['title'] || $this->text($input, 'description') !== $before['description']) {
            throw new RuleViolation('El título y la descripción quedaron fijos al enviar. Solo puedes corregir los criterios marcados como «No cumple».', 409);
        }
        $members = array_values(array_unique(array_merge([$before['leader']], array_filter($input['members'], 'is_string'))));
        $old = $before['members'];
        sort($members);
        sort($old);
        if ($members !== $old) throw new RuleViolation('El equipo quedó fijo al enviar la propuesta. Solo puedes corregir los criterios marcados como «No cumple».', 409);
        $evidence = $input['evidence'] ?? [];
        if (!is_array($evidence)) return;
        foreach ($before['relations'] as $link) {
            $proof = $evidence[$link['rubric']] ?? null;
            if ($link['withdrawn'] || !is_array($proof)) continue;
            foreach ($proof as $criterion => $text) {
                $open = $link['decision'] === 'OBSERVADA' && ($link['verification'][$criterion] ?? '') === 'NO_CUMPLE';
                if (!$open && is_string($text) && trim($text) !== ($link['evidence'][$criterion] ?? '')) {
                    throw new RuleViolation('Solo puedes modificar los criterios marcados como «No cumple».', 409);
                }
            }
        }
    }
    private function selected(array $ids, bool $new, array $existing = []): array
    {
        if (!$ids) throw new RuleViolation('Elige al menos una rúbrica para el borrador.');
        $rubrics = [];
        foreach ($ids as $id) {
            $rubric = $this->rubrics->get($id, true);
            if (!$rubric) throw new RuleViolation('Una rúbrica elegida ya no existe.', 409);
            if (($new || !in_array($id, $existing, true)) && $rubric['deadline'] < $this->today()) throw new RuleViolation('Recepción cerrada para «' . $rubric['title'] . '».');
            $rubrics[] = $rubric;
        }
        return $rubrics;
    }
    public function candidates(array $actor, array $input): array
    {
        if ($actor['role'] !== 'alumno') throw new RuleViolation('La búsqueda de integrantes corresponde al alumno.', 403);
        return Transaction::run($this->pdo, function() use($actor, $input) {
            $existing = [];
            if (isset($input['id'])) {
                $proposal = $this->proposals->get($this->id($input['id']));
                $this->leader($actor, $proposal);
                $existing = array_column($proposal['relations'], 'rubric');
            }
            $rubrics = $this->selected($this->ids($input['rubrics'] ?? null), false, $existing);
            $leader = $this->student($actor['id']);
            return array_values(array_filter($this->academic->candidates($leader['program'], $this->text($input, 'query')), fn($s) => $this->applicable($s, $leader, $rubrics)));
        });
    }
    public function save(array $actor, array $input): array
    {
        if ($actor['role'] !== 'alumno') throw new RuleViolation('Solo un alumno puede crear o corregir propuestas.', 403);
        $this->expire();
        return Transaction::run($this->pdo, function() use($actor, $input) {
            $this->periodOpen();
            $mode = $input['mode'] ?? '';
            if (!in_array($mode, ['draft', 'send'], true)) throw new RuleViolation('Modo de guardado inválido.');
            $id = $input['id'] ?? null;
            $before = $id === null ? null : $this->proposals->get($this->id($id), true);
            if ($before) {
                $this->leader($actor, $before);
                $this->editable($before);
                $this->version($before, $input);
                if (!$before['draft'] && $mode !== 'send') throw new RuleViolation('Una propuesta enviada no vuelve a borrador.', 409);
            }
            $ids = $this->ids($input['rubrics'] ?? null);
            if (count($ids) < 2) throw new RuleViolation('Una propuesta necesita al menos dos rúbricas.');
            $existing = array_column(array_filter($before['relations'] ?? [], fn($r) => !$r['withdrawn']), 'rubric');
            $correction = $before && !$before['draft'];
            if ($correction) {
                $sorted = $ids;
                $old = $existing;
                sort($sorted);
                sort($old);
                if ($sorted !== $old) throw new RuleViolation('Una propuesta enviada conserva sus vínculos. Usa la acción de retirada para vínculos terminales.', 409);
            }
            $rubrics = $this->selected($ids, !$before || $before['draft'], $existing);
            if (!is_array($input['members'] ?? null)) throw new RuleViolation('Indica el equipo.');
            if ($correction) $this->onlyObserved($before, $input);
            [$members, $removed] = $this->team($actor['id'], $input['members'], $rubrics, $before['members'] ?? [], !$correction && $before !== null && $ids !== $existing);
            $title = $this->text($input, 'title');
            $description = $this->text($input, 'description');
            if ($mode === 'send') {
                if (count($members) < 2) throw new RuleViolation('El envío requiere al menos dos integrantes.');
                if ($title === '' || $description === '') throw new RuleViolation('Completa título y descripción.');
                $this->coverage($members, $rubrics);
            }
            $evidence = $input['evidence'] ?? [];
            if (!is_array($evidence) || array_diff(array_keys($evidence), $ids)) throw new RuleViolation('Sustentos de rúbrica ajena.');
            $team = $before['teamId'] ?? Id::new();
            $id ??= Id::new();
            if (!$before) $this->proposals->create($id, $team, $actor['id']);
            $proposal = $before ?? $this->proposals->get($id);
            $proposal['title'] = $title;
            $proposal['description'] = $description;
            $proposal['members'] = $members;
            $proposal['version'] = ($before['version'] ?? 0)+1;
            $proposal['contentVersion'] = ($before['contentVersion'] ?? 0)+1;
            $this->proposals->saveContent($proposal, $mode === 'send');
            foreach ($before['relations'] ?? [] as $link) {
                if ($before['draft'] && !in_array($link['rubric'], $ids, true)) $this->proposals->removeDraftLink($link['id']);
            }
            foreach ($rubrics as $rubric) {
                $old = null;
                foreach ($proposal['relations'] as $relation) if ($relation['rubric'] === $rubric['id']) $old = $relation;
                if ($old && in_array($old['decision'], ['RECHAZADA', 'CADUCADA'], true)) continue;
                // En una corrección solo se reenvían las rúbricas observadas; las demás quedan como están.
                if ($correction && ($old['decision'] ?? '') !== 'OBSERVADA') continue;
                $linkId = $old['id'] ?? $this->proposals->addLink($id, $rubric['id']);
                $link = $old ?? ['id' => $linkId, 'rubric' => $rubric['id']];
                $proof = $evidence[$rubric['id']] ?? [];
                if (!is_array($proof) || array_diff(array_keys($proof), array_column($rubric['criteria'],'id'))) throw new RuleViolation('Sustento con criterio ajeno a esta rúbrica.');
                foreach (array_column($rubric['criteria'],'id') as $criterion) {
                    // Lo que el profesor marcó «Cumple» queda fijo con su verificación; solo se corrige lo que «No cumple».
                    if ($correction && ($old['verification'][$criterion] ?? '') !== 'NO_CUMPLE') continue;
                    $text = $proof[$criterion] ?? '';
                    if (!is_string($text)) throw new RuleViolation('El sustento debe ser texto.');
                    if ($mode === 'send' && trim($text) === '') throw new RuleViolation('Completa el sustento de cada criterio de «' . $rubric['title'] . '».');
                    $this->proposals->evidence($link, $criterion, trim($text), $correction || ($old['decision'] ?? '') !== 'APROBADA');
                }
                $corrected = ($old['decision'] ?? '') === 'OBSERVADA';
                if ($corrected) {
                    $link['decision'] = 'PENDIENTE';
                    $link['feedback'] = '';
                    $link['reviewedVersion'] = null;
                    $this->proposals->updateLink($link);
                }
                $label = $mode === 'draft' ? 'Borrador guardado' : ($corrected ? 'Corrección reenviada' : ($before && !$before['draft'] ? 'Propuesta actualizada' : 'Propuesta enviada'));
                $this->proposals->history($actor, $proposal, 'propuesta_rubrica', $linkId, $label, ['before' => $old, 'evidence' => $proof, 'note' => 'Versión de contenido ' . $proposal['contentVersion']]);
                if ($mode === 'send') $this->proposals->notice($proposal, $link, 'send', $label, [$rubric['teacher']]);
            }
            $this->proposals->history($actor, $proposal, 'propuesta', $id, 'Contenido guardado', ['before' => $before, 'note' => implode(', ', $removed)]);
            $this->proposals->recalculate($id);
            return ['id' => $id, 'removed' => $removed];
        });
    }
    public function review(array $actor, array $input): string
    {
        if ($actor['role'] !== 'profesor') throw new RuleViolation('Solo el profesor responsable puede revisar.', 403);
        $this->expire();
        return Transaction::run($this->pdo, function() use($actor, $input) {
            $this->periodOpen();
            $proposal = $this->proposals->get($this->id($input['pid'] ?? null), true);
            $link = null;
            foreach ($proposal['relations'] as $relation) if ($relation['id'] === ($input['linkId'] ?? null)) $link = $relation;
            if (!$link) throw new RuleViolation('El vínculo no pertenece a la propuesta.', 404);
            $rubric = $this->rubrics->get($link['rubric'], true);
            if ($rubric['teacher'] !== $actor['id']) throw new RuleViolation('Este vínculo corresponde a otro profesor.', 403);
            $this->version($proposal, $input);
            $this->editable($proposal);
            if ($proposal['draft'] || $link['withdrawn'] || in_array($link['decision'], ['RECHAZADA', 'CADUCADA', 'OBSERVADA'], true)) throw new RuleViolation('El vínculo no admite revisión en su estado actual.', 409);
            $this->proposals->bump($proposal);
            if (isset($input['criterionId'])) {
                $criterion = $this->id($input['criterionId']);
                if (!in_array($criterion, array_column($rubric['criteria'],'id'), true)) throw new RuleViolation('El criterio pertenece a otra rúbrica.');
                $value = $input['value'] ?? null;
                if (!in_array($value, ['', 'CUMPLE', 'NO_CUMPLE'], true)) throw new RuleViolation('Verificación inválida.');
                $this->proposals->verify($link['id'], $criterion, $value === '' ? null : $value);
                $this->proposals->history($actor, $proposal, 'propuesta_rubrica', $link['id'], 'Criterio verificado', ['criterion' => $criterion, 'value' => $value, 'note' => 'Versión de contenido ' . $proposal['contentVersion']]);
                return $proposal['id'];
            }
            $criteria = array_column($rubric['criteria'],'id');
            foreach ($criteria as $criterion) if (empty($link['verification'][$criterion])) throw new RuleViolation('Verifica cada criterio antes de decidir.');
            $decision = $input['decision'] ?? '';
            if (!in_array($decision, ['APROBADA', 'OBSERVADA', 'RECHAZADA'], true)) throw new RuleViolation('Decisión inválida.');
            // Un criterio que no cumple otorga puntos que el equipo aún no sustenta: se corrige (OBSERVADA) o se rechaza.
            $failed = array_filter($criteria, fn($criterion) => $link['verification'][$criterion] === 'NO_CUMPLE');
            if ($decision === 'APROBADA' && $failed) throw new RuleViolation('No puedes aprobar con criterios marcados como «No cumple». Solicita corrección o rechaza.', 409);
            if ($decision === 'OBSERVADA' && !$failed) throw new RuleViolation('Para solicitar corrección marca como «No cumple» los criterios que el equipo debe corregir.', 409);
            if ($link['decision'] === 'APROBADA' && $decision !== 'APROBADA' && $proposal['born']) {
                throw new RuleViolation('El proyecto ya nació: no se puede revocar una aprobación ni retirar la rúbrica. Ante un caso extremo, usa la cancelación excepcional del proyecto.', 409);
            }
            $before = $link;
            $link['feedback'] = $this->text($input, 'feedback');
            $link['start'] = null;
            $link['end'] = null;
            $link['deliverables'] = [];
            if ($decision === 'APROBADA') {
                $link['start'] = $this->date($input, 'start');
                $link['end'] = $this->date($input, 'end');
                if ($link['end'] < $link['start']) throw new RuleViolation('La fecha de fin debe ser igual o posterior al inicio.');
                $link['deliverables'] = $this->approvalDeliverables($input['deliverables'] ?? [], $before['deliverables'], $link['start'], $link['end']);
            } else {
                if ($link['feedback'] === '') throw new RuleViolation('Observar o rechazar requiere feedback.');
                if ($decision === 'OBSERVADA') {
                    if ($link['observations'] >= 2) throw new RuleViolation('Ya hubo dos observaciones. Solo puedes aprobar o rechazar.', 409);
                    $link['observations']++;
                }
            }
            $link['decision'] = $decision;
            $link['reviewedVersion'] = $proposal['contentVersion'];
            $this->proposals->updateLink($link);
            $this->proposals->deliverables($link['id'], $link['deliverables']);
            if ($decision === 'APROBADA' && $proposal['born']) (new ProjectRepository($this->pdo))->syncApproval($proposal['projectId'], $link, array_column($before['deliverables'], 'id'));
            $this->proposals->history($actor, $proposal, 'propuesta_rubrica', $link['id'], $decision, ['before' => $before, 'after' => $link, 'note' => $link['feedback'] ?: $link['start'] . ' / ' . $link['end']]);
            $this->proposals->notice($proposal, $link, 'decision', 'Rúbrica ' . strtolower($decision), $proposal['members']);
            $this->proposals->recalculate($proposal['id']);
            return $proposal['id'];
        });
    }
    /** Entregables definidos al aprobar: hasta 15, con nombre y fecha dentro del rango de la rúbrica. */
    private function approvalDeliverables(mixed $items, array $previous, string $start, string $end): array
    {
        if (!is_array($items) || !array_is_list($items)) throw new RuleViolation('Los entregables deben enviarse como lista.');
        if (count($items) > ProjectService::MAX_DELIVERABLES) throw new RuleViolation('Registra como máximo ' . ProjectService::MAX_DELIVERABLES . ' entregables por rúbrica.');
        $known = array_column($previous, 'id');
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['name'] ?? null) || !is_string($item['date'] ?? null)) throw new RuleViolation('Cada entregable necesita nombre y fecha.');
            $name = trim($item['name']);
            // Se cuentan caracteres sin depender de la extensión mbstring.
            if ($name === '' || preg_match_all('/./su', $name) > 120) throw new RuleViolation('El nombre de cada entregable es obligatorio y admite hasta 120 caracteres.');
            $date = $this->date(['date' => $item['date']], 'date');
            if ($date < $start || $date > $end) throw new RuleViolation('El entregable «' . $name . '» debe estar entre el inicio y el fin de tu rúbrica.');
            $id = $item['id'] ?? null;
            $id = is_string($id) && in_array($id, $known, true) && !isset($result[$id]) ? $id : Id::new();
            $result[$id] = ['id' => $id, 'name' => $name, 'date' => $date];
        }
        return array_values($result);
    }
    private function date(array $input, string $field): string
    {
        $value = $this->text($input, $field);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) throw new RuleViolation('Fecha inválida en ' . $field . '.');
        return $value;
    }
    public function withdraw(array $actor, array $input): array
    {
        $this->expire();
        return Transaction::run($this->pdo, function() use($actor, $input) {
            $proposal = $this->proposals->get($this->id($input['pid'] ?? null), true);
            $this->leader($actor, $proposal);
            if ($this->closedProject($proposal)) throw new RuleViolation('El proyecto ya fue confirmado o cerrado. Sus rúbricas quedaron fijas.', 409);
            $this->version($proposal, $input);
            $link = null;
            $active = [];
            foreach ($proposal['relations'] as $r) {
                if ($r['rubric'] === ($input['rid'] ?? null)) $link = $r;
                if (!$r['withdrawn']) $active[] = $r;
            }
            if (!$link || $link['withdrawn'] || !in_array($link['decision'], ['RECHAZADA', 'CADUCADA'], true)) throw new RuleViolation('Solo se retiran vínculos rechazados o caducados.', 409);
            if (count($active) <= 2) throw new RuleViolation('Deben quedar al menos dos vínculos activos.', 409);
            $ids = array_column(array_filter($active, fn($r) => $r['id'] !== $link['id']), 'rubric');
            $rubrics = $this->selected($ids, false, $ids);
            [$members, $removed] = $this->team($proposal['leader'], $proposal['members'], $rubrics, $proposal['members'], true);
            $this->coverage($members, $rubrics);
            $this->proposals->bump($proposal);
            $this->proposals->members($proposal['teamId'], $members);
            $this->proposals->withdraw($link['id']);
            $this->proposals->history($actor, $proposal, 'propuesta_rubrica', $link['id'], 'Vínculo retirado', ['before' => $link, 'removed' => $removed, 'note' => implode(', ', $removed)]);
            $this->proposals->recalculate($proposal['id']);
            return $removed;
        });
    }
    public function expire(): void
    {
        if ($this->today() < $this->academic->period()['caducidad']) return;
        Transaction::run($this->pdo, function() {
            $system = ['id' => 'sistema'];
            foreach ($this->proposals->expiredIds() as $id) {
                $proposal = $this->proposals->get($id, true);
                if ($this->closedProject($proposal)) continue;
                $this->proposals->bump($proposal);
                foreach ($proposal['relations'] as $link) {
                    if ($link['withdrawn'] || !in_array($link['decision'], ['PENDIENTE', 'OBSERVADA'], true)) continue;
                    $before = $link;
                    $link['expiryReason'] = $link['decision'] === 'PENDIENTE' ? 'Falta de respuesta del profesor' : 'Falta de corrección del equipo';
                    $link['decision'] = 'CADUCADA';
                    $this->proposals->updateLink($link);
                    $this->proposals->history($system, $proposal, 'propuesta_rubrica', $link['id'], 'CADUCADA', ['before' => $before, 'note' => $link['expiryReason']]);
                    $teacher = $this->rubrics->get($link['rubric'])['teacher'];
                    $this->proposals->notice($proposal, $link, 'expiry', 'Revisión caducada', array_merge($proposal['members'], [$teacher]));
                }
                $this->proposals->recalculate($id);
            }
        });
    }
}
