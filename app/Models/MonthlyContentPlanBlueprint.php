<?php

namespace App\Models;

use App\Support\ContentCalendarBrand;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

class MonthlyContentPlanBlueprint extends Model
{
    protected $table = 'monthly_content_plan_blueprints';

    protected $fillable = [
        'brand',
        'plan_type',
        'date_from',
        'date_to',
        'month_key',
        'import_id',
        'title',
        'subtitle',
        'compliance_standard',
        'campaign_banner',
        'pillar_architecture',
        'editorial_moodboard',
        'weekly_master_rotation',
        'weekly_themes',
        'template_reference',
        'source_pdf_path',
        'source_pdf_filename',
        'visual_reference_image_path',
        'updated_by',
    ];

    protected $casts = [
        'date_from' => 'date',
        'date_to' => 'date',
        'import_id' => 'integer',
        'pillar_architecture' => 'array',
        'editorial_moodboard' => 'array',
        'weekly_master_rotation' => 'array',
        'weekly_themes' => 'array',
        'template_reference' => 'array',
        'updated_by' => 'integer',
    ];

    public function contentImport(): BelongsTo
    {
        return $this->belongsTo(ContentPlanImport::class, 'import_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function hasSourcePdf(): bool
    {
        return filled($this->source_pdf_path) && Storage::disk('public')->exists((string) $this->source_pdf_path);
    }

    public function hasVisualReferenceImage(): bool
    {
        return filled($this->visual_reference_image_path) && Storage::disk('public')->exists((string) $this->visual_reference_image_path);
    }

    public function sourcePdfUrl(): ?string
    {
        if (! $this->hasSourcePdf()) {
            return null;
        }

        if (Route::has('kpi.content-calendar.monthly.blueprint.pdf')) {
            return route('kpi.content-calendar.monthly.blueprint.pdf', $this);
        }

        return Storage::disk('public')->url((string) $this->source_pdf_path);
    }

    public function visualReferenceImageUrl(): ?string
    {
        if (! $this->hasVisualReferenceImage()) {
            return null;
        }

        if (Route::has('kpi.content-calendar.monthly.blueprint.visual')) {
            return route('kpi.content-calendar.monthly.blueprint.visual', $this);
        }

        return Storage::disk('public')->url((string) $this->visual_reference_image_path);
    }

    public function hasAnyReelsContent(): bool
    {
        if ($this->plan_type !== ContentCalendarBrand::PLAN_REELS) {
            return false;
        }

        $mood = is_array($this->editorial_moodboard) ? $this->editorial_moodboard : [];
        $coverBrief = is_array($mood['cover_brief'] ?? null) ? array_filter($mood['cover_brief']) : [];

        return filled($this->compliance_standard)
            || ! empty($this->pillar_architecture)
            || ! empty($mood['color_palette'] ?? [])
            || filled($mood['color_grading'] ?? null)
            || filled($mood['typography'] ?? null)
            || filled($mood['pacing'] ?? null)
            || filled($mood['sonic_identity'] ?? null)
            || ! empty($coverBrief)
            || $this->hasSourcePdf();
    }

    public function hasAnyStoriesContent(): bool
    {
        if ($this->plan_type !== ContentCalendarBrand::PLAN_STORIES) {
            return false;
        }

        return filled($this->campaign_banner)
            || ! empty($this->weekly_master_rotation)
            || ! empty($this->weekly_themes)
            || ! empty($this->template_reference)
            || $this->hasSourcePdf();
    }

    /**
     * Delete any stored source PDF and extracted visual reference image from the public disk cleanly.
     */
    public function deleteStoredFiles(): void
    {
        foreach ([$this->source_pdf_path, $this->visual_reference_image_path] as $path) {
            if (filled($path) && Storage::disk('public')->exists((string) $path)) {
                Storage::disk('public')->delete((string) $path);
            }
        }
    }
}
