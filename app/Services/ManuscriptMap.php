<?php

namespace App\Services;

use App\Models\Book;
use Illuminate\Support\Facades\Cache;

/** Locations use immutable source character offsets, even after a new pass splits blocks. */
class ManuscriptMap
{
    private array $blocks = [];
    private array $paragraphs = [];
    private array $headings = [];
    private int $length;
    private array $editedLines = [];

    public function __construct(private Book $book)
    {
        $run = $book->activeRun;
        $this->length = mb_strlen($book->original_text);
        $versions = $run?->chunks()->get(['id', 'revision', 'position'])->toArray();
        $key = 'editor.map.v2.'.$book->id.'.'.hash('sha256', json_encode([
            $run?->id, $versions, $book->version, $book->chunk_size, $book->original_text,
        ]));
        [$this->blocks, $this->paragraphs, $this->headings, $this->editedLines] = Cache::remember($key, 3600, fn () => $this->build());
    }

    private function build(): array
    {
        $source = $this->book->original_text;
        $rows = $this->book->original_formatting['paragraphs'] ?? [];
        if (!$rows) {
            $offset = 0;
            foreach (explode("\n\n", $source) as $line) {
                $rows[] = ['start' => $offset, 'end' => $offset + mb_strlen($line)];
                $offset += mb_strlen($line) + 2;
            }
        }
        $paragraphs = $headings = [];
        foreach ($rows as $i => $row) {
            $start = $row['start'];
            $end = $rows[$i + 1]['start'] ?? $this->length;
            $line = trim(mb_substr($source, $start, $end - $start));
            $paragraphs[$i+1] = [$start, $end];
            $level = $row['attributes']['header'] ?? null;
            $chapter = null;
            if (mb_strlen($line) <= 140 && preg_match('/^(?:(?:chapter|bölüm|kısım)\s*[:.-]?\s*(\d{1,3}|[ivxlcdm]+)\b|(\d{1,3})\.?\s*(?:bölüm|kısım)\b|(\d{1,3})\.?$)/iu', $line, $m)) {
                $chapter = $m[1] ?: (($m[2] ?? '') ?: $m[3]);
            }
            if (!$level && !$chapter && mb_strlen($line) <= 100 && preg_match('/^(?:chapter|bölüm|kısım)\s+\S+|^[\p{Lu}\d][\p{Lu}\d\s’\'-]{3,}$/u', $line)) $level = 1;
            if ($line !== '' && ($level || $chapter)) {
                $headings[] = ['title' => mb_substr($line, 0, 140), 'paragraph' => $i+1,
                    'chapter' => $chapter, 'level' => $chapter ? 1 : (int) $level];
            }
        }
        $chunks = $this->book->activeRun?->chunks()->get(['id','source','segments'])->all();
        if (!$chunks) $chunks = array_map(fn ($s) => (object) ['source' => $s],
            app(TextEditor::class)->chunks($source, $this->book->chunk_size));
        $blocks = $editedLines = [];
        $offset = 0; $p = 1;
        foreach ($chunks as $i => $chunk) {
            $end = $offset + mb_strlen($chunk->source);
            while (isset($paragraphs[$p+1]) && $paragraphs[$p+1][0] <= $offset) $p++;
            $first = $p;
            while (isset($paragraphs[$p+1]) && $paragraphs[$p+1][0] < $end) $p++;
            $current = !empty($chunk->segments) ? app(ChunkReview::class)->text($chunk->segments) : $chunk->source;
            if ($current !== $chunk->source && $paragraphs[$first][0] === $offset) {
                $lines = explode("\n\n", $current);
                if (count($lines) === count(explode("\n\n", $chunk->source))) {
                    foreach ($lines as $j => $line) {
                        if ($first + $j <= $p) $editedLines[$first + $j] = $this->normalize($line);
                    }
                }
            }
            $blocks[$i+1] = ['start' => $offset, 'end' => $end, 'first' => $first, 'last' => $p,
                'opening' => mb_substr(trim($current), 0, 54), 'id' => $chunk->id ?? null,
                'changes' => count(array_filter($chunk->segments ?? [], fn ($s) => $s['type'] !== 'equal' && $s['status'] !== 'rejected'))];
            $offset = $end;
        }
        if ($offset !== $this->length) return [[], [], [], []];
        return [$blocks, $paragraphs, $headings, $editedLines];
    }

