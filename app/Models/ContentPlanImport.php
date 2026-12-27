<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContentPlanImport extends Model
{
    protected $table = 'content_plan_imports';

    protected $fillable = [
        'brand',
        'plan_type',
        'original_filename',
        'date_range_start',
        'date_range_end',
        'days_imported',
        'items_imported',
        'import_mode',
        'notes',
        'uploaded_by',
    ];

    protected $casts = [
        'days_imported' => 'integer',
        'items_imported' => 'integer',
        'notes' => 'array',
        'uploaded_by' => 'integer',
    ];

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
