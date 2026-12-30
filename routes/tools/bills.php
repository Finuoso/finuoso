<?php

use App\Http\Controllers\BillController;
use App\Http\Controllers\BillDateController;
use Illuminate\Support\Facades\Route;

// Bills & Subscriptions (docs/bills-rules.md). Required inside the auth group of
// routes/web.php, and outside `accounts-enabled`: a bill typed by hand needs no
// ledger.
Route::get('/bills', [BillController::class, 'index'])->name('bills.index');
Route::post('/bills', [BillController::class, 'store'])->name('bills.store');
Route::put('/bills/{bill}', [BillController::class, 'update'])->name('bills.update');
Route::delete('/bills/{bill}', [BillController::class, 'destroy'])->name('bills.destroy');
Route::put('/bills/{bill}/state', [BillController::class, 'state'])->name('bills.state');

// One due date, named by its day on the schedule.
Route::put('/bills/{bill}/dates/{day}', [BillDateController::class, 'update'])
    ->where('day', '\d{4}-\d{2}-\d{2}')->name('bills.dates.update');
Route::delete('/bills/{bill}/dates/{day}', [BillDateController::class, 'destroy'])
    ->where('day', '\d{4}-\d{2}-\d{2}')->name('bills.dates.destroy');
