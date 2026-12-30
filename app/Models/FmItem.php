<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class FmItem extends Model
{
    use SoftDeletes;

    protected $table = 'fm_items';

    protected $fillable = ['parent_id', 'is_folder', 'name', 'extension', 'size', 'path'];

    protected $casts = ['is_folder' => 'boolean', 'size' => 'integer', 'parent_id' => 'integer'];
}
