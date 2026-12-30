(() => {
    const { createApp, h, ref, onMounted, onBeforeUnmount } = Vue;
    const CFG = window.FM;
    const token = CFG.token;
    const PDFJS = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@4/build/';

    const kindOf = (item) => {
        if (item.is_folder) return 'folder';
        const e = item.extension;
        if (['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'].includes(e)) return 'image';
        if (e === 'pdf') return 'pdf';
        if (['txt', 'csv', 'md', 'log', 'json', 'xml', 'html', 'css', 'js', 'ts', 'vue', 'php', 'sql', 'yml', 'yaml', 'ini', 'env', 'sh', 'py', 'java', 'kt', 'dart'].includes(e)) return 'text';
        if (e === 'docx') return 'docx';
        if (['mp4', 'mov', 'mkv', 'avi', 'm4v', 'webm'].includes(e)) return 'video';
        if (['mp3', 'wav', 'aac', 'm4a', 'ogg', 'flac'].includes(e)) return 'audio';
        if (['zip', 'rar', '7z', 'tar'].includes(e)) return 'zip';
        return 'other';
    };
    const DOCS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv'];

    const bytes = (n) => {
        if (!n) return '0 B';
        const i = Math.min(Math.floor(Math.log(n) / Math.log(1024)), 4);
        return +(n / 1024 ** i).toFixed(1) + ' ' + ['B', 'KB', 'MB', 'GB', 'TB'][i];
    };
    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const raw = (item, download = false) =>
        `${CFG.base}/items/${item.id}/raw?` + (download ? 'download=1' : 'v=' + encodeURIComponent(item.updated));

    let pdfLib;
    const loadPdf = async () => {
        if (!pdfLib) {
            pdfLib = await import(PDFJS + 'pdf.min.mjs');
            pdfLib.GlobalWorkerOptions.workerSrc = PDFJS + 'pdf.worker.min.mjs';
        }
        return pdfLib;
    };
    const drawPage = async (doc, number, width) => {
        const page = await doc.getPage(number);
        const scale = width / page.getViewport({ scale: 1 }).width;
        const viewport = page.getViewport({ scale });
        const canvas = document.createElement('canvas');
        canvas.width = viewport.width;
        canvas.height = viewport.height;
        await page.render({ canvasContext: canvas.getContext('2d'), viewport }).promise;
        return canvas;
    };

    /* Thumbnail: loads only when scrolled into view, skeleton until ready. */
    const Thumb = {
        props: ['item', 'url'],
        setup(props) {
            const el = ref(null);
            const state = ref('wait');
            const data = ref(null);
            const kind = kindOf(props.item);
            let observer;

            const load = async () => {
                try {
                    if (kind === 'pdf') {
                        const lib = await loadPdf();
                        const doc = await lib.getDocument({ url: props.url, isEvalSupported: false }).promise;
                        data.value = (await drawPage(doc, 1, 240)).toDataURL();
                        doc.destroy();
                    } else if (kind === 'text') {
                        const res = await fetch(props.url, { headers: { Range: 'bytes=0-400' } });
                        if (!res.ok) throw new Error();
                        data.value = (await res.text()).slice(0, 300);
                    }
                    state.value = 'ready';
                } catch (e) {
                    state.value = 'icon';
                }
            };

            onMounted(() => {
                if (!['image', 'pdf', 'text', 'video'].includes(kind)) {
                    state.value = 'icon';
                    return;
                }
                observer = new IntersectionObserver(([entry]) => {
                    if (!entry.isIntersecting) return;
                    observer.disconnect();
                    state.value = 'loading';
                    if (kind === 'pdf' || kind === 'text') load();
                });
                observer.observe(el.value);
            });
            onBeforeUnmount(() => observer && observer.disconnect());

            return () => {
                const icon = h(window.FMArt, { ext: props.item.extension, folder: props.item.is_folder });
                const children = [];
                const busy = state.value === 'wait' || state.value === 'loading';
                if (state.value === 'icon') children.push(icon);
                else {
                    if (busy) children.push(h('div', { class: 'fm-sk fm-sk-fill' }));
                    if (state.value !== 'wait') {
                        const done = () => (state.value = 'ready');
                        const failed = () => (state.value = 'icon');
                        if (kind === 'image') children.push(h('img', { src: props.url, alt: '', draggable: false, class: 'tw:h-full tw:w-full tw:object-cover', onLoad: done, onError: failed }));
                        if (kind === 'video') children.push(h('video', { src: props.url + '#t=0.5', muted: true, preload: 'metadata', class: 'tw:h-full tw:w-full tw:object-cover', onLoadeddata: done, onError: failed }));
                        if (kind === 'pdf' && data.value) children.push(h('img', { src: data.value, alt: '', draggable: false, class: 'tw:h-full tw:w-full tw:object-cover tw:object-top' }));
                        if (kind === 'text' && state.value === 'ready') children.push(h('pre', { class: 'tw:h-full tw:w-full tw:overflow-hidden tw:text-left tw:text-[9px] tw:leading-tight tw:p-2 tw:whitespace-pre-wrap' }, data.value));
                    }
                }
                return h('div', { ref: el, class: 'tw:relative tw:h-full tw:w-full tw:flex tw:items-center tw:justify-center tw:overflow-hidden' }, children);
            };
        },
    };

    async function api(path, method = 'GET', body) {
        const res = await fetch(CFG.base + path, {
            method,
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': token,
                'X-Requested-With': 'XMLHttpRequest',
                ...(body ? { 'Content-Type': 'application/json' } : {}),
            },
            body: body ? JSON.stringify(body) : undefined,
        });
        const json = await res.json().catch(() => null);
        if (!res.ok || json === null) {
            throw new Error(res.status === 419 ? 'Session expired. Reload the page.' : (json && json.message) || `Request failed (${res.status}).`);
        }
        return json;
    }

    const PATHS = {
        home: 'M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z',
        folder: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',
        folderPlus: 'M12 10v6m-3-3h6M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',
        filePlus: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M12 12v6m-3-3h6',
        upload: 'M12 16V4m0 0L7 9m5-5 5 5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2',
        download: 'M12 4v12m0 0-5-5m5 5 5-5M4 20h16',
        spark: 'M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9zM19 16l.8 2.2L22 19l-2.2.8L19 22l-.8-2.2L16 19l2.2-.8z',
        grid: 'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z',
        list: 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01',
        clock: 'M12 7v5l3 3M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
        trash: 'M3 6h18M8 6V4h8v2M6 6l1 14a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-14',
        copy: 'M9 9h11v11H9zM5 15H4V4h11v1',
        copyTo: 'M9 9h11v11H9zM5 15H4V4h11v1M14.5 12v5M12 14.5h5',
        cut: 'M9 6a3 3 0 1 1-6 0 3 3 0 0 1 6 0zM9 18a3 3 0 1 1-6 0 3 3 0 0 1 6 0zM8.1 8.1 20 20M8.1 15.9 20 4',
        paste: 'M9 4h6v3H9zM9 5H6a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V6a1 1 0 0 0-1-1h-3',
        move: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM9 13h7m-3-3 3 3-3 3',
        rename: 'M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4z',
        link: 'M10 14a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1M14 10a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1',
        eye: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12zM15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z',
        restore: 'M3 12a9 9 0 1 0 3-6.7L3 8m0-5v5h5',
        more: 'M12 5h.01M12 12h.01M12 19h.01',
    };
    const Icon = {
        props: ['n'],
        render() {
            return h('svg', { class: 'fm-i', viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': this.n === 'more' ? 3 : 1.8, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true' },
                [h('path', { d: PATHS[this.n] })]);
        },
    };
    const TYPES = [
        { id: '', label: 'All' }, { id: 'image', label: 'Images' }, { id: 'doc', label: 'Documents' },
        { id: 'video', label: 'Videos' }, { id: 'audio', label: 'Music' }, { id: 'zip', label: 'Zip' },
    ];
    const matches = (item, type) => !type || (!item.is_folder && (type === 'doc' ? DOCS.includes(item.extension) : kindOf(item) === type));

    createApp({
        template: '#fm-template',
        components: { 'fm-thumb': Thumb, 'fm-uploader': window.FMUploader, 'fm-i': Icon },
        data: () => ({
            home: CFG.home, types: TYPES,
            views: [
                { id: 'folder', label: 'My files', icon: 'folder' },
                { id: 'all', label: 'All files', icon: 'grid' },
                { id: 'recent', label: 'Recent', icon: 'clock' },
                { id: 'trash', label: 'Trash', icon: 'trash' },
            ],
            view: 'folder', folder: null, crumbs: [], items: [], used: null, quota: 1,
            booting: true, loading: true, mode: 'grid', query: '', filter: '', busy: false,
            selected: [], clip: null, ctx: null, dragIds: [], dropId: null,
            form: {}, tree: [], pv: null, toast: null,
        }),
        computed: {
            title() {
                if (this.view !== 'folder') return this.views.find((v) => v.id === this.view).label;
                return this.crumbs.length ? this.crumbs[this.crumbs.length - 1].name : 'My files';
            },
            summary() {
                const n = this.items.length;
                return this.view === 'trash' ? `${n} deleted ${n === 1 ? 'item' : 'items'}` : 'Drag cards onto a folder to move them. Hold ⌥ or Ctrl to copy.';
            },
            counts() {
                const c = { folder: this.items.filter((i) => i.is_folder).length };
                TYPES.forEach((t) => (c[t.id || 'all'] = this.items.filter((i) => matches(i, t.id)).length));
                return c;
            },
            folderFiles() { return this.view === 'folder' && !this.loading ? this.items.filter((i) => !i.is_folder) : []; },
            visible() {
                const q = this.query.trim().toLowerCase();
                return this.items.filter((i) => (!q || i.name.toLowerCase().includes(q)) && matches(i, this.filter));
            },
            allSelected() { return this.visible.length > 0 && this.visible.every((i) => this.selected.includes(i.id)); },
        },
        watch: {
            // Never act on items that are no longer on screen.
            visible(list) {
                const shown = new Set(list.map((i) => i.id));
                this.selected = this.selected.filter((id) => shown.has(id));
                this.redraw();
            },
            selected: { deep: true, handler() { this.syncChecks(); } },
            mode(value) {
                try { localStorage.setItem('fm-mode', value); } catch (e) { /* ignore */ }
                this.$nextTick(() => this.table && this.table.columns.adjust());
            },
        },
        mounted() {
            try { this.mode = localStorage.getItem('fm-mode') || 'grid'; } catch (e) { /* ignore */ }
            if (this.$refs.table && typeof DataTable === 'function') this.makeTable();

            window.addEventListener('hashchange', () => this.fromHash());
            window.addEventListener('keydown', (e) => this.key(e));
            window.addEventListener('pointerdown', (e) => {
                if (this.ctx && this.$refs.menu && !this.$refs.menu.contains(e.target)) this.ctx = null;
            });
            window.addEventListener('resize', () => (this.ctx = null));
            window.addEventListener('wheel', (e) => { if (this.ctx && !this.$refs.menu?.contains(e.target)) this.ctx = null; }, { passive: true });
            this.fromHash();
        },
        methods: {
            bytes, raw,
            reload() { return this.load(true); },
            makeTable() {
                const button = (act, id, cls, inner, label) => `<button type="button" class="${cls}" data-act="${act}" data-id="${id}" aria-label="${label}">${inner}</button>`;
                this.table = new DataTable(this.$refs.table, {
                    data: [], autoWidth: false, pageLength: 25, order: [],
                    layout: { topStart: null, topEnd: null, bottomStart: ['pageLength', 'info'], bottomEnd: 'paging' },
                    columns: [
                        { data: 'id', orderable: false, render: (v, type, row) => `<input type="checkbox" class="tw:checkbox tw:checkbox-xs" data-act="pick" data-id="${v}" aria-label="Select ${esc(row.name)}">` },
                        { data: 'name', render: (v, type, row) => type === 'display'
                            ? button('open', row.id, 'tw:link tw:link-hover tw:text-left tw:break-all', `<span class="fm-badge">${row.is_folder ? '📁' : esc(row.extension.toUpperCase())}</span> ${esc(v)}`, 'Open ' + esc(v)) : v },
                        { data: null, render: (v, type, row) => esc(row.is_folder ? 'Folder' : row.extension.toUpperCase()) },
                        { data: 'size', render: (v, type, row) => type === 'display' ? (row.is_folder ? '—' : bytes(v)) : v },
                        { data: 'updated', render: (v, type) => type === 'display' ? esc(new Date(v).toLocaleString()) : v },
                        { data: 'id', orderable: false, render: (v) => button('menu', v, 'tw:btn tw:btn-ghost tw:btn-xs', '⋮', 'Actions') },
                    ],
                });
                this.table.on('draw', () => this.syncChecks());
                this.$refs.table.addEventListener('click', (e) => {
                    const el = e.target.closest('[data-act]');
                    const item = el && this.items.find((i) => i.id === +el.dataset.id);
                    if (!item) return;
                    if (el.dataset.act === 'pick') this.toggle(item, e);
                    else if (el.dataset.act === 'open') this.activate(item);
                    else this.openMenu(e, item);
                });
            },
            redraw() {
                if (this.table) this.table.clear().rows.add(this.visible.map((i) => ({ ...i }))).draw();
            },
            syncChecks() {
                if (!this.$refs.table) return;
                this.$refs.table.querySelectorAll('[data-act="pick"]').forEach((box) => (box.checked = this.selected.includes(+box.dataset.id)));
            },

            /* ---- navigation ---- */
            go(view, folder = null) {
                const hash = '#' + view + (folder ? '/' + folder : '');
                location.hash === hash ? this.load() : (location.hash = hash);
            },
            open(id) { this.go('folder', id); },
            fromHash() {
                const [view, folder] = location.hash.slice(1).split('/');
                this.view = this.views.some((v) => v.id === view) ? view : 'folder';
                this.folder = +folder || null;
                this.query = '';
                this.selected = [];
                this.ctx = null;
                this.load();
            },
            async load(silent = false) {
                const request = (this.seq = (this.seq || 0) + 1);
                if (!silent) this.loading = true;
                if (new URLSearchParams(location.search).get('skeleton') === '1') {
                    this.booting = this.loading = true;
                    return;
                }
                try {
                    const res = await api(`/list?view=${this.view}&folder=${this.folder || ''}`);
                    if (request !== this.seq) return;
                    Object.assign(this, { items: res.items, crumbs: res.crumbs, used: res.used, quota: res.quota, loading: false, booting: false });
                } catch (e) {
                    if (request !== this.seq) return;
                    this.notify(e.message, false);
                    this.loading = this.booting = false;
                    this.items = [];
                    if (this.folder) this.open(null);
                }
            },
            notify(text, ok = true) {
                this.toast = { text, ok };
                clearTimeout(this.timer);
                this.timer = setTimeout(() => (this.toast = null), 3500);
            },

            /* ---- selection ---- */
            isSelected(item) { return this.selected.includes(item.id); },
            isCut(item) { return this.clip?.action === 'move' && this.clip.ids.includes(item.id); },
            toggle(item, event) {
                const ids = this.visible.map((i) => i.id);
                const from = ids.indexOf(this.anchor);
                if (event?.shiftKey && from > -1) {
                    const to = ids.indexOf(item.id);
                    this.selected = [...new Set([...this.selected, ...ids.slice(Math.min(from, to), Math.max(from, to) + 1)])];
                } else {
                    this.selected = this.isSelected(item) ? this.selected.filter((id) => id !== item.id) : [...this.selected, item.id];
                    this.anchor = item.id;
                }
            },
            selectAll() { this.selected = this.allSelected ? [] : this.visible.map((i) => i.id); },
            tap(item, event) {
                if (event.metaKey || event.ctrlKey || event.shiftKey) return this.toggle(item, event);
                this.activate(item);
            },
            activate(item) {
                if (this.view === 'trash') return this.toggle(item);
                if (item.is_folder) return this.open(item.id);
                this.preview(item);
            },

            /* ---- menu ---- */
            backgroundMenu(event) {
                if (this.view !== 'folder' || event.target.closest('button, a, input, table, .fm-card')) return;
                event.preventDefault();
                this.openMenu(event, null);
            },
            async openMenu(event, item) {
                let { clientX: x, clientY: y } = event;
                if (!x && !y) ({ left: x, bottom: y } = event.target.getBoundingClientRect()); // keyboard
                if (item && !this.isSelected(item)) this.selected = [];
                this.ctx = { item, x, y };
                await this.$nextTick();
                const box = this.$refs.menu?.getBoundingClientRect();
                if (box) Object.assign(this.ctx, {
                    x: Math.max(8, Math.min(x, window.innerWidth - box.width - 8)),
                    y: Math.max(8, Math.min(y, window.innerHeight - box.height - 8)),
                });
            },
            /* The selection when the clicked item is part of it, otherwise just that item. */
            targets(item = this.ctx?.item) {
                return item && !this.selected.includes(item.id) ? [item.id] : [...this.selected];
            },

            /* ---- copy / cut / paste / drag ---- */
            hold(action, ids) {
                this.clip = { action, ids: [...ids] };
                this.selected = [];
                this.ctx = null;
                this.notify(`${ids.length} ${ids.length === 1 ? 'item' : 'items'} ${action === 'copy' ? 'copied' : 'cut'}. Open a folder and paste.`);
            },
            async paste(target) {
                if (!this.clip) return;
                const { action, ids } = this.clip;
                if (await this.run(action, ids, target) && action === 'move') this.clip = null;
            },
            duplicate(item) {
                const ids = this.targets(item);
                const parents = [...new Set(this.items.filter((i) => ids.includes(i.id)).map((i) => i.parent_id))];
                if (parents.length > 1) return this.notify('Duplicate items from one folder at a time.', false);
                this.run('copy', ids, parents[0]);
            },
            async run(action, ids, target = null) {
                this.ctx = null;
                if (this.busy || !ids.length) return false;
                this.busy = true;
                const done = { copy: 'Copied', move: 'Moved', delete: 'Moved to Trash', restore: 'Restored', force: 'Deleted' };
                try {
                    await api('/bulk', 'POST', { action, ids: [...ids], parent_id: target });
                    this.selected = [];
                    if (['delete', 'force'].includes(action) && this.clip?.ids.some((id) => ids.includes(id))) this.clip = null;
                    this.notify(done[action]);
                    await this.load(true);
                    return true;
                } catch (e) {
                    this.notify(e.message, false);
                    return false;
                } finally {
                    this.busy = false;
                }
            },
            dragStart(event, item) {
                this.dragIds = this.targets(item);
                this.ctx = null;
                event.dataTransfer.effectAllowed = 'copyMove';
                event.dataTransfer.setData('text/plain', item.name);
            },
            dragEnd() { this.dragIds = []; this.dropId = null; },
            dragOver(event, folder) {
                if (!this.dragIds.length || (folder && this.dragIds.includes(folder.id))) return;
                event.preventDefault();
                event.dataTransfer.dropEffect = event.altKey || event.ctrlKey ? 'copy' : 'move';
                this.dropId = folder ? folder.id : 0;
            },
            dropOn(event, folder) {
                if (!this.dragIds.length) return;
                event.preventDefault();
                const ids = this.dragIds;
                this.dragEnd();
                this.run(event.altKey || event.ctrlKey ? 'copy' : 'move', ids, folder ? folder.id : null);
            },
            async copyLink(item) {
                this.ctx = null;
                try {
                    await navigator.clipboard.writeText(item.url);
                    this.notify('Link copied');
                } catch (e) {
                    window.prompt('Copy this link', item.url);
                }
            },

            /* ---- keyboard ---- */
            key(e) {
                if (e.key === 'Escape') { if (this.ctx) this.ctx = null; else this.selected = []; return; }
                if (document.querySelector('dialog[open]') || this.booting) return;
                const mod = e.metaKey || e.ctrlKey;
                const k = e.key.toLowerCase();
                if (mod && k === 'k') { e.preventDefault(); this.$refs.search.focus(); return; }
                if (e.target.closest('input, textarea, select, [contenteditable]') && e.target.type !== 'checkbox') return;
                if (mod && k === 'a') { e.preventDefault(); this.selected = this.visible.map((i) => i.id); }
                else if (mod && (k === 'c' || k === 'x') && this.selected.length && this.view !== 'trash' && !String(window.getSelection())) {
                    e.preventDefault();
                    this.hold(k === 'c' ? 'copy' : 'move', this.selected);
                } else if (mod && k === 'v' && this.clip && this.view === 'folder') { e.preventDefault(); this.paste(this.folder); }
                else if ((e.key === 'Delete' || (mod && e.key === 'Backspace')) && this.selected.length) {
                    e.preventDefault();
                    this.ask(this.view === 'trash' ? 'force' : 'delete');
                }
            },

            /* ---- dialogs ---- */
            async ask(kind, item = null) {
                this.ctx = null;
                const ids = ['folder', 'file', 'rename'].includes(kind) ? [] : item ? this.targets(item) : [...this.selected];
                const what = ids.length === 1 ? `"${(this.items.find((i) => i.id === ids[0]) || {}).name}"` : `${ids.length} items`;
                const forms = {
                    folder: { title: 'New folder', ok: 'Create' },
                    file: { title: 'New file', ok: 'Create', type: 'txt', content: '' },
                    rename: { title: 'Rename', name: item?.name },
                    copyTo: { title: `Copy ${what} to`, ok: 'Copy here', target: null },
                    moveTo: { title: `Move ${what} to`, ok: 'Move here', target: null },
                    delete: { title: 'Delete', ok: 'Move to Trash', danger: true, message: `Move ${what} to Trash?` },
                    force: { title: 'Delete forever', ok: 'Delete', danger: true, message: `Permanently delete ${what}, including anything inside? This cannot be undone.` },
                };
                this.form = { kind, item, ids, error: '', name: '', ok: 'Save', ...forms[kind] };
                if (kind === 'copyTo' || kind === 'moveTo') {
                    try { this.tree = [{ id: null, name: 'My files', depth: 0 }, ...this.branch(await api('/folders'), ids, null, 1)]; }
                    catch (e) { return this.notify(e.message, false); }
                }
                this.$refs.form.showModal();
                this.$nextTick(() => this.$refs.name && this.$refs.name.focus());
            },
            /* Folder tree without the chosen items (and so without their sub-folders). */
            branch(folders, skip, parent, depth) {
                return folders.filter((f) => f.parent_id === parent && !skip.includes(f.id))
                    .flatMap((f) => [{ id: f.id, name: f.name, depth }, ...this.branch(folders, skip, f.id, depth + 1)]);
            },
            async submit() {
                const f = this.form;
                const bulk = (action) => () => api('/bulk', 'POST', { action, ids: f.ids, parent_id: f.target ?? null });
                const actions = {
                    folder: () => api('/folders', 'POST', { name: f.name, parent_id: this.folder }),
                    file: () => api('/files', 'POST', { name: f.name, type: f.type, content: f.content, parent_id: this.folder }),
                    rename: () => api(`/items/${f.item.id}`, 'PATCH', { name: f.name }),
                    copyTo: bulk('copy'), moveTo: bulk('move'), delete: bulk('delete'), force: bulk('force'),
                };
                this.busy = true;
                try {
                    await actions[f.kind]();
                    this.$refs.form.close();
                    if (['moveTo', 'delete', 'force'].includes(f.kind)) this.clip = null;
                    this.selected = [];
                    this.notify('Done');
                    await this.load(true);
                } catch (e) {
                    f.error = e.message;
                } finally {
                    this.busy = false;
                }
            },
            async preview(item) {
                let kind = kindOf(item);
                if (['other', 'zip'].includes(kind) || ['mkv', 'avi'].includes(item.extension)) kind = 'none';
                if (kind === 'text' && item.size > 500000) kind = 'none'; // too big to edit in the page
                this.$refs.doc.innerHTML = '';
                this.pv = { item, kind, loading: kind !== 'none', error: '', text: '' };
                const pv = this.pv;
                this.$refs.preview.showModal();
                const stale = () => this.pv !== pv;

                try {
                    if (!['text', 'pdf', 'docx'].includes(kind)) return;
                    const res = await fetch(raw(item));
                    if (!res.ok) throw new Error('Could not load the file.');

                    if (kind === 'text') {
                        pv.text = await res.text();
                    } else if (kind === 'pdf') {
                        const lib = await loadPdf();
                        const doc = await lib.getDocument({ data: await res.arrayBuffer(), isEvalSupported: false }).promise;
                        for (let n = 1; n <= doc.numPages && !stale(); n++) {
                            const canvas = await drawPage(doc, n, 1200);
                            if (stale()) break;
                            canvas.className = 'tw:w-full tw:mb-3 tw:shadow';
                            this.$refs.doc.appendChild(canvas);
                            pv.loading = false;
                        }
                        doc.destroy();
                    } else {
                        const box = document.createElement('div');
                        await docx.renderAsync(await res.blob(), box, null, { renderAltChunks: false, ignoreWidth: true });
                        // Uploaded documents are untrusted: keep only ordinary web links.
                        box.querySelectorAll('a[href]').forEach((a) => {
                            if (!/^https?:/i.test(a.getAttribute('href'))) a.removeAttribute('href');
                            else { a.target = '_blank'; a.rel = 'noopener noreferrer'; }
                        });
                        if (!stale()) this.$refs.doc.appendChild(box);
                    }
                    pv.loading = false;
                } catch (e) {
                    pv.loading = false;
                    pv.error = 'Could not preview this file.';
                }
            },
            fail() {
                if (this.pv) Object.assign(this.pv, { loading: false, error: 'This file cannot be played or shown in your browser.' });
            },
            closed() {
                this.pv = null;
                this.$refs.doc.innerHTML = '';
            },
            async saveText() {
                this.busy = true;
                try {
                    await api(`/items/${this.pv.item.id}/content`, 'PUT', { content: this.pv.text });
                    this.notify('Saved');
                    this.$refs.preview.close();
                    this.load(true);
                } catch (e) {
                    if (this.pv) this.pv.saveError = e.message;
                } finally {
                    this.busy = false;
                }
            },
        },
    }).mount('#fm-app');
    const root = document.getElementById('fm-app');
    if (root) root.dataset.ready = '1';
})();
