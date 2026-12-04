import { screen } from '../ui.js';
import { eligibleMember, db, terminal, hasObservation, hasOpenReviews, student, teacher, course, rubric, proposal, isTeacher, own, active, projectRubrics, dates, projectState, visibleProject, pill, fmt, cover } from "../model.js";
import { icon, esc, btn, note, head, empty } from "../ui.js";
import { historyHTML, membersHTML, rubricParticipants, verificationSummary } from "../views/components.js";
import { eventsList } from "../views/calendario.js";
function deliverablesView(p) {
    const scheduled = (p.deliverables || []).filter(d => projectRubrics(p).some(r => r.rubric === d.rubric));
    return `<section class="card"><div class="card-title"><h2>Entregables</h2>${icon('calendar')}</div>${scheduled.length ? eventsList(scheduled.slice().sort((a, b) => a.date.localeCompare(b.date)).map(d => ({
        day: d.date,
        level: 'Importante',
        title: d.title,
        context: rubric(d.rubric)?.title || p.title,
        action: 'nav',
        id: 'agenda'
    }))) : '<p class=muted>Todavía no hay entregables programados.</p>'}</section>`;
}
// Proyectos reales: estado, fechas, bloqueos y permisos vienen del servidor (db.projects).
const OPEN = ['PENDIENTE_INICIO', 'EN_EJECUCION', 'EN_EVALUACION'];
const liveProject = id => (db.projects || []).find(p => p.id === id);
const participant = p => isTeacher() && p.rubrics.some(r => r.teacherId === db.profile);
const day = moment => moment ? fmt(moment.slice(0, 10)) : '';
function stagesHTML(state) {
    const idx = ['PENDIENTE_INICIO', 'EN_EJECUCION', 'EN_EVALUACION', 'FINALIZADO'].indexOf(state);
    return idx >= 0 ? `<ol class="track-stages" aria-label="Etapas del proyecto">${['Preparación', 'En ejecución', 'En evaluación', 'Finalizado'].map((label, i) => `
    <li class="${i === idx ? 'current' : i < idx ? 'done' : ''}" ${i === idx ? 'aria-current="step"' : ''}>
      <span class="stage-marker" aria-hidden="true">${i < idx ? icon('check') : i + 1}</span>
      <span><strong>${label}</strong><small>${i === idx ? 'Etapa actual' : i < idx ? 'Completada' : 'Pendiente'}</small></span>
    </li>`).join('')}</ol>` : '';
}
function liveProjectsView() {
    const list = db.projects || [];
    return screen('proyectos/lista', {
        heading: head(isTeacher() ? 'Proyectos' : 'Mis proyectos', 'Elige un proyecto para consultar su estado, rúbricas, fechas y entregables.'),
        projects: list.length ? `<div class="stack">${list.map(p => `<section class="card"><div class="row wrap"><div><h2>${esc(p.title)}</h2><p class="small muted" style="margin-top:5px">Equipo de ${esc(p.team.members.find(m => m.leader)?.name)} · ${p.rubrics.length} rúbricas participantes${p.status === 'PENDIENTE_INICIO' ? (p.confirmed ? ' · Inicio confirmado' : ' · Falta confirmar el inicio') : ''}</p></div>${pill(p.status)}</div><div class="divider"></div><div class="row wrap"><span class="small muted">Inicio · ${fmt(p.startDate)} &nbsp; / &nbsp; Fin · ${fmt(p.endDate)}</span>${btn('Abrir seguimiento', 'project-open', p.id, 'primary')}</div></section>`).join('')}</div>` : empty('Todavía no hay proyectos vinculados', 'El proyecto nace cuando una propuesta alcanza al menos dos aprobaciones.')
    });
}
function liveStatus(p) {
    if (p.status === 'CANCELADO') return note('Proyecto cancelado excepcionalmente', `Motivo: ${p.cancelReason} · Registrado por ${p.canceledByName || p.canceledBy} el ${day(p.canceledAt)}.`, 'danger');
    if (p.status === 'FINALIZADO') return note('Evaluación completa', 'Todos los profesores marcaron su rúbrica como evaluada. Las notas se registran fuera del módulo.', 'success');
    if (p.status === 'EN_EVALUACION') return note('Evaluación en curso', 'Cada profesor revisa su rúbrica y la marca como evaluada.');
    if (p.status === 'EN_EJECUCION') return note('Proyecto en ejecución', 'Las fechas y entregables quedaron fijos. El proyecto pasará a evaluación el ' + fmt(p.endDate) + '.', 'success');
    if (p.confirmed) return note('Inicio confirmado', 'El proyecto comenzará en la fecha de inicio más temprana: ' + fmt(p.startDate) + '.', 'success');
    if (p.confirmBlockers.length) return `<div class="notice warning">${icon('info')}<div><strong>El inicio todavía no puede confirmarse</strong><ul>${p.confirmBlockers.map(b => `<li>${esc(b)}</li>`).join('')}</ul></div></div>`;
    return note('Listo para confirmar', 'Todos los profesores respondieron y las matrículas cubren cada rúbrica. El líder puede confirmar el inicio.', 'success');
}
const MAX_FILES = 5, MAX_BYTES = 20 * 1024 * 1024;
const megabytes = bytes => (bytes / 1048576).toFixed(1) + ' MB';
// Entregable con sus archivos. Los integrantes suben archivos mientras el proyecto está en ejecución o evaluación.
function deliverableHTML(p, d) {
    const used = d.files.reduce((sum, f) => sum + f.size, 0);
    const member = !isTeacher() && p.team.members.some(m => m.id === db.profile);
    const open = member && p.confirmed && ['EN_EJECUCION', 'EN_EVALUACION'].includes(p.status);
    const full = d.files.length >= MAX_FILES || used >= MAX_BYTES;
    const files = d.files.length ? `<ul class="small">${d.files.map(f => `<li><a href="api.php?op=deliverableFile&id=${encodeURIComponent(f.id)}">${esc(f.name)}</a> · ${megabytes(f.size)} · ${esc(f.uploadedBy)}</li>`).join('')}</ul>` : '<p class="small muted">Sin archivos entregados.</p>';
    const upload = open ? `<div class="actions" style="margin-top:8px"><input type="file" data-file-for="${esc(d.id)}" ${full ? 'disabled' : ''}>${btn('Subir archivo', 'deliverable-upload', p.id + '|' + d.id, 'small secondary', full)}<small class="muted">Quedan ${MAX_FILES - d.files.length} archivos y ${megabytes(Math.max(0, MAX_BYTES - used))} en conjunto.</small></div>` : '';
    return `<div class="deliverable" style="margin-top:8px"><div class="row wrap"><strong>${esc(d.name)}</strong><span class="small muted">${fmt(d.date)}</span></div>${files}${upload}</div>`;
}
function liveRubric(p, r) {
    const mine = isTeacher() && r.teacherId === db.profile;
    const rel = proposal(p.proposalId)?.relations.find(x => x.rubric === r.rubricId);
    const actions = mine ? (p.status === 'PENDIENTE_INICIO' ? btn('Ajustar fechas y entregables', 'project-schedule', p.id + '|' + r.rubricId, 'small secondary') : '')
        + (p.status === 'EN_EVALUACION' && !r.evaluated ? btn('Marcar rúbrica como evaluada', 'project-evaluate', p.id + '|' + r.rubricId, 'small primary') : '') : '';
    return `<article class="relation"><div class="row wrap"><div><h3>${esc(r.title)}</h3><p class="small muted">${esc(r.courseName)} · ${esc(r.teacherName)}</p></div>${r.evaluated ? '<span class="pill finalizado">Evaluada</span>' : '<span class="pill">Pendiente de evaluación</span>'}</div>
    <div class="dates"><span>Inicio · ${fmt(r.startDate)}</span><span>Fin · ${fmt(r.endDate)}</span>${r.evaluated ? `<span>Evaluada el ${day(r.evaluatedAt)}</span>` : ''}</div>
    <p class="small muted"><strong>Participantes por matrícula</strong> · ${r.assignedStudents.length ? esc(r.assignedStudents.map(s => s.name).join(', ')) : 'Sin integrantes matriculados'}</p>
    <details class="history"><summary>Criterios y puntaje máximo (${r.criteria.length})</summary>${r.criteria.map(c => `<p><strong>${esc(c.name)}</strong> · Puntaje máximo: ${esc(c.maxScore ?? 'Sin asignar')}<br>${esc(c.description || 'Sin descripción asignada')}</p>`).join('')}</details>
    <div style="margin-top:10px"><strong class="small">Entregables</strong>${r.deliverables.length ? r.deliverables.map(d => deliverableHTML(p, d)).join('') : '<p class="small muted">Sin entregables programados.</p>'}</div>
    ${rel?.feedback ? `<div class="feedback"><strong>Comentario del profesor</strong>${esc(rel.feedback)}</div>` : ''}${rel ? historyHTML(rel) : ''}
    ${actions ? `<div class="actions" style="margin-top:15px">${actions}</div>` : ''}</article>`;
}
function liveProjectView(id) {
    const p = liveProject(id);
    if (!p) return empty('Proyecto no disponible', 'Accede desde los proyectos de tu equipo o de tus rúbricas participantes.');
    const leader = !isTeacher() && p.team.leader === db.profile;
    const others = (proposal(p.proposalId)?.relations || []).filter(rel => !rel.withdrawn && !p.rubrics.some(r => r.rubricId === rel.rubric));
    const deliverables = p.rubrics.flatMap(r => r.deliverables.map(d => ({ ...d, rubric: r.title }))).sort((a, b) => a.date.localeCompare(b.date));
    const myRubric = p.rubrics.find(r => r.teacherId === db.profile)?.rubricId;
    return screen('proyectos/seguimiento', {
        back: icon('back'),
        heading: head(p.title, 'Seguimiento del proyecto', pill(p.status)),
        stages: stagesHTML(p.status),
        status: liveStatus(p),
        coverage: others.length ? `<section class="card"><h2>Otras rúbricas de la propuesta</h2>${others.map(rel => `<div class="row wrap" style="margin-top:8px"><span>${esc(rubric(rel.rubric)?.title || 'Rúbrica')}</span>${pill(rel.decision)}</div>${terminal(rel) ? `<p class="small muted">${p.confirmed ? 'Excluida del proyecto.' : 'Quedará fuera del proyecto al confirmar.'}</p>` : ''}${rel.feedback ? `<div class="feedback"><strong>Comentario del profesor</strong>${esc(rel.feedback)}</div>` : ''}${rel.expiryReason ? note('Motivo de caducidad', rel.expiryReason) : ''}`).join('')}</section>` : '',
        count: p.rubrics.length,
        rubrics: p.rubrics.map(r => liveRubric(p, r)).join(''),
        deliverables: `<section class="card"><div class="card-title"><h2>Entregables</h2>${icon('calendar')}</div>${deliverables.length ? eventsList(deliverables.map(d => ({ day: d.date, level: 'Importante', title: d.name, context: d.rubric, action: 'nav', id: 'agenda' }))) : '<p class=muted>Todavía no hay entregables programados.</p>'}</section>`,
        calendarIcon: icon('calendar'),
        start: fmt(p.startDate),
        end: fmt(p.endDate),
        team: p.team.members.map(m => `<div class="member"><div class="avatar">${esc(m.id.slice(1).padStart(2, '0'))}</div><div class="member-info"><strong>${esc(m.name)} ${m.leader ? '<span class="pill">Líder</span>' : ''}</strong><small>${esc(m.courses.map(c => c.name).join(' · ') || 'Sin curso participante')}</small></div></div>`).join(''),
        confirm: (leader && !p.confirmed && p.status === 'PENDIENTE_INICIO' ? `<div class="stack">${btn('Confirmar inicio del proyecto', 'project-confirm', p.id, 'block primary', !p.canConfirm)}<p class="small muted">${p.canConfirm ? 'Se volverán a validar las matrículas al confirmar.' : 'Resuelve los motivos indicados para habilitar la confirmación.'}</p></div>` : '')
            + (participant(p) && OPEN.includes(p.status) ? `<div class="stack">${btn('Cancelar proyecto excepcionalmente', 'project-cancel', p.id, 'block danger')}<p class="small muted">Solo para casos extremos. Cancela el proyecto completo y exige un motivo escrito.</p></div>` : ''),
        proposal: isTeacher() ? (myRubric && proposal(p.proposalId) ? btn('Ver propuesta', 'review-open', p.proposalId + '|' + myRubric, 'block secondary') : '') : btn('Ver propuesta', 'detail-open', p.proposalId, 'block secondary')
    });
}
function projectsView() {
    if (db.demo === false) return liveProjectsView();
    const ps = db.proposals.filter(visibleProject);
    return screen('proyectos/lista', {
        heading: head(isTeacher() ? 'Proyectos' : 'Mis proyectos', 'Elige un proyecto para consultar sus rúbricas, fechas y entregables.'),
        projects: ps.length ? `<div class="stack">${ps.map(p => `<section class="card"><div class="row wrap"><div><h2>${esc(p.title)}</h2><p class="small muted" style="margin-top:5px">Equipo de ${esc(student(p.leader).name)} · ${projectRubrics(p).length} rúbricas activas</p></div>${pill(projectState(p))}</div><div class="divider"></div><div class="row wrap"><span class="small muted">Inicio · ${fmt(dates(p).start)} &nbsp; / &nbsp; Fin · ${fmt(dates(p).end)}</span>${btn('Abrir seguimiento', 'project-open', p.id, 'primary')}</div></section>`).join('')}</div>` : empty('Todavía no hay proyectos vinculados', 'El proyecto nace cuando una propuesta alcanza al menos dos aprobaciones.')
    });
}
function projectView(id) {
    if (db.demo === false) return liveProjectView(id);
    const p = proposal(id);
    if (!p || !visibleProject(p))
        return empty('Proyecto no disponible', 'Accede desde los proyectos de tu equipo o de tus rúbricas aprobadas.');
    const state = projectState(p), d = dates(p), rs = projectRubrics(p), waiting = hasOpenReviews(p), bad = p.members.some(id => !eligibleMember(student(id), p.leader, rs.map(x => x.rubric))) || rs.some(r => !cover(p.members, rubric(r.rubric)).length), canConfirm = own(p) && !p.confirmed && !waiting && !bad && rs.length >= 2 && state !== 'CANCELADO';
    return screen('proyectos/seguimiento', {
        back: icon('back'),
        heading: head(p.title, 'Seguimiento del proyecto', pill(state)),
        stages: stagesHTML(state),
        status: state === 'CANCELADO' ? note('Proyecto cancelado', 'Quedaron menos de dos rúbricas activas.', 'warning') : state === 'FINALIZADO' ? note('Evaluación completa', 'Los profesores evaluaron todas las rúbricas activas.', 'success') : state === 'EN_EVALUACION' ? note('Evaluación en curso', 'Cada profesor revisa su rúbrica y la marca como evaluada.') : waiting ? note(hasObservation(p) ? 'Observación pendiente' : 'Falta una respuesta', hasObservation(p) ? 'El líder debe corregir y reenviar la propuesta antes de iniciar.' : 'Aunque hay dos aprobaciones, todos los profesores deben responder antes de confirmar.', 'warning') : p.confirmed ? note('Inicio confirmado', state === 'PENDIENTE_INICIO' ? 'El proyecto comenzará en la fecha de inicio más temprana: ' + fmt(d.start) + '.' : 'El equipo está trabajando en los entregables del proyecto.', 'success') : note('Revisión completada', 'El líder puede confirmar con dos aprobaciones y las matrículas cubiertas.', 'success'),
        coverage: bad ? note('Revisa las matrículas', 'Cada integrante debe cursar una asignatura aplicable y cada rúbrica activa debe tener cobertura.', 'danger') : '',
        count: rs.length,
        rubrics: active(p).map(rel => {
            const r = rubric(rel.rubric);
            const rejected = terminal(rel);
            const mine = isTeacher() && r.teacher === db.profile;
            return `<article class="relation"><div class="row wrap"><div><h3>${esc(r.title)}</h3><p class="small muted">${esc(course(r.course).name)} · ${esc(teacher(r.teacher).name)}</p></div>${rel.cancelled ? pill('CANCELADO') : pill(rel.decision)}</div>${!rejected && !rel.cancelled ? rubricParticipants(p.members, r) : ''}${rel.expiryReason ? note('Motivo de caducidad', rel.expiryReason) : ''}${rel.decision === 'APROBADA' ? `<div class="dates"><span>Inicio · ${fmt(rel.start)}</span><span>Fin · ${fmt(rel.end)}</span></div><div style="margin-top:10px">${rel.cancelled ? '' : rel.evaluated ? '<span class="pill finalizado">Evaluada</span>' : '<span class="small muted">Evaluación pendiente</span>'}</div>` : ''}${rel.feedback ? `<div class="feedback"><strong>Comentario del profesor</strong>${esc(rel.feedback)}</div>` : ''}${rejected ? '<p class="small muted" style="margin-top:10px">Fuera del proyecto.</p>' : ''}${historyHTML(rel)}${verificationSummary(r, rel)}${mine && rel.decision === 'APROBADA' && !rel.cancelled && state !== 'CANCELADO' && state !== 'FINALIZADO' ? `<div class="actions" style="margin-top:15px">${state === 'PENDIENTE_INICIO' ? btn('Ajustar fechas','dates-edit',p.id+'|'+r.id,'small secondary') : ''}${btn('Marcar como evaluada', 'evaluate', p.id + '|' + r.id, 'small secondary', state !== 'EN_EVALUACION' || rel.evaluated)}${state !== 'EN_EVALUACION' ? '<small>Disponible al llegar la fecha de fin más tardía.</small>' : ''}</div>` : ''}</article>`;
        }).join(''),
        deliverables: deliverablesView(p),
        calendarIcon: icon('calendar'),
        start: fmt(d.start),
        end: fmt(d.end),
        team: membersHTML(p),
        confirm: own(p) && !p.confirmed && state !== 'CANCELADO' ? `<div class="stack">${btn('Confirmar inicio', 'confirm-start', p.id, 'block primary', !canConfirm)}<p class="small muted">${waiting ? 'Espera la respuesta de todos los profesores.' : bad ? 'Se necesita cobertura de matrícula en todas las rúbricas activas.' : 'Se volverán a validar las matrículas al confirmar.'}</p></div>` : '',
        proposal: !isTeacher() ? btn('Ver propuesta', 'detail-open', p.id, 'block secondary') : ''
    });
}
export { deliverablesView, projectsView, projectView, liveProject };
