'use strict';
const $ = selector => document.querySelector(selector);
document.querySelectorAll('.close').forEach(el => el.onclick = () => el.closest('dialog').close());

async function request(url, method = 'POST', data = {}, signal) {
    const response = await fetch(url, {
        method, signal, body: JSON.stringify(data),
        headers: {'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':$('meta[name=csrf-token]').content}
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) {
        const message = {
            401:'Войдите снова.',419:'Обновите страницу и войдите снова.',
            403:'Нет доступа.',429:'Слишком много запросов. Повторите позже.'
        }[response.status] || result.message || 'Ошибка сервера';
        throw Object.assign(new Error(message), {status:response.status});
    }
    return result;
}

const drop = $('#drop');
if (drop) {
    const counter = $('#count');
    const rows = $('#rows');
    const modal = $('#change');
    const form = $('#amend');
    const title = form.querySelector('input');
    const save = form.querySelector('[type=submit]');
    const warning = form.querySelector('[role=alert]');
    function refreshCount() {
        counter.textContent = rows.querySelectorAll('[data-pending="0"]').length;
        $('[data-tour="'+drop.dataset.id+'"]').textContent = counter.textContent;
        $('.empty').hidden = rows.childElementCount > 0;
    }
    function markArchived(row) {
        if (!row) return;
        row.querySelector('.controls').replaceChildren();
        const name = row.querySelector('.filename div');
        if (!name.querySelector('small')) {
            const badge = document.createElement('small');
            badge.textContent = 'В архиве';
            name.append(badge);
        }
    }
    if (rows.querySelector('.edit')) {
        request('/tours/'+drop.dataset.id+'/sync').then(response => {
            for (const id of response.archived) markArchived(rows.querySelector('[data-id="'+id+'"]'));
        }).catch(() => {
            // The server still checks the object on each edit and deletion.
        });
    }
    rows.onclick = event => {
        const button = event.target.closest('button');
        if (!button) return;
        const row = button.closest('.row');
        const name = row.querySelector('b');
        const editing = button.classList.contains('edit');
        title.hidden = title.disabled = !editing;
        title.value = name.textContent;
        form.querySelector('h2').textContent = editing ? 'Переименовать видео' : 'Удалить видео?';
        form.querySelector('p').textContent = editing ? 'Новое название' : '«'+title.value+'» будет удалено из хранилища. Отменить это действие нельзя.';
        save.hidden = false; save.textContent = editing ? 'Сохранить' : 'Удалить';
        save.className = editing ? 'primary' : 'danger';
        warning.textContent = '';
        modal.showModal();
        if (editing) title.select();
        form.onsubmit = async event => {
            event.preventDefault();
            save.disabled = true;
            try {
                const result = await request('/videos/'+row.dataset.id,editing ? 'PATCH':'DELETE',{name:title.value});
                if (editing) name.textContent = result.name;
                else row.remove();
                refreshCount();
                modal.close();
            } catch (e) { warning.textContent = e.message; if (e.status === 409) { markArchived(row); save.hidden = true; } }
            finally { save.disabled = false; }
        };
    };

    function put(url, blob, progress, signal) {
        return new Promise((resolve,reject) => {
            const xhr = new XMLHttpRequest();
            const cancel = () => xhr.abort();
            xhr.open('PUT',url);
            xhr.timeout = 0;
            let idle;
            const watch = () => {
                clearTimeout(idle);
                idle = setTimeout(cancel, 120000);
            };
            watch();
            xhr.upload.onprogress = e => { watch(); progress(e.loaded); };
            xhr.onload = () => xhr.status >= 200 && xhr.status < 300 ? resolve() : reject(new Error('S3 отклонил часть файла ('+xhr.status+').'));
            xhr.onerror = xhr.ontimeout = xhr.onabort = () => reject(new Error('Нет связи с хранилищем.'));
            signal.throwIfAborted();
            signal.addEventListener('abort',cancel,{once:true});
            xhr.onloadend = () => {clearTimeout(idle); signal.removeEventListener('abort',cancel);};
            xhr.send(blob);
        });
    }
    async function fingerprint(file) {
        // Distinguish camera files with identical names and sizes without reading gigabytes into memory.
        const blocks = [file.slice(0,65536),file.slice(file.size/2,file.size/2+65536),file.slice(-65536),String(file.lastModified)];
        const bytes = await new Blob(blocks).arrayBuffer();
        if (!crypto.subtle) {
            // HTTP on Laragon's local domain has no Web Crypto. This is only a resume hint.
            const sample = new Uint8Array(bytes);
            const offsets = Array.from({length:24},(_,i)=>Math.floor(i*sample.length/24));
            return file.lastModified.toString(16).padStart(16,'0') +
                offsets.map(i=>sample[i].toString(16).padStart(2,'0')).join('');
        }
        const hash = await crypto.subtle.digest('SHA-256',bytes);
        return Array.from(new Uint8Array(hash),n=>n.toString(16).padStart(2,'0')).join('');
    }
    const pending = [];
    let busy = false;
    window.addEventListener('beforeunload',e => {
        if (busy) {e.preventDefault(); e.returnValue = '';}
    });
    async function run(job) {
        const {file,element,action,status,bar} = job;
        const controller = new AbortController();
        const {signal} = controller;
        action.textContent = 'Пауза';
        action.onclick = () => controller.abort();
        status.textContent = 'Подготовка…';
        status.classList.remove('error');
        try {
            const info = await request(drop.dataset.url,'POST',{
                name:file.name, size:file.size, fingerprint:await fingerprint(file)
            });
            const url = '/videos/'+info.id; status.textContent = 'Отправляем видео…';
            const oldRow = rows.querySelector('[data-id="'+info.id+'"]');
            if (oldRow) oldRow.hidden = true;
            job.row = oldRow;
            const count = Math.ceil(file.size/info.partSize);
            const completed = new Set(info.parts);
            const sent = Array.from({length:count},(_,i) =>
                completed.has(i+1) ? Math.min(info.partSize,file.size-i*info.partSize) : 0
            );
            const format = (bytes) => bytes >= 1048576
                ? (bytes / 1048576).toFixed(1)+' МБ'
                : (bytes / 1024).toFixed(1)+' КБ';
            const remaining = seconds => {
                const minutes = Math.ceil(seconds / 60);
                if (seconds < 60) return Math.ceil(seconds)+' с';
                if (minutes < 60) return minutes+' мин';
                return Math.floor(minutes / 60)+' ч '+minutes % 60+' мин';
            };
            let next = 0;
            const samples = [];
            const draw = () => {
                const total = sent.reduce((sum,n)=>sum+n,0);
                bar.value = total/file.size;
                status.textContent = Math.floor(100*bar.value)+'% · '+format(total)+' из '+format(file.size);
                const now = performance.now();
                while (samples.length > 1 && now - samples[1].time >= 10000) samples.shift();
                const last = samples[samples.length-1];
                if (!last || now - last.time >= 500) samples.push({time:now,total});
                const elapsed = (now - samples[0].time) / 1000;
                if (elapsed < 1 || total === file.size) return;
                const speed = Math.max(0, total - samples[0].total) / elapsed;
                status.textContent += ' · '+format(speed)+'/с';
                if (elapsed >= 4 && speed > 0) status.textContent += ' · осталось ≈ '+remaining((file.size-total)/speed);
            };
            draw();
            async function worker() {
                while (next < count) {
                    signal.throwIfAborted();
                    const i = next++;
                    const part = file.slice(i*info.partSize,(i+1)*info.partSize);
                    if (!completed.has(i+1)) {
                        for (let attempt=0;attempt<4;attempt++) {
                            try {
                                const signed = await request(url+'/parts/'+(i+1),'POST',{},signal);
                                await put(signed.url,part,loaded=>{sent[i]=loaded;draw();},signal);
                                break;
                            } catch (error) {
                                if (signal.aborted || attempt===3) throw error;
                                status.textContent = 'Повторная отправка части '+(i+1)+'…';
                                await new Promise(resolve => setTimeout(resolve,1000 * 2**attempt));
                            }
                        }
                    }
                    sent[i] = part.size;
                    draw();
                }
            }
            const ticker = setInterval(draw,1000);
            try {
                await Promise.all([worker(),worker(),worker()]);
            } finally {
                clearInterval(ticker);
            }
            signal.throwIfAborted();
            action.disabled = true;
            status.textContent = 'Проверяем размер в хранилище…';
            const video = await request(url+'/complete');
            const row = $('#row').content.firstElementChild.cloneNode(true);
            row.dataset.id = video.id;
            row.querySelector('b').textContent = video.name;
            row.querySelector('.bytes').textContent = video.size;
            row.querySelector('.time').textContent = video.time;
            oldRow?.remove();
            rows.prepend(row);
            refreshCount();
            element.remove();
        } catch (error) {
            if (job.row) job.row.hidden = false;
            const paused = signal.aborted;
            controller.abort();
            status.classList.add('error');
            status.textContent = paused ? 'Приостановлено' : error.message;
            action.disabled = false;
            action.textContent = 'Продолжить';
            action.onclick = () => enqueue(job);
            const remove = document.createElement('button');
            remove.textContent = 'Закрыть';
            remove.onclick = () => {element.remove(); if(!busy) location.reload();};
            element.append(remove);
            action.addEventListener('click',()=>remove.remove(),{once:true});
        }
    }
    async function enqueue(job) {
        job.status.textContent = 'В очереди';
        job.action.textContent = 'Убрать';
        job.action.onclick = () => {pending.splice(pending.indexOf(job),1);job.element.remove();};
        pending.push(job);
        if (busy) return;
        busy = true;
        try { while (pending.length) await run(pending.shift()); }
        finally {busy=false;}
    }
    function addFiles(files) {
        for (const file of files) {
            const element = document.createElement('div');
            element.className = 'job panel';
            element.innerHTML = '<div class="line"><b></b><button class="secondary"></button></div><small></small><progress max="1" value="0"></progress>';
            element.querySelector('b').textContent = file.name;
            $('#queue').append(element);
            enqueue({file,element,action:element.querySelector('button'),status:element.querySelector('small'),bar:element.querySelector('progress')});
        }
    }
    $('#choose').onclick = () => $('#files').click();
    $('#files').onchange = e => {addFiles(e.target.files); e.target.value='';};
    drop.ondragover = e => {e.preventDefault();drop.classList.add('dragging');};
    drop.ondragleave = () => drop.classList.remove('dragging');
    drop.ondrop = e => {e.preventDefault();drop.classList.remove('dragging');addFiles(e.dataTransfer.files);};
}
