<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fm_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('fm_items')->cascadeOnDelete();
            $table->boolean('is_folder')->default(false);
            $table->string('name');
            $table->string('extension', 10)->nullable();
            $table->unsignedBigInteger('size')->default(0); // bytes
            $table->string('path')->nullable();             // location on disk (files only)
            $table->timestamps();
            $table->softDeletes();
            $table->index(['parent_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fm_items');
    }
};
