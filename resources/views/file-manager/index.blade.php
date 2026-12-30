@extends('layout.master')

@section('title')
{{ __('File Manager') }}
@endsection

@section('main_content')
@php $fmFile = fn ($f) => route('fm.asset', $f) . '?v=' . @filemtime(public_path("vendor/file-manager/$f")); @endphp
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/datatables.net-dt@2/css/dataTables.dataTables.min.css">
<link rel="stylesheet" href="{{ $fmFile('tailwind.css') }}">
<link rel="stylesheet" href="{{ $fmFile('fm.css') }}">
<div class="page-content fm-page" data-theme="light">
    <div class="container-fluid">
        <div id="fm-app">
            <div class="fm-shell">
                <div class="fm-sk fm-sk-head"></div>
                <div class="fm-sk fm-sk-zone"></div>
                <div class="fm-grid">@for ($i = 0; $i < 10; $i++)<div class="fm-sk fm-sk-tile"></div>@endfor</div>
            </div>
        </div>
    </div>
</div>

<script type="text/x-template" id="fm-template">
@verbatim
<div class="fm-shell">
    <header class="fm-hero sk-field" :class="{ 'is-loading': booting }">
        <i class="sk-box" aria-hidden="true"></i>
        <div>
            <div class="fm-hero-top">
                <div class="tw:min-w-0">
                    <nav class="fm-crumbs" aria-label="Breadcrumb">
                        <a :href="home"><fm-i n="home"></fm-i>Dashboard</a> <span>/</span>
                        <button @click="open(null)" :class="{ 'is-drop-target': dropId === 0 }" @dragover="dragOver($event, null)" @dragleave="dropId = null" @drop="dropOn($event, null)">My files</button>
                        <template v-for="c in (view === 'folder' ? crumbs : [])" :key="c.id">
                            <span>/</span>
                            <button @click="open(c.id)" :class="{ 'is-drop-target': dropId === c.id }" @dragover="dragOver($event, c)" @dragleave="dropId = null" @drop="dropOn($event, c)">{{ c.name }}</button>
                        </template>
                    </nav>
                    <h1 class="fm-title">{{ title }}</h1>
                    <p class="fm-summary">{{ summary }}</p>
                </div>
                <div class="fm-actions" v-if="view === 'folder'">
                    <button class="fm-glass" @click="ask('folder')"><fm-i n="folderPlus"></fm-i>New folder</button>
                    <button class="fm-glass" @click="ask('file')"><fm-i n="filePlus"></fm-i>New file</button>
                    <button class="fm-glass is-solid" @click="$refs.uploader.pick()"><fm-i n="upload"></fm-i>Upload</button>
                </div>
            </div>
            <label class="fm-command">
                <fm-i n="spark"></fm-i>
                <input ref="search" v-model="query" type="search" placeholder="Search this view by name…" aria-label="Search">
                <span class="fm-kbd">⌘ K</span>
            </label>
            <div class="fm-stats">
                <div class="fm-stat"><small>Folders</small><b>{{ counts.folder }}</b></div>
                <div class="fm-stat"><small>Files</small><b>{{ items.length - counts.folder }}</b></div>
                <div class="fm-stat"><small>Storage</small><b>{{ bytes(used || 0) }}</b>
                    <div class="fm-meter"><i :style="{ width: Math.min(100, Math.max((used || 0) / quota * 100, used ? 2 : 0)) + '%' }"></i></div>
                </div>
            </div>
        </div>
    </header>

    <nav class="sk-field fm-tabs" :class="{ 'is-loading': booting }" aria-label="File views">
        <i class="sk-box" aria-hidden="true"></i>
        <button v-for="v in views" :key="v.id" :class="{ 'is-on': view === v.id }" @click="go(v.id)"><fm-i :n="v.icon"></fm-i>{{ v.label }}</button>
    </nav>

    <fm-uploader ref="uploader" v-show="view === 'folder'" :folder="folder" :folder-name="title" :files="folderFiles"
        :used="used" :quota="quota" :booting="booting" :reload="reload" :loading="loading"
        @open="activate" @view-all="go('recent')"></fm-uploader>

    <main class="fm-browser" @contextmenu="backgroundMenu">
        <div class="fm-toolbar sk-field" :class="{ 'is-loading': booting }">
            <i class="sk-box" aria-hidden="true"></i>
            <div class="fm-pills" role="group" aria-label="Filter by type">
                <button v-for="t in types" :key="t.id" class="fm-pill" :class="{ 'is-on': filter === t.id }" @click="filter = t.id">{{ t.label }} <em>{{ counts[t.id || 'all'] }}</em></button>
            </div>
            <div class="fm-tools">
                <button v-if="visible.length" class="tw:btn tw:btn-sm tw:rounded-full" @click="selectAll">{{ allSelected ? 'Clear selection' : 'Select all' }}</button>
                <div class="tw:join" role="group" aria-label="Layout">
                    <button class="tw:btn tw:btn-sm tw:join-item" :class="{ 'tw:btn-active': mode === 'grid' }" @click="mode = 'grid'" title="Grid view" aria-label="Grid view"><fm-i n="grid"></fm-i></button>
                    <button class="tw:btn tw:btn-sm tw:join-item" :class="{ 'tw:btn-active': mode === 'list' }" @click="mode = 'list'" title="List view" aria-label="List view"><fm-i n="list"></fm-i></button>
                </div>
            </div>
        </div>

        <div v-if="loading && mode === 'grid'" class="fm-grid">
            <div v-for="n in 10" :key="n" class="fm-card"><div class="fm-sk fm-sk-tile"></div><div class="fm-sk fm-sk-text"></div><div class="fm-sk fm-sk-text fm-sk-short"></div></div>
        </div>
        <div v-if="loading && mode === 'list'">
            <div v-for="n in 6" :key="n" class="fm-sk-row"><div class="fm-sk fm-sk-dot"></div><div class="fm-sk fm-sk-text"></div><div class="fm-sk fm-sk-text fm-sk-short"></div></div>
        </div>

        <div v-if="!loading && !visible.length" class="fm-empty-state">
            <span><fm-i n="spark"></fm-i></span>
            <p class="tw:font-bold">{{ query || filter ? 'No matching items' : view === 'folder' ? 'This folder is empty' : 'Nothing here yet' }}</p>
            <p class="tw:text-sm tw:opacity-60">{{ query || filter ? 'Try clearing your search or type filter.' : 'Drop files above, or create a folder to get started.' }}</p>
        </div>

        <div v-show="!loading && mode === 'grid' && visible.length" class="fm-grid" :class="{ 'is-picking': selected.length }">
            <div v-for="item in visible" :key="item.id + '-' + item.updated" class="fm-card" :data-id="item.id"
                :class="{ 'is-selected': isSelected(item), 'is-cut': isCut(item), 'is-drop-target': dropId === item.id }"
                :draggable="view === 'folder'" @dragstart="dragStart($event, item)" @dragend="dragEnd"
                @dragover="item.is_folder && dragOver($event, item)" @dragleave="dropId = null" @drop="item.is_folder && dropOn($event, item)"
                @contextmenu.prevent.stop="openMenu($event, item)">
                <button class="fm-pick" @click="toggle(item, $event)" :aria-pressed="isSelected(item)" :aria-label="'Select ' + item.name">✓</button>
                <button class="fm-tile" @click="tap(item, $event)" :aria-label="'Open ' + item.name"><fm-thumb :item="item" :url="raw(item)"></fm-thumb></button>
                <div class="tw:flex tw:items-start tw:gap-1.5">
                    <div class="tw:min-w-0 tw:grow tw:cursor-pointer" @click="tap(item, $event)">
                        <p class="fm-name" :title="item.name">{{ item.name }}</p>
                        <p class="fm-meta"><span class="fm-kind" :class="{ 'is-folder': item.is_folder }">{{ item.is_folder ? 'FOLDER' : (item.extension || 'file').toUpperCase() }}</span><span v-if="!item.is_folder">{{ bytes(item.size) }}</span></p>
                    </div>
                    <button class="fm-more" @click.stop="openMenu($event, item)" :aria-label="'Actions for ' + item.name"><fm-i n="more"></fm-i></button>
                </div>
            </div>
        </div>

        <div v-show="!loading && mode === 'list' && visible.length" class="tw:overflow-x-auto">
            <table ref="table" class="tw:table tw:table-sm tw:w-full">
                <thead><tr><th></th><th>Name</th><th>Type</th><th>Size</th><th>Modified</th><th></th></tr></thead>
            </table>
        </div>
    </main>

    <transition name="fm-dock">
        <div v-if="selected.length" class="fm-dock" role="toolbar" aria-label="Selection actions">
            <b>{{ selected.length }} selected</b>
            <template v-if="view === 'trash'">
                <button @click="run('restore', selected)"><fm-i n="restore"></fm-i>Restore</button>
                <button class="is-danger" @click="ask('force')"><fm-i n="trash"></fm-i>Delete forever</button>
            </template>
            <template v-else>
                <button @click="hold('copy', selected)"><fm-i n="copy"></fm-i>Copy</button>
                <button @click="hold('move', selected)"><fm-i n="cut"></fm-i>Cut</button>
                <button @click="ask('copyTo')"><fm-i n="copyTo"></fm-i>Copy to…</button>
                <button @click="ask('moveTo')"><fm-i n="move"></fm-i>Move to…</button>
                <button class="is-danger" @click="ask('delete')"><fm-i n="trash"></fm-i>Delete</button>
            </template>
            <button @click="selected = []" aria-label="Clear selection">✕</button>
        </div>
        <div v-else-if="clip && view === 'folder'" class="fm-dock" role="toolbar" aria-label="Clipboard">
            <b>{{ clip.ids.length }} {{ clip.ids.length === 1 ? 'item' : 'items' }} ready to {{ clip.action }}</b>
            <button class="is-main" :disabled="busy" @click="paste(folder)"><fm-i n="paste"></fm-i>Paste here</button>
            <button @click="clip = null">Cancel</button>
        </div>
    </transition>

    <div v-if="ctx" class="fm-menu" ref="menu" :style="{ left: ctx.x + 'px', top: ctx.y + 'px' }" role="menu" @contextmenu.prevent>
        <template v-if="!ctx.item">
            <button @click="ask('folder')"><fm-i n="folderPlus"></fm-i>New folder</button>
            <button @click="ask('file')"><fm-i n="filePlus"></fm-i>New file</button>
            <button v-if="clip" @click="paste(folder)"><fm-i n="paste"></fm-i>Paste <kbd>⌘V</kbd></button>
            <button @click="selectAll(); ctx = null"><fm-i n="grid"></fm-i>Select all <kbd>⌘A</kbd></button>
        </template>
        <template v-else-if="view === 'trash'">
            <button @click="run('restore', targets())"><fm-i n="restore"></fm-i>Restore</button>
            <button class="is-danger" @click="ask('force', ctx.item)"><fm-i n="trash"></fm-i>Delete forever</button>
        </template>
        <template v-else>
            <button @click="activate(ctx.item); ctx = null"><fm-i n="eye"></fm-i>Open</button>
            <a v-if="!ctx.item.is_folder" :href="raw(ctx.item, true)" @click="ctx = null"><fm-i n="download"></fm-i>Download</a>
            <button v-if="ctx.item.url" @click="copyLink(ctx.item)"><fm-i n="link"></fm-i>Copy public link</button>
            <hr>
            <button @click="hold('copy', targets())"><fm-i n="copy"></fm-i>Copy <kbd>⌘C</kbd></button>
            <button @click="hold('move', targets())"><fm-i n="cut"></fm-i>Cut <kbd>⌘X</kbd></button>
            <button v-if="clip && ctx.item.is_folder" @click="paste(ctx.item.id)"><fm-i n="paste"></fm-i>Paste into folder</button>
            <button @click="duplicate(ctx.item)"><fm-i n="copyTo"></fm-i>Duplicate</button>
            <button @click="ask('copyTo', ctx.item)"><fm-i n="copyTo"></fm-i>Copy to…</button>
            <button @click="ask('moveTo', ctx.item)"><fm-i n="move"></fm-i>Move to…</button>
            <button @click="ask('rename', ctx.item)"><fm-i n="rename"></fm-i>Rename</button>
            <hr>
            <button class="is-danger" @click="ask('delete', ctx.item)"><fm-i n="trash"></fm-i>Delete</button>
        </template>
    </div>

    <dialog ref="form" class="tw:modal">
        <div class="tw:modal-box fm-modal">
            <h3 class="tw:font-bold tw:text-lg tw:mb-3">{{ form.title }}</h3>
            <form @submit.prevent="submit" class="tw:space-y-3">
                <input v-if="['folder','file','rename'].includes(form.kind)" ref="name" v-model="form.name" class="tw:input tw:w-full" placeholder="Name" maxlength="200" required>
                <template v-if="form.kind === 'file'">
                    <select v-model="form.type" class="tw:select tw:w-full">
                        <option value="txt">Text file (.txt)</option>
                        <option value="docx">Microsoft Word (.docx)</option>
                        <option value="pdf">PDF (.pdf)</option>
                    </select>
                    <textarea v-model="form.content" class="tw:textarea tw:w-full tw:h-40" placeholder="Content (optional)"></textarea>
                    <p v-if="form.type === 'pdf'" class="tw:text-xs tw:opacity-60">PDF creation supports English and Spanish characters. Use Word or text for Hindi or Urdu.</p>
                </template>
                <div v-if="form.kind === 'copyTo' || form.kind === 'moveTo'" class="fm-tree" role="listbox" aria-label="Destination folder">
                    <button v-for="f in tree" :key="f.id ?? 0" type="button" role="option" :aria-selected="form.target === f.id" :class="{ 'is-on': form.target === f.id }" :style="{ paddingLeft: .6 + f.depth * 1.1 + 'rem' }" @click="form.target = f.id"><fm-i :n="f.id ? 'folder' : 'home'"></fm-i>{{ f.name }}</button>
                </div>
                <p v-if="form.message" class="tw:text-sm tw:opacity-80">{{ form.message }}</p>
                <p v-if="form.error" class="tw:text-error tw:text-sm">{{ form.error }}</p>
                <div class="tw:modal-action">
                    <button type="button" class="tw:btn" @click="$refs.form.close()">Cancel</button>
                    <button class="tw:btn" :class="form.danger ? 'tw:btn-error' : 'tw:btn-primary'" :disabled="busy">
                        <span v-if="busy" class="tw:loading tw:loading-spinner tw:loading-xs"></span>{{ form.ok }}
                    </button>
                </div>
            </form>
        </div>
    </dialog>

    <dialog ref="preview" class="tw:modal" @close="closed">
        <div class="tw:modal-box tw:max-w-4xl tw:w-11/12 fm-modal">
            <div class="tw:flex tw:gap-2 tw:items-center tw:mb-3" v-if="pv">
                <h3 class="tw:font-bold tw:grow tw:truncate">{{ pv.item.name }}</h3>
                <button v-if="pv.item.url && view !== 'trash'" class="tw:btn tw:btn-sm" @click="copyLink(pv.item)">Copy link</button>
                <a class="tw:btn tw:btn-sm" :href="raw(pv.item, true)">Download</a>
                <button class="tw:btn tw:btn-sm tw:btn-circle" @click="$refs.preview.close()" aria-label="Close">✕</button>
            </div>
            <div v-if="pv && pv.loading"><div class="fm-sk fm-sk-preview"></div><div class="fm-sk fm-sk-text"></div></div>
            <template v-if="pv">
                <p v-if="pv.error" class="tw:text-error">{{ pv.error }}</p>
                <img v-if="pv.kind === 'image'" :src="raw(pv.item)" class="tw:mx-auto tw:max-h-[70vh] fm-preview-media" :class="{ 'tw:hidden': pv.loading }" @load="pv.loading = false" @error="fail">
                <video v-if="pv.kind === 'video'" :src="raw(pv.item)" controls class="tw:w-full tw:max-h-[70vh] fm-preview-media" @loadedmetadata="pv.loading = false" @error="fail"></video>
                <audio v-if="pv.kind === 'audio'" :src="raw(pv.item)" controls class="tw:w-full" @loadedmetadata="pv.loading = false" @error="fail"></audio>
                <template v-if="pv.kind === 'text' && !pv.loading && !pv.error">
                    <textarea v-model="pv.text" class="tw:textarea tw:w-full tw:h-[60vh] tw:font-mono tw:text-sm" :readonly="view === 'trash'"></textarea>
                    <p v-if="pv.saveError" class="tw:text-error tw:text-sm">{{ pv.saveError }}</p>
                    <div class="tw:text-right tw:mt-2" v-if="view !== 'trash'"><button class="tw:btn tw:btn-primary tw:btn-sm" @click="saveText" :disabled="busy">Save changes</button></div>
                </template>
                <p v-if="pv.kind === 'none'">No preview for this file type. Use Download to open it.</p>
            </template>
            <div ref="doc" class="tw:max-h-[70vh] tw:overflow-auto"></div>
        </div>
    </dialog>

    <div class="tw:toast tw:toast-top tw:z-50" role="status"><div v-if="toast" class="tw:alert" :class="toast.ok ? 'tw:alert-success' : 'tw:alert-error'">{{ toast.text }}</div></div>
