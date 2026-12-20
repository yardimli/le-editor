<?php

namespace App\Http\Controllers;

use App\Services\BrowserQueue;
use App\Services\ChunkReview;
use App\Models\Book;
use App\Models\Chunk;
use App\Models\Feedback;
use App\Models\PromptTemplate;
use App\Services\Docx;
use App\Services\OpenRouter;
use App\Services\TextEditor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class BookController extends Controller
{
    private function owner(Book $book): void { abort_unless($book->user_id === auth()->id(), 404); }
    private function idle(Book $book): void { abort_if($book->activeRun?->isActive(), 409, __('editor.busy')); }

    public function details(Request $request, Book $book)
    {
        $this->owner($book);
        $data = $request->validate(['title' => 'required|string|max:255', 'language' => 'required|string|size:2',
            'context' => 'nullable|string|max:10000', 'chunk_size' => 'required|integer|min:100|max:10000',
            'version' => 'required|integer']);
        DB::transaction(function () use ($book, $data) {
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            $this->idle($locked);
            abort_unless($locked->version === $data['version'], 409, __('editor.conflict'));
            $data['version']++; $data['metadata_status'] = 'complete';
            $locked->update($data);
        });
        return back();
    }

    public function selections(Request $request, Book $book, \App\Models\EditorialMessage $message)
    {
        $this->owner($book);
        abort_unless($message->book_id === $book->id, 404);
        $data = $request->validate(['selected' => 'present|array|max:8', 'selected.*' => 'integer|min:0|distinct', 'version' => 'required|integer']);
        return DB::transaction(function () use ($book, $message, $data) {
            Book::lockForUpdate()->findOrFail($book->id);
            $locked = \App\Models\EditorialMessage::lockForUpdate()->findOrFail($message->id);
            abort_if($locked->submitted_at || $locked->role !== 'assistant', 409, __('editor.conflict'));
            abort_unless($locked->selection_version === $data['version'], 409, __('editor.conflict'));
            foreach ($data['selected'] as $index) abort_unless(isset($locked->suggestions[$index]), 422);
            $locked->update(['selected' => $data['selected'], 'selection_version' => $locked->selection_version + 1]);
            return response()->json(['version' => $locked->selection_version]);
        });
    }

    public function startParagraph(Request $request, Book $book)
    {
        $this->owner($book);
        $data = $request->validate(['paragraph' => 'required|integer|min:1']);
        return DB::transaction(function () use ($book, $data) {
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            $this->idle($locked);
            abort_if($locked->editorialMessages()->where('status', 'pending')->exists(), 409, __('editor.chat_pending'));
            $format = $locked->original_formatting;
            $number = (int) $data['paragraph'];
            abort_unless(isset($format['paragraphs'][$number - 1]), 422);
            $format['start_paragraph'] = $number;
            $format['start_pending'] = true;
            unset($format['pending_target']);
            $locked->update(['original_formatting' => $format]);
            return response()->json(['paragraph' => $number]);
        });
    }

    public function chat(Request $request, Book $book)
    {
        $this->owner($book);
        $data = $request->validate(['content' => 'present|nullable|string|max:4000', 'suggestion_id' => 'nullable|integer', 'selection_version' => 'required_with:suggestion_id|integer',
            'start_paragraph' => 'sometimes|integer|min:1']);
        DB::transaction(function () use ($book, $data) {
            $user = \App\Models\User::lockForUpdate()->findOrFail($book->user_id);
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            abort_if($locked->editorialMessages()->where('status', 'pending')->exists(), 409, __('editor.chat_pending'));
            $format = $locked->original_formatting;
            if (!$locked->activeRun?->completed_chunks && isset($data['start_paragraph'])) {
                abort_unless(isset($format['paragraphs'][$data['start_paragraph'] - 1]), 422);
                $format['start_paragraph'] = (int) $data['start_paragraph'];
            }
            if ($format !== $locked->original_formatting) $locked->update(['original_formatting' => $format]);
            $selection = [];
            if (!empty($data['suggestion_id'])) {
                $suggestion = $locked->editorialMessages()->lockForUpdate()->findOrFail($data['suggestion_id']);
                abort_if($suggestion->submitted_at || $suggestion->role !== 'assistant', 409, __('editor.conflict'));
                abort_unless($suggestion->selection_version === $data['selection_version'], 409, __('editor.conflict'));
                foreach ($suggestion->selected ?? [] as $index) $selection[] = $suggestion->suggestions[$index];
                $suggestion->update(['submitted_at' => now()]);
            }
            $content = trim($data['content'] ?? '');
            abort_if($content === '' && empty($data['suggestion_id']) && $locked->editorial_stage !== 'awaiting_consent', 422, __('editor.chat_message_required'));
            // Fence an in-flight edit before interpreting a possible stop or new instruction.
            if ($locked->activeRun?->isActive()) $locked->activeRun->update(['status' => 'cancelled']);
            $user->forceFill(['llm_paused' => false, 'llm_lease' => null, 'llm_lease_until' => null])->save();
            $locked->editorialMessages()->create(['role' => 'user', 'content' => $content, 'suggestions' => $selection, 'status' => 'pending']);
        });
        return response()->json(['ok' => true]);
    }

    public function retryMetadata(Book $book)
    {
        $this->owner($book);
        Book::whereKey($book->id)->where('metadata_status', 'failed')->update(['metadata_status' => 'pending', 'metadata_error' => null]);
        app(BrowserQueue::class)->resume(auth()->id(), false);
        return response()->json(['ok' => true]);
    }

    public function originalDownload(Book $book)
    {
        $this->owner($book);
        abort_unless($book->original_path && Storage::exists($book->original_path), 404);

        return Storage::download($book->original_path, $book->original_filename ?: 'manuscript-'.$book->id.'.docx');
    }

    public function apiHistory(Book $book)
    {
        $this->owner($book);
        $totals = $book->apiLogs()->selectRaw('COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(cost), 0) as cost, COUNT(*) - COUNT(total_tokens) as missing_tokens, COUNT(*) - COUNT(cost) as missing_cost')->first();
        return view('books.api-history', ['book' => $book, 'logs' => $book->apiLogs()->latest('id')->paginate(50), 'totals' => $totals]);
    }

    public function index()
    {
        return view('books.index', ['books' => Book::where('user_id', auth()->id())->withExists([
            'analyses as has_summary' => fn ($query) => $query->where('kind', 'summary')->where('status', 'completed'),
            'analyses as has_logic' => fn ($query) => $query->where('kind', 'logic')->where('status', 'completed'),
        ])->latest('updated_at')->paginate(12)]);
    }

    public function store(Request $request, Docx $docx, OpenRouter $api)
    {
        $request->validate(['file' => ['required', 'file', 'max:20480', 'extensions:docx']]);
        try {
            $api->key($request->user());
            $model = $request->user()->default_model ?: config('editor.model');
            $api->model($model);
            $import = $docx->import($request->file('file')->getRealPath());
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['file' => __('editor.'.$e->getMessage()) === 'editor.'.$e->getMessage()
                ? __('editor.import_failed') : __('editor.'.$e->getMessage())]);
        }
        $path = $request->file('file')->store('manuscripts/'.$request->user()->id);
        $book = Book::create([
            'user_id' => $request->user()->id, 'title' => pathinfo($request->file('file')->getClientOriginalName(), PATHINFO_FILENAME),
            'original_formatting' => $import['formatting'], 'italics' => $import['italics'],
            'original_filename' => $request->file('file')->getClientOriginalName(),
            'metadata_status' => 'awaiting_consent', 'editorial_stage' => 'awaiting_consent', 'learn' => false,
            'original_path' => $path, 'original_text' => $import['text'], 'text' => $import['text'], 'model' => $model,
        ]);
        app(\App\Services\EditorialWorkflow::class)->say($book, 'chat_opening', 'opening');
        $book->versions()->create(['text' => $book->text, 'italics' => $book->italics, 'reason' => 'import']);
        app(BrowserQueue::class)->resume(auth()->id(), false);
        return redirect()->route('books.show', $book)->with('status', __('editor.import_notice'));
    }

    public function show(Book $book, TextEditor $editor)
    {
        $this->owner($book);
        $format = $book->original_formatting;
        if (!isset($format['word_marks']) && $book->original_path && Storage::exists($book->original_path)) {
            try {
                $source = app(Docx::class)->import(Storage::path($book->original_path));
                if ($source['text'] === $book->original_text) {
                    $first = $format['start_paragraph'] ?? $format['revisions']['start'] ?? null;
                    $format = $source['formatting'];
                    if ($first) $format['start_paragraph'] = $first;
                    $book->update(['original_formatting' => $format]);
                }
            } catch (\RuntimeException $e) {
                report($e);
            }
        }
        if ($book->editorial_stage === 'awaiting_consent') {
            $opening = $book->editorialMessages()->where('kind', 'opening')->first();
            $content = app(\App\Services\EditorialWorkflow::class)->opening($book);
            if ($opening && $opening->content !== $content) $opening->update(['content' => $content]);
            elseif (!$opening && !$book->editorialMessages()->exists()) {
                app(\App\Services\EditorialWorkflow::class)->say($book, 'chat_opening', 'opening');
            }
        }
        return view('books.show', [
            'starts' => array_column($format['paragraphs'] ?? [], 'start'),
            'lastTracked' => $format['revisions']['last'] ?? null,
            'chosenStart' => $format['start_paragraph'] ?? $format['revisions']['start'] ?? null,
            'pendingStart' => $format['start_pending'] ?? false,
            'book' => $book,
            'presets' => PromptTemplate::whereNull('user_id')->orWhere('user_id', auth()->id())->get()->sortBy(fn ($preset) => str_starts_with($preset->slug ?? '', 'editorial-') ? 0 : 1),
            'runs' => $book->runs()->latest()->get(),
        ]);
    }

    private function ensureBlocks(Book $book, TextEditor $editor): void
    {
        DB::transaction(function () use ($book, $editor) {
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            if ($locked->active_run_id) return;
            $parts = $editor->chunks($locked->text, $locked->chunk_size);
            if (!$parts) $parts = [''];
            $originals = $editor->originalChunks($locked->original_text, $parts);
            $run = $locked->runs()->create(['status' => 'cancelled', 'prompt' => $locked->prompt ?? '',
                'context' => $locked->context, 'model' => $locked->model ?? '', 'language' => $locked->language,
                'chunk_size' => $locked->chunk_size, 'total_chunks' => count($parts)]);
            foreach ($parts as $position => $text) {
                $segments = $editor->diff($originals[$position], $text);
                foreach ($segments as &$segment) $segment['status'] = 'accepted';
                unset($segment);
                $run->chunks()->create(['position' => $position, 'source' => $originals[$position],
                    'input_text' => $text, 'segments' => $segments]);
            }
            $locked->update(['active_run_id' => $run->id]);
        });
        $book->refresh();
    }

    public function reviewChunk(Request $request, Book $book, Chunk $chunk, OpenRouter $api)
    {
        $this->owner($book);
        $data = $request->validate(['revision' => 'required|integer|min:1', 'prompt' => 'required|string|max:10000',
            'context' => 'nullable|string|max:10000', 'model' => 'required|string|max:255',
            'editorial_chat' => 'sometimes|boolean', 'reasoning_effort' => 'required|in:low,medium,high', 'italicize' => 'required|boolean']);
        try { $api->key($request->user()); $api->model($data['model']); }
        catch (\Throwable $e) { throw ValidationException::withMessages(['model' => __('editor.model_unavailable')]); }
        DB::transaction(function () use ($book, $chunk, $data) {
            // Fence any in-flight response before replacing this block's review.
            $user = \App\Models\User::lockForUpdate()->findOrFail($book->user_id);
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            abort_unless($chunk->editing_run_id === $locked->active_run_id, 404);
            $chunk = Chunk::lockForUpdate()->findOrFail($chunk->id);
            abort_unless($chunk->revision === $data['revision'], 409, __('editor.save_conflict'));
            $settings = $data; unset($settings['revision'], $settings['editorial_chat']);
            if ($data['editorial_chat'] ?? false) $locked->update(['editorial_plan' => $locked->editorial_plan ?? []]);
            $chunk->update(['review_settings' => $settings, 'review_error' => null, 'revision' => $chunk->revision + 1]);
            $user->forceFill(['llm_paused' => false, 'llm_lease' => null, 'llm_lease_until' => null])->save();
        });
        return response()->json(['ok' => true]);
    }

    public function state(Request $request, Book $book, TextEditor $editor)
    {
        $this->owner($book);
        $request->validate(['chunk' => 'nullable|integer|min:1', 'known_book' => 'nullable|string|max:64', 'known_run' => 'nullable|string|max:64', 'known_chunk' => 'nullable|string|max:64']);
        if ($request->boolean('all') && !$book->active_run_id) $this->ensureBlocks($book, $editor);
        $run = $book->activeRun;
        $number = max(1, min($request->integer('chunk', 1), $run?->total_chunks ?? PHP_INT_MAX));
        if ($run) {
            $chunk = $run->chunks()->where('position', $number - 1)->first();
            $count = $run->total_chunks;

        } else {
            $parts = $editor->chunks($book->text, $book->chunk_size);
            $count = max(1, count($parts));
            $number = min($number, $count);
            $chunk = ['id' => null, 'position' => $number - 1, 'source' => $parts[$number - 1] ?? '',
                'status' => 'pending', 'segments' => null, 'revision' => 0, 'ai_edit_count' => 0];
        }
        $chunkToken = hash('sha256', json_encode($run ? [$run->id, $chunk?->id, $chunk?->revision, $chunk?->status, 'styles-v1'] : [$book->id, $book->version, $number, 'unprocessed-v1']));
        $sendChunk = $request->query('known_chunk') !== $chunkToken;
        if ($run && $sendChunk && $chunk) $chunk->segments = app(\App\Services\SourceFormatting::class)->chunk($book, $chunk);
        if (!$run && $sendChunk) {
            $sourceStyles = app(\App\Services\SourceFormatting::class);
            $format = $sourceStyles->forBook($book);
            $offset = mb_strlen(implode('', array_slice($parts, 0, $number - 1)));
            $mapped = $sourceStyles->project($book->original_text, $book->text, $format['runs'] ?? []);
            $chunk['segments'] = $sourceStyles->annotate($editor->diff($chunk['source'], $chunk['source']), $sourceStyles->slice($mapped, $offset, mb_strlen($chunk['source'])));
        }
        $waiting = Feedback::where('book_id', $book->id)->where('status', 'awaiting')->count();
        $metadata = [
            'version' => $book->version, 'prompt_version' => $book->prompt_version,
            'editorial_genre' => $book->editorial_genre, 'italicize' => $book->italicize,
            'chunk_size' => $book->chunk_size, 'prompt' => $book->prompt, 'context' => $book->context, 'learn' => $book->learn,
            'word_count' => $editor->words($book->text),
            'title' => $book->title, 'language' => $book->language,
            'metadata_status' => $book->metadata_status,
            'author' => $book->author,
            'editorial_stage' => $book->editorial_stage,
            'pending_start' => !empty($book->original_formatting['start_pending']) ? $book->original_formatting['start_paragraph'] : null,
            'chat' => $book->editorialMessages()->orderBy('id')->get(['id', 'role', 'content', 'suggestions', 'selected', 'submitted_at', 'selection_version', 'kind', 'status']),
            'learning_hint' => $book->learn && !$book->learning_hint_dismissed && $waiting > 50,
            'learning_awaiting' => $waiting, 'learning_requested' => (bool) $book->learning_requested,
            'learning_failed' => Feedback::where('book_id', $book->id)->where('status', 'failed')->count(),
            'learning_pending' => Feedback::where('book_id', $book->id)->where('status', 'pending')->count(),
        ];
        $progress = ['run' => $run?->only(['id', 'status', 'completed_chunks', 'total_chunks', 'chunk_size', 'model', 'error']), 'chunk_count' => $count,
            'can_resume' => $book->canResumeEditing() && !$metadata['chat']->contains('status', 'pending')];
        $bookToken = hash('sha256', json_encode($metadata));
        $runToken = hash('sha256', json_encode($progress));
        $response = ['queue' => app(BrowserQueue::class)->state(auth()->id()),
            'tokens' => ['book' => $bookToken, 'run' => $runToken, 'chunk' => $chunkToken]];
        if ($request->query('known_book') !== $bookToken) $response += $metadata;
        if ($request->query('known_run') !== $runToken) $response += $progress;
        if ($sendChunk) $response['chunk'] = $this->chunkPayload($chunk);
        if ($request->boolean('all')) {
            $chunks = $run->chunks()->get();
            $token = hash('sha256', $chunks->map(fn ($c) => [$c->id, $c->revision, $c->status, $c->review_settings, $c->review_error])->toJson());
            $response['tokens']['chunks'] = $token;
            if ($request->query('known_chunks') !== $token) {
                $styles = app(\App\Services\SourceFormatting::class);
                $format = $styles->forBook($book);
                $slice = $styles->slicer($format['runs'] ?? []);
                $offset = 0;
                $response['chunks'] = $chunks->map(function ($c) use ($styles, $slice, &$offset, $editor) {
                    $length = mb_strlen($c->source);
                    $c->segments = $styles->annotate($c->segments ?? $editor->diff($c->source, $c->input_text ?? $c->source), $slice($offset, $length));
                    $offset += $length;
                    return $this->chunkPayload($c);
                });
            }
        }
        return response()->json($response)->header('Cache-Control', 'private, no-store');
    }

    private function chunkPayload($chunk): ?array
    {
        if (!$chunk) return null;
        $data = $chunk instanceof Chunk ? $chunk->only(['id', 'position', 'status', 'revision', 'ai_edit_count', 'segments', 'review_error']) : $chunk;
        if ($chunk instanceof Chunk) $data['review_requested'] = (bool) $chunk->review_settings;
        // The browser needs display attributes, not raw Word XML or loaded Eloquent relationships.
        $data['segments'] = array_map(function ($segment) {
            foreach (['styles', 'before_styles'] as $key) {
                if (isset($segment[$key])) $segment[$key] = array_map(fn ($span) => array_intersect_key($span, array_flip(['start', 'end', 'attributes'])), $segment[$key]);
            }
            return $segment;
        }, $data['segments'] ?? []);
        unset($data['source'], $data['input_text'], $data['output']);
        return $data;
    }

    public function saveChunk(Request $request, Book $book, Chunk $chunk, ChunkReview $review)
    {
        $this->owner($book);
        $data = $request->validate(['text' => 'present|nullable|string|max:1000000', 'revision' => 'required|integer|min:1',
            'italics' => 'sometimes|array|max:10000', 'italics.*' => 'array|size:2', 'italics.*.*' => 'integer|min:0']);
        $data['text'] ??= '';
        return DB::transaction(function () use ($book, $chunk, $data, $review) {
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            abort_unless($chunk->editing_run_id === $locked->active_run_id, 404);
            $chunk = Chunk::lockForUpdate()->findOrFail($chunk->id);
            abort_if($chunk->review_settings && !$chunk->review_error, 409, __('editor.busy'));
            abort_unless($chunk->revision === $data['revision'], 409, __('editor.save_conflict'));
            try {
                $styles = app(\App\Services\SourceFormatting::class);
                $chunk->segments = $styles->chunk($locked, $chunk);
                $segments = $review->revise($chunk->segments, $data['text']);
                $spans = []; $offset = 0;
                foreach ($chunk->segments as $segment) {
                    foreach ($segment['before_styles'] ?? [] as $span) $spans[] = array_merge($span, ['start' => $span['start'] + $offset, 'end' => $span['end'] + $offset]);
                    $offset += mb_strlen($segment['before']);
                }
                $segments = $styles->annotate($segments, $spans);
            }
            catch (\RuntimeException $e) { abort(409, __('editor.save_conflict')); }
            if (isset($data['italics'])) {
                $end = 0;
                foreach ($data['italics'] as [$a, $b]) {
                    abort_unless($a >= $end && $b > $a && $b <= mb_strlen($data['text']), 422);
                    $end = $b;
                }
                $segments = app(\App\Services\Italics::class)->apply($segments, $data['italics']);
            }
            if ($segments !== $chunk->segments) {
                DB::table('chunk_revisions')->insert(['chunk_id' => $chunk->id,
                    'text' => $review->text($chunk->segments), 'created_at' => now(), 'updated_at' => now()]);
                $chunk->update(['segments' => $segments, 'input_text' => $data['text'], 'revision' => $chunk->revision + 1]);
                $locked->increment('version');
            }
            $chunk->segments = app(\App\Services\SourceFormatting::class)->chunk($locked, $chunk);
            return response()->json(['version' => $locked->version, 'chunk' => $this->chunkPayload($chunk)]);
        });
    }

    public function update(Request $request, Book $book)
    {
        $this->owner($book);
        $data = $request->validate([
            'title' => 'required|string|max:255', 'language' => 'required|string|size:2',
            'prompt' => 'nullable|string|max:10000', 'context' => 'nullable|string|max:10000',
            'editorial_genre' => 'sometimes|in:fiction,nonfiction', 'italicize' => 'sometimes|boolean',
            'learn' => 'sometimes|boolean', 'prompt_version' => 'required|integer',
        ]);
        DB::transaction(function () use ($data, $book) {
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            $this->idle($locked);
            abort_unless($locked->prompt_version === $data['prompt_version'], 409, __('editor.prompt_conflict'));
            if ($locked->prompt !== ($data['prompt'] ?? null)) {
                $locked->promptRevisions()->create(['prompt' => $locked->prompt ?? '', 'reason' => 'manual']);
                $data['prompt_version']++;
            }
            $data['learn'] = true;
            $data['metadata_status'] = 'complete';
            $locked->update($data);
        });
        return response()->json(['ok' => true, 'prompt_version' => $book->fresh()->prompt_version]);
    }

    public function save(Request $request, Book $book, TextEditor $editor)
    {
        $this->owner($book);
        $data = $request->validate(['text' => 'required|string|max:1000000', 'version' => 'required|integer']);
        return DB::transaction(function () use ($data, $book, $editor) {
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            abort_if($locked->active_run_id, 409, __('editor.chunk_edit_required'));
            abort_unless($locked->version === $data['version'], 409, __('editor.save_conflict'));
            if ($data['text'] !== $editor->rendered($locked)) {
                $locked->versions()->create(['text' => $data['text'], 'reason' => 'manual']);
                $locked->update(['text' => $data['text'], 'version' => $locked->version + 1]);
            }
            return response()->json(['version' => $locked->version]);
        });
    }

    public function run(Request $request, Book $book, OpenRouter $api, TextEditor $editor)
    {
        $this->owner($book);
        $data = $request->validate(['editorial_chat' => 'sometimes|boolean', 'scope' => 'sometimes|in:unfinished,all', 'reasoning_effort' => 'sometimes|in:low,medium,high', 'model' => 'required|string|max:255', 'chunk_size' => 'required|integer|min:100|max:10000', 'version' => 'required|integer']);
        try { $api->key($request->user()); $api->model($data['model']); }
        catch (\Throwable $e) { throw ValidationException::withMessages(['model' => __('editor.model_unavailable')]); }
        DB::transaction(function () use ($book, $data, $editor) {
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            $this->idle($locked);
            abort_unless($locked->version === $data['version'], 409, __('editor.save_conflict'));
            abort_unless(trim($locked->prompt ?? '') !== '', 422, __('editor.prompt_required'));
            if ($data['editorial_chat'] ?? false) $locked->update(['editorial_plan' => $locked->editorial_plan ?? []]);
            $existing = $locked->activeRun()->lockForUpdate()->first();
            if (($data['scope'] ?? 'all') === 'unfinished' && $existing) {
                // Keep chunk identities, reviews and manual edits. Only future API calls use the new settings.
                $pending = $existing->chunks()->where('status', '!=', 'completed')->count();
                abort_unless($pending > 0, 422, __('editor.no_unfinished_chunks'));
                $existing->chunks()->where('status', '!=', 'completed')->update(['status' => 'pending', 'review_settings' => null, 'review_error' => null]);
                $existing->update([
                    'prompt' => $locked->prompt, 'context' => $locked->context,
                    'language' => $locked->language, 'italicize' => $locked->italicize,
                    'model' => $data['model'], 'reasoning_effort' => $data['reasoning_effort'] ?? 'low',
                    'completed_chunks' => $existing->chunks()->where('status', 'completed')->count(),
                    'status' => 'queued', 'error' => null,
                ]);
                $locked->update(['model' => $data['model'], 'version' => $locked->version + 1]);
                return;
            }
            $text = $editor->rendered($locked);
            $italics = app(\App\Services\Italics::class)->book($locked);
            abort_unless(trim($text) !== '', 422, __('editor.empty_manuscript'));
            $locked->versions()->create(['text' => $text, 'italics' => $italics, 'reason' => 'run']);
            $chunks = $editor->chunks($text, $data['chunk_size']);
            // Preserve original boundaries and counters only when they match the current splitter.
            $previous = $locked->activeRun?->chunk_size === $data['chunk_size']
                ? $locked->activeRun->chunks : collect();
            if ($previous->pluck('source')->implode('') !== $locked->original_text) { $previous = collect(); }
            if ($previous->isNotEmpty()) {
                $previousInputs = $previous->map(fn ($chunk) => app(ChunkReview::class)->text($chunk->segments
                    ?: $editor->diff($chunk->source, $chunk->input_text ?? $chunk->source), false))->all();
                if ($previousInputs !== $chunks) $previous = collect();
            }
            $originals = $previous->isNotEmpty() ? $previous->pluck('source')->all()
                : $editor->originalChunks($locked->original_text, $chunks);
            $run = $locked->runs()->create([
                'reasoning_effort' => $data['reasoning_effort'] ?? 'low', 'italicize' => $locked->italicize, 'prompt' => $locked->prompt, 'context' => $locked->context, 'model' => $data['model'],
                'language' => $locked->language, 'chunk_size' => $data['chunk_size'], 'total_chunks' => count($chunks),
            ]);
            $sourceStyles = app(\App\Services\SourceFormatting::class);
            $originalFormat = $sourceStyles->forBook($locked);
            $formatOffset = 0; $originalOffset = 0;
            foreach ($chunks as $position => $source) {
                $prior = $previous->get($position);
                $baseline = $originals[$position];
                $accepted = $editor->diff($baseline, $source);
                foreach ($accepted as &$segment) { $segment['status'] = 'accepted'; }
                unset($segment);
                $accepted = $sourceStyles->annotate($accepted, $sourceStyles->slice($originalFormat['runs'] ?? [], $originalOffset, mb_strlen($baseline)));
                $originalOffset += mb_strlen($baseline);
                $accepted = app(\App\Services\Italics::class)->apply($accepted, app(\App\Services\Italics::class)->slice($italics, $formatOffset, mb_strlen($source)));
                $formatOffset += mb_strlen($source);
                $run->chunks()->create(['position' => $position, 'source' => $baseline, 'input_text' => $source,
                    'segments' => $accepted, 'ai_edit_count' => $prior?->ai_edit_count ?? 0]);
            }
            $locked->update(['text' => $text, 'active_run_id' => $run->id, 'model' => $data['model'],
                'chunk_size' => $data['chunk_size'], 'version' => $locked->version + 1]);
        });
        app(BrowserQueue::class)->resume(auth()->id(), false);
        return response()->json(['ok' => true]);
    }

    public function cancel(Book $book)
    {
        $this->owner($book);
        DB::transaction(function () use ($book) {
            $user = \App\Models\User::lockForUpdate()->findOrFail($book->user_id);
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            $user->forceFill(['llm_lease' => null, 'llm_lease_until' => null])->save();
            if ($locked->activeRun?->isActive()) $locked->activeRun->update(['status' => 'cancelled']);
            $locked->editorialMessages()->where('status', 'pending')->update(['status' => 'failed']);
            if ($locked->editorial_stage === 'editing') $locked->update(['editorial_stage' => 'paused']);
            if ($locked->canResumeEditing()) app(\App\Services\EditorialWorkflow::class)->say($locked, 'chat_paused');
        });
        return response()->json(['ok' => true]);
    }

    public function resume(Request $request, Book $book)
    {
        $this->owner($book);
        $data = $request->validate(['run_id' => 'required|integer']);
        return DB::transaction(function () use ($book, $data) {
            $user = \App\Models\User::lockForUpdate()->findOrFail($book->user_id);
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            $run = $locked->activeRun()->lockForUpdate()->first();
            $locked->setRelation('activeRun', $run);
            abort_unless($locked->canResumeEditing() && $run->id === (int) $data['run_id'], 409, __('editor.conflict'));
            abort_if($locked->editorialMessages()->where('status', 'pending')->exists(), 409, __('editor.chat_pending'));
            $user->forceFill(['llm_paused' => false])->save();
            $run->update(['status' => 'queued', 'error' => null, 'prompt' => $locked->prompt ?: $run->prompt]);
            $locked->update(['editorial_stage' => 'editing']);
            app(\App\Services\EditorialWorkflow::class)->say($locked, 'chat_resumed');
            return response()->json(['ok' => true]);
        });
    }

    public function retry(Book $book)
    {
        $this->owner($book);
        DB::transaction(function () use ($book) {
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            $run = $locked->activeRun()->lockForUpdate()->first();
            abort_unless($run && in_array($run->status, ['failed', 'cancelled', 'queued', 'running']), 409);
            abort_unless(trim($run->prompt ?? '') !== '', 422, __('editor.prompt_required'));
            $run->update(['status' => 'queued', 'error' => null]);
        });
        app(BrowserQueue::class)->resume(auth()->id(), false);
        return response()->json(['ok' => true]);
    }

    public function decision(Request $request, Book $book, Chunk $chunk)
    {
        $this->owner($book);
        $data = $request->validate(['index' => 'required|integer|min:0', 'status' => 'required|in:accepted,rejected,pending',
            'version' => 'required_without:revision|integer', 'revision' => 'nullable|integer|min:1']);
        $response = DB::transaction(function () use ($book, $chunk, $data) {
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            if (!isset($data['revision'])) {
                abort_unless($locked->version === $data['version'], 409, __('editor.save_conflict'));
            }
            abort_unless($chunk->editing_run_id === $locked->active_run_id, 404);
            $chunk = Chunk::lockForUpdate()->findOrFail($chunk->id);
            abort_unless($chunk->status === 'completed', 409, __('editor.chunk_not_processed'));
            if (isset($data['revision'])) {
                abort_unless($chunk->revision === $data['revision'], 409, __('editor.save_conflict'));
            }
            $segments = $chunk->segments;
            abort_unless(isset($segments[$data['index']]) && $segments[$data['index']]['type'] === 'change', 422);
            $segment = $segments[$data['index']];
            if ($segment['status'] !== $data['status']) {
                $segments[$data['index']]['status'] = $data['status'];
                $chunk->update(['segments' => $segments, 'revision' => $chunk->revision + 1]);
                $locked->increment('version');
                if ($locked->learn) {
                    $offset = mb_strlen(implode('', array_column(array_slice($segments, 0, $data['index']), 'before')));
                    $identity = ['book_id' => $book->id, 'chunk_id' => $chunk->id,
                        'suggestion_key' => hash('sha256', json_encode([$offset, $segment['before'], $segment['after']]))];
                    if ($data['status'] === 'pending') {
                        Feedback::where($identity)->whereIn('status', ['awaiting', 'pending', 'failed'])->delete();
                    } else {
                        Feedback::updateOrCreate($identity, ['before' => $segment['before'],
                            'after' => app(\App\Services\Italics::class)->encode($segment['after'], $segment['italics'] ?? []), 'decision' => $data['status'], 'status' => 'awaiting']);
                    }
                }
            }
            $chunk->segments = app(\App\Services\SourceFormatting::class)->chunk($locked, $chunk);
            return response()->json(['version' => $locked->version, 'chunk' => $this->chunkPayload($chunk)]);
        });
        // Reviewing never resumes cancelled editing or overrides an explicitly paused queue.
        return $response;
    }

    public function retryLearning(Book $book)
    {
        $this->owner($book);
        DB::transaction(function () use ($book) {
            $locked = Book::lockForUpdate()->findOrFail($book->id);
            abort_unless($locked->learn, 422);
            Feedback::where('book_id', $book->id)->whereIn('status', ['awaiting', 'failed'])->update(['status' => 'pending']);
            $locked->update(['learning_requested' => true, 'learning_hint_dismissed' => true]);
        });
        app(BrowserQueue::class)->resume(auth()->id(), false);
        return response()->json(['ok' => true]);
    }

    public function dismissLearning(Book $book)
    {
        $this->owner($book);
        $book->update(['learning_hint_dismissed' => true]);
        return response()->json(['ok' => true]);
    }

    private function exportSource(Book $book): ?string
    {
        if (Storage::exists($book->original_path)) return Storage::path($book->original_path);
        $format = $book->original_formatting;
        abort_if(!empty($format['revisions']) || app(\App\Services\SourceFormatting::class)->yellowRanges($format['runs'] ?? []) !== [],
            409, __('editor.word_missing'));
        return null;
    }

    public function export(Request $request, Book $book, TextEditor $editor, Docx $docx)
    {
        $this->owner($book);
        set_time_limit(240);
        $path = $docx->export($book->original_text, $editor->rendered($book, true), $book->title, app(\App\Services\Italics::class)->book($book, true), $this->exportSource($book), $book->language, $request->user()->revision_author ?? 'LE Editor');
        return response()->download($path, app(\App\Services\ExportFilename::class)->next($book),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])->deleteFileAfterSend();
    }

    public function prepareExport(Request $request, Book $book, TextEditor $editor, Docx $docx)
    {
        $this->owner($book);
        set_time_limit(240);
        $downloads = app(\App\Services\PreparedDownload::class);
        $downloads->cleanup(auth()->id());
        $path = $docx->export($book->original_text, $editor->rendered($book, true), $book->title, app(\App\Services\Italics::class)->book($book, true), $this->exportSource($book), $book->language, $request->user()->revision_author ?? 'LE Editor');
        $token = $downloads->store($book, $path, app(\App\Services\ExportFilename::class)->next($book));
        return response()->json(['url'=>route('books.prepared-download', [$book, $token])]);
    }

    public function preparedDownload(Book $book, string $token)
    {
        $this->owner($book);
        return app(\App\Services\PreparedDownload::class)->download($book, $token);
    }

    public function destroy(Book $book)
    {
        $this->owner($book);
        Storage::delete($book->original_path);
        $book->delete();
        return redirect()->route('books.index');
    }
}
