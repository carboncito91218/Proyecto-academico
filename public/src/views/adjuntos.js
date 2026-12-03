import { esc } from '../ui.js';

let files = [];
const downloadUrls = new Map();

function setFiles(next) {
    for (const [file, url] of downloadUrls) {
        if (next.includes(file)) continue;
        URL.revokeObjectURL(url);
        downloadUrls.delete(file);
    }
    for (const file of next) {
        if (!downloadUrls.has(file)) downloadUrls.set(file, URL.createObjectURL(file));
    }
    files = next;
}

export function clearAttachments() {
    setFiles([]);
}

function fileRows(list, downloadable = false) {
    return list.map((file, index) => {
        const extension = file.name.includes('.') ? file.name.split('.').pop().slice(0, 5).toUpperCase() : 'ARCH';
        const size = file.size < 1048576 ? Math.ceil(file.size / 1024) + ' KB' : (file.size / 1048576).toFixed(1) + ' MB';
        const name = esc(file.name);
        const label = downloadable
            ? `<a href="${esc(downloadUrls.get(file))}" download="${name}" aria-label="Descargar ${name}">${name}</a>`
            : name;
        return `<li><strong class="attachment-type${extension === 'PDF' ? ' attachment-pdf' : ''}">${esc(extension)}</strong>
            <span class="attachment-name">${label}<small>${size}</small></span>
            <button type="button" data-remove-file="${index}" aria-label="Quitar ${esc(file.name)}">Quitar</button></li>`;
    }).join('');
}

export function attachmentCard() {
    return `<section class="card attachment-card"><div class="attachment-heading"><div><h2>Adjuntos</h2><small>Opcional</small></div>
        <button type="button" class="btn secondary" data-action="add-files" aria-haspopup="dialog">+ Agregar archivos</button></div>
        <ul class="attachment-list" id="attachedFiles">${fileRows(files, true)}</ul>
        <small class="attachment-local" ${files.length ? '' : 'hidden'}>Vista previa local. Los archivos solo están en este formulario. El guardado de adjuntos está pendiente.</small></section>`;
}

export function bindAttachments(showModal, closeModal) {
    const card = document.querySelector('.attachment-card');
    const refresh = () => {
        card.querySelector('ul').innerHTML = fileRows(files, true);
        card.querySelector('.attachment-local').hidden = !files.length;
    };
    card.querySelector('ul').onclick = event => {
        const button = event.target.closest('[data-remove-file]');
        if (!button) return;
        setFiles(files.filter((_, index) => index !== Number(button.dataset.removeFile)));
        refresh();
        card.querySelector('[data-action="add-files"]').focus();
    };
    card.querySelector('[data-action="add-files"]').onclick = () => {
        const pending = [...files];
        showModal('Adjuntar archivos', `<div class="attachment-drop">
            <strong>Arrastra tus archivos aquí</strong>
            <button type="button" class="btn secondary" id="chooseFiles">+ Elegir archivos</button>
            <input type="file" id="attachmentInput" multiple hidden></div>
            <ul class="attachment-list" id="pendingFiles"></ul>`,
            '<button type="button" class="btn secondary" data-action="close-modal">Cancelar</button><button type="button" class="btn primary" id="confirmFiles">Confirmar adjuntos</button>');
        const input = document.querySelector('#attachmentInput');
        const zone = document.querySelector('.attachment-drop');
        const list = document.querySelector('#pendingFiles');
        const render = () => { list.innerHTML = fileRows(pending); };
        const append = incoming => {
            for (const file of incoming) {
                if (!pending.some(f => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified)) pending.push(file);
            }
            render();
        };
        document.querySelector('#chooseFiles').onclick = () => input.click();
        input.onchange = () => { append(input.files); input.value = ''; };
        zone.ondragover = event => { event.preventDefault(); zone.classList.add('dragging'); };
        zone.ondragleave = () => zone.classList.remove('dragging');
        zone.ondrop = event => {
            event.preventDefault();
            zone.classList.remove('dragging');
            append(event.dataTransfer.files);
        };
        list.onclick = event => {
            const button = event.target.closest('[data-remove-file]');
            if (!button) return;
            pending.splice(Number(button.dataset.removeFile), 1);
            render();
            document.querySelector('#chooseFiles').focus();
        };
        document.querySelector('#confirmFiles').onclick = () => { setFiles(pending); refresh(); closeModal(); };
        render();
    };
}
