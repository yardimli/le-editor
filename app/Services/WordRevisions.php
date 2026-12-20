<?php

namespace App\Services;

use DOMElement;
use DOMXPath;

class WordRevisions
{
    public function counts(array $format): array
    {
        $marks = $format['word_marks'] ?? [];
        return [
            'edits' => count(array_unique(array_column($marks, 'id'))),
            'yellow' => count(app(SourceFormatting::class)->yellowRanges($format['runs'] ?? [])),
        ];
    }

    // Display offsets use the visible source text. Deleted words and paragraph
    // marks occupy no characters in that text, even when Word splits their runs.
    public static function mark(array &$marks, DOMElement $change, string $type, int $start, int $end, string $text = ''): void
    {
        $id = $change->getAttributeNS(OoxmlFormatting::NS, 'id');
        $author = $change->getAttributeNS(OoxmlFormatting::NS, 'author');
        $last = array_key_last($marks);
        if ($last !== null && $marks[$last]['id'] === $id && $marks[$last]['type'] === $type
            && $marks[$last]['end'] === $start && $text !== '¶') {
            $marks[$last]['end'] = $end;
            $marks[$last]['text'] .= $text;
            return;
        }
        $marks[] = compact('id', 'type', 'start', 'end', 'text', 'author');
    }

    /**
     * Reapply the source revision wrappers on the original-text axis. A new
     * insertion consumes no source characters. A new deletion still does.
     */
    public function restore(DOMXPath $xp, DOMElement $source, DOMElement $output, int &$id): void
    {
        $deletions = $insertions = [];
        $offset = 0;
        foreach ($xp->query('.//w:del[not(ancestor::w:rPr or ancestor::w:del)] | .//w:r[not(ancestor::w:del)]', $source) as $node) {
            if ($node->localName === 'del') {
                // A previous export can have a deletion inside an older insertion.
                $deleted = $node->cloneNode(true);
                foreach ($xp->query('ancestor::w:ins', $node) as $parent) {
                    $outer = $parent->cloneNode(false);
                    $outer->appendChild($deleted);
                    $deleted = $outer;
                }
                $deletions[$offset][] = $deleted;
                continue;
            }
            $start = $offset;
            foreach ($xp->query('./w:t | ./w:tab | ./w:br', $node) as $part) {
                $offset += $part->localName === 't' ? mb_strlen($part->textContent) : 1;
            }
            $ins = $xp->query('ancestor::w:ins[1]', $node)->item(0);
            if ($ins && $offset > $start) $insertions[$start] = [$offset, $ins];
        }
        if (!$insertions && !$deletions) return;
        $boundaries = array_unique(array_merge(array_keys($deletions), array_keys($insertions), [$offset]));
        sort($boundaries);
        $offset = 0;
        $seen = [];
        $appendDeleted = function () use (&$deletions, &$offset, $output) {
            foreach ($deletions[$offset] ?? [] as $del) $output->appendChild($del->cloneNode(true));
            unset($deletions[$offset]);
        };
        foreach (iterator_to_array($output->childNodes) as $child) {
            if (!$child instanceof DOMElement || $child->localName === 'pPr') continue;
            $output->removeChild($child);
            $appendDeleted();
            if ($child->localName === 'ins') {
                $output->appendChild($child);
                continue;
            }
            $deleted = $child->localName === 'del';
            $first = true;
            foreach ($deleted ? $xp->query('./w:r', $child) : [$child] as $run) {
                $part = $xp->query('./w:t | ./w:delText | ./w:tab | ./w:br', $run)->item(0);
                if (!$part) continue;
                $isText = in_array($part->localName, ['t', 'delText']);
                $length = $isText ? mb_strlen($part->textContent) : 1;
                for ($pos = 0; $pos < $length; $pos += $take) {
                    $appendDeleted();
                    while ($boundaries && $boundaries[0] <= $offset) array_shift($boundaries);
                    $take = min($length - $pos, ($boundaries[0] ?? PHP_INT_MAX) - $offset);
                    $wrapper = null;
                    foreach ($insertions as $start => [$end, $ins]) {
                        if ($start > $offset) break;
                        if ($offset < $end) {
                            $wrapper = $ins;
                            $take = min($take, $end - $offset);
                            break;
                        }
                    }
                    $piece = $run->cloneNode(true);
                    if ($isText) $piece->lastChild->firstChild->nodeValue = mb_substr($part->textContent, $pos, $take);
                    if ($deleted) {
                        $del = $output->ownerDocument->createElementNS(OoxmlFormatting::NS, 'w:del');
                        foreach (['id', 'author', 'date'] as $attr) {
                            $del->setAttributeNS(OoxmlFormatting::NS, 'w:'.$attr, $child->getAttributeNS(OoxmlFormatting::NS, $attr));
                        }
                        if (!$first) $del->setAttributeNS(OoxmlFormatting::NS, 'w:id', (string) ++$id);
                        $first = false;
                        $del->appendChild($piece);
                        $piece = $del;
                    }
                    if ($wrapper) {
                        $ins = $wrapper->cloneNode(false);
                        $key = $ins->getAttributeNS(OoxmlFormatting::NS, 'id');
                        if (isset($seen[$key])) $ins->setAttributeNS(OoxmlFormatting::NS, 'w:id', (string) ++$id);
                        $seen[$key] = true;
                        $ins->appendChild($piece);
                        $piece = $ins;
                    }
                    $output->appendChild($piece);
                    $offset += $take;
                }
            }
        }
        $appendDeleted();
        if ($deletions) throw new \RuntimeException('invalid_docx');
    }

    /** Capture a bounded set of paired examples without changing the visible text. */
    public function inspect(DOMXPath $xp, array $paragraphs): array
    {
        $examples = [];
        $last = 0;
        foreach ($paragraphs as $i => $p) {
            if (!$xp->query('.//w:ins | .//w:del', $p)->length) continue;
            $last = $i + 1;
            if ($xp->query('.//w:vanish | .//w:webHidden', $p)->length) continue;
            $before = $after = '';
            $at = null;
            foreach ($xp->query('.//w:t | .//w:delText | .//w:br | .//w:tab', $p) as $node) {
                $text = match ($node->localName) { 'br' => "\n", 'tab' => "\t", default => $node->textContent };
                $insert = $xp->query('ancestor::w:ins', $node)->length;
                $delete = $xp->query('ancestor::w:del', $node)->length;
                if ($insert || $delete) $at ??= mb_strlen($after);
                if (!$insert) $before .= $text;
                if (!$delete) $after .= $text;
            }
            if ($before === $after) continue;
            $start = max(0, $at - 65);
            $examples[] = ['paragraph' => $last, 'before' => mb_substr($before, $start, 180),
                'after' => mb_substr($after, $start, 180)];
        }
        if (!$last) return [];
        $sample = [];
        $count = count($examples);
        for ($i = 0; $i < min(16, $count); $i++) {
            $sample[] = $examples[(int) round($i * ($count - 1) / max(1, min(16, $count) - 1))];
        }
        return ['last' => $last, 'examples' => $sample, 'changed' => $count];
    }
}
