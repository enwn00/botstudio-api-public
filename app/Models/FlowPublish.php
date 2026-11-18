<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FlowPublish extends Model
{
    public $timestamps = false;

    protected $fillable = ['bot_id', 'flow_key', 'flow_name', 'version', 'memo', 'published_at'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }
}
