import { fmt, rubricDeadlineError } from '../model.js';
import { esc, icon } from '../ui.js';

export function rubricDeadlineField({ min, max, available }, currentDate, extending) {
    return `<div class="field rubric-deadline">
        <div class="rubric-deadline-period" id="rubricDeadlineHelp">
            <span class="rubric-deadline-icon">${icon('calendar')}</span>
            <div><strong>${available ? 'Rango permitido' : 'Sin fechas disponibles'}</strong>
            <span>${esc(available ? `Del ${fmt(min)} al ${fmt(max)}` : 'Se alcanzó el límite del periodo académico.')}</span></div>
        </div>
        ${extending ? `<div class="rubric-deadline-current">Plazo vigente: <strong>${esc(fmt(currentDate))}</strong></div>` : ''}
        <label for="rubricDeadline">${extending ? 'Nuevo plazo de recepción' : 'Plazo de recepción'} <span aria-hidden="true">*</span></label>
        <input type="date" id="rubricDeadline" value="${esc(extending ? '' : currentDate)}"
            min="${esc(min)}" max="${esc(max)}" required ${available ? '' : 'disabled'}
            aria-describedby="rubricDeadlineHelp rubricDeadlineFeedback">
        <div class="rubric-deadline-feedback" id="rubricDeadlineFeedback" role="status"></div>
    </div>`;
}

export function showRubricDeadlineFeedback(input, range, showRequired = true) {
    const feedback = input.closest('.rubric-deadline').querySelector('#rubricDeadlineFeedback');
    const message = input.validity.badInput
        ? 'Completa la fecha de recepción.'
        : rubricDeadlineError(input.value, range);
    const showError = !!message && (showRequired || !!input.value);
    input.setAttribute('aria-invalid', String(showError));
    feedback.classList.toggle('has-error', showError);
    feedback.innerHTML = showError
        ? `${icon('info')}<span>${esc(message)}</span>`
        : input.value ? `${icon('check')}<span>Fecha válida</span>` : '';
    return !message;
}

export function bindRubricDeadline(input, range) {
    if (!range.available) return;
    input.addEventListener('input', () => showRubricDeadlineFeedback(input, range, false));
    input.addEventListener('blur', () => showRubricDeadlineFeedback(input, range));
    if (input.value) showRubricDeadlineFeedback(input, range);
}
