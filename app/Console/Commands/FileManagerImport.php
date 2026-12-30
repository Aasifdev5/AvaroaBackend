<?php

namespace App\Console\Commands;

use App\Models\FmItem;
use App\Support\FmStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class FileManagerImport extends Command
{
    protected $signature = 'fm:import {dir=uploads/video : Folder inside public/}';
    protected $description = 'Copy old uploads into the file manager (originals are left in place)';

    public function handle(): int
    {
        $source = public_path($this->argument('dir'));
        if (! File::isDirectory($source)) {
            $this->error("Not found: $source");
            return self::FAILURE;
        }

        $folder = FmItem::firstOrCreate(['parent_id' => null, 'is_folder' => true, 'name' => 'Imported']);
        $count = 0;

        foreach (File::files($source) as $file) {
            $ext = strtolower($file->getExtension());
            $ext = preg_match('/^[a-z0-9]{1,10}$/', $ext) ? $ext : '';
            $name = $file->getFilename();
            if (FmItem::where('parent_id', $folder->id)->where('name', $name)->exists()) {
                $this->line("Skipped $name");
                continue;
            }
            $path = FmStorage::newPath($ext);
            $stream = fopen($file->getPathname(), 'r');
            FmStorage::disk()->writeStream($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            FmItem::create([
                'parent_id' => $folder->id, 'name' => $name, 'extension' => $ext,
                'size' => $file->getSize(), 'path' => $path,
            ]);
            $count++;
        }

        $this->info("Imported $count file(s).");
        return self::SUCCESS;
    }
}
