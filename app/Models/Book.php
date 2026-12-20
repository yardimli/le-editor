<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Book extends Model
{
    protected $guarded = ['id'];
    protected $attributes = ['chunk_size' => 1000];
    public function analyses() { return $this->hasMany(BookAnalysis::class); }
    public function apiLogs() { return $this->hasMany(ApiLog::class); }
    public function editorialMessages() { return $this->hasMany(EditorialMessage::class); }
    protected $casts = ['editorial_plan' => 'array', 'original_formatting' => 'array', 'italics' => 'array', 'italicize' => 'boolean', 'learn' => 'boolean', 'learning_requested' => 'boolean', 'learning_hint_dismissed' => 'boolean'];
    protected $hidden = ['original_text', 'original_path'];

    public function canResumeEditing(): bool
    {
        $run = $this->activeRun;
        return $run && in_array($run->status, ['cancelled', 'failed'], true)
            && in_array($this->editorial_stage, ['paused', 'editing'], true)
            && $run->completed_chunks < $run->total_chunks
            && trim($run->prompt ?? '') !== ''
            && empty($this->original_formatting['start_pending'])
            && empty($this->original_formatting['pending_target']);
    }

    public function user() { return $this->belongsTo(User::class); }
    public function runs() { return $this->hasMany(EditingRun::class); }
    public function activeRun() { return $this->belongsTo(EditingRun::class, 'active_run_id'); }
    public function versions() { return $this->hasMany(ManuscriptVersion::class); }
    public function promptRevisions() { return $this->hasMany(PromptRevision::class); }
}
