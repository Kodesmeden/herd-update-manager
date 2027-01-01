<?php

use App\Http\Controllers\AppInfoController;
use App\Http\Controllers\DiagnosticsController;
use App\Http\Controllers\GitController;
use App\Http\Controllers\InstallationController;
use App\Http\Controllers\SectionController;
use Illuminate\Support\Facades\Route;

Route::get('/', [InstallationController::class, 'index'])->name('home');
Route::patch('/installations/{installation}/dismiss', [InstallationController::class, 'dismiss'])->name('installations.dismiss');
Route::patch('/installations/{installation}/hide', [InstallationController::class, 'hide'])->name('installations.hide');
Route::patch('/installations/{installation}/unhide', [InstallationController::class, 'unhide'])->name('installations.unhide');
Route::post('/installations/{installation}/update', [InstallationController::class, 'update'])->name('installations.update');
Route::post('/installations/{installation}/push', [InstallationController::class, 'push'])->name('installations.push');
Route::post('/installations/update-all', [InstallationController::class, 'updateAll'])->name('installations.update-all');
Route::post('/installations/push-all', [InstallationController::class, 'pushAll'])->name('installations.push-all');
Route::post('/installations/fetch-all', [InstallationController::class, 'fetchAll'])->name('installations.fetch-all');

Route::get('/installations/{installation}/git/branches', [GitController::class, 'branches'])->name('installations.git.branches');
Route::post('/installations/{installation}/git/switch', [GitController::class, 'switchBranch'])->name('installations.git.switch');
Route::post('/installations/{installation}/git/branch', [GitController::class, 'createBranch'])->name('installations.git.branch');
Route::get('/installations/{installation}/git/branch-deletion', [GitController::class, 'previewBranchDeletion'])->name('installations.git.branch-deletion');
Route::delete('/installations/{installation}/git/branch', [GitController::class, 'deleteBranch'])->name('installations.git.delete-branch');
Route::post('/installations/{installation}/git/sync', [GitController::class, 'syncWithDefault'])->name('installations.git.sync');
Route::post('/installations/{installation}/git/pr', [GitController::class, 'createPr'])->name('installations.git.pr');
Route::get('/installations/{installation}/git/pr-status', [GitController::class, 'prStatus'])->name('installations.git.pr-status');
Route::post('/installations/{installation}/git/merge', [GitController::class, 'mergePr'])->name('installations.git.merge');

Route::get('/installations/{installation}/app-info', [AppInfoController::class, 'show'])->name('installations.app-info');

Route::get('/sections/suggestions', [SectionController::class, 'suggestions'])->name('sections.suggestions');
Route::get('/sections/folders', [SectionController::class, 'folders'])->name('sections.folders');
Route::post('/sections', [SectionController::class, 'store'])->name('sections.store');
Route::get('/sections/{section}', [SectionController::class, 'show'])->name('sections.show');
Route::put('/sections/{section}', [SectionController::class, 'update'])->name('sections.update');
Route::delete('/sections/{section}', [SectionController::class, 'destroy'])->name('sections.destroy');

Route::get('/diagnostics', [DiagnosticsController::class, 'index'])->name('diagnostics.index');
Route::get('/diagnostics/{check}', [DiagnosticsController::class, 'run'])->name('diagnostics.run');
