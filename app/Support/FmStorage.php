<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Files live in public/uploads/file-manager.
 * Only the types below keep their extension (and so get a direct public link).
 * Everything else (php, html, svg, js ...) is saved without one, so the web
 * server never runs or renders an upload.
 */
class FmStorage
{
    private const LINKABLE = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'pdf', 'txt', 'csv',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', '7z',
        'mp3', 'wav', 'aac', 'm4a', 'ogg', 'flac', 'mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi',
    ];

    public static function disk(): Filesystem
    {
        return Storage::build(['driver' => 'local', 'root' => config('filemanager.root'), 'visibility' => 'public']);
    }

    public static function newPath(string $ext): string
    {
        self::guard();

        return 'file-manager/' . Str::uuid() . (in_array($ext, self::LINKABLE, true) ? ".$ext" : '');
    }

    public static function url(?string $path): ?string
    {
        return $path && pathinfo($path, PATHINFO_EXTENSION) !== ''
            ? config('filemanager.url') . '/' . $path
            : null;
    }

    /** Files uploaded by the earlier version sit on the private disk: move them across when first used. */
    public static function adopt(string $path): void
    {
        $old = Storage::disk('local');
        if (self::disk()->exists($path) || ! $old->exists($path)) {
            return;
        }
        self::guard();
        $stream = $old->readStream($path);
        $saved = self::disk()->writeStream($path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }
        if ($saved) {
            $old->delete($path);
        }
    }

    /** Apache / LiteSpeed rules for the upload folder, written once. */
    private static function guard(): void
    {
        $disk = self::disk();
        if ($disk->exists('file-manager/.htaccess')) {
            return;
        }
        $disk->put('file-manager/.htaccess', <<<'HTACCESS'
Options -Indexes
<FilesMatch "\.(php[0-9]?|phtml|phar|cgi|pl|py|sh)$">
    Require all denied
</FilesMatch>
<FilesMatch "^[^.]+$">
    ForceType application/octet-stream
</FilesMatch>
HTACCESS);
    }
}
