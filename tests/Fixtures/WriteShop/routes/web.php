<?php

declare(strict_types=1);

use Fixtures\WriteShop\Http\Controllers\WriteController;
use Illuminate\Support\Facades\Route;

Route::get('write/interface-repo', [WriteController::class, 'interfaceRepo']);
Route::get('write/service-depth', [WriteController::class, 'serviceDepth']);
Route::get('write/foreach-delete', [WriteController::class, 'foreachDelete']);
Route::get('write/each-delete', [WriteController::class, 'eachDelete']);
Route::get('write/tap-update', [WriteController::class, 'tapUpdate']);
Route::get('write/repo-find-delete', [WriteController::class, 'repoFindDelete']);
Route::get('write/vendor-model-create', [WriteController::class, 'vendorModelCreate']);
Route::get('write/vendor-model-delete', [WriteController::class, 'vendorModelDelete']);
Route::get('write/unjudgeable-vendor-delete', [WriteController::class, 'unjudgeableVendorDelete']);
Route::get('write/db-manager-delete', [WriteController::class, 'dbManagerDelete']);
Route::get('write/request-user-delete', [WriteController::class, 'requestUserDelete']);
Route::get('write/destroy-ids', [WriteController::class, 'destroyIds']);
Route::get('write/fill-save', [WriteController::class, 'fillSave']);
Route::post('write/quiet-delete/{order}', [WriteController::class, 'quietDelete']);
Route::post('write/quiet-force-delete/{order}', [WriteController::class, 'quietForceDelete']);
Route::patch('write/fail-delete/{order}', [WriteController::class, 'failDelete']);
Route::post('write/force-destroy', [WriteController::class, 'forceDestroyIds']);
Route::post('write/truncate', [WriteController::class, 'truncateAll']);
Route::patch('write/quiet-update/{order}', [WriteController::class, 'quietUpdate']);
