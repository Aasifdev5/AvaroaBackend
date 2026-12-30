<?php

namespace App\Http\Controllers;

use App\Models\FmItem;
use App\Models\User;
use App\Support\FmStorage;
use App\Support\SimpleDocuments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

class FileManagerController extends Controller
{
    /**
     * Any file type can be uploaded. Only these are opened inside the browser;
     * everything else is sent as a download, so uploaded code never runs.
     */
    private const INLINE = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'bmp' => 'image/bmp', 'pdf' => 'application/pdf',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'aac' => 'audio/aac', 'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg', 'flac' => 'audio/flac',
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
    ];

    /** Shown and edited as plain text (HTML, JS, PHP and the like are never rendered). */
    private const TEXT = [
        'txt', 'csv', 'md', 'log', 'json', 'xml', 'html', 'css', 'js', 'ts', 'vue', 'php', 'sql',
        'yml', 'yaml', 'ini', 'env', 'sh', 'py', 'java', 'kt', 'dart',
    ];

    public function index()
    {
        $user_session = User::where('id', Session::get('LoggedIn'))->first();

        return view('file-manager.index', compact('user_session'));
    }

    public function list(Request $request)
    {
        $view = $request->query('view', 'folder');
        $folder = null;
        $crumbs = [];

        if ($view === 'folder') {
            if ($request->filled('folder')) {
                $folder = $this->liveFolder((int) $request->query('folder'));
                for ($node = $folder; $node; $node = $node->parent_id ? FmItem::find($node->parent_id) : null) {
                    array_unshift($crumbs, ['id' => $node->id, 'name' => $node->name]);
                }
            }
            $items = FmItem::where('parent_id', $folder?->id)->orderByDesc('is_folder')->orderBy('name')->get();
        } elseif ($view === 'trash') {
            $items = FmItem::onlyTrashed()->latest('deleted_at')->get();
        } else {
            $hidden = $this->hiddenFolderIds();
            $query = FmItem::where('is_folder', false)
                ->where(fn ($q) => $q->whereNull('parent_id')->orWhereNotIn('parent_id', $hidden))
                ->latest('updated_at');
            $items = $view === 'recent' ? $query->limit(30)->get() : $query->get();
        }

        return response()->json([
            'items'  => $items->map(fn (FmItem $i) => $this->present($i))->values(),
            'crumbs' => $crumbs,
            'used'   => (int) FmItem::withTrashed()->sum('size'),
            'quota'  => (int) config('filemanager.quota'),
        ]);
    }

    /** Flat list of folders for the "Move to" picker. */
    public function folders()
    {
        $hidden = $this->hiddenFolderIds();

        return response()->json(
            FmItem::where('is_folder', true)->whereNotIn('id', $hidden)->orderBy('name')
                ->get(['id', 'parent_id', 'name'])
        );
    }

    public function storeFolder(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:200', 'parent_id' => 'nullable|integer']);
        $parent = $this->parentId($data['parent_id'] ?? null);

        $item = FmItem::create([
            'parent_id' => $parent,
            'is_folder' => true,
            'name'      => $this->uniqueName($parent, $this->cleanName($data['name'])),
        ]);

        return response()->json($this->present($item), 201);
    }

    public function storeFile(Request $request)
    {
        $data = $request->validate([
            'name'      => 'required|string|max:200',
            'type'      => 'required|in:txt,docx,pdf',
            'content'   => 'nullable|string|max:500000',
            'parent_id' => 'nullable|integer',
        ]);
        $parent = $this->parentId($data['parent_id'] ?? null);
        $type = $data['type'];
        $text = $data['content'] ?? '';

        $bytes = match ($type) {
            'docx' => SimpleDocuments::docx($text),
            'pdf'  => SimpleDocuments::pdf($text),
            default => $text,
        };
        $this->assertQuota(strlen($bytes));

        $base = preg_replace('/\.' . $type . '$/i', '', $this->cleanName($data['name']));
        $path = FmStorage::newPath($type);
        abort_unless($this->disk()->put($path, $bytes), 500, 'The file could not be saved.');

        $item = FmItem::create([
            'parent_id' => $parent,
            'name'      => $this->uniqueName($parent, "$base.$type"),
            'extension' => $type,
            'size'      => strlen($bytes),
            'path'      => $path,
        ]);

        return response()->json($this->present($item), 201);
    }

    public function upload(Request $request)
    {
        $request->validate([
            'file'      => 'required|file|max:' . config('filemanager.max_upload'),
            'parent_id' => 'nullable|integer',
        ]);
        $file = $request->file('file');
        $size = $file->getSize();
        $this->assertQuota($size);

        $parent = $this->parentId($request->input('parent_id'));
        $name = $this->cleanName($file->getClientOriginalName());
        $ext = $this->extensionOf($name);

        $path = FmStorage::newPath($ext);
        $stream = fopen($file->getRealPath(), 'r');
        $saved = $this->disk()->writeStream($path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }
        abort_unless($saved, 500, 'The file could not be saved.');

        $item = FmItem::create([
            'parent_id' => $parent,
            'name'      => $this->uniqueName($parent, $name),
            'extension' => $ext,
            'size'      => $size,
            'path'      => $path,
        ]);

        return response()->json($this->present($item), 201);
    }

    public function rename(Request $request, int $id)
    {
        $data = $request->validate(['name' => 'required|string|max:200']);
        $item = FmItem::findOrFail($id);
        $name = $this->cleanName($data['name']);

        // A file keeps its extension so that it still opens correctly.
        if (! $item->is_folder && $item->extension && $this->extensionOf($name) !== $item->extension) {
            $name .= '.' . $item->extension;
        }
        $item->update(['name' => $this->uniqueName($item->parent_id, $name, $item->id)]);

        return response()->json($this->present($item));
    }

    public function move(Request $request, int $id)
    {
        $data = $request->validate(['parent_id' => 'nullable|integer']);
        $item = FmItem::findOrFail($id);
        $target = $this->parentId($data['parent_id'] ?? null);

        $this->assertNotInside($target, $item->id);
        $item->update(['parent_id' => $target, 'name' => $this->uniqueName($target, $item->name, $item->id)]);

        return response()->json($this->present($item));
    }

    public function updateContent(Request $request, int $id)
    {
        $data = $request->validate(['content' => 'nullable|string|max:500000']);
        $item = FmItem::findOrFail($id);
        abort_unless(in_array($item->extension, self::TEXT, true), 422, 'Only text files can be edited.');

        $text = $data['content'] ?? '';
        $this->assertQuota(strlen($text) - $item->size);
        FmStorage::adopt($item->path);
        $this->disk()->put($item->path, $text);
        $item->update(['size' => strlen($text)]);

        return response()->json($this->present($item));
    }

    public function destroy(int $id)
    {
        FmItem::findOrFail($id)->delete(); // to Trash

        return response()->json(['ok' => true]);
    }

    public function restore(int $id)
    {
        $item = FmItem::onlyTrashed()->findOrFail($id);
        $parent = $item->parent_id;
        if ($parent && in_array($parent, $this->hiddenFolderIds(), true)) {
            $parent = null; // its folder is still in Trash, so restore to Home
        }
        $item->parent_id = $parent;
        $item->name = $this->uniqueName($parent, $item->name, $item->id);
        $item->restore();

        return response()->json($this->present($item));
    }

    public function forceDelete(int $id)
    {
        $this->purge(FmItem::onlyTrashed()->findOrFail($id));

        return response()->json(['ok' => true]);
    }

    /** Copy, move, trash, restore or permanently delete several items in one request. */
    public function bulk(Request $request)
    {
        $data = $request->validate([
            'action'    => 'required|in:copy,move,delete,restore,force',
            'ids'       => 'required|array|min:1|max:500',
            'ids.*'     => 'integer',
            'parent_id' => 'nullable|integer',
        ]);
        $action = $data['action'];

        if (in_array($action, ['restore', 'force'], true)) {
            foreach ($data['ids'] as $id) {
                // A parent deleted earlier in this loop may already have removed this one.
                if (FmItem::onlyTrashed()->whereKey($id)->exists()) {
                    $action === 'restore' ? $this->restore($id) : $this->forceDelete($id);
                }
            }

            return response()->json(['ok' => true]);
        }

        $items = FmItem::whereIn('id', $data['ids'])->get();
        abort_if($items->isEmpty(), 404, 'Those items no longer exist.');

        if ($action === 'delete') {
            $items->each->delete();

            return response()->json(['ok' => true]);
        }

        $target = $this->parentId($data['parent_id'] ?? null);
        foreach ($items->where('is_folder', true) as $folder) {
            $this->assertNotInside($target, $folder->id);
        }
        if ($action === 'copy') {
            $this->assertQuota($items->sum(fn (FmItem $i) => $this->treeSize($i)));
        }

        $written = [];
        try {
            DB::transaction(function () use ($items, $action, $target, &$written) {
                foreach ($items as $item) {
                    if ($action === 'copy') {
                        $this->duplicate($item, $target, $written);
                    } elseif ($item->parent_id !== $target) {
                        $item->update(['parent_id' => $target, 'name' => $this->uniqueName($target, $item->name, $item->id)]);
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->disk()->delete($written); // no half-finished copies on disk
            throw $e;
        }

        return response()->json(['ok' => true]);
    }

    /** Serves the page's own CSS and JS, so ASSET_URL settings cannot break them. */
    public function asset(string $file)
    {
        $path = public_path("vendor/file-manager/$file");
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type'  => str_ends_with($file, '.css') ? 'text/css' : 'application/javascript',
            'Cache-Control' => 'private, max-age=31536000',
        ]);
    }

    public function raw(Request $request, int $id)
    {
        $item = FmItem::withTrashed()->where('is_folder', false)->findOrFail($id);
        FmStorage::adopt($item->path);
        abort_unless($this->disk()->exists($item->path), 404);

        $type = self::INLINE[$item->extension] ?? null;
        if (in_array($item->extension, self::TEXT, true)) {
            $type = 'text/plain; charset=UTF-8';
        }
        $inline = $type !== null && ! $request->boolean('download');
        $headers = [
            'Content-Type' => $inline ? $type : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ];

        // response()->file() supports Range requests, which video seeking needs (local disk).
        $response = response()->file($this->disk()->path($item->path), $headers);
        $response->setContentDisposition(
            $inline ? 'inline' : 'attachment',
            $item->name,
            preg_replace('/[^\x20-\x7e]|[%\/\\\\]/', '_', $item->name)
        );

        return $response;
    }

    /* ---------- helpers ---------- */

    private function disk()
    {
        return FmStorage::disk();
    }

    private function present(FmItem $item): array
    {
        return [
            'id'        => $item->id,
            'parent_id' => $item->parent_id,
            'is_folder' => $item->is_folder,
            'name'      => $item->name,
            'extension' => (string) $item->extension,
            'size'      => $item->size,
            'url'       => $item->is_folder ? null : FmStorage::url($item->path),
            'updated'   => $item->updated_at?->toIso8601String(),
        ];
    }

    /** Folders that are in Trash, plus everything nested under them. */
    private function hiddenFolderIds(): array
    {
        $folders = FmItem::withTrashed()->where('is_folder', true)->get(['id', 'parent_id', 'deleted_at']);
        $children = $folders->groupBy(fn ($f) => (int) $f->parent_id);
        $queue = $folders->filter(fn ($f) => $f->deleted_at !== null)->pluck('id')->all();
        $hidden = [];

        while ($queue) {
            $id = array_pop($queue);
            if (isset($hidden[$id])) {
                continue;
            }
            $hidden[$id] = true;
            foreach ($children->get($id, []) as $child) {
                $queue[] = $child->id;
            }
        }

        return array_keys($hidden);
    }

    private function liveFolder(int $id): FmItem
    {
        abort_if(in_array($id, $this->hiddenFolderIds(), true), 404, 'Folder not found.');

        return FmItem::where('is_folder', true)->findOrFail($id);
    }

    private function parentId($id): ?int
    {
        return $id ? $this->liveFolder((int) $id)->id : null;
    }

    private function extensionOf(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        // Unusual or very long endings are treated as "no extension" (the name is kept as it is).
        return preg_match('/^[a-z0-9]{1,10}$/', $ext) ? $ext : '';
    }

    private function cleanName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '', $name) ?? '';
        $name = trim($name, " .");
        abort_if($name === '', 422, 'Please enter a valid name.');

        return mb_substr($name, -200);
    }

    private function uniqueName(?int $parent, string $name, ?int $ignore = null): string
    {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $base = $ext === '' ? $name : mb_substr($name, 0, -(mb_strlen($ext) + 1));
        $candidate = $name;

        for ($i = 1; FmItem::where('parent_id', $parent)->where('name', $candidate)
            ->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))->exists(); $i++) {
            $candidate = $ext === '' ? "$base ($i)" : "$base ($i).$ext";
        }

        return $candidate;
    }

    private function assertQuota(int $extra): void
    {
        $used = (int) FmItem::withTrashed()->sum('size');
        abort_if($used + $extra > config('filemanager.quota'), 422, 'Storage limit reached.');
    }

    private function assertNotInside(?int $target, int $folderId): void
    {
        for ($node = $target; $node; $node = FmItem::find($node)?->parent_id) {
            abort_if($node === $folderId, 422, 'A folder cannot be placed inside itself.');
        }
    }

    private function treeSize(FmItem $item): int
    {
        return $item->is_folder
            ? (int) FmItem::where('parent_id', $item->id)->get()->sum(fn (FmItem $c) => $this->treeSize($c))
            : $item->size;
    }

    private function duplicate(FmItem $item, ?int $parent, array &$written): void
    {
        $path = null;
        if (! $item->is_folder) {
            FmStorage::adopt($item->path);
            $path = FmStorage::newPath((string) $item->extension);
            abort_unless($this->disk()->copy($item->path, $path), 500, "Could not copy {$item->name}.");
            $written[] = $path;
        }

        $copy = FmItem::create([
            'parent_id' => $parent,
            'is_folder' => $item->is_folder,
            'name'      => $this->uniqueName($parent, $item->name),
            'extension' => $item->extension,
            'size'      => $item->size,
            'path'      => $path,
        ]);

        if ($item->is_folder) {
            foreach (FmItem::where('parent_id', $item->id)->get() as $child) {
                $this->duplicate($child, $copy->id, $written);
            }
        }
    }

    private function purge(FmItem $root): void
    {
        $ids = [$root->id];
        for ($level = [$root->id]; $level;) {
            $level = FmItem::withTrashed()->whereIn('parent_id', $level)->pluck('id')->all();
            array_push($ids, ...$level);
        }
        $paths = FmItem::withTrashed()->whereIn('id', $ids)->whereNotNull('path')->pluck('path')->all();

        DB::transaction(function () use ($ids) {
            foreach (array_reverse($ids) as $id) {
                FmItem::withTrashed()->where('id', $id)->forceDelete();
            }
        });
        array_map([FmStorage::class, 'adopt'], $paths);
        $this->disk()->delete($paths);
    }
}
