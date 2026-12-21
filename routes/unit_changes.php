<?php

use App\Http\Controllers\UnitChangeController;
use App\Models\UnitChange;
use Illuminate\Support\Facades\Route;

Route::controller(UnitChangeController::class)->name('unit-changes.')->group(function () {
    Route::get('/property/escalations/{id}/record', 'rentRecord')->whereNumber('id')->name('rent-record');
    $kinds = array_keys(UnitChange::LABELS);
    Route::get('/approvals/unit-changes', 'index')->name('index');
    Route::get('/approvals/unit-changes/{id}', 'show')->whereNumber('id')->name('show');
    Route::get('/approvals/unit-changes/{id}/evidence', 'evidence')->whereNumber('id')->name('evidence');
    Route::post('/approvals/unit-changes/{id}', 'decide')->whereNumber('id')->name('decide');
    Route::post('/approvals/setup/unit-changes/{kind}', 'publish')->whereIn('kind', $kinds)->name('publish');
    Route::post('/unit-changes/claim/preview', 'paymentPreview')->middleware('throttle:30,1')->name('payment-preview');
    Route::get('/unit-changes/units/{property}', 'units')->whereNumber('property')->name('units');
    Route::get('/unit-changes/{kind}', 'index')->whereIn('kind', $kinds)->name('register');
    Route::get('/unit-changes/{kind}/create', 'create')->whereIn('kind', $kinds)->name('create');
    Route::post('/unit-changes/{kind}', 'store')->whereIn('kind', $kinds)->name('store');
});
