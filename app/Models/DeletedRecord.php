<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeletedRecord extends Model
{
    protected $fillable = ['batch', 'model', 'row_id', 'data', 'deleted_by', 'restored_at'];

    protected $casts = ['data' => 'array', 'restored_at' => 'datetime'];
}
