<?php

use App\Http\Controllers\SiteController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SiteController::class, 'index'])->name('sites.index');
Route::get('/sites/new', [SiteController::class, 'create'])->name('sites.create');
Route::post('/sites', [SiteController::class, 'store'])->name('sites.store');

Route::prefix('/sites/{site}')->name('sites.')->group(function () {
    Route::get('/', [SiteController::class, 'show'])->name('show');
    Route::get('/status', [SiteController::class, 'status'])->name('status');
    Route::get('/preview', [SiteController::class, 'preview'])->name('preview');
    Route::post('/sources', [SiteController::class, 'addSources'])->name('sources.store');
    Route::post('/sources/{source}/toggle-image', [SiteController::class, 'toggleImage'])->name('sources.toggle');
    Route::post('/questions/{question}', [SiteController::class, 'answer'])->name('questions.answer');
    Route::post('/retry', [SiteController::class, 'retry'])->name('retry');
    Route::post('/regenerate', [SiteController::class, 'regenerateAll'])->name('regenerate');
    Route::post('/facts', [SiteController::class, 'storeFact'])->name('facts.store');
    Route::delete('/facts/{fact}', [SiteController::class, 'rejectFact'])->name('facts.reject');
    Route::put('/sections/{section}', [SiteController::class, 'updateSection'])->name('sections.update');
    Route::post('/sections/{section}/regenerate', [SiteController::class, 'regenerateSection'])->name('sections.regenerate');
    Route::post('/sections/{section}/toggle', [SiteController::class, 'toggleSection'])->name('sections.toggle');
    Route::put('/settings', [SiteController::class, 'updateSettings'])->name('settings');
    Route::post('/publish', [SiteController::class, 'publish'])->name('publish');
    Route::post('/unpublish', [SiteController::class, 'unpublish'])->name('unpublish');
    Route::delete('/', [SiteController::class, 'destroy'])->name('destroy');
});

// Public, published websites
Route::get('/s/{slug}', [SiteController::class, 'publicSite'])->name('public.site');
