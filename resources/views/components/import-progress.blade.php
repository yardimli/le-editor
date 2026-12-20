<dialog id="import-progress" class="editor-dialog" aria-labelledby="import-title" aria-describedby="import-status">
    <h2 id="import-title">{{ __('editor.import_title') }}</h2>
    <div class="dialog-status">
        <span class="queue-spinner" aria-hidden="true"></span>
        <p id="import-status" role="status" aria-live="polite">{{ __('editor.'.$step) }}</p>
    </div>
</dialog>
