<?php

namespace App\Services;

class BlockReplacements
{
    // Some providers return the manuscript directly despite a JSON request.
    // Require matching paragraph structure and strong text overlap throughout.
    public function matchesBlock(string $input, string $response): bool
    {
        $input = trim($input);
        $response = trim($response);
        if ($input === '' || $response === '' || preg_match('/^[\[{#]|[\x60{}]|<\/?(?!le-italic>)[a-z]|needs_followup|edited_text|previous_context/iu', $response)) return false;
        if (substr_count($input, '<le-italic>') !== substr_count($response, '<le-italic>')) return false;
        $source = explode("\n", $input);
        $target = explode("\n", $response);
        if (count($source) !== count($target)) return false;
        $editor = app(TextEditor::class);
        foreach ($source as $i => $line) {
            $other = $target[$i];
            if ($line === $other) continue;
            if (trim($line) === '' || trim($other) === '') return false;
            $length = max(mb_strlen($line), mb_strlen($other));
            if (min(mb_strlen($line), mb_strlen($other)) < $length * .8) return false;
            $same = 0;
            foreach ($editor->diff($line, $other) as $part) {
                if ($part['type'] === 'equal') $same += mb_strlen($part['before']);
            }
            if ($same < $length * .75) return false;
        }
        return true;
    }

    // Resolve every replacement against the same immutable, italic-tagged input.
    // A missing, repeated or overlapping anchor invalidates the entire response.
    public function apply(string $input, mixed $changes): string
    {
        if (!is_array($changes) || !array_is_list($changes)) throw new \RuntimeException('invalid_edit_response');
        $edits = [];
        foreach ($changes as $change) {
            $old = $change['before'] ?? null;
            $new = $change['after'] ?? null;
            if (!is_string($old) || trim($old) === '' || !is_string($new)) throw new \RuntimeException('invalid_edit_response');
            $start = strpos($input, $old);
            if ($start === false || strpos($input, $old, $start + 1) !== false) throw new \RuntimeException('invalid_edit_response');
            $edits[] = [$start, $start + strlen($old), $new];
        }
        usort($edits, fn ($a, $b) => $a[0] <=> $b[0]);
        $cursor = 0;
        $result = '';
        foreach ($edits as [$start, $end, $new]) {
            if ($start < $cursor) throw new \RuntimeException('invalid_edit_response');
            $result .= substr($input, $cursor, $start - $cursor).$new;
            $cursor = $end;
        }
        return $result.substr($input, $cursor);
    }
}
