<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

class FileUploadService
{
    /**
     * Upload file
     */
    public function upload(UploadedFile $file, string $folder): string
    {
        $destination = 'uploads/' . trim($folder, '/');

        // Create directory if not exists
        if (!file_exists(public_path($destination))) {
            mkdir(public_path($destination), 0777, true);
        }

        // Generate unique filename
        $filename = time() . '-' . Str::random(10) . '.' . $file->getClientOriginalExtension();

        // Move file
        $file->move(public_path($destination), $filename);

        return $destination . '/' . $filename;
    }

    /**
     * Update file (delete old + upload new)
     */
    public function update(UploadedFile $file, ?string $oldPath, string $folder): string
    {
        // Delete old file if exists
        if ($oldPath && file_exists(public_path($oldPath))) {
            unlink(public_path($oldPath));
        }

        // Upload new file
        return $this->upload($file, $folder);
    }

    /**
     * Delete file
     */
    public function delete(?string $path): bool
    {
        if ($path && file_exists(public_path($path))) {
            return unlink(public_path($path));
        }

        return false;
    }

    /**
     * Get full URL of file
     */
    public function getUrl(?string $path): ?string
    {
        return $path ? asset($path) : null;
    }
}
