<?php
namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use App\Services\BrowserQueue;
use App\Services\EditorialWorkflow;
use App\Services\OpenRouter;
use App\Services\TextEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EditorialConversationTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejected_api_key_is_reported_in_chat_when_queue_request_succeeds(): void
    {
        $book = $this->book();
        $book->user->update(['openrouter_api_key' => 'test-bad-key']);
        config(['editor.dev_mode' => false, 'editor.api_key' => 'test-server', 'editor.providers' => ['test']]);
        \Illuminate\Support\Facades\Http::fake([
            '*/models' => \Illuminate\Support\Facades\Http::response(['data' => [[
                'id' => 'test/model', 'name' => 'Test', 'pricing' => ['completion' => '0.000002'],
            ]]]),
            '*/chat/completions' => \Illuminate\Support\Facades\Http::response(['error' => ['message' => 'private provider detail']], 401),
        ]);
        $this->postJson("/books/{$book->id}/chat", ['content' => 'Plan'])->assertOk();
        $this->postJson('/queue/step')->assertOk();
        $this->assertDatabaseHas('api_logs', ['book_id' => $book->id, 'http_status' => 401]);
        $this->getJson("/books/{$book->id}/state?all=1")->assertOk()
            ->assertJsonPath('chat.0.status', 'failed')->assertJsonPath('chat.0.kind', 'error:chat_user_key')
            ->assertDontSee('test-bad-key')->assertDontSee('private provider detail');
    }

    public function test_opening_and_initial_plan_report_the_actual_word_annotations(): void
    {
        $book = $this->book();
        $workflow = app(EditorialWorkflow::class);
        $this->assertSame(trans('editor.chat_opening', [], 'en'), $workflow->opening($book));
        $format = ['word_marks' => [['id' => '1'], ['id' => '2'], ['id' => '2']],
            'revisions' => ['last' => 1, 'examples' => [['before' => 'Earlier', 'after' => 'Original']]],
            'runs' => [], 'paragraphs' => [['start' => 0, 'end' => 20]]];
        $book->update(['original_formatting' => $format, 'editorial_stage' => 'awaiting_consent']);
        $this->assertStringContainsString('2 tracked changes', $workflow->opening($book));
        $this->assertStringNotContainsString('yellow', $workflow->opening($book));
        $format['runs'] = [['start' => 0, 'end' => 3, 'attributes' => ['background' => '#ffff00']],
            ['start' => 3, 'end' => 8, 'attributes' => ['background' => '#ffff00']]];
        $book->update(['original_formatting' => array_merge($format, ['word_marks' => [], 'revisions' => []])]);
        $this->assertStringContainsString('one yellow highlight', $workflow->opening($book));
        $this->assertStringNotContainsString('tracked change', $workflow->opening($book));
        $book->update(['original_formatting' => $format]);
        $book->editorialMessages()->create(['role' => 'assistant', 'kind' => 'opening', 'content' => 'Old opening']);
        $this->get("/books/{$book->id}")->assertOk();
        $this->get("/books/{$book->id}")->assertOk();
        $opening = $book->editorialMessages()->sole()->content;
        $this->assertStringContainsString('2 tracked changes', $opening);
        $this->assertStringContainsString('one yellow highlight', $opening);
        $this->postJson("/books/{$book->id}/chat", ['content' => ''])->assertOk();
        $this->answer(['action' => 'plan'], function ($args) {
            $payload = json_decode($args[3], true);
            $this->assertSame(['edits' => 2, 'yellow' => 1], $payload['word_mark_counts']);
            $this->assertSame('Earlier', $payload['word_history']['examples'][0]['before']);
            $this->assertSame('Original', $payload['yellow_examples'][0]['preview']);
            $this->assertStringContainsString('tell the user', $args[2]);
        });
        app(BrowserQueue::class)->step($book->user_id);
        $this->assertSame('clarifying', $book->fresh()->editorial_stage);
    }

    public function test_resume_button_preserves_the_run_and_skips_completed_blocks(): void
    {
        $book = $this->book();
        $text = str_repeat('First ', 100)."\n\nSecond.";
        $book->update(['chunk_size' => 100, 'text' => $text, 'original_text' => $text]);
        app(EditorialWorkflow::class)->start($book, 'original');
        $run = $book->fresh()->activeRun;
        $run->chunks()->first()->update(['status' => 'completed']);
        $run->update(['completed_chunks' => 1, 'status' => 'running']);
        $token = app(BrowserQueue::class)->claim($book->user_id);
        $base = "/books/{$book->id}";
        $this->postJson("$base/cancel")->assertOk();
        $this->get($base)->assertOk()->assertSee('resume-work');
        $this->getJson("$base/state?all=1")->assertJsonPath('can_resume', true);
        $this->postJson("$base/resume", ['run_id' => $run->id + 1])->assertStatus(409);
        $this->postJson("$base/resume", ['run_id' => $run->id])->assertOk();
        $this->assertNull(app(BrowserQueue::class)->commit($book->user_id, $token, fn () => true));
        $this->assertSame($run->id, $book->fresh()->active_run_id);
        $this->assertSame(1, $run->fresh()->completed_chunks);
        $this->getJson("$base/state?all=1")->assertJsonPath('can_resume', false)->assertJsonPath('run.status', 'queued');
        $this->answer(['edited_text' => 'Second.', 'comment' => 'Done.'], function ($args) {
            $this->assertSame('Second.', explode("\n", $args[3], 2)[1]);
        });
        app(BrowserQueue::class)->step($book->user_id);
        $this->assertSame('completed', $run->fresh()->status);
        $this->postJson("$base/resume", ['run_id' => $run->id])->assertStatus(409);
    }

    public function test_paragraph_button_sets_next_pass_and_previous_context_is_bounded(): void
    {
        $book = $this->book();
        $opening = 'Omitted '.str_repeat('önce ', 250)."\n\n";
        $text = $opening.'Last paragraph.';
        $book->update(['text' => $text, 'original_text' => $text, 'editorial_stage' => 'ready',
            'original_formatting' => ['paragraphs' => [['start' => 0], ['start' => mb_strlen($opening)]], 'runs' => []]]);
        $this->assertSame(1000, $book->chunk_size);
        $url = "/books/{$book->id}/start-paragraph";
        $this->patchJson($url, ['paragraph' => 3])->assertStatus(422);
        $this->patchJson($url, ['paragraph' => 2])->assertOk();
        $this->assertNull($book->fresh()->active_run_id);
        $this->send($book, 'Start', ['action' => 'start']);
        $run = $book->fresh()->activeRun;
        $this->assertSame(1, $run->completed_chunks);
        $this->assertArrayNotHasKey('start_pending', $book->fresh()->original_formatting);
        $this->patchJson($url, ['paragraph' => 1])->assertStatus(409);
        $this->answer(['edited_text' => 'Edited ending.', 'comment' => 'Reviewed.'], function ($args) {
            [$metadata, $text] = explode("\n", $args[3], 2);
            $this->assertSame(trim(str_repeat('önce ', 250)), json_decode($metadata, true)['previous_context']);
            $this->assertSame('Last paragraph.', $text);
        });
        app(BrowserQueue::class)->step($book->user_id);
        $this->assertSame($opening.'Edited ending.', app(TextEditor::class)->rendered($book->fresh(), true));
        $this->patchJson($url, ['paragraph' => 1])->assertOk();
        $this->send($book, 'Resume', ['action' => 'resume']);
        $next = $book->fresh()->activeRun;
        $this->assertNotSame($run->id, $next->id);
        $this->assertSame(0, $next->completed_chunks);
        $this->assertSame($opening.'Edited ending.', $next->chunks[0]->input_text);
    }

    public function test_word_continuation_skips_prefix_and_automatically_includes_examples_and_highlights(): void
    {
        $book = $this->book();
        $text = "Önce.\n\nYeni metin.";
        $book->update(['text' => $text, 'original_text' => $text, 'editorial_stage' => 'ready',
            'original_formatting' => ['paragraphs' => [['start' => 0, 'end' => 5], ['start' => 7, 'end' => 18]],
                'runs' => [['start' => 7, 'end' => 11, 'attributes' => ['background' => '#ffff00']]],
                'revisions' => ['last' => 1, 'examples' => [['before' => 'Evvel.', 'after' => 'Önce.']]]]]);
        $this->get("/books/{$book->id}")->assertOk()->assertSee('reading-dialog')
            ->assertDontSee('word-start')->assertDontSee('word-yellow')->assertDontSee('word-examples');
        $this->getJson("/books/{$book->id}/state?all=1")->assertOk();
        $this->postJson("/books/{$book->id}/chat", ['content' => 'Plan', 'start_paragraph' => 2])->assertOk();
        $this->answer([], function ($args) {
            $payload = json_decode($args[3], true);
            $this->assertSame(2, $payload['word_history']['first_editable_paragraph']);
            $this->assertSame('Evvel.', $payload['word_history']['examples'][0]['before']);
            $this->assertSame('Yeni', $payload['yellow_examples'][0]['preview']);
        });
        app(BrowserQueue::class)->step($book->user_id);
        $this->postJson("/books/{$book->id}/chat", ['content' => 'Start'])->assertOk();
        $this->answer(['action' => 'start', 'prompt' => 'Review yellow words.'], function ($args) {
            $payload = json_decode($args[3], true);
            $this->assertSame('Evvel.', $payload['word_history']['examples'][0]['before']);
            $this->assertSame('', $payload['excerpt']);
            $this->assertSame('Yeni', $payload['yellow_examples'][0]['preview']);
        });
        app(BrowserQueue::class)->step($book->user_id);
        $run = $book->fresh()->activeRun;
        $this->assertSame(1, $run->completed_chunks);
        $this->assertSame("Önce.\n\n", $run->chunks[0]->source);
        $this->assertSame('completed', $run->chunks[0]->status);
        $this->assertSame('pending', $run->chunks[1]->status);
        $this->answer(['edited_text' => 'Yeni metin.', 'comment' => 'Reviewed.'], function ($args) {
            $this->assertStringContainsString('yellow_highlights', $args[3]);
            $this->assertStringContainsString('Yeni metin.', $args[3]);
            [$metadata, $editable] = explode("\n", $args[3], 2);
            $this->assertSame('Önce.', json_decode($metadata, true)['previous_context']);
            $this->assertStringNotContainsString('Önce', $editable);
        });
        app(BrowserQueue::class)->step($book->user_id);
        $this->assertSame($text, app(TextEditor::class)->rendered($book->fresh(), true));
    }

    public function test_followup_pass_only_sends_requested_chapter_with_prior_edits_and_keeps_surrounding_text(): void
    {
        $book = $this->book();
        $original = "Chapter 1\n\nEarly.\n\nChapter 2\n\nRed house.\n\nChapter 3\n\nEnd.";
        $current = str_replace(['Early','Red','End'], ['Earlier','Blue','Ending'], $original);
        $book->update(['text' => $current, 'original_text' => $original, 'editorial_stage' => 'completed']);
        $this->getJson("/books/{$book->id}/state?all=1")->assertOk();
        $book->refresh()->activeRun->update(['status' => 'completed', 'completed_chunks' => 1]);
        $this->postJson("/books/{$book->id}/chat", ['content' => 'Only in chapter 2, undo the color change'])->assertOk();
        $this->answer(['action' => 'pass', 'prompt' => 'Restore the old color.',
            'target' => ['kind' => 'chapter', 'value' => 2, 'extent' => 'only']], function ($args) {
            $input = json_decode($args[3], true);
            $this->assertSame('', $input['excerpt']);
            $this->assertCount(3, $input['block_map']['headings']);
        });
        app(BrowserQueue::class)->step($book->user_id);
        $run = $book->fresh()->activeRun;
        $this->assertSame(['completed','pending','completed'], $run->chunks->pluck('status')->all());
        $this->answer(['edited_text' => "Chapter 2\n\nRed house.", 'comment' => 'Restored.'], function ($args) {
            [$info, $text] = explode("\n", $args[3], 2);
            $this->assertSame("Chapter 2\n\nBlue house.\n\n", $text);
            $edit = json_decode($info, true)['prior_edits'][0];
            $this->assertSame('Red', $edit['before']);
            $this->assertSame('Blue', $edit['after']);
            $this->assertStringNotContainsString('Ending.', $args[3]);
        });
        app(BrowserQueue::class)->step($book->user_id);
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(str_replace('Blue', 'Red', $current), app(TextEditor::class)->rendered($book->fresh(), true));
    }

    public function test_ambiguous_missing_or_substituted_locations_do_not_start_an_edit(): void
    {
        $book = $this->book();
        $text = "1\n\nWords.\n\n1\n\nMore.";
        $book->update(['text' => $text, 'original_text' => $text, 'editorial_stage' => 'completed']);
        foreach ([['chapter',1], ['chapter',9], ['block',1]] as [$kind,$value]) {
            $this->send($book, 'Start from chapter '.$value, ['action' => 'pass', 'prompt' => 'Replace.',
                'target' => ['kind' => $kind, 'value' => $value, 'extent' => 'from']]);
            $this->assertSame(__('editor.location_missing', [], 'en'), $book->editorialMessages()->latest('id')->first()->content);
            $this->assertNull($book->fresh()->active_run_id);
            $this->assertSame('Preserve voice.', $book->fresh()->prompt);
        }
    }

    public function test_question_reads_one_passage_and_followup_can_target_it(): void
    {
        $book = $this->book();
        $book->update(['original_text' => "First.\n\nOld wording.\n\nLast.", 'text' => "First.\n\nNew wording.\n\nLast.", 'editorial_stage' => 'completed']);
        $this->getJson("/books/{$book->id}/state?all=1")->assertOk();
        $id = $book->refresh()->active_run_id;
        $this->postJson("/books/{$book->id}/chat", ['content' => 'Why did you write New wording?'])->assertOk();
        $this->mock(OpenRouter::class, function ($mock) {
            $mock->shouldReceive('model')->andReturn([]);
            $mock->shouldReceive('editingBudget')->andReturn(['max_tokens' => 9000, 'reasoning' => []]);
            $mock->shouldReceive('complete')->once()->andReturn(['text' => json_encode([
                'action' => 'inspect', 'target' => ['kind' => 'quote', 'value' => 'New wording', 'extent' => 'only'],
                'message' => 'Checking', 'title' => 'Book', 'language' => 'en', 'genre' => 'fiction', 'suggestions' => []])]);
            $mock->shouldReceive('complete')->once()->andReturnUsing(function (...$args) {
                $payload = json_decode($args[3], true);
                $this->assertSame("New wording.\n\n", $payload['passage']);
                $this->assertSame('Old', $payload['prior_edits'][0]['before']);
                return ['text' => 'I changed Old to New.'];
            });
        });
        app(BrowserQueue::class)->step($book->user_id);
        $this->assertSame($id, $book->fresh()->active_run_id);
        $this->assertSame('I changed Old to New.', $book->editorialMessages()->latest('id')->first()->content);
        $this->send($book, 'Undo just that.', ['action' => 'pass','prompt' => 'Restore Old.',
            'target' => ['kind' => 'previous', 'extent' => 'only']]);
        $this->assertSame("New wording.\n\n", $book->fresh()->activeRun->chunks()->where('status', 'pending')->sole()->input_text);
    }

    public function test_from_chapter_continues_to_end_and_changes_only_skips_untouched_blocks(): void
    {
        $book = $this->book();
        $blocks = ["1. Bölüm\n\nBaşlangıç.\n\n", "2. Bölüm\n\nİkinci.\n\n", "3. Bölüm\n\nSon."];
        $book->update(['original_text' => implode('', $blocks), 'text' => implode('', $blocks), 'editorial_stage' => 'completed']);
        $run = $book->runs()->create(['status' => 'completed', 'prompt' => 'Old prompt', 'language' => 'tr',
            'model' => 'test/model', 'chunk_size' => 1000, 'total_chunks' => 3, 'completed_chunks' => 3]);
        foreach ($blocks as $position => $source) {
            $edited = str_replace('İkinci.', 'İkinci kısım.', $source);
            $run->chunks()->create(['position' => $position, 'status' => 'completed', 'source' => $source,
                'input_text' => $source, 'segments' => app(TextEditor::class)->diff($source, $edited)]);
        }
        $book->update(['active_run_id' => $run->id]);
        $map = new \App\Services\ManuscriptMap($book->fresh());
        $target = ['kind' => 'chapter','value' => 2,'extent' => 'from'];
        $pieces = app(\App\Services\EditorialPassage::class)->partition($book->fresh(), $map->resolve($target));
        $this->assertSame([false, true, true], array_column($pieces, 'edit'));
        $this->send($book, '2. bölümden itibaren sadece yapılan değişikliklere bak.', [
            'action' => 'pass', 'prompt' => 'Review the previous edits only.', 'target' => $target + ['changes_only' => true]]);
        $this->assertSame(['completed', 'pending', 'completed'], $book->fresh()->activeRun->chunks->pluck('status')->all());
    }

    private function book(): Book
    {
        $user = User::factory()->create(['locale' => 'en', 'default_model' => 'test/model']);
        $this->actingAs($user);
        return Book::create(['user_id' => $user->id, 'title' => 'Book', 'language' => 'en',
            'original_path' => 'missing.docx', 'original_text' => 'Original manuscript.', 'text' => 'Original manuscript.',
            'model' => 'test/model', 'metadata_status' => 'complete', 'editorial_plan' => [], 'prompt' => 'Preserve voice.']);
    }

    private function answer(array $data, ?\Closure $inspect = null): void
    {
        $reply = array_merge(['action' => 'reply', 'title' => 'Book', 'author' => null, 'language' => 'en', 'genre' => 'fiction',
            'message' => 'Would you like to start editing?', 'suggestions' => []], $data);
        $this->mock(OpenRouter::class, function ($mock) use ($reply, $inspect) {
            $mock->shouldReceive('model')->andReturn(['id' => 'test/model']);
            $mock->shouldReceive('editingBudget')->andReturn(['max_tokens' => 8000, 'reasoning' => []]);
            $mock->shouldReceive('complete')->once()->andReturnUsing(function (...$args) use ($reply, $inspect) {
                if ($inspect) $inspect($args);
                return ['text' => json_encode($reply), 'tokens' => 10, 'cost' => 0.001];
            });
        });
    }

    private function send(Book $book, string $text, array $response): void
    {
        $this->postJson("/books/{$book->id}/chat", ['content' => $text])->assertOk();
        $this->answer($response);
        app(BrowserQueue::class)->step($book->user_id);
    }

    public function test_an_open_legacy_checklist_becomes_one_chat_question_once(): void
    {
        $book = $this->book();
        $items = [['label' => 'Style', 'instruction' => 'Preserve voice.', 'reason' => 'Distinct voice.']];
        $book->update(['editorial_plan' => $items]);
        $book->editorialMessages()->create(['role' => 'assistant', 'content' => 'Plan', 'suggestions' => $items]);
        $this->get("/books/{$book->id}")->assertOk();
        $this->get("/books/{$book->id}")->assertOk();
        $this->assertSame(2, $book->editorialMessages()->count());
        $this->assertSame('clarifying', $book->fresh()->editorial_stage);
        $this->assertStringContainsString('Preserve voice.', $book->editorialMessages()->latest('id')->first()->content);
    }

    public function test_group_answers_and_final_approval_are_separate_chat_turns(): void
    {
        $book = $this->book();
        $book->update(['editorial_stage' => 'awaiting_consent']);
        $this->send($book, '', ['action' => 'plan', 'message' => 'I found repetitions. Shall I start?', 'prompt' => 'Unapproved.',
            'suggestions' => [
                ['label' => 'Highlights', 'reason' => 'Repeated words.', 'instruction' => 'Review highlights.', 'question' => 'Review yellow highlights?'],
                ['label' => 'Tone', 'reason' => 'Mixed tone.', 'instruction' => 'Change tone.', 'question' => 'Change tone?'],
                ['label' => 'Grammar', 'reason' => 'Typos.', 'instruction' => 'Fix grammar.', 'question' => 'Correct grammar?'],
            ]]);
        $last = fn () => $book->editorialMessages()->latest('id')->first()->content;
        $this->assertSame("I found repetitions.\n\nReview yellow highlights?", $last());
        $this->send($book, 'Yes, only repeats', ['decision' => 'custom', 'instruction' => 'Check highlighted repeats only.']);
        $this->assertSame('Change tone?', $last());
        $this->send($book, 'no', ['decision' => 'decline']);
        $this->assertSame('Correct grammar?', $last());
        $this->send($book, 'yes go ahead', ['decision' => 'accept']);
        $this->assertSame('confirming_plan', $book->fresh()->editorial_stage);
        $this->assertStringContainsString('Check highlighted repeats only.', $last());
        $this->assertStringContainsString('Fix grammar.', $last());
        $this->assertStringNotContainsString('Change tone.', $last());
        $this->assertSame('Preserve voice.', $book->fresh()->prompt);
        $this->assertNull($book->fresh()->activeRun);
        $this->postJson("/books/{$book->id}/chat", ['content' => ''])->assertStatus(422);
        $this->send($book, 'no', ['decision' => 'decline']);
        $this->send($book, 'Just grammar', ['decision' => 'revise', 'goals' => ['Fix grammar.']]);
        $this->assertStringNotContainsString('repeats', $last());
        $this->assertNull($book->fresh()->activeRun);
        $this->send($book, 'good go ahead', ['decision' => 'confirm']);
        $this->assertSame('editing', $book->fresh()->editorial_stage);
        $this->assertSame('Fix grammar.', $book->fresh()->activeRun->prompt);
    }

    public function test_clarification_and_declining_every_group_cannot_start_an_edit(): void
    {
        $book = $this->book();
        $this->send($book, 'Plan', ['action' => 'plan', 'suggestions' => array_fill(0, 8,
            ['label' => 'Tone', 'reason' => 'Mixed tone.', 'instruction' => 'Change tone.'])]);
        $this->assertCount(4, $book->fresh()->editorial_plan['groups']);
        $this->send($book, 'Why?', ['decision' => 'clarify', 'question' => 'The tone changes. Make it consistent?']);
        $this->send($book, 'yes', ['decision' => 'confirm']);
        $this->assertSame(0, $book->fresh()->editorial_plan['index']);
        for ($i = 0; $i < 4; $i++) $this->send($book, 'no', ['decision' => 'decline']);
        $this->assertSame('clarifying', $book->fresh()->editorial_stage);
        $this->assertSame([], $book->fresh()->editorial_plan['goals']);
        $this->assertNull($book->fresh()->activeRun);
    }

    public function test_restart_requires_source_and_confirmation_and_uses_requested_baseline(): void
    {
        $book = $this->book();
        app(EditorialWorkflow::class)->start($book, 'original');
        $book->refresh(); $oldRun = $book->activeRun;
        $oldRun->chunks()->first()->update(['status' => 'completed', 'output' => 'Edited manuscript.',
            'segments' => app(TextEditor::class)->diff('Original manuscript.', 'Edited manuscript.')]);
        $oldRun->update(['status' => 'completed', 'completed_chunks' => 1]);
        $this->send($book, 'Restart', ['action' => 'restart_ask']);
        $this->assertSame('restart_choice', $book->fresh()->editorial_stage);
        $this->assertSame($oldRun->id, $book->fresh()->active_run_id);
        $this->send($book, 'Keep the edits', ['action' => 'restart_keep', 'prompt' => 'Correct punctuation only.']);
        $this->assertSame('restart_confirmation', $book->fresh()->editorial_stage);
        $this->assertSame($oldRun->id, $book->fresh()->active_run_id);
        $this->send($book, 'Yes', ['action' => 'confirm_restart']);
        $kept = $book->fresh()->activeRun;
        $this->assertNotSame($oldRun->id, $kept->id);
        $this->assertSame('Edited manuscript.', $kept->chunks()->first()->input_text);
        $this->assertSame('Original manuscript.', $kept->chunks()->first()->source);
        $this->send($book, 'Start over with the original', ['action' => 'restart_original']);
        $this->assertSame($kept->id, $book->fresh()->active_run_id);
        $this->send($book, 'Confirm', ['action' => 'confirm_restart']);
        $this->assertSame('Original manuscript.', $book->fresh()->activeRun->chunks()->first()->input_text);
    }

    public function test_context_contains_five_pairs_and_current_prompt_without_progress_displacing_pairs(): void
    {
        $book = $this->book();
        for ($i = 0; $i < 7; $i++) {
            $user = $book->editorialMessages()->create(['role' => 'user', 'content' => "Question $i"]);
            $book->editorialMessages()->create(['role' => 'assistant', 'content' => "Answer $i", 'reply_to' => $user->id]);
            $book->editorialMessages()->create(['role' => 'assistant', 'content' => "Progress $i", 'kind' => 'progress']);
        }
        $this->postJson("/books/{$book->id}/chat", ['content' => 'Current message'])->assertOk();
        $this->answer([], function ($args) {
            $input = json_decode($args[3], true);
            $this->assertCount(5, $input['conversation']);
            $this->assertSame('Question 2', $input['conversation'][0]['user']['content']);
            $this->assertSame('Answer 6', $input['last_assistant_message']);
            $this->assertSame('Current message', $input['current_message']);
            $this->assertSame('Preserve voice.', $input['chosen_instructions']);
        });
        app(BrowserQueue::class)->step($book->user_id);
    }

    private function heldRewrite(): array
    {
        $book = $this->book();
        $source = 'This is the original passage with a quiet voice. The author pauses to look outside and sees the familiar trees across the street. Nothing moves for several minutes.';
        $replacement = 'Without warning everyone began rushing towards an enormous building beyond town. Suddenly dozens of birds appeared overhead while lightning lit up every window in sight.';
        $book->update(['text' => $source, 'original_text' => $source]);
        app(EditorialWorkflow::class)->start($book, 'original');
        $chunk = $book->refresh()->activeRun->chunks()->first();
        $this->answer(['edited_text' => $replacement, 'comment' => 'Fixed punctuation.', 'needs_followup' => false]);
        app(BrowserQueue::class)->step($book->user_id);
        $this->assertSame('awaiting_followup', $book->fresh()->editorial_stage);
        $this->assertSame('cancelled', $book->fresh()->activeRun->status);
        $this->assertSame(0, $book->fresh()->activeRun->completed_chunks);
        $this->assertSame($chunk->segments, $chunk->fresh()->segments);
        $this->assertNull($chunk->fresh()->output);
        $this->assertStringContainsString('Proposed wording', $book->fresh()->editorial_question);
        $this->assertSame($source, app(\App\Services\TextEditor::class)->rendered($book->fresh(), true));
        return [$book, $chunk, $replacement];
    }

    public function test_large_edit_needs_specific_approval_and_only_applies_the_held_output(): void
    {
        [$book, $chunk, $replacement] = $this->heldRewrite();
        app(BrowserQueue::class)->resume($book->user_id);
        $this->assertSame('cancelled', $book->fresh()->activeRun->status);
        $this->send($book, 'continue', ['action' => 'resume', 'large_edit_decision' => 'apply']);
        $this->assertNull($chunk->fresh()->output);
        $this->send($book, 'No, do not apply this.', ['large_edit_decision' => 'apply']);
        $this->assertNull($chunk->fresh()->output);
        $this->send($book, 'Apply the proposed rewrite to this block.', ['large_edit_decision' => 'apply']);
        $this->assertSame($replacement, $chunk->fresh()->output);
        $this->assertSame('completed', $book->fresh()->activeRun->status);
        $this->assertArrayNotHasKey('held_edit', $book->fresh()->editorial_plan);
    }

    public function test_skipping_a_held_rewrite_preserves_the_original(): void
    {
        [$book, $chunk] = $this->heldRewrite();
        $this->send($book, 'Skip this block', ['large_edit_decision' => 'skip']);
        $this->assertSame('completed', $chunk->fresh()->status);
        $this->assertSame($chunk->segments, $chunk->fresh()->segments);
        $this->assertNull($chunk->fresh()->output);
    }

    public function test_retry_uses_the_original_input_and_still_checks_for_large_edits(): void
    {
        [$book, $chunk, $replacement] = $this->heldRewrite();
        $this->send($book, 'Try minimal corrections', ['large_edit_decision' => 'retry']);
        $this->assertSame('queued', $book->fresh()->activeRun->status);
        $this->answer(['edited_text' => $replacement, 'comment' => 'Rewritten.'], function ($args) use ($chunk) {
            $this->assertStringContainsString('Retry this block conservatively', $args[2]);
            $this->assertStringContainsString($chunk->source, $args[3]);
        });
        app(BrowserQueue::class)->step($book->user_id);
        $this->assertSame('awaiting_followup', $book->fresh()->editorial_stage);
        $this->assertNull($chunk->fresh()->output);
    }

    public function test_small_corrections_are_allowed_but_moved_passages_are_flagged(): void
    {
        $guard = app(\App\Services\LargeEditGuard::class);
        $a = "13\n\nKalbim yamuk yumuk atmaya devam ediyordu. Yirmi dakika dedim, yirmi dakika bekleyince bu korku geçicek. Bir nefes çektim. Ağzıma burnuma yapışan toz kokusu daha azdı. Elimi getirmek istedim, yapamadım.";
        $b = "14\n\nBu düşünce ciğerimi kesik kesik yaptı. Keşke sigara içmeseydim. Manuel, parça parça çekiyordum nefesimi, sonra parça parça verebiliyordum. Burnumda yamukluk vardı, ondan da gelmiyordu. Burnumu koparıp atmak istedim.";
        $before = $a."\n\n".$b;
        $after = str_replace(['Yirmi dakika dedim', 'geçicek.'], ['“Yirmi dakika,” dedim', 'geçicek.”'], $before);
        $this->assertNull($guard->sample($before, $after));
        $this->assertNotNull($guard->sample($before, $b."\n\n".$a));
        $this->assertNotNull($guard->sample($before, $a));
    }

    private function blockResponse(Book $book, string $text, ?\Closure $check = null): void
    {
        $this->mock(OpenRouter::class, function ($mock) use ($text, $check) {
            $mock->shouldReceive('model')->andReturn(['id' => 'test/model']);
            $mock->shouldReceive('editingBudget')->andReturn(['max_tokens' => 8000, 'reasoning' => []]);
            $mock->shouldReceive('complete')->once()->andReturnUsing(function (...$args) use ($text, $check) {
                if ($check) $check($args[2]);
                if ($text === 'incomplete_output') throw new \RuntimeException($text);
                return ['text' => $text, 'tokens' => 15, 'cost' => 0.001];
            });
        });
        app(BrowserQueue::class)->step($book->user_id);
    }

    public function test_failed_edit_resumes_and_accepts_matching_plain_manuscript_without_json(): void
    {
        $book = $this->book();
        $text = "Sokağın ucunda durdum ve etrafa baktım.\n\nHava kararmıştı ama hâlâ yürüyordum.";
        $book->update(['original_text' => $text, 'text' => $text]);
        app(EditorialWorkflow::class)->start($book, 'original');
        $run = $book->fresh()->activeRun;
        $run->update(['status' => 'failed', 'error' => 'suspicious_output']);
        $this->assertTrue($book->fresh()->canResumeEditing());
        $this->postJson("/books/{$book->id}/resume", ['run_id' => $run->id])->assertOk();
        $edited = str_replace(' ama', ', ama', $text);
        $this->blockResponse($book, $edited);
        $this->assertSame($edited, $run->chunks()->first()->output);
        $this->assertSame('completed', $run->fresh()->status);
    }

    public function test_followup_answers_survive_truncation_and_a_compact_retry(): void
    {
        $book = $this->book();
        app(EditorialWorkflow::class)->start($book, 'original');
        $run = $book->fresh()->activeRun;
        foreach (['Change the first word?', 'Keep this ending?'] as $question) {
            $this->answer(['needs_followup' => true, 'question' => $question]);
            app(BrowserQueue::class)->step($book->user_id);
            $this->send($book, 'Yes please', ['action' => 'resume', 'prompt' => 'Preserve voice.']);
        }
        $this->blockResponse($book, 'incomplete_output');
        $this->assertSame('queued', $run->fresh()->status);
        $this->assertNull($run->chunks()->first()->output);
        $this->blockResponse($book, '{"replacements":[{"before":"Original","after":"Revised"}]}', function ($system) {
            $this->assertStringContainsString('Change the first word?', $system);
            $this->assertStringContainsString('Keep this ending?', $system);
            $this->assertStringContainsString('replacements', $system);
        });
        $this->assertSame('Revised manuscript.', $run->chunks()->first()->output);
        $this->assertSame('completed', $run->fresh()->status);
    }

    public function test_invalid_reply_retries_once_then_asks_without_committing(): void
    {
        $book = $this->book();
        app(EditorialWorkflow::class)->start($book, 'original');
        $run = $book->fresh()->activeRun;
        $this->blockResponse($book, '{"edited_text":"partial');
        $this->blockResponse($book, '{"replacements":[{"before":"missing","after":"wrong"}]}');
        $this->assertSame('awaiting_followup', $book->fresh()->editorial_stage);
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertNull($run->chunks()->first()->output);
        $this->assertStringContainsString('retry or skip', $book->fresh()->editorial_question);
    }

    public function test_deviation_does_not_commit_edits_and_answer_updates_prompt_before_resume(): void
    {
        $book = $this->book(); app(EditorialWorkflow::class)->start($book, 'original');
        $book->refresh(); $chunk = $book->activeRun->chunks()->first();
        $this->answer(['needs_followup' => true, 'question' => 'Is this abrupt change of narrator intentional?', 'edited_text' => 'Must not be committed.', 'comment' => 'Different narrator.']);
        app(BrowserQueue::class)->step($book->user_id);
        $this->assertSame('awaiting_followup', $book->fresh()->editorial_stage);
        $this->assertSame('cancelled', $book->fresh()->activeRun->status);
        $this->assertNull($chunk->fresh()->output);
        $this->assertSame('pending', $chunk->fresh()->status);
        app(BrowserQueue::class)->resume($book->user_id);
        $this->assertSame('cancelled', $book->fresh()->activeRun->status);
        $this->send($book, 'Yes, preserve the narrator change and continue.', ['action' => 'resume', 'prompt' => 'Preserve voice and the intentional narrator change.']);
        $this->assertSame('queued', $book->fresh()->activeRun->status);
        $this->assertSame('Preserve voice and the intentional narrator change.', $book->fresh()->activeRun->prompt);
        $this->assertNull($book->fresh()->editorial_question);
    }

    public function test_readonly_page_has_one_chat_send_button_and_can_render_preview(): void
    {
        $book = $this->book();
        $this->getJson("/books/{$book->id}/state?all=1")->assertOk();
        $book->editorialMessages()->create(['role' => 'assistant', 'content' => 'I have read the opening. The restrained narrative voice is effective. These checks would help preserve it while improving clarity.',
            'suggestions' => [['label' => 'Clarify sentence structure', 'instruction' => 'Clarify long sentences while preserving the author’s voice.', 'reason' => 'Several long sentences obscure who is speaking.'], ['label' => 'Check consistency', 'instruction' => 'Check names and tense consistency.', 'reason' => 'The opening switches tense in two scenes.']], 'selected' => [0]]);
        $page = $this->get("/books/{$book->id}")->assertOk()->assertDontSee('id="run-button"', false)
            ->assertDontSee('id="chunk-editor"', false)->assertDontSee('id="learning-status"', false)
            ->assertSee('id="chat-send"', false);
        if (getenv('LE_CHAT_PREVIEW')) {
            $state = $this->getJson("/books/{$book->id}/state?all=1")->json();
            $state['chunks'][0]['segments'] = [['type' => 'equal', 'before' => 'The house stood at the end of the lane. ', 'after' => 'The house stood at the end of the lane. ', 'status' => 'accepted'], ['type' => 'change', 'before' => 'It was a house that nobody had lived in for years.', 'after' => 'Nobody had lived there for years.', 'status' => 'pending'], ['type' => 'equal', 'before' => "\n\nElena stopped at the gate. She remembered the garden, but not the silence.", 'after' => "\n\nElena stopped at the gate. She remembered the garden, but not the silence.", 'status' => 'accepted']];
            $state['queue'] = ['paused' => false, 'task' => null, 'working' => false];
            $mock = '<script>window.fetch = async () => ({ok:true, json:async () => ('.json_encode($state).')});</script>';
            $html = str_replace('</head>', $mock.'</head>', $page->getContent());
            $html = preg_replace('~https?://[^/"\s]+/(build|images|favicon|apple-touch)~', 'http://127.0.0.1:8097/$1', $html);
            file_put_contents(base_path('.scaffold/chat-preview.html'), $html);
        }
    }

    public function test_chat_interrupts_an_inflight_edit_and_stays_paused_after_answering(): void
    {
        $book = $this->book();
        app(EditorialWorkflow::class)->start($book, 'original');
        $run = $book->fresh()->activeRun;
        $queue = app(BrowserQueue::class);
        $this->answer(['edited_text' => 'Late edit.', 'comment' => 'Too late.'], function () use ($book, $queue) {
            $this->postJson("/books/{$book->id}/chat", ['content' => 'What is your plan?'])->assertOk();
            $this->assertSame('paused', $book->fresh()->editorial_stage);
            $this->assertSame('chat', $queue->state($book->user_id)['task']['kind']);
            $this->assertFalse($queue->state($book->user_id)['working']);
        });
        $queue->step($book->user_id);
        $this->assertNull($run->chunks()->first()->output);
        $this->answer(['action' => 'reply', 'message' => 'I am preserving the voice.']);
        $queue->step($book->user_id);
        $this->assertSame('I am preserving the voice.', $book->editorialMessages()->latest('id')->first()->content);
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertTrue($book->fresh()->canResumeEditing());
        $this->assertNull($queue->state($book->user_id)['task']);
        $this->send($book, 'Please continue', ['action' => 'resume']);
        $this->assertSame('queued', $run->fresh()->status);
        $this->assertSame(0, $run->fresh()->completed_chunks);
    }

    public function test_pause_button_fences_pending_response_and_chat_can_resume(): void
    {
        $book = $this->book(); app(EditorialWorkflow::class)->start($book, 'original');
        $queue = app(BrowserQueue::class); $token = $queue->claim($book->user_id);
        $this->postJson("/books/{$book->id}/cancel")->assertOk();
        $this->assertNull($queue->commit($book->user_id, $token, fn () => true));
        $this->assertSame('paused', $book->fresh()->editorial_stage);
        $this->assertStringContainsString('paused', $book->editorialMessages()->latest('id')->first()->content);
        $this->send($book, 'Please continue', ['action' => 'resume']);
        $this->assertSame('queued', $book->fresh()->activeRun->status);
    }
}
