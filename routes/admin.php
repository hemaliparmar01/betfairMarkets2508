<?php

use App\Http\Controllers\Admin\Auth\LoginController;
use App\Http\Controllers\Admin\ContactMessages\ContactMessagesController;
use App\Http\Controllers\Admin\Dashboard\DashboardController;
use App\Http\Controllers\Admin\MatchScenarioLessonController;
use App\Http\Controllers\Admin\MatchScenarioSettingsController;
use App\Http\Controllers\Admin\Subscriptions\SubscriptionsController;
use App\Http\Controllers\Admin\Users\UsersController;
use App\Http\Middleware\Admin\AuthMiddleware;
use App\Http\Middleware\ProtectPublicForm;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->group(function (): void {
    Route::get('login', [LoginController::class, 'loginView'])->name('logins.index');
    Route::post('login', [LoginController::class, 'login'])->middleware(['throttle:5,1', ProtectPublicForm::class.':admin_login'])->name('login');

    Route::middleware(AuthMiddleware::class)->group(function (): void {
        Route::redirect('/', '/admin/dashboard');
        Route::get('scenario-lessons', [MatchScenarioLessonController::class, 'index'])->name('scenarios.lessons');
        Route::get('scenario-settings', [MatchScenarioSettingsController::class, 'edit'])->name('scenarios.edit');
        Route::put('scenario-settings', [MatchScenarioSettingsController::class, 'update'])->middleware('throttle:10,1')->name('scenarios.update');
        Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::post('dashboard/branding', [DashboardController::class, 'update'])->name('branding.update');
        Route::get('users', [UsersController::class, 'index'])->name('users');
        Route::get('users/create', [UsersController::class, 'create'])->name('users.create');
        Route::post('users', [UsersController::class, 'store'])->name('users.store');
        Route::delete('users/bulk', [UsersController::class, 'bulkDestroy'])->name('users.bulk-destroy');
        Route::delete('users/{customer}', [UsersController::class, 'destroy'])->name('users.destroy');
        Route::get('users/{customer}/edit', [UsersController::class, 'edit'])->name('users.edit');
        Route::put('users/{customer}', [UsersController::class, 'update'])->name('users.update');
        Route::delete('contact-messages/bulk', [ContactMessagesController::class, 'bulkDestroy'])->name('contact_messages.bulk-destroy');
        Route::delete('contact-messages/robertbug', [ContactMessagesController::class, 'destroySpam'])->name('contact_messages.spam-destroy');
        Route::delete('contact-messages/{contactMessage}', [ContactMessagesController::class, 'destroy'])->name('contact_messages.destroy');
        Route::get('contact-messages', [ContactMessagesController::class, 'index'])->name('contact_messages.index');
        Route::resource('subscriptions', SubscriptionsController::class)->except('show');
        Route::post('logout', [LoginController::class, 'logout'])->name('logout');
    });
});
