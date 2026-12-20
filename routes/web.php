<?php

use App\Http\Controllers\BookController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SettingsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => auth()->check() ? redirect()->route('books.index') : view('welcome'));
Route::post('/locale', function (Request $request) {
    $data = $request->validate(['locale' => 'required|in:tr,en']);
    session($data);
    $request->user()?->update($data);
    return back();
})->name('locale');

Route::middleware('auth')->group(function () {
    Route::match(['get','patch'], '/analysis-prompts', [\App\Http\Controllers\BookAnalysisController::class, 'preferences']);
    Route::get('/books/{book}/analyses/latest', [\App\Http\Controllers\BookAnalysisController::class, 'latest']);
    Route::get('/books/{book}/analyses', [\App\Http\Controllers\BookAnalysisController::class, 'index'])->name('books.analyses');
    Route::post('/books/{book}/analyses', [\App\Http\Controllers\BookAnalysisController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/analyses/{analysis}', [\App\Http\Controllers\BookAnalysisController::class, 'show']);
    Route::post('/analyses/{analysis}/step', [\App\Http\Controllers\BookAnalysisController::class, 'step']);
    Route::post('/analyses/{analysis}/cancel', [\App\Http\Controllers\BookAnalysisController::class, 'cancel']);
    Route::post('/analyses/{analysis}/resume', [\App\Http\Controllers\BookAnalysisController::class, 'resume']);
    Route::get('/queue/state', [\App\Http\Controllers\QueueController::class, 'state']);
    Route::post('/queue/step', [\App\Http\Controllers\QueueController::class, 'step']);
    Route::post('/queue/cancel', [\App\Http\Controllers\QueueController::class, 'cancel']);
    Route::post('/queue/resume', [\App\Http\Controllers\QueueController::class, 'resume']);
    Route::get('/dashboard', fn () => redirect()->route('books.index'))->name('dashboard');
    Route::get('/books', [BookController::class, 'index'])->name('books.index');
    Route::post('/books', [BookController::class, 'store'])->middleware('throttle:10,1')->name('books.store');
    Route::get('/books/{book}', [BookController::class, 'show'])->name('books.show');
    Route::get('/books/{book}/api-history', [BookController::class, 'apiHistory'])->name('books.api-history');
    Route::patch('/books/{book}/chat/{message}/selections', [BookController::class, 'selections']);
    Route::post('/books/{book}/chat', [BookController::class, 'chat'])->middleware('throttle:10,1');
    Route::post('/books/{book}/metadata/retry', [BookController::class, 'retryMetadata']);
    Route::get('/books/{book}/state', [BookController::class, 'state'])->name('books.state');
    Route::patch('/books/{book}/details', [BookController::class, 'details'])->name('books.details');
    Route::patch('/books/{book}/start-paragraph', [BookController::class, 'startParagraph']);
    Route::get('/books/{book}/original', [BookController::class, 'originalDownload'])->name('books.original');
    Route::patch('/books/{book}', [BookController::class, 'update'])->name('books.update');
    Route::post('/books/{book}/chunks/{chunk}/review', [BookController::class, 'reviewChunk'])->middleware('throttle:10,1');
    Route::put('/books/{book}/chunks/{chunk}/text', [BookController::class, 'saveChunk']);
    Route::post('/books/{book}/learning/dismiss', [BookController::class, 'dismissLearning']);
    Route::put('/books/{book}/text', [BookController::class, 'save'])->name('books.text');
    Route::post('/books/{book}/run', [BookController::class, 'run'])->middleware('throttle:10,1')->name('books.run');
    Route::post('/books/{book}/cancel', [BookController::class, 'cancel'])->name('books.cancel');
    Route::post('/books/{book}/resume', [BookController::class, 'resume'])->name('books.resume');
    Route::post('/books/{book}/retry', [BookController::class, 'retry'])->name('books.retry');
    Route::post('/books/{book}/learning/retry', [BookController::class, 'retryLearning'])->name('books.learning');
    Route::patch('/books/{book}/chunks/{chunk}', [BookController::class, 'decision'])->name('books.decision');
    Route::post('/books/{book}/export/prepare', [BookController::class, 'prepareExport']);
    Route::get('/books/{book}/downloads/{token}', [BookController::class, 'preparedDownload'])->whereUuid('token')->name('books.prepared-download');
    Route::get('/books/{book}/export', [BookController::class, 'export'])->name('books.export');
    Route::delete('/books/{book}', [BookController::class, 'destroy'])->name('books.destroy');
    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings');
    Route::patch('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::get('/models', [SettingsController::class, 'models'])->name('models');
    Route::post('/settings/test', [SettingsController::class, 'test'])->middleware('throttle:5,1')->name('settings.test');
    Route::get('/prompts', [SettingsController::class, 'prompts'])->name('prompts');
    Route::post('/prompts', [SettingsController::class, 'savePrompt'])->name('prompts.save');
    Route::delete('/prompts/{preset}', [SettingsController::class, 'deletePrompt'])->name('prompts.delete');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
