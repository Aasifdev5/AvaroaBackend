/* Upload zone, cloud animation, queue panel and "Recent" strip. */
(() => {
    const { h } = Vue;
    const CFG = window.FM;
    const MIN_MS = 900; // shortest time one file's progress is shown, so small files still animate
    const reduced = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const wait = (ms) => new Promise((r) => setTimeout(r, reduced() ? 0 : ms));
    const extOf = (name) => (name.includes('.') ? name.split('.').pop().toLowerCase() : '');
    const isImage = (e) => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'].includes(e);
    const isVideo = (e) => ['mp4', 'mov', 'mkv', 'avi', 'm4v', 'webm'].includes(e);
    const bytes = (n) => {
        if (!n) return '0 B';
        const i = Math.min(Math.floor(Math.log(n) / Math.log(1024)), 4);
        return +(n / 1024 ** i).toFixed(1) + ' ' + ['B', 'KB', 'MB', 'GB', 'TB'][i];
    };
    const TAGS = { pdf: '#e5484d', doc: '#2f6fed', docx: '#2f6fed', txt: '#64748b', csv: '#16a34a', xls: '#16a34a', xlsx: '#16a34a', ppt: '#ea580c', pptx: '#ea580c', zip: '#6b7280', rar: '#6b7280', '7z': '#6b7280', tar: '#6b7280', mp3: '#9333ea', wav: '#9333ea', aac: '#9333ea' };

    /* Small "paper card" artwork for any file type. */
    const FileArt = {
        props: { ext: String, src: String, folder: Boolean },
        render() {
            if (this.folder) {
                return h('svg', { class: 'fm-folder', viewBox: '0 0 64 52', innerHTML:
                    '<path d="M4 9a5 5 0 015-5h15l7 7h24a5 5 0 015 5v6H4z" fill="#5b8def"/><rect x="4" y="16" width="56" height="32" rx="6" fill="#8fb4ff"/>' });
            }
            const e = this.ext || '';
            if (isImage(e) && this.src) {
                return h('div', { class: 'fm-art fm-art-media' }, [h('img', { src: this.src, alt: '' }), h('b', e.toUpperCase())]);
            }
            if (isVideo(e)) return h('div', { class: 'fm-art fm-art-video' }, [h('i'), h('b', e.toUpperCase())]);
            return h('div', { class: 'fm-art' }, [
                h('span'), h('span'),
                h('div', { class: 'fm-bars' }, [5, 11, 8, 14, 7].map((v) => h('u', { style: { height: v + 'px' } }))),
                h('b', { style: { background: TAGS[e] || '#475569' } }, (e || 'file').toUpperCase()),
            ]);
        },
    };

    const SHAPE = 'M52 118C27 118 10 101 10 81c0-18 13-32 31-35C46 24 66 9 91 9c24 0 44 14 51 34 3-1 6-1 9-1 23 0 41 16 41 38s-18 38-41 38z';
    const ARROW = 'M101 92V50M83 67l18-18 18 18';

    const Cloud = {
        props: { level: Number, state: String },
        computed: {
            y() { return 122 - 118 * this.level; },
        },
        template: `
        <svg class="fm-cloud" :class="'is-' + state" viewBox="-20 -20 242 170" aria-hidden="true">
            <defs>
                <linearGradient id="fm-glass" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fff"/><stop offset="1" stop-color="#bfcdec"/></linearGradient>
                <linearGradient id="fm-blue" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#66a3ff"/><stop offset="1" stop-color="#1c54d6"/></linearGradient>
                <linearGradient id="fm-green" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#5fe08a"/><stop offset="1" stop-color="#14883e"/></linearGradient>
                <clipPath id="fm-shape"><path d="${SHAPE}"/></clipPath>
                <clipPath id="fm-wet"><rect x="0" width="202" height="170" :style="{ transform: 'translateY(' + y + 'px)' }" class="fm-level"/></clipPath>
            </defs>
            <g class="fm-rings"><path v-for="n in 2" :key="n" d="${SHAPE}"/></g>
            <path d="${SHAPE}" fill="url(#fm-glass)"/>
            <path d="${ARROW}" class="fm-arrow" stroke="#2f6fed"/>
            <g clip-path="url(#fm-shape)">
                <g class="fm-level" :style="{ transform: 'translateY(' + y + 'px)' }">
                    <path class="fm-wave" fill="url(#fm-blue)" d="M-100 8q25-10 50 0t50 0 50 0 50 0 50 0 50 0 50 0V180H-100z"/>
                </g>
                <g v-if="state === 'busy'" class="fm-bubbles"><circle v-for="n in 6" :key="n" :cx="30 + n * 22" cy="118" :r="2 + n % 3" :style="{ animationDelay: n * 0.23 + 's' }"/></g>
            </g>
            <g clip-path="url(#fm-wet)"><path d="${ARROW}" class="fm-arrow" stroke="#fff"/></g>
            <g class="fm-success">
                <path d="${SHAPE}" fill="url(#fm-green)"/>
                <path class="fm-tick" d="M74 78l20 20 36-38"/>
                <circle v-for="n in 10" :key="n" class="fm-spark" :cx="101 + 108 * Math.cos(n * 0.628)" :cy="68 + 74 * Math.sin(n * 0.628)" :r="n % 2 ? 2.5 : 4" :style="{ animationDelay: n * 0.04 + 's' }"/>
            </g>
            <ellipse cx="68" cy="38" rx="20" ry="11" fill="#fff" opacity=".55" transform="rotate(-24 68 38)"/>
            <ellipse cx="164" cy="66" rx="10" ry="5" fill="#fff" opacity=".6" transform="rotate(32 164 66)"/>
        </svg>`,
    };

    window.FMArt = FileArt;
    window.FMUploader = {
        components: { 'fm-art': FileArt, 'fm-cloud': Cloud },
        props: ['folder', 'folderName', 'files', 'used', 'quota', 'reload', 'loading', 'booting'],
        emits: ['open', 'view-all'],
        data: () => ({
            queue: [], phase: 'idle', dragCount: 0, depth: 0, level: 0,
            recent: [], fresh: [], hidden: [], holding: false, maxUpload: CFG.maxUpload,
        }),
        computed: {
            total() { return this.queue.reduce((s, f) => s + f.size, 0); },
            percent() {
                if (!this.queue.length) return 0;
                const all = this.queue.reduce((s, f) => s + Math.max(f.size, 1), 0);
                return this.queue.reduce((s, f) => s + Math.max(f.size, 1) * f.shown, 0) / all;
            },
            doneCount() { return this.queue.filter((f) => f.status === 'done').length; },
            position() { return Math.min(this.queue.filter((f) => ['done', 'error'].includes(f.status)).length + 1, this.queue.length); },
            waiting() { return this.queue.filter((f) => ['queued', 'uploading'].includes(f.status)).slice(0, 3).reverse(); },
            failed() { return this.queue.filter((f) => f.status === 'error'); },
            cloudState() {
                if (this.phase === 'success') return 'success';
                if (this.phase === 'finishing') return 'full';
                return this.phase === 'uploading' ? 'busy' : 'idle';
            },
            title() {
                return { idle: 'Upload files', uploading: 'Uploading files', finishing: 'Almost there', success: 'All files uploaded', partial: 'Some files failed' }[this.phase];
            },
            subtitle() {
                if (this.depth) return 'Release to add ' + (this.dragCount || '') + (this.dragCount === 1 ? ' file' : ' files');
                if (this.phase === 'idle') return 'Audio, video, images, documents, zip and more · up to ' + bytes(CFG.maxUpload);
                if (this.phase === 'finishing') return 'Saving your files…';
                if (this.phase === 'partial') return `${this.doneCount} of ${this.queue.length} uploaded`;
                return `${this.queue.length} ${this.queue.length === 1 ? 'file' : 'files'} · ${bytes(this.total)}`;
            },
        },
        watch: {
            files: { immediate: true, handler() { if (!this.holding) this.syncRecent(); } },
            folder() { this.fresh = []; this.hidden = []; },
        },
        mounted() {
            this.onDrag = (e) => {
                if (!e.dataTransfer || ![...e.dataTransfer.types].includes('Files')) return;
                e.preventDefault();
                if (e.type === 'dragover') return;
                if (document.querySelector('dialog[open]') || this.$el.offsetParent === null || this.booting) { this.depth = 0; return; }
                if (e.type === 'dragenter') { this.depth++; this.dragCount = e.dataTransfer.items.length; }
                if (e.type === 'dragleave') this.depth = Math.max(0, this.depth - 1);
                if (e.type === 'drop') { this.depth = 0; this.add([...e.dataTransfer.files]); }
            };
            ['dragenter', 'dragover', 'dragleave', 'drop'].forEach((t) => window.addEventListener(t, this.onDrag));
        },
        beforeUnmount() {
            ['dragenter', 'dragover', 'dragleave', 'drop'].forEach((t) => window.removeEventListener(t, this.onDrag));
        },
        methods: {
            bytes, extOf,
            raw(item) { return `${CFG.base}/items/${item.id}/raw?v=${encodeURIComponent(item.updated)}`; },
            when(item) { return new Date(item.updated).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); },
            syncRecent() {
                this.recent = [...this.files].sort((a, b) => new Date(b.updated) - new Date(a.updated)).slice(0, 5);
            },
            pick() { this.$refs.input.click(); },
            picked(e) { this.add([...e.target.files]); e.target.value = ''; },
            add(files) {
                if (!files.length) return;
                if (!['uploading'].includes(this.phase)) this.reset();
                const added = files.map((file) => ({
                    key: Math.random(), file, name: file.name, size: file.size, ext: extOf(file.name),
                    src: isImage(extOf(file.name)) ? URL.createObjectURL(file) : null,
                    parent: this.folder, status: 'queued', shown: 0, error: '', xhr: null, id: null,
                }));
                this.queue.push(...added);
                this.run();
            },
            reset() {
                if (this.phase === 'finishing') return;
                this.queue.forEach((f) => f.src && URL.revokeObjectURL(f.src));
                this.queue = [];
                this.phase = 'idle';
                this.level = 0;
            },
            async run() {
                if (this.running) return;
                this.running = true;
                this.phase = 'uploading';
                let next;
                while ((next = this.queue.find((f) => f.status === 'queued'))) {
                    next.status = 'uploading';
                    try {
                        const [saved] = await Promise.all([this.send(next), this.animate(next)]);
                        next.id = saved.id;
                        next.status = 'done';
                    } catch (e) {
                        if (e.message === 'cancelled') continue;
                        next.status = 'error';
                        next.error = e.message;
                        next.shown = 0;
                    }
                    this.level = this.percent;
                }
                if (!this.queue.length) { this.phase = 'idle'; this.level = 0; }
                else if (this.failed.length) { this.phase = 'partial'; await this.reload(); }
                else await this.celebrate();
                this.running = false;
                if (this.queue.some((f) => f.status === 'queued')) this.run();
            },
            /* Moves the bar towards the real progress, no faster than MIN_MS per file. */
            animate(f) {
                return new Promise((resolve) => {
                    let last = performance.now();
                    const step = (now) => {
                        if (f.failed || f.status !== 'uploading') return resolve();
                        f.shown = Math.min(f.sent || 0, f.shown + (reduced() ? 1 : (now - last) / MIN_MS));
                        last = now;
                        this.level = this.percent;
                        f.shown >= 1 ? resolve() : requestAnimationFrame(step);
                    };
                    requestAnimationFrame(step);
                });
            },
            send(f) {
                return new Promise((resolve, reject) => {
                    f.sent = 0;
                    f.failed = false;
                    const fail = (message) => { f.failed = true; reject(new Error(message)); };
                    if (f.size > CFG.maxUpload) return fail('Larger than ' + bytes(CFG.maxUpload));
                    const body = new FormData();
                    body.append('file', f.file);
                    if (f.parent) body.append('parent_id', f.parent);
                    const xhr = (f.xhr = new XMLHttpRequest());
                    xhr.open('POST', CFG.base + '/upload');
                    xhr.setRequestHeader('X-CSRF-TOKEN', CFG.token);
                    xhr.setRequestHeader('Accept', 'application/json');
                    xhr.upload.onprogress = (e) => (f.sent = e.loaded / e.total);
                    xhr.onload = () => {
                        let json = null;
                        try { json = JSON.parse(xhr.responseText); } catch (e) { /* not JSON */ }
                        if (xhr.status === 201 && json) { f.sent = 1; return resolve(json); }
                        fail((json && json.message) || (xhr.status === 413 ? 'Too large for the server' : `Upload failed (${xhr.status})`));
                    };
                    xhr.onerror = () => fail('Connection lost');
                    xhr.onabort = () => fail('cancelled');
                    xhr.send(body);
                });
            },
            remove(f) {
                this.queue.splice(this.queue.indexOf(f), 1);
                if (f.xhr && f.status === 'uploading') { f.status = 'cancelled'; f.xhr.abort(); }
                if (f.src) URL.revokeObjectURL(f.src);
                if (!this.running) {
                    if (!this.queue.length) this.reset();
                    else if (!this.failed.length) this.phase = 'success';
                }
            },
            retry(f) {
                Object.assign(f, { status: 'queued', error: '', shown: 0 });
                this.run();
            },
            async celebrate() {
                const here = this.queue.filter((f) => f.parent === this.folder);
                this.phase = 'finishing';
                this.level = 1;
                this.holding = true;
                await wait(800);
                this.phase = 'success';
                await wait(1200);
                await this.reload();
                const ids = here.map((f) => f.id);
                this.hidden = ids;
                this.syncRecent();
                this.holding = false;
                await this.$nextTick();
                await this.fly(here);
                this.hidden = [];
                this.fresh = ids;
            },
            /* Cards jump out of the cloud and land in their places under "Recent". */
            async fly(files) {
                if (reduced() || !this.$refs.cloud) return;
                const from = this.$refs.cloud.getBoundingClientRect();
                await Promise.all(files.slice(-5).map(async (f, i) => {
                    const card = this.$el.querySelector(`[data-recent="${f.id}"] .fm-tile`);
                    const art = this.$refs.ghosts.querySelector(`[data-ghost="${f.key}"]`);
                    if (!card || !art) return;
                    const to = card.getBoundingClientRect();
                    const x = from.left + from.width / 2 - 24, y = from.top + from.height / 3;
                    const tx = to.left + to.width / 2 - 24, ty = to.top + to.height / 2 - 30;
                    await art.animate([
                        { transform: `translate(${x}px, ${y}px) scale(.6)`, opacity: 0 },
                        { transform: `translate(${x}px, ${y - 60}px) scale(1.15) rotate(-8deg)`, opacity: 1, offset: 0.35 },
                        { transform: `translate(${tx}px, ${ty}px) scale(.9)`, opacity: 1 },
                    ], { duration: 850, delay: i * 180, easing: 'cubic-bezier(.45,.05,.25,1)', fill: 'both' }).finished;
                    art.getAnimations().forEach((a) => a.cancel());
                    this.hidden = this.hidden.filter((id) => id !== f.id);
                    this.fresh.push(f.id);
                }));
            },
        },
        template: `
        <div class="fm-up-wrap"><div class="fm-up">
            <input ref="input" type="file" multiple class="tw:hidden" @change="picked">

            <section class="fm-zone sk-field" :class="['is-' + phase, { 'is-drag': depth, 'is-loading': booting }]"><i class="sk-box" aria-hidden="true"></i>
                <span class="fm-chip">📂 Uploading to {{ folderName }}</span>
                <div class="fm-stage" ref="cloud"><fm-cloud :level="level" :state="cloudState"></fm-cloud></div>

                <div v-if="phase === 'idle'" class="fm-hint">
                    <p class="tw:font-semibold">{{ depth ? 'Release to upload' : 'Drag & drop files here' }}</p>
                    <p class="tw:text-sm tw:opacity-60">or <button class="tw:link tw:link-primary" @click="pick">browse</button> from your device</p>
                </div>
                <template v-else>
                    <div class="fm-stack" v-if="phase === 'uploading'">
                        <i class="fm-ripple"></i>
                        <transition-group name="fm-suck">
                            <div v-for="(f, i) in waiting" :key="f.key" class="fm-stacked" :class="{ 'is-active': f.status === 'uploading' }" :style="{ '--i': waiting.length - 1 - i }">
                                <fm-art :ext="f.ext" :src="f.src"></fm-art>
                            </div>
                        </transition-group>
                    </div>
                    <transition-group name="fm-drop" tag="div" class="fm-failed">
                        <div v-for="f in failed.slice(0, 2)" :key="f.key" class="fm-fallen"><fm-art :ext="f.ext" :src="f.src"></fm-art><em>!</em></div>
                    </transition-group>
                </template>
                <div class="fm-foot"><span>Any file type</span><span>Up to {{ bytes(maxUpload) }} each</span></div>
            </section>

            <aside class="fm-panel">
                <header class="sk-field" :class="{ 'is-loading': booting }"><i class="sk-box" aria-hidden="true"></i>
                    <h2>{{ title }}</h2>
                    <p>{{ subtitle }}</p>
                </header>

                <div v-if="!queue.length" :class="{ 'is-loading': booting }" class="sk-field fm-empty"><i class="sk-box" aria-hidden="true"></i>
                    <div class="fm-pair"><fm-art ext="pdf"></fm-art><fm-art ext="mp4"></fm-art></div>
                    <p class="tw:font-semibold tw:text-sm">Any kind of file</p>
                    <p class="tw:text-xs tw:opacity-60">Up to {{ bytes(maxUpload) }} each</p>
                </div>

                <transition-group v-else name="fm-row" tag="ul" class="fm-rows">
                    <li v-for="(f, i) in queue" :key="f.key" :class="'is-' + f.status" :style="{ '--i': i }">
                        <div class="fm-fill" :style="{ width: f.status === 'uploading' ? f.shown * 100 + '%' : 0 }"></div>
                        <div class="fm-mini"><fm-art :ext="f.ext" :src="f.src"></fm-art></div>
                        <div class="tw:min-w-0 tw:grow">
                            <p class="fm-name">{{ f.name }}</p>
                            <p class="fm-meta">
                                <template v-if="f.status === 'error'">{{ f.error }} · tap Retry</template>
                                <template v-else-if="f.status === 'uploading'">{{ bytes(f.size * f.shown) }} of {{ bytes(f.size) }}</template>
                                <template v-else>{{ bytes(f.size) }} · {{ f.status === 'done' ? 'Uploaded' : 'Up next' }}</template>
                            </p>
                        </div>
                        <span v-if="f.status === 'done'" class="fm-check">✓</span>
                        <button v-else-if="f.status === 'error'" class="fm-retry" @click="retry(f)">⟳ Retry</button>
                        <span v-else-if="f.status === 'uploading'" class="fm-pct">{{ Math.round(f.shown * 100) }}%</span>
                        <button v-if="f.status !== 'done'" class="fm-x" @click="remove(f)" :aria-label="'Remove ' + f.name">✕</button>
                    </li>
                </transition-group>

                <div class="fm-storage">
                    <div class="sk-field" :class="{ 'is-loading': used === null }"><i class="sk-box" aria-hidden="true"></i>
                        <div class="tw:flex tw:justify-between tw:text-xs"><b>Storage</b><span class="tw:opacity-60">{{ bytes(used || 0) }} of {{ bytes(quota) }}</span></div>
                        <div class="fm-meter"><i :style="{ width: Math.max(used / quota * 100, used ? 1 : 0) + '%' }"></i></div>
                    </div>
                </div>

                <div v-if="phase === 'idle'" class="sk-field sk-pill" :class="{ 'is-loading': booting }"><i class="sk-box" aria-hidden="true"></i><button class="fm-cta fm-dark" @click="pick">Browse files</button></div>
                <div v-else-if="phase === 'uploading'" class="fm-cta fm-progress" role="progressbar" :aria-valuenow="Math.round(percent * 100)">
                    <div class="fm-label"><span>Uploading {{ position }} of {{ queue.length }}</span><span>{{ Math.round(percent * 100) }}%</span></div>
                    <div class="fm-label fm-over" aria-hidden="true" :style="{ clipPath: 'inset(0 ' + (100 - percent * 100) + '% 0 0)' }"><span>Uploading {{ position }} of {{ queue.length }}</span><span>{{ Math.round(percent * 100) }}%</span></div>
                </div>
                <button v-else-if="phase === 'finishing'" class="fm-cta fm-blue fm-shimmer" disabled>Finishing up…</button>
                <button v-else class="fm-cta fm-blue" @click="reset">✓ Done</button>
            </aside>

            <section class="fm-recent">
                <header class="sk-field" :class="{ 'is-loading': booting }"><i class="sk-box" aria-hidden="true"></i>
                    <h3>Recent in {{ folderName }} <span>{{ files.length }} {{ files.length === 1 ? 'file' : 'files' }}</span></h3>
                    <button class="tw:link tw:link-primary tw:link-hover tw:text-sm" @click="$emit('view-all')">View all ›</button>
                </header>
                <div v-if="loading" class="fm-strip"><div v-for="n in 5" :key="n" class="fm-card"><div class="fm-sk fm-sk-tile"></div><div class="fm-sk fm-sk-text"></div><div class="fm-sk fm-sk-text fm-sk-short"></div></div></div>
                <p v-else-if="!recent.length" class="tw:text-sm tw:opacity-60">No files here yet.</p>
                <transition-group v-else name="fm-slide" tag="div" class="fm-strip">
                    <button v-for="item in recent" :key="item.id" class="fm-card" :class="{ 'is-hidden': hidden.includes(item.id) }" :data-recent="item.id" @click="$emit('open', item)">
                        <span v-if="fresh.includes(item.id)" class="fm-new">New</span>
                        <div class="fm-tile"><fm-art :ext="item.extension" :src="raw(item)"></fm-art></div>
                        <p class="fm-name">{{ item.name }}</p>
                        <p class="fm-meta">{{ bytes(item.size) }} · {{ when(item) }}</p>
                    </button>
                </transition-group>
            </section>

            <teleport to="body"><div ref="ghosts" class="fm-ghosts" aria-hidden="true">
                <div v-for="f in queue" :key="f.key" :data-ghost="f.key"><fm-art :ext="f.ext" :src="f.src"></fm-art></div>
            </div></teleport>
        </div></div>`,
    };
})();
