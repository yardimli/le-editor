<?php

namespace App\Services;

use App\Models\Book;
use App\Models\Chunk;
use App\Models\EditingRun;

class LargeEditGuard
{
    // Compare this pass to its input, never to the entire Word revision history.
    // Ignore typography and case. Short common words can split one big replacement.
    public function sample(string $input, string $output): ?array
    {
        $words = static fn ($text) => preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $text);
        $size = max($words($input), $words($output));
        if ($input === $output || $size < 12) return null;
        $total = $largest = $removed = $added = 0;
        $before = $after = '';
        $sample = null;
        foreach (app(TextEditor::class)->diff($input, $output) as $s) {
            $old = $s['before'];
            $new = $s['after'];
            if ($s['type'] === 'equal' || mb_strtolower($old) === mb_strtolower($new)) {
                if ($words($old) >= 3) {
                    $before = $after = '';
                    $removed = $added = 0;
                    continue;
                }
            } else {
                $removed += $words($old);
                $added += $words($new);
                $total += max($words($old), $words($new));
            }
            $before .= $old;
            $after .= $new;
            if (max($removed, $added) > $largest) {
                $largest = max($removed, $added);
                $sample = ['before' => trim($before), 'after' => trim($after)];
            }
        }
        // Catch a concentrated rewrite, a high proportion of a short block,
        // or widespread edits even in a long block.
        $large = $largest >= 24 || ($total >= 12 && $total >= $size * .30) || $total >= 150;
        return $large ? $sample : null;
    }

    public function question(Book $book, ?array $sample): string
    {
        $locale = $book->user->locale;
        if (!$sample) return trans('editor.large_edit_unsafe', [], $locale);
        foreach ($sample as &$text) {
            if ($text === '') $text = trans('editor.large_edit_empty', [], $locale);
            elseif (mb_strlen($text) > 360) $text = mb_substr($text, 0, 360).'…';
        }
        return trans('editor.large_edit', $sample, $locale);
    }

    // The queue lease and book row are locked. No pending proposal is a manuscript edit.
    public function hold(Book $book, EditingRun $run, Chunk $chunk, array $result, string $question, ?array $proposal): void
    {
        $plan = $book->editorial_plan ?? [];
        $plan['held_edit'] = ['run' => $run->id, 'chunk' => $chunk->id, 'revision' => $chunk->revision, 'proposal' => $proposal];
        $run->update(['status' => 'cancelled', 'tokens' => $run->tokens + $result['tokens'], 'cost' => $run->cost + $result['cost']]);
        $book->update(['editorial_plan' => $plan, 'editorial_stage' => 'awaiting_followup', 'editorial_question' => $question]);
        $book->editorialMessages()->create(['role' => 'assistant', 'kind' => 'followup', 'content' => '#'.($chunk->position + 1).' — '.$question]);
    }

    public function resolve(Book $book, array $data): void
    {
        $plan = $book->editorial_plan;
        $held = $plan['held_edit'];
        $decision = $data['large_edit_decision'] ?? 'wait';
        if (!in_array($decision, ['apply', 'skip', 'retry'], true)) return;
        $run = $book->activeRun()->lockForUpdate()->first();
        $chunk = $run?->chunks()->lockForUpdate()->find($held['chunk']);
        if (!$chunk || $run->id !== $held['run'] || $chunk->revision !== $held['revision']
            || $chunk->status !== 'pending' || $run->status !== 'cancelled') throw new \RuntimeException('save_conflict');

        unset($plan['held_edit']);
        if ($decision === 'retry') {
            $plan['minimal_retry'] = $chunk->id;
            if (!empty($data['prompt'])) {
                $book->update(['prompt' => $data['prompt'], 'prompt_version' => $book->prompt_version + 1]);
                $book->promptRevisions()->create(['prompt' => $data['prompt'], 'reason' => 'chat']);
                $run->prompt = $data['prompt'];
            }
        } else {
            unset($plan['minimal_retry']);
            if ($decision === 'apply') {
                if (!$held['proposal']) throw new \RuntimeException('suspicious_output');
                $chunk->output = $held['proposal']['output'];
                $chunk->segments = $held['proposal']['segments'];
                $chunk->ai_edit_count++;
            }
            $chunk->update(['status' => 'completed', 'revision' => $chunk->revision + 1]);
            $run->completed_chunks++;
        }
        $complete = $run->completed_chunks === $run->total_chunks;
        $run->update(['status' => $complete ? 'completed' : 'queued']);
        $book->update(['editorial_plan' => $plan, 'editorial_question' => null,
            'editorial_stage' => $complete ? 'completed' : 'editing']);
        if ($complete) app(EditorialWorkflow::class)->say($book, 'chat_complete');
    }
}