    public function summary(): array
    {
        $blocks = [];
        foreach (array_slice($this->blocks, 0, 120, true) as $n => $block) {
            $blocks[] = [$n, $block['first'], $block['last'], $block['opening'], $block['changes']];
        }
        return ['block_count' => count($this->blocks), 'paragraph_count' => count($this->paragraphs),
            'columns' => ['block','first_paragraph','last_paragraph','opening','edits'], 'blocks' => $blocks,
            'headings' => array_slice($this->headings, 0, 100)];
    }

    private function normalize(string $value): string
    {
        return preg_replace('/\s+/u', ' ', mb_strtolower(str_replace('İ', 'i', trim($value))));
    }

    // A numbered request must never silently turn into a different location.
    public function numbered(string $message): ?array
    {
        $names = ['chapter' => 'chapter|bölüm|kısım', 'block' => 'block|blok', 'paragraph' => 'paragraph|paragraf'];
        foreach ($names as $kind => $name) {
            if (preg_match('/\b(?:'.$name.')\s*#?\s*(\d+)\b|\b(\d+)\.\s*(?:'.$name.')/iu', $message, $m)) {
                return ['kind' => $kind, 'value' => (int) ($m[1] !== '' ? $m[1] : $m[2])];
            }
        }
        return null;
    }

    public function resolve(array $target): ?array
    {
        $kind = $target['kind'] ?? '';
        $value = $target['value'] ?? '';
        if (!is_string($kind) || (!is_string($value) && !is_int($value))) return null;
        $key = $this->normalize((string) $value);
        $only = ($target['extent'] ?? '') === 'only';
        if (!$this->blocks || !in_array($target['extent'] ?? null, ['only','from'], true)) return null;
        $span = null;
        if ($kind === 'beginning' && !$only) $span = [0, $this->length];
        if ($kind === 'selected') {
            $format = $this->book->original_formatting;
            $span = $this->paragraphs[$format['start_paragraph'] ?? $format['revisions']['start'] ?? 0] ?? null;
        }
        if ($kind === 'previous') {
            $last = $this->book->original_formatting['last_target'] ?? null;
            if ($last) $span = [$last['start'], $last['end']];
        }
        if ($kind === 'block' && ctype_digit($key) && isset($this->blocks[(int)$key])) {
            $block = $this->blocks[(int)$key];
            $span = [$block['start'], $block['end']];
        }
        if ($kind === 'paragraph' && ctype_digit($key)) $span = $this->paragraphs[(int)$key] ?? null;
        if (in_array($kind, ['chapter','heading'], true) && $key !== '') {
            $matches = array_filter($this->headings, fn ($entry) =>
                $this->normalize((string) $entry[$kind === 'chapter' ? 'chapter' : 'title']) === $key);
            if (count($matches) !== 1) return null;
            $index = array_key_first($matches);
            $heading = $matches[$index];
            $end = $this->length;
            foreach (array_slice($this->headings, $index + 1) as $next) {
                if ($next['level'] > $heading['level']) continue;
                $end = $this->paragraphs[$next['paragraph']][0];
                break;
            }
            $span = [$this->paragraphs[$heading['paragraph']][0], $end];
        }
        if ($kind === 'quote' && mb_strlen($key) >= 3) {
            foreach ($this->paragraphs as $number => [$start, $end]) {
                $line = mb_substr($this->book->original_text, $start, $end - $start);
                if (!str_contains($this->normalize($line), $key) && !str_contains($this->editedLines[$number] ?? '', $key)) continue;
                if ($span) return null;
                $span = [$start, $end];
            }
        }
        if (!$span || $span[0] >= $span[1] || $span[1] > $this->length) return null;
        if (isset($target['changes_only']) && !is_bool($target['changes_only'])) return null;
        return ['start' => $span[0], 'end' => $only ? $span[1] : $this->length, 'changes_only' => $target['changes_only'] ?? false,
            'kind' => $kind, 'value' => mb_substr($key, 0, 140), 'extent' => $target['extent']];
    }
}
