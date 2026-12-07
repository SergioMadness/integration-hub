<?php

namespace App\Models;

use Database\Factories\WorkflowTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WorkflowTemplate extends Model
{
    /** @use HasFactory<WorkflowTemplateFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['name', 'description', 'nodes', 'is_active', 'is_default'];

    protected function casts(): array
    {
        return ['nodes' => 'array', 'is_active' => 'boolean', 'is_default' => 'boolean', 'revision' => 'integer'];
    }
}
