import { esc } from '../ui.js';

const maxScore = 20;
const precision = 1000;
const format = new Intl.NumberFormat('es-PE', { maximumFractionDigits: 3 });

function readCriteria(rubric) {
    return rubric?.criteria || [];
}

// Exactitud en milésimas y el mismo formato permitido por PHP.
export function scoreUnits(value) {
    const text = String(value ?? '');
    if (!/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,3})?$/.test(text) || Number(text) > maxScore) return null;
    const [whole, fraction = ''] = text.split('.');
    const units = Number(whole) * precision + Number(fraction.padEnd(3, '0'));
    return units > 0 ? units : null;
}

export function validateCriteria(rows) {
    if (!Array.isArray(rows) || !rows.length) throw new Error('Agrega al menos un criterio.');
    let total = 0;
    for (const [index, row] of rows.entries()) {
        if (!row.name?.trim() || !row.description?.trim()) throw new Error(`Completa el nombre y la descripción del criterio ${index + 1}.`);
        const units = scoreUnits(row.maxScore);
        if (units === null) throw new Error(`El puntaje del criterio ${index + 1} debe ser positivo, máximo 20 y tener hasta tres decimales.`);
        total += units;
    }
    if (total > maxScore * precision) throw new Error('El puntaje total no puede superar 20 puntos.');
    return rows;
}

function totalScore(rows) {
    return rows.reduce((sum, row) => sum + Math.round(row.maxScore * precision), 0) / precision;
}

function hasScores(rows) {
    return rows.length > 0 && rows.every(row => scoreUnits(row.maxScore) !== null);
}

export function criteriaSummary(rubric) {
    const rows = readCriteria(rubric);
    if (!rows.length) return 'Sin criterios registrados';
    const count = rows.length === 1 ? '1 criterio' : rows.length + ' criterios';
    const points = totalScore(rows);
    return count + ' · ' + (hasScores(rows) ? format.format(points) + (points === 1 ? ' punto' : ' puntos') : 'Puntaje sin asignar');
}

export function criteriaTable(rubric) {
    const rows = readCriteria(rubric);
    const body = rows.map(({ name, description, maxScore }) => `<tr><th scope="row">${esc(name)}</th>
        <td>${esc(description || '—')}</td><td>${scoreUnits(maxScore) !== null ? format.format(Number(maxScore)) : 'Sin asignar'}</td></tr>`).join('');
    return `<div class="criteria-scroll"><table class="criteria-table"><caption>Criterios de evaluación</caption>
        <thead><tr><th scope="col">Criterio</th><th scope="col">Descripción</th><th scope="col">Puntaje máximo</th></tr></thead>
        <tbody>${body}</tbody><tfoot><tr><th colspan="2" scope="row">Total</th>
        <td>${hasScores(rows) ? format.format(totalScore(rows)) + ' de 20 puntos' : 'Sin asignar'}</td></tr></tfoot></table></div>`;
}

function editorRow(row = {}) {
    return `<tr data-id="${esc(row.id || '')}">
        <td><input aria-label="Nombre del criterio" data-name value="${esc(row.name || '')}" required></td>
        <td><textarea aria-label="Descripción del criterio" data-description required>${esc(row.description || '')}</textarea></td>
        <td><input aria-label="Puntaje máximo del criterio" type="number" min="0.001" max="${maxScore}" step="0.001" data-score value="${esc(row.maxScore ?? '')}" required></td>
        <td><button type="button" class="btn small secondary" data-up aria-label="Subir criterio">↑</button><button type="button" class="btn small secondary" data-down aria-label="Bajar criterio">↓</button><button type="button" class="btn small secondary" data-remove>Quitar</button></td></tr>`;
}

export function criteriaEditor(rubric) {
    const rows = readCriteria(rubric);
    return `<section class="field" id="criteriaEditor">
        <div class="criteria-scroll"><table class="criteria-table"><caption>Criterios de evaluación</caption>
        <thead><tr><th scope="col">Criterio</th><th scope="col">Descripción</th><th scope="col">Puntaje máximo</th><th scope="col">Acción</th></tr></thead>
        <tbody>${(rows.length ? rows : [{}]).map(editorRow).join('')}</tbody>
        <tfoot><tr><th colspan="2" scope="row">Total</th><td><output aria-live="polite"></output></td><td></td></tr></tfoot></table></div>
        <button type="button" class="btn secondary" data-add>Agregar criterio</button></section>`;
}

function editorValues(editor) {
    return Array.from(editor.querySelectorAll('tbody tr'), tr => ({
        name: tr.querySelector('[data-name]').value.trim(),
        description: tr.querySelector('[data-description]').value.trim(),
        id: tr.dataset.id || null,
        maxScore: tr.querySelector('[data-score]').value
    }));
}

export function bindCriteriaEditor(editor) {
    const refresh = () => {
        const rows = editorValues(editor).filter(row => row.maxScore !== '' && Number.isFinite(Number(row.maxScore)));
        const total = totalScore(rows);
        const output = editor.querySelector('output');
        output.textContent = `${format.format(total)} de ${maxScore} puntos`;
        output.classList.toggle('criteria-total-exceeded', total > maxScore);
    };
    editor.addEventListener('click', event => {
        const body = editor.querySelector('tbody');
        if (event.target.closest('[data-add]')) {
            body.insertAdjacentHTML('beforeend', editorRow());
            body.lastElementChild.querySelector('input').focus();
        } else if (event.target.closest('[data-remove]')) {
            event.target.closest('tr').remove();
            editor.querySelector('[data-add]').focus();
        } else if (event.target.closest('[data-up]')) {
            const row = event.target.closest('tr');
            if (row.previousElementSibling) body.insertBefore(row, row.previousElementSibling);
        } else if (event.target.closest('[data-down]')) {
            const row = event.target.closest('tr');
            if (row.nextElementSibling) body.insertBefore(row.nextElementSibling, row);
        } else return;
        refresh();
    });
    editor.addEventListener('input', refresh);
    refresh();
}

export function criteriaPayload(editor) {
    return validateCriteria(editorValues(editor));
}