</div>
@endverbatim
</script>
@endsection

@push('scripts')
<script>
    window.FM = {!! json_encode(['base' => route('fm.index'), 'home' => route('dashboard'), 'token' => csrf_token(), 'maxUpload' => (int) config('filemanager.max_upload') * 1024], JSON_HEX_TAG) !!};

    (function () {
        var cdn = 'https://cdn.jsdelivr.net/npm/';

        function load(src) {
            return new Promise(function (resolve, reject) {
                var script = document.createElement('script');
                script.src = src;
                script.onload = resolve;
                script.onerror = function () { reject(new Error('Could not load ' + src)); };
                document.body.appendChild(script);
            });
        }
        function next(src) { return function () { return load(src); }; }
        function showError(message) {
            var box = document.getElementById('fm-app');
            if (!box) return;
            box.textContent = 'File manager could not start. ' + message;
            box.style.cssText = 'padding:2rem;color:#b42318;font-weight:600';
        }
        function start() {
            (window.jQuery ? Promise.resolve() : load(cdn + 'jquery@3/dist/jquery.min.js'))
                .then(next(cdn + 'datatables.net@2/js/dataTables.min.js'))
                .then(next(cdn + 'vue@3/dist/vue.global.prod.js'))
                .then(next({!! json_encode($fmFile('uploader.js')) !!}))
                .then(next({!! json_encode($fmFile('app.js')) !!}))
                .then(function () {
                    var box = document.getElementById('fm-app');
                    if (!box || box.dataset.ready !== '1') {
                        showError('Open the browser console (F12) to see the error.');
                        return;
                    }
                    load(cdn + 'jszip@3/dist/jszip.min.js')
                        .then(next(cdn + 'docx-preview@0.3/dist/docx-preview.min.js'))
                        .catch(function () {});
                })
                .catch(function (error) { showError(error.message); });
        }

        if (document.readyState === 'complete') start();
        else window.addEventListener('load', start);
    })();
</script>
@endpush
