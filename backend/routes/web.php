<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\OrderController;
use App\Http\Middleware\ActiveAccount;
use App\Http\Middleware\Role;
use App\Services\Catalog;
use Illuminate\Support\Facades\Route;

Route::prefix('api')->middleware(ActiveAccount::class)->group(function () {
    Route::get('chat/options', [ChatController::class,'capabilities']);
    Route::post('chat', [ChatController::class,'reply'])->middleware('throttle:20,1');
    Route::get('bootstrap',[AccountController::class,'bootstrap']);
    Route::get('products',fn () => Catalog::all());
    Route::put('preferences',[AccountController::class,'preferences']);
    Route::post('register',[AccountController::class,'register'])->middleware('throttle:12,1');
    Route::post('login',[AccountController::class,'login'])->middleware('throttle:15,1');
    Route::post('logout',[AccountController::class,'logout']);
    Route::post('orders',[OrderController::class,'place'])->middleware('throttle:90,1');
    Route::get('orders/{id}',[OrderController::class,'show']);
    Route::middleware(Role::class.':admin,accounting,student,chef')->group(function () {
        Route::get('profile',[AccountController::class,'show']);
        Route::patch('profile',[AccountController::class,'update']);
        Route::delete('profile',[AccountController::class,'delete']);
    });
    Route::patch('users/{id}/access',[AccountController::class,'access'])->middleware(Role::class.':admin');
    Route::post('invoices/{id}/payments',[FinanceController::class,'pay'])->middleware(Role::class.':admin,accounting,student');
    Route::get('payroll',[FinanceController::class,'payroll'])->middleware(Role::class.':admin,accounting,chef');
    Route::middleware(Role::class.':admin,accounting')->group(function () {
        Route::post('invoices',[FinanceController::class,'invoice']);
        Route::post('reports',[FinanceController::class,'report']);
        Route::post('staff',[FinanceController::class,'staff']);
        Route::patch('staff/{id}',[FinanceController::class,'staff']);
        Route::post('adjustments',[FinanceController::class,'adjustment']);
        Route::delete('adjustments/{id}',[FinanceController::class,'removeAdjustment']);
        Route::post('events/{id}/approve',[FinanceController::class,'approve']);
        Route::post('transactions',[FinanceController::class,'transaction']);
        Route::patch('transactions/{id}',[FinanceController::class,'transaction']);
        Route::delete('transactions/{id}',[FinanceController::class,'removeTransaction']);
        Route::post('performance',[FinanceController::class,'performance']);
        Route::patch('performance/{id}',[FinanceController::class,'performance']);
    });
});
