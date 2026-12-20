<?php
namespace App\Services;

use App\Models\Book;

class EditorialWorkflow
{
    public function opening(Book $book): string
    {
        $locale = $book->user->locale;
        $counts = app(WordRevisions::class)->counts($book->original_formatting ?? []);
        $lines = [];
        if ($counts['edits']) $lines[] = trans_choice('editor.opening_changes', $counts['edits'], [], $locale);
        if ($counts['yellow']) $lines[] = trans_choice('editor.opening_yellow', $counts['yellow'], [], $locale);
        $lines[] = trans('editor.chat_opening', [], $locale);
        return implode("\n\n", $lines);
    }

    public function say(Book $book, string $key, string $kind = 'event'): void
    {
        $book->editorialMessages()->create(['role' => 'assistant', 'kind' => $kind,
            'content' => $kind === 'opening' ? $this->opening($book) : trans('editor.'.$key, [], $book->user->locale)]);
    }

    // Called with the account lease and book row locked. Chat never starts a second worker.
    public function apply(Book $book, array $data): void
    {
        if ($book->editorial_stage === 'awaiting_followup' && isset($book->editorial_plan['held_edit'])) {
            app(LargeEditGuard::class)->resolve($book, $data);
            return;
        }
        $action = $data['action'] ?? 'reply';
        if (in_array($action, ['inspect','not_found','locate'])) {
            if ($book->editorial_stage === 'editing') $book->update(['editorial_stage' => 'paused']);
            if ($action === 'not_found') return;
        }
        if (isset($data['range'])) {
            $format = $book->original_formatting ?? [];
            $format['last_target'] = $data['range'];
            if ($action !== 'inspect') {
                $format['pending_target'] = $data['range'];
                unset($format['start_pending']);
            }
            $book->update(['original_formatting' => $format]);
        }
        if (in_array($action, ['inspect','locate'])) return;
        if (!empty($data['prompt'])) {
            $book->update(['prompt' => $data['prompt'], 'prompt_version' => $book->prompt_version + 1, 'learn' => false]);
            $book->promptRevisions()->create(['prompt' => $data['prompt'], 'reason' => 'chat']);
            if ($book->activeRun && !$book->activeRun->completed_chunks && $action !== 'pass') $book->activeRun->update(['prompt' => $data['prompt']]);
        }
        if ($action === 'plan') {
            $book->update(['title' => $data['title'], 'author' => $data['author'] ?? null,
                'language' => $data['language'], 'editorial_genre' => $data['genre'],
                'metadata_status' => 'complete', 'metadata_error' => null]);
        }
        if (isset($data['interview'])) {
            $book->update(['editorial_stage' => $data['stage'], 'editorial_plan' => $data['interview']]);
            return;
        }
        if ($action === 'pause') {
            $book->activeRun?->update(['status' => 'cancelled']);
            $book->update(['editorial_stage' => 'paused']);
        }
        if ($action === 'restart_ask') {
            $book->activeRun?->update(['status' => 'cancelled']);
            $book->update(['editorial_stage' => 'restart_choice', 'restart_source' => null]);
        }
        if (in_array($action, ['restart_keep', 'restart_original'])) {
            $book->activeRun?->update(['status' => 'cancelled']);
            $book->update(['editorial_stage' => 'restart_confirmation', 'restart_source' => $action === 'restart_keep' ? 'current' : 'original']);
        }
        if ($action === 'confirm_restart' && $book->editorial_stage === 'restart_confirmation' && $book->restart_source) {
            $this->start($book, $book->restart_source);
        } elseif (in_array($action, ['start', 'resume', 'pass'])) {
            if ($book->editorial_stage === 'confirming_plan') {
                if (!empty($data['confirmed'])) $this->start($book, 'current');
                return;
            }
            if (in_array($book->editorial_stage, ['awaiting_consent', 'clarifying', 'restart_choice', 'restart_confirmation'])) return;
            if ($book->editorial_stage === 'awaiting_followup' && empty($data['prompt']) && empty($data['resolved_answer'])) return;
            $run = $book->activeRun;
            if ($run && isset($data['resolved_answer'])) {
                $id = $run->chunks()->where('status', 'pending')->value('id');
                $plan = $book->editorial_plan ?? [];
                if (($plan['decisions']['chunk'] ?? null) !== $id) $plan['decisions'] = ['chunk' => $id, 'answers' => []];
                $plan['decisions']['answers'][] = $data['resolved_answer'];
                $book->update(['editorial_plan' => $plan]);
            }
            if (!empty($book->original_formatting['pending_target'])) {
                $this->start($book, 'current');
                return;
            }
            if (!empty($book->original_formatting['start_pending']) ||
                (!$book->canResumeEditing() && !$run?->completed_chunks && ($book->original_formatting['start_paragraph'] ?? $book->original_formatting['revisions']['start'] ?? 1) > 1)) {
                $this->start($book, 'current');
                return;
            }
            if ($run && $run->completed_chunks < $run->total_chunks) {
                if (trim($book->prompt ?? '') === '') return;
                $run->update(['status' => 'queued', 'error' => null, 'prompt' => $book->prompt,
                    'language' => $book->language, 'italicize' => true,
                    'model' => $book->user->default_model ?: config('editor.model'), 'reasoning_effort' => $book->user->reasoning_effort]);
                $book->update(['editorial_stage' => 'editing', 'editorial_question' => null, 'editorial_plan' => $book->editorial_plan ?? []]);
            } elseif (!$run || $run->completed_chunks === 0) {
                $this->start($book, 'current');
            } else {
                $book->update(['editorial_stage' => 'restart_choice']);
                $this->say($book, 'chat_restart_choice');
            }
        }
    }

