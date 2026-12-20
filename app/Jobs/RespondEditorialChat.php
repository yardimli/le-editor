<?php
namespace App\Jobs;
use App\Models\EditorialMessage;
use App\Services\BrowserQueue;
use App\Services\EditorialPlanner;
class RespondEditorialChat {
    public function __construct(public int $messageId, public string $token) {}
    public function handle(BrowserQueue $queue, EditorialPlanner $planner): void {
        $message = EditorialMessage::find($this->messageId);
        if (!$message || $message->status !== 'pending') return;
        $book = $message->book;
        if (!$queue->commit($book->user_id, $this->token, fn () => true)) return;
        try {
            $data = $planner->respond($book, false, $message);
            $queue->commit($book->user_id, $this->token, function () use ($message, $book, $data) {
                $book = \App\Models\Book::lockForUpdate()->findOrFail($book->id);
                $message->update(['status' => 'complete']);
                $book->editorialMessages()->create(['role' => 'assistant', 'reply_to' => $message->id, 'content' => $data['message'], 'suggestions' => $data['suggestions'], 'selected' => []]);
                app(\App\Services\EditorialWorkflow::class)->apply($book, $data);
            });
        } catch (\Throwable $e) {
            // Store only known translation keys. Provider exceptions can contain private data.
            $reason = match ($e->getMessage()) {
                'api_key_invalid', 'api_key_required' => config('editor.dev_mode') ? 'chat_server_key' : 'chat_user_key',
                'catalog_key_required', 'catalog_unavailable', 'model_unavailable',
                'insufficient_credits', 'rate_limited', 'empty_output' => $e->getMessage(),
                default => 'chat_failed',
            };
            $queue->commit($book->user_id, $this->token, fn () => $message->update([
                'status' => 'failed', 'kind' => 'error:'.$reason,
            ]));
        }
    }
}
