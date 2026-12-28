<?php

use App\Http\Controllers\AdjustmentController;
use App\Http\Controllers\EmployeeStatementController;
use App\Http\Controllers\ManagementController;
use App\Http\Controllers\PayrollController;
use App\Payroll\EmployerAccess;
use App\Payroll\FilingWorkbook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

Route::prefix('v1')->middleware(EmployerAccess::class)->controller(PayrollController::class)->group(function () {
    Route::post('preview', 'preview');
    Route::get('salary-schedule', 'schedule');
    Route::post('runs', 'post');
    Route::get('runs', 'index');
    Route::get('runs/{run}', 'show')->whereUuid('run');
    Route::get('runs/{run}/register', 'register')->whereUuid('run');
    Route::get('runs/{run}/slips/{employee}', 'slip')->whereUuid('run');
});

Route::middleware(EmployerAccess::class)->controller(AdjustmentController::class)->group(function () {
    Route::get('v1/adjustments', 'index');
    Route::post('v1/adjustments', 'save');
});

Route::get('v1/me/slips', EmployeeStatementController::class);

Route::get('v1/filings/{month}', function (Request $request, string $month, FilingWorkbook $service) {
    $book = $service->posted($request->attributes->get('employer')->id, $month);

    return response()->streamDownload(function () use ($book) {
        (new Xlsx($book))->save('php://output');
    }, "draft-$month.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
})->middleware(EmployerAccess::class);

Route::post('v1/management/{action}', ManagementController::class)
    ->middleware(EmployerAccess::class)->whereIn('action', ['load', 'attendance', 'schedule', 'profile', 'preview', 'policy', 'directory', 'submit', 'inspect', 'review', 'approve', 'return', 'withdraw', 'bank', 'settle', 'report', 'receipt', 'payslips', 'filing', 'history']);
