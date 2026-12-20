<?php

namespace App\Services;

use App\Models\Book;

class EditorialPassage
{
    /** Partition the existing review without re-diffing or accepting unrelated suggestions. */
    public function partition(Book $book, array $range, bool $original = false, bool $inspect = false): ?array
    {
        $editor = app(TextEditor::class);
        $styles = app(SourceFormatting::class);
        $slice = $styles->slicer($book->original_formatting['runs'] ?? []);
        $chunks = $book->activeRun?->chunks;
        if (!$chunks || $chunks->isEmpty()) {
            $inputs = $editor->chunks($book->text, $book->chunk_size);
            $sources = $editor->originalChunks($book->original_text, $inputs);
            $chunks = [];
            foreach ($inputs as $i => $input) {
                $chunks[] = (object) ['source' => $sources[$i], 'segments' => $editor->diff($sources[$i], $input)];
            }
        }
        $pieces = [];
        $start = 0;
        foreach ($chunks as $chunk) {
            $end = $start + mb_strlen($chunk->source);
            $cuts = [$start];
            foreach ([$range['start'], $range['end']] as $cut) {
                if ($cut > $start && $cut < $end) $cuts[] = $cut;
            }
            $cuts[] = $end;
            $segments = $chunk->segments ?: $editor->diff($chunk->source, $chunk->source);
            for ($i = 0; $i + 1 < count($cuts); $i++) {
                $a = $cuts[$i]; $b = $cuts[$i + 1];
                $edit = $a >= $range['start'] && $a < $range['end'];
                if ($inspect && !$edit) continue;
                $source = mb_substr($chunk->source, $a - $start, $b - $a);
                if ($original && $edit) {
                    $parts = $editor->diff($source, $source);
                } else {
                    $parts = count($cuts) === 2 ? $segments : $this->slice($segments, $a - $start, $b - $start, $b === $end);
                    if ($parts === null) return null;
                }
                if ($edit && !$inspect && !empty($range['changes_only']) && !$this->changes($parts)) {
                    $edit = false;
                }
                if (!$inspect && ($original || !isset($parts[0]['italics']))) {
                    $parts = $styles->annotate($parts, $slice($a, $b - $a));
                }
                $input = app(ChunkReview::class)->text($parts);
                $pieces[] = compact('source', 'input', 'parts', 'edit');
                if ($inspect) return $pieces;
            }
            $start = $end;
        }
        if ($start !== mb_strlen($book->original_text)) return null;
        if (!array_filter($pieces, fn ($p) => $p['edit'])) return [];
        return $pieces;
    }

    private function slice(array $segments, int $from, int $to, bool $last): ?array
    {
        $result = [];
        $offset = 0;
        foreach ($segments as $s) {
            $a = $offset;
            $offset += mb_strlen($s['before']);
            if ($offset === $a) {
                if ($a >= $from && ($a < $to || ($last && $a === $to))) $result[] = $s;
                continue;
            }
            if ($offset <= $from || $a >= $to) continue;
            if ($a < $from || $offset > $to) {
                // Do not guess a boundary inside an indivisible replacement.
                if ($s['before'] !== $s['after']) return null;
                $skip = max(0, $from - $a);
                $length = min($offset, $to) - max($from, $a);
                $s['before'] = $s['after'] = mb_substr($s['before'], $skip, $length);
                foreach (['italics','before_italics'] as $key) {
                    if (isset($s[$key])) $s[$key] = app(Italics::class)->slice($s[$key], $skip, $length);
                }
                unset($s['styles'], $s['before_styles']);
            }
            $result[] = $s;
        }
        return $result;
    }

    /** Only send differences. Offsets refer to the current plain text, never Word markup. */
    public function changes(array $segments, bool $pending = true): array
    {
        $changes = [];
        $offset = 0;
        foreach ($segments as $segment) {
            $current = app(ChunkReview::class)->text([$segment], $pending);
            if ($segment['type'] !== 'equal' && $segment['status'] !== 'rejected' && ($pending || $segment['status'] === 'accepted')) {
                $change = ['offset' => $offset, 'before' => $segment['before'], 'after' => $current,
                    'origin' => $segment['origin'] ?? 'prior_pass'];
                if ($segment['before'] === $current) {
                    $change['prior_italics'] = $segment['before_italics'] ?? [];
                    $change['current_italics'] = $segment['italics'] ?? [];
                }
                $changes[] = $change;
            }
            $offset += mb_strlen($current);
        }
        return $changes;
    }
}
