<?php

use App\Http\Controllers\FileManagerController as FM;
use App\Http\Middleware\FileManagerAccess;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', FileManagerAccess::class])
    ->prefix('admin/file-manager')
    ->name('fm.')
    ->group(function () {
        Route::get('/', [FM::class, 'index'])->name('index');
        Route::get('/list', [FM::class, 'list']);
        Route::get('/folders', [FM::class, 'folders']);
        Route::post('/folders', [FM::class, 'storeFolder']);
        Route::post('/files', [FM::class, 'storeFile']);
        Route::post('/upload', [FM::class, 'upload']);
        Route::post('/bulk', [FM::class, 'bulk']);
        Route::get('/assets/{file}', [FM::class, 'asset'])
            ->where('file', '(app|uploader)\.js|(fm|tailwind)\.css')->name('asset');

        Route::whereNumber('id')->group(function () {
            Route::patch('/items/{id}', [FM::class, 'rename']);
            Route::patch('/items/{id}/move', [FM::class, 'move']);
            Route::put('/items/{id}/content', [FM::class, 'updateContent']);
            Route::delete('/items/{id}', [FM::class, 'destroy']);
            Route::post('/items/{id}/restore', [FM::class, 'restore']);
            Route::delete('/items/{id}/force', [FM::class, 'forceDelete']);
            Route::get('/items/{id}/raw', [FM::class, 'raw']);
        });
    });
