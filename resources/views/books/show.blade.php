@extends('layouts.editor')
@section('work-controls')
<div class="work-footer-status"><span id="work-label" role="status">{{ __('editor.no_run') }}</span><progress id="work-progress" max="100" value="0" aria-label="{{ __('editor.editorial_progress') }}"></progress><span id="work-error" class="hint" role="alert"></span></div>
<div class="flex gap-2 shrink-0">
    <a class="button-secondary" data-docx-download href="{{ route('books.export', $book) }}">{{ __('editor.export') }}</a>
    <button type="button" id="pause-work" class="button-secondary hidden">{{ __('editor.pause') }}</button>
    <button type="button" id="resume-work" class="button-secondary hidden">{{ __('editor.resume') }}</button>
</div>
@endsection
@section('content')
@if(session('imported_book') === $book->id)
    @include('components.import-progress', ['step' => 'import_preparing'])
    <script>document.getElementById('import-progress').showModal();</script>
@endif
<div id="book-editor" class="document-workspace">
    <div class="document-column">
        <div class="page-heading editor-heading"><h1 id="book-title">{{ $book->title }}</h1></div>
        <div id="editor-message" class="notice hidden" role="alert"></div>
        <div id="book-blocks" class="space-y-8"></div>
        <button id="paragraph-start" type="button" hidden title="{{ __('editor.start_here') }}" aria-label="{{ __('editor.start_here') }}">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 22V3m0 1c6-5 8 4 15 0v10c-7 4-9-5-15 0"/></svg>
            <span>{{ __('editor.start_here') }}</span>
        </button>
    </div>
    <aside id="setup-panel" class="editorial-chat" aria-labelledby="setup-title">
        <div class="chat-heading"><h2 id="setup-title">{{ __('editor.editorial_chat') }}</h2></div>
        <div id="chat-messages" role="log" aria-live="polite" aria-label="{{ __('editor.editorial_chat') }}"></div>
        <form id="chat-form" class="chat-composer">
            <label class="sr-only" for="chat-input">{{ __('editor.chat_request') }}</label>
            <textarea id="chat-input" rows="3" maxlength="4000" placeholder="{{ __('editor.chat_placeholder') }}"></textarea>
            <div class="chat-composer-actions"><span class="hint">{{ __('editor.chat_keyboard') }}</span><button class="button" id="chat-send">{{ __('editor.send') }}</button></div>
            <p id="chat-status" class="hint" role="status"></p>
        </form>
    </aside>
</div>
<dialog id="reply-reminder" class="editor-dialog" aria-labelledby="reply-title" aria-describedby="reply-detail reply-question">
    <h2 id="reply-title">{{ __('editor.chat_waiting_answer') }}</h2>
    <p id="reply-detail" class="mt-2 text-sm">{{ __('editor.reply_needed') }}</p>
    <blockquote id="reply-question" class="mt-4 max-h-[40dvh] overflow-y-auto whitespace-pre-wrap break-words border-l-2 pl-3"></blockquote>
    <form method="dialog" class="dialog-actions">
        <button type="submit" value="review" class="button-secondary">{{ __('editor.show_question_block') }}</button>
        <button type="submit" value="reply" class="button" autofocus>{{ __('editor.reply_in_chat') }}</button>
    </form>
</dialog>
<dialog id="reading-dialog" class="editor-dialog" aria-labelledby="reading-title" aria-describedby="reading-detail">
    <h2 id="reading-title"></h2>
    <p id="reading-detail" class="mt-2 text-sm"></p>
    <blockquote id="reading-preview" class="mt-4 border-l-2 pl-3 italic"></blockquote>
    <form method="dialog" class="dialog-actions">
        <button type="submit" value="beginning" class="button-secondary">{{ __('editor.read_beginning') }}</button>
        <button type="submit" value="continue" class="button" autofocus>{{ __('editor.read_continue') }}</button>
    </form>
</dialog>
@endsection
@push('scripts')
<script>
window.leStrings = @js(__('editor'));
window.leBook = @js(['id' => $book->id, 'version' => $book->version, 'locale' => app()->getLocale(), 'user' => $book->user_id, 'starts' => $starts, 'lastTracked' => $lastTracked, 'chosenStart' => $chosenStart]);
window.leBook.wordMarks = @js($book->original_formatting['word_marks'] ?? []);
window.leBook.pendingStart = @js($pendingStart);
</script>
@endpush
