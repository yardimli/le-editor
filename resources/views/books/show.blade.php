@extends('layouts.editor')
@section('work-controls')
<div class="work-footer-status"><span id="work-label" role="status">{{ __('editor.no_run') }}</span><progress id="work-progress" max="100" value="0" aria-label="{{ __('editor.editorial_progress') }}"></progress><span id="work-error" class="hint" role="alert"></span></div>
<div class="flex gap-2 shrink-0"><a class="button-secondary" data-docx-download href="{{ route('books.export', $book) }}">{{ __('editor.export') }}</a><button type="button" id="pause-work" class="button-secondary hidden">{{ __('editor.pause') }}</button></div>
@endsection
@section('content')
<div id="book-editor" class="document-workspace">
    <div class="document-column">
        <div class="page-heading editor-heading"><h1 id="book-title">{{ $book->title }}</h1></div>
        <div id="editor-message" class="notice hidden" role="alert"></div>
        <div id="book-blocks" class="space-y-8"></div>
    </div>
    <aside id="setup-panel" class="editorial-chat" aria-labelledby="setup-title">
        <div class="chat-heading"><h2 id="setup-title">{{ __('editor.editorial_chat') }}</h2></div>
        <div id="chat-messages" role="log" aria-live="polite" aria-label="{{ __('editor.editorial_chat') }}"></div>
        <form id="chat-form" class="chat-composer">
            @if($yellowCount)
                <label class="block text-sm mb-2">
                    <input id="word-yellow" type="checkbox" @checked($book->original_formatting['share_yellow'] ?? false)>
                    {{ __('editor.word_yellow', ['count' => min(32, $yellowCount)]) }}
                </label>
            @endif
            @if($history && !$book->activeRun?->completed_chunks)
                @php
                    $paragraphs = $book->original_formatting['paragraphs'];
                    $next = $paragraphs[$history['last']] ?? null;
                @endphp
                <fieldset id="word-history" class="mb-3 text-sm">
                    <legend>{{ __('editor.word_last', ['number' => $history['last']]) }}</legend>
                    @if($next)
                        <p class="hint">{{ $history['last'] + 1 }} · {{ mb_substr($book->original_text, $next['start'], min(80, $next['end'] - $next['start'])) }}</p>
                    @endif
                    <label>{{ __('editor.word_start') }}
                        <input id="word-start" type="number" required min="1" max="{{ count($paragraphs) }}" style="width:6rem"
                            value="{{ $history['start'] ?? ($next ? $history['last'] + 1 : '') }}">
                    </label>
                    <label class="block mt-2"><input id="word-examples" type="checkbox" @checked($history['use_examples'] ?? false)>
                        {{ __('editor.word_examples', ['count' => count($history['examples'])]) }}
                    </label>
                </fieldset>
            @endif
            <label class="sr-only" for="chat-input">{{ __('editor.chat_request') }}</label>
            <textarea id="chat-input" rows="3" maxlength="4000" placeholder="{{ __('editor.chat_placeholder') }}"></textarea>
            <div class="chat-composer-actions"><span class="hint">{{ __('editor.chat_keyboard') }}</span><button class="button" id="chat-send">{{ __('editor.send') }}</button></div>
            <p id="chat-status" class="hint" role="status"></p>
        </form>
    </aside>
</div>
@endsection
@push('scripts')
<script>
window.leStrings = @js(__('editor'));
window.leBook = @js(['id' => $book->id, 'version' => $book->version, 'locale' => app()->getLocale()]);
</script>
@endpush
