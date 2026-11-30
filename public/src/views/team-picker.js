import { db, student, course, eligibleMember } from '../model.js';
import { esc, icon } from '../ui.js';

export function teamPickerHTML() {
    return `<div class="team-picker" id="teamPicker">
        <label for="memberSearch" class="team-search-label">Buscar alumnos</label>
        <div class="team-search-box">${icon('users')}<input id="memberSearch" type="search" placeholder="Escribe un nombre o correo…" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="memberResults" aria-describedby="memberSearchHelp"></div>
        <p id="memberSearchHelp" class="team-help">Busca un alumno y selecciónalo para agregarlo. Los no habilitados indican el motivo.</p>
        <div class="team-results" id="memberResults" role="listbox" aria-label="Alumnos encontrados" hidden></div>
        <p class="team-search-status" id="memberSearchStatus" role="status" aria-live="polite"></p>
        <div class="team-selected-heading"><h3>Integrantes del equipo</h3><span id="teamCount"></span></div>
        <div id="selectedMembers" class="team-selected"></div>
        <p class="team-help team-footer">El líder permanece en el equipo. Puedes quitar a los demás integrantes.</p>
    </div>`;
}
const normalize = value => String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
const initials = name => name.trim().split(/\s+/).slice(0, 2).map(word => word[0]).join('');
const courses = person => person.courses.map(id => course(id)?.name || id).join(' · ');
const avatar = person => `<span class="team-avatar" aria-hidden="true">${esc(initials(person.name))}</span>`;

export function bindTeamPicker(getState, setMembers) {
    const root = document.querySelector('#teamPicker');
    if (!root) return;
    const input = root.querySelector('#memberSearch');
    const results = root.querySelector('#memberResults');
    const status = root.querySelector('#memberSearchStatus');
    let activeIndex = -1, matches = [];
    function reason(person) {
        const { leader, ids, members } = getState();
        if (members.includes(person.id)) return 'Ya está en el equipo';
        if (person.program !== student(leader)?.program) return 'Otra carrera';
        if (!eligibleMember(person, leader, ids)) return ids.length ? 'No cursa asignaturas de las rúbricas elegidas' : 'Selecciona primero una rúbrica';
        return '';
    }
    function close() {
        results.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        activeIndex = -1;
    }
    function selected() {
        const { members, leader } = getState();
        root.querySelector('#teamCount').textContent = `${members.length} ${members.length === 1 ? 'integrante' : 'integrantes'}`;
        root.querySelector('#selectedMembers').innerHTML = members.map(id => {
            const person = student(id);
            if (!person) return '';
            return `<article class="team-member ${id === leader ? 'is-leader' : ''}">${avatar(person)}<div class="team-person"><div class="team-person-name"><strong>${esc(person.name)}</strong>${id === leader ? '<span class="team-leader">Líder</span>' : ''}</div><small>${esc(courses(person))}</small></div>${id === leader ? `<span class="team-fixed" title="Líder del equipo">${icon('check')}</span>` : `<button type="button" class="team-remove" data-remove-member="${esc(id)}" aria-label="Quitar a ${esc(person.name)}" title="Quitar integrante">${icon('close')}</button>`}</article>`;
        }).join('');
    }
    function search() {
        const query = normalize(input.value).trim();
        if (!query) { close(); status.textContent = ''; return; }
        const tokens = query.split(/\s+/);
        matches = db.students.filter(person => tokens.every(token => normalize(person.name + ' ' + (person.email || '')).includes(token)));
        activeIndex = -1;
        input.removeAttribute('aria-activedescendant');
        results.innerHTML = matches.map((person, index) => {
            const why = reason(person);
            return `<div id="member-option-${index}" class="team-option" role="option" aria-selected="false" aria-disabled="${!!why}" data-member-index="${index}">${avatar(person)}<div class="team-person"><strong>${esc(person.name)}</strong><small>${esc(person.email || person.program)}</small><small>${esc(courses(person)) || 'Sin asignaturas registradas'}</small><span class="team-eligibility ${why ? 'unavailable' : ''}">${esc(why || 'Disponible para tu equipo')}</span></div><span class="team-option-symbol" aria-hidden="true">${icon(why ? 'info' : 'plus')}</span></div>`;
        }).join('') || '<div class="team-no-results">No se encontraron alumnos. Prueba con otro nombre.</div>';
        results.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        status.textContent = `${matches.length} ${matches.length === 1 ? 'alumno encontrado' : 'alumnos encontrados'}.`;
    }
    function add(index) {
        const person = matches[index];
        if (!person || reason(person)) return;
        setMembers([...getState().members, person.id]);
        selected();
        input.value = '';
        close();
        status.textContent = `${person.name} agregado al equipo.`;
        input.focus();
    }
    input.addEventListener('input', search);
    input.addEventListener('focus', () => { if (input.value.trim()) search(); });
    input.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !results.hidden) {
            event.preventDefault(); event.stopPropagation(); close(); return;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            if (!results.hidden && activeIndex >= 0) add(activeIndex);
            return;
        }
        if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
        event.preventDefault();
        if (results.hidden) search();
        if (!matches.length || results.hidden) return;
        activeIndex = (activeIndex + (event.key === 'ArrowDown' ? 1 : activeIndex < 0 ? 0 : -1) + matches.length) % matches.length;
        [...results.querySelectorAll('[role="option"]')].forEach((option, index) => option.setAttribute('aria-selected', String(index === activeIndex)));
        const option = results.children[activeIndex];
        input.setAttribute('aria-activedescendant', option.id);
        option.scrollIntoView({ block: 'nearest' });
    });
    results.addEventListener('mousedown', event => event.preventDefault());
    results.addEventListener('click', event => {
        const option = event.target.closest('[data-member-index]');
        if (option) add(Number(option.dataset.memberIndex));
    });
    root.addEventListener('focusout', () => {
        queueMicrotask(() => { if (!root.contains(document.activeElement)) close(); });
    });
    input.addEventListener('blur', close);
    root.querySelector('#selectedMembers').addEventListener('click', event => {
        const button = event.target.closest('[data-remove-member]');
        if (!button) return;
        const { leader, members } = getState();
        const id = button.dataset.removeMember;
        if (id === leader) return;
        const name = student(id)?.name || 'Integrante';
        setMembers(members.filter(member => member !== id));
        selected();
        input.value = '';
        input.focus();
        close();
        status.textContent = `${name} retirado del equipo.`;
    });
    selected();
}