    public function start(Book $book, string $source): void
    {
        if (trim($book->prompt ?? '') === '') return;
        $editor = app(TextEditor::class); $formatting = app(Italics::class); $styles = app(SourceFormatting::class);
        $text = $source === 'original' ? $book->original_text : $editor->rendered($book, true);
        $italics = $source === 'original' ? $styles->italicRanges($styles->forBook($book)['runs'] ?? []) : $formatting->book($book, true);
        $format = $book->original_formatting;
        if (isset($format['pending_target'])) {
            $pieces = app(EditorialPassage::class)->partition($book, $format['pending_target'], $source === 'original');
            if (!$pieces) {
                unset($format['pending_target']);
                $book->update(['original_formatting' => $format, 'editorial_stage' => 'paused']);
                $this->say($book, $pieces === [] ? 'no_prior_edits' : 'location_missing');
                return;
            }
            $this->targeted($book, $pieces, $format, $source);
            return;
        }
        $first = $book->editorial_stage === 'restart_confirmation' && empty($format['start_pending'])
            ? 1 : ($format['start_paragraph'] ?? $format['revisions']['start'] ?? 1);
        $boundary = $format['paragraphs'][$first - 1]['start'] ?? 0;
        // A restart can have different text lengths. Locate the same source boundary.
        $cut = $boundary;
        if ($boundary && $text !== $book->original_text) {
            $cut = $old = 0;
            foreach ($editor->diff($book->original_text, $text) as $segment) {
                if ($old >= $boundary) break;
                $length = mb_strlen($segment['before']);
                $cut += $segment['type'] === 'equal' ? min($boundary - $old, $length) : mb_strlen($segment['after']);
                $old += $length;
            }
        }
        $prefix = $editor->chunks(mb_substr($text, 0, $cut), $book->chunk_size);
        $parts = array_merge($prefix, $editor->chunks(mb_substr($text, $cut), $book->chunk_size));
        if (!$parts) return;
        $originals = $editor->originalChunks($book->original_text, $parts);
        $book->activeRun?->update(['status' => 'cancelled']);
        $book->versions()->create(['text' => $text, 'italics' => $italics, 'reason' => 'chat_'.$source]);
        $run = $book->runs()->create(['status' => 'queued', 'completed_chunks' => count($prefix), 'prompt' => $book->prompt, 'context' => $book->context,
            'model' => $book->user->default_model ?: config('editor.model'), 'reasoning_effort' => $book->user->reasoning_effort,
            'language' => $book->language, 'italicize' => true, 'chunk_size' => $book->chunk_size, 'total_chunks' => count($parts)]);
        $offset = 0;
        foreach ($parts as $position => $input) {
            $segments = $editor->diff($originals[$position], $input);
            foreach ($segments as &$segment) $segment['status'] = 'accepted';
            unset($segment);
            $segments = $formatting->apply($segments, $formatting->slice($italics, $offset, mb_strlen($input)));
            $run->chunks()->create(['position' => $position, 'status' => $position < count($prefix) ? 'completed' : 'pending',
                'source' => $originals[$position], 'input_text' => $input, 'segments' => $segments]);
            $offset += mb_strlen($input);
        }
        unset($format['start_pending']);
        $book->update(['original_formatting' => $format, 'active_run_id' => $run->id, 'text' => $text, 'italics' => $italics,
            'editorial_stage' => 'editing', 'editorial_question' => null, 'restart_source' => null,
            'editorial_plan' => $book->editorial_plan ?? [], 'learn' => false, 'version' => $book->version + 1]);
        $book->unsetRelation('activeRun');
    }

    private function targeted(Book $book, array $pieces, array $format, string $source): void
    {
        $text = implode('', array_column($pieces, 'input'));
        $italics = app(Italics::class)->ranges(array_merge(...array_column($pieces, 'parts')));
        $book->versions()->create(['text' => $text, 'italics' => $italics, 'reason' => 'chat_'.$source]);
        if ($book->activeRun?->isActive()) $book->activeRun->update(['status' => 'cancelled']);
        $run = $book->runs()->create(['status' => 'queued', 'prompt' => $book->prompt, 'context' => $book->context,
            'model' => $book->user->default_model ?: config('editor.model'), 'reasoning_effort' => $book->user->reasoning_effort,
            'language' => $book->language, 'italicize' => true, 'chunk_size' => $book->chunk_size,
            'total_chunks' => count($pieces), 'completed_chunks' => count(array_filter($pieces, fn ($p) => !$p['edit']))]);
        foreach ($pieces as $position => $piece) {
            $run->chunks()->create(['position' => $position, 'status' => $piece['edit'] ? 'pending' : 'completed',
                'source' => $piece['source'], 'input_text' => $piece['input'], 'segments' => $piece['parts']]);
        }
        unset($format['pending_target'], $format['start_pending']);
        $book->update(['original_formatting' => $format, 'active_run_id' => $run->id, 'text' => $text, 'italics' => $italics,
            'editorial_stage' => 'editing', 'editorial_question' => null, 'restart_source' => null,
            'editorial_plan' => $book->editorial_plan ?? [], 'learn' => false, 'version' => $book->version + 1]);
        $book->unsetRelation('activeRun');
    }
}
