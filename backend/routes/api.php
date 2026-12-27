<?php

use App\Http\Controllers\Api\AdminExamController;
use App\Http\Controllers\Api\AdminQuestionController;
use App\Http\Controllers\Api\AdminTaxonomyController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CommerceController;
use App\Http\Controllers\Api\ExamController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\UploadController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Porikkhar Hall API (session-cookie auth, no Sanctum)
|--------------------------------------------------------------------------
| All routes here are prefixed with /api by the framework and run through
| the stateful session + CSRF stack configured in bootstrap/app.php.
| Clients: GET /api/csrf-cookie first, then send X-CSRF-TOKEN on mutations.
|
| Section ownership:
|   1. Health / CSRF / Auth          (Part B)
|   2. Public catalog                (Part B)
|   3. Admin taxonomy + questions    (Part B)
|   4. Exam / Commerce / Support     (Part C appends below the marker)
*/

// === 1. Health / CSRF / Auth ============================================

Route::get('/health', HealthController::class)->name('health');
Route::get('/csrf-cookie', [AuthController::class, 'csrfCookie'])->name('csrf-cookie');

Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:5,1,register')->name('register');
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1,login')->name('login');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/me', [AuthController::class, 'me'])
        ->middleware('auth')->name('me');

    Route::post('/password/forgot', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:5,1,password.forgot')->name('password.forgot');
    Route::post('/password/reset', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:5,1,password.reset')->name('password.reset');

    Route::get('/google/redirect', [AuthController::class, 'googleRedirect'])
        ->middleware('throttle:10,1')->name('google.redirect');
    Route::get('/google/callback', [AuthController::class, 'googleCallback'])
        ->middleware('throttle:10,1')->name('google.callback');
});

// === 2. Public catalog ===================================================
// Active rows only, paginated (per_page capped at 50), Cache-Control
// public max-age=300. Never includes questions/answers.

Route::prefix('catalog')->name('catalog.')->group(function () {
    Route::get('/tracks', [CatalogController::class, 'tracks'])->name('tracks');
    Route::get('/levels', [CatalogController::class, 'levels'])->name('levels');
    Route::get('/subjects', [CatalogController::class, 'subjects'])->name('subjects');
    Route::get('/chapters', [CatalogController::class, 'chapters'])->name('chapters');
    Route::get('/plans', [CatalogController::class, 'plans'])->name('plans');
    Route::get('/announcements', [CatalogController::class, 'announcements'])->name('announcements');
});

// === 3. Admin taxonomy + questions =======================================
// Authenticated + active account + explicit permission (root bypasses).

Route::prefix('admin')->name('admin.')->middleware(['auth', 'active.account'])->group(function () {
    Route::middleware('permission:manage_tracks')->group(function () {
        Route::get('/tracks', [AdminTaxonomyController::class, 'tracksIndex'])->name('tracks.index');
        Route::post('/tracks', [AdminTaxonomyController::class, 'tracksStore'])->name('tracks.store');
        Route::get('/tracks/{id}', [AdminTaxonomyController::class, 'tracksShow'])->whereNumber('id')->name('tracks.show');
        Route::put('/tracks/{id}', [AdminTaxonomyController::class, 'tracksUpdate'])->whereNumber('id')->name('tracks.update');
        Route::patch('/tracks/{id}', [AdminTaxonomyController::class, 'tracksUpdate'])->whereNumber('id');
        Route::delete('/tracks/{id}', [AdminTaxonomyController::class, 'tracksDestroy'])->whereNumber('id')->name('tracks.destroy');
    });

    Route::middleware('permission:manage_levels')->group(function () {
        Route::get('/levels', [AdminTaxonomyController::class, 'levelsIndex'])->name('levels.index');
        Route::post('/levels', [AdminTaxonomyController::class, 'levelsStore'])->name('levels.store');
        Route::get('/levels/{id}', [AdminTaxonomyController::class, 'levelsShow'])->whereNumber('id')->name('levels.show');
        Route::put('/levels/{id}', [AdminTaxonomyController::class, 'levelsUpdate'])->whereNumber('id')->name('levels.update');
        Route::patch('/levels/{id}', [AdminTaxonomyController::class, 'levelsUpdate'])->whereNumber('id');
        Route::delete('/levels/{id}', [AdminTaxonomyController::class, 'levelsDestroy'])->whereNumber('id')->name('levels.destroy');
    });

    Route::middleware('permission:manage_subjects')->group(function () {
        Route::get('/subjects', [AdminTaxonomyController::class, 'subjectsIndex'])->name('subjects.index');
        Route::post('/subjects', [AdminTaxonomyController::class, 'subjectsStore'])->name('subjects.store');
        Route::get('/subjects/{id}', [AdminTaxonomyController::class, 'subjectsShow'])->whereNumber('id')->name('subjects.show');
        Route::put('/subjects/{id}', [AdminTaxonomyController::class, 'subjectsUpdate'])->whereNumber('id')->name('subjects.update');
        Route::patch('/subjects/{id}', [AdminTaxonomyController::class, 'subjectsUpdate'])->whereNumber('id');
        Route::delete('/subjects/{id}', [AdminTaxonomyController::class, 'subjectsDestroy'])->whereNumber('id')->name('subjects.destroy');
    });

    Route::middleware('permission:manage_chapters')->group(function () {
        Route::get('/chapters', [AdminTaxonomyController::class, 'chaptersIndex'])->name('chapters.index');
        Route::post('/chapters', [AdminTaxonomyController::class, 'chaptersStore'])->name('chapters.store');
        Route::get('/chapters/{id}', [AdminTaxonomyController::class, 'chaptersShow'])->whereNumber('id')->name('chapters.show');
        Route::put('/chapters/{id}', [AdminTaxonomyController::class, 'chaptersUpdate'])->whereNumber('id')->name('chapters.update');
        Route::patch('/chapters/{id}', [AdminTaxonomyController::class, 'chaptersUpdate'])->whereNumber('id');
        Route::delete('/chapters/{id}', [AdminTaxonomyController::class, 'chaptersDestroy'])->whereNumber('id')->name('chapters.destroy');
    });

    Route::middleware('permission:manage_questions')->group(function () {
        Route::get('/questions', [AdminQuestionController::class, 'index'])->name('questions.index');
        Route::post('/questions', [AdminQuestionController::class, 'store'])->name('questions.store');
        Route::get('/questions/{id}', [AdminQuestionController::class, 'show'])->whereNumber('id')->name('questions.show');
        Route::put('/questions/{id}', [AdminQuestionController::class, 'update'])->whereNumber('id')->name('questions.update');
        Route::patch('/questions/{id}', [AdminQuestionController::class, 'update'])->whereNumber('id');
        Route::delete('/questions/{id}', [AdminQuestionController::class, 'destroy'])->whereNumber('id')->name('questions.destroy');
    });

    Route::middleware('permission:manage_exams')->group(function () {
        Route::get('/exams', [AdminExamController::class, 'index'])->name('exams.index');
        Route::post('/exams', [AdminExamController::class, 'store'])->name('exams.store');
        Route::get('/exams/{id}', [AdminExamController::class, 'show'])->whereNumber('id')->name('exams.show');
        Route::put('/exams/{id}', [AdminExamController::class, 'update'])->whereNumber('id')->name('exams.update');
        Route::patch('/exams/{id}', [AdminExamController::class, 'update'])->whereNumber('id');
        Route::delete('/exams/{id}', [AdminExamController::class, 'destroy'])->whereNumber('id')->name('exams.destroy');
    });

    // Declared after /questions/{id} is safe: {id} is numeric-only, so
    // "import" can never be captured as an id.
    Route::post('/questions/import', [AdminQuestionController::class, 'import'])
        ->middleware('permission:import_questions')
        ->name('questions.import');
});

// === 4. Exam / Commerce / Support / Uploads (Part C) =====================
// Authenticated + active account. Ownership failures are 404, admin
// actions are permission-gated, voucher failures are constant-shape.

Route::middleware(['auth', 'active.account'])->group(function () {
    // --- Exam engine ---
    Route::prefix('exams')->name('exams.')->group(function () {
        Route::post('/attempts', [ExamController::class, 'storeAttempt'])->name('attempts.store');
        Route::get('/attempts/{id}', [ExamController::class, 'showAttempt'])
            ->whereNumber('id')->name('attempts.show');
        Route::post('/attempts/{id}/autosave', [ExamController::class, 'autosave'])
            ->whereNumber('id')->name('attempts.autosave');
        Route::post('/attempts/{id}/submit', [ExamController::class, 'submit'])
            ->whereNumber('id')->name('attempts.submit');
        Route::post('/attempts/{id}/abandon', [ExamController::class, 'abandon'])
            ->whereNumber('id')->name('attempts.abandon');
        Route::post('/attempts/{id}/retry-incorrect', [ExamController::class, 'retryIncorrect'])
            ->whereNumber('id')->name('attempts.retry-incorrect');
        Route::get('/history', [ExamController::class, 'history'])->name('history');
        Route::get('/available', [ExamController::class, 'available'])->name('available');
        Route::get('/{id}/leaderboard', [ExamController::class, 'leaderboard'])
            ->whereNumber('id')->name('leaderboard');
    });

    Route::get('/favourites', [ExamController::class, 'favouritesIndex'])->name('favourites.index');
    Route::post('/favourites', [ExamController::class, 'favouritesStore'])->name('favourites.store');
    Route::delete('/favourites/{question}', [ExamController::class, 'favouritesDestroy'])
        ->whereNumber('question')->name('favourites.destroy');
    Route::post('/questions/{id}/report', [ExamController::class, 'reportQuestion'])
        ->whereNumber('id')->name('questions.report');

    // --- Commerce ---
    Route::post('/orders', [CommerceController::class, 'storeOrder'])->name('orders.store');
    Route::get('/orders', [CommerceController::class, 'indexOrders'])->name('orders.index');
    Route::get('/orders/{public_code}', [CommerceController::class, 'showOrder'])
        ->where('public_code', '[A-Za-z0-9-]+')->name('orders.show');
    Route::post('/orders/{public_code}/payments', [CommerceController::class, 'storePayment'])
        ->where('public_code', '[A-Za-z0-9-]+')->name('orders.payments.store');

    Route::post('/vouchers/redeem', [CommerceController::class, 'redeemVoucher'])
        ->middleware('throttle:5,1,vouchers.redeem')->name('vouchers.redeem');

    Route::prefix('admin')->name('admin.')->group(function () {
        Route::get('/orders', [CommerceController::class, 'adminIndexOrders'])
            ->middleware('permission:view_orders')->name('orders.index');
        Route::post('/payments/{id}/approve', [CommerceController::class, 'approvePayment'])
            ->whereNumber('id')->middleware('permission:approve_payments')->name('payments.approve');
        Route::post('/payments/{id}/reject', [CommerceController::class, 'rejectPayment'])
            ->whereNumber('id')->middleware('permission:reject_payments')->name('payments.reject');
        Route::post('/vouchers', [CommerceController::class, 'adminStoreVoucher'])
            ->middleware('permission:manage_vouchers')->name('vouchers.store');
        Route::get('/vouchers', [CommerceController::class, 'adminIndexVouchers'])
            ->middleware('permission:manage_vouchers')->name('vouchers.index');
    });

    // --- Support ---
    Route::prefix('support')->name('support.')->group(function () {
        Route::post('/conversations', [SupportController::class, 'storeConversation'])
            ->name('conversations.store');
        Route::get('/conversations', [SupportController::class, 'indexConversations'])
            ->name('conversations.index');
        Route::get('/conversations/{id}', [SupportController::class, 'showConversation'])
            ->whereNumber('id')->name('conversations.show');
        Route::post('/conversations/{id}/messages', [SupportController::class, 'storeMessage'])
            ->whereNumber('id')->name('conversations.messages.store');
        Route::get('/conversations/{id}/messages', [SupportController::class, 'indexMessages'])
            ->whereNumber('id')->name('conversations.messages.index');
        Route::post('/chat-token', [SupportController::class, 'chatToken'])
            ->middleware('throttle:30,1')->name('chat-token');
    });

    // --- R2 uploads ---
    Route::post('/uploads/presign', [UploadController::class, 'presign'])
        ->middleware('throttle:30,1')->name('uploads.presign');
    Route::post('/uploads/{id}/verify', [UploadController::class, 'verify'])
        ->whereNumber('id')->name('uploads.verify');
});

// === 5. Student self-service + Admin operations (completion slice) ======
use App\Http\Controllers\Api\AdminOpsController;
use App\Http\Controllers\Api\StudentController;

Route::get('/catalog/tree', [CatalogController::class, 'tree'])->name('catalog.tree');

Route::middleware(['auth', 'active.account'])->group(function () {
    Route::get('/notifications', [StudentController::class, 'notifications'])->name('notifications.index');
    Route::post('/notifications/read-all', [StudentController::class, 'markAllNotificationsRead'])->name('notifications.read-all');
    Route::post('/notifications/{id}/read', [StudentController::class, 'markNotificationRead'])->whereNumber('id')->name('notifications.read');
    Route::get('/announcements', [StudentController::class, 'announcements'])->name('announcements.index');
    Route::get('/subscriptions', [StudentController::class, 'subscriptions'])->name('subscriptions.index');
    Route::get('/payment-accounts', [StudentController::class, 'paymentAccounts'])->name('payment-accounts.index');
    Route::get('/analytics/summary', [StudentController::class, 'analytics'])->name('analytics.summary');
    Route::put('/profile', [StudentController::class, 'updateProfile'])->name('profile.update');
    Route::patch('/profile', [StudentController::class, 'updateProfile']);
    Route::post('/auth/password/change', [StudentController::class, 'changePassword'])
        ->middleware('throttle:5,1,password.change')->name('auth.password.change');
    Route::get('/auth/sessions', [StudentController::class, 'sessions'])->name('auth.sessions.index');
    Route::post('/auth/sessions/revoke-others', [StudentController::class, 'revokeOtherSessions'])->name('auth.sessions.revoke-others');
    Route::delete('/auth/sessions/{id}', [StudentController::class, 'revokeSession'])->name('auth.sessions.destroy');

    Route::prefix('admin')->name('admin.')->group(function () {
        Route::get('/dashboard', [AdminOpsController::class, 'dashboard'])
            ->middleware('permission:view_analytics')->name('dashboard');
        Route::middleware('permission:manage_students')->group(function () {
            Route::get('/users', [AdminOpsController::class, 'usersIndex'])->name('users.index');
            Route::get('/users/{id}', [AdminOpsController::class, 'usersShow'])->whereNumber('id')->name('users.show');
            Route::put('/users/{id}', [AdminOpsController::class, 'usersUpdate'])->whereNumber('id')->name('users.update');
            Route::patch('/users/{id}', [AdminOpsController::class, 'usersUpdate'])->whereNumber('id');
        });
        Route::middleware('permission:manage_permissions')->group(function () {
            Route::get('/permissions', [AdminOpsController::class, 'permissionsIndex'])->name('permissions.index');
            Route::get('/users/{id}/permissions', [AdminOpsController::class, 'userPermissions'])->whereNumber('id')->name('users.permissions.index');
            Route::put('/users/{id}/permissions', [AdminOpsController::class, 'setUserPermissions'])->whereNumber('id')->name('users.permissions.update');
        });
        Route::middleware('permission:manage_plans')->group(function () {
            Route::get('/plans', [AdminOpsController::class, 'plansIndex'])->name('plans.index');
            Route::post('/plans', [AdminOpsController::class, 'plansStore'])->name('plans.store');
            Route::put('/plans/{id}', [AdminOpsController::class, 'plansUpdate'])->whereNumber('id')->name('plans.update');
            Route::patch('/plans/{id}', [AdminOpsController::class, 'plansUpdate'])->whereNumber('id');
            Route::delete('/plans/{id}', [AdminOpsController::class, 'plansDestroy'])->whereNumber('id')->name('plans.destroy');
        });
        Route::middleware('permission:manage_payment_accounts')->group(function () {
            Route::get('/payment-accounts', [AdminOpsController::class, 'paymentAccountsIndex'])->name('payment-accounts.index');
            Route::post('/payment-accounts', [AdminOpsController::class, 'paymentAccountsStore'])->name('payment-accounts.store');
            Route::put('/payment-accounts/{id}', [AdminOpsController::class, 'paymentAccountsUpdate'])->whereNumber('id')->name('payment-accounts.update');
            Route::patch('/payment-accounts/{id}', [AdminOpsController::class, 'paymentAccountsUpdate'])->whereNumber('id');
            Route::delete('/payment-accounts/{id}', [AdminOpsController::class, 'paymentAccountsDestroy'])->whereNumber('id')->name('payment-accounts.destroy');
        });
        Route::get('/payments', [AdminOpsController::class, 'paymentsIndex'])
            ->middleware('permission:view_orders')->name('payments.index');
        Route::middleware('permission:manage_vouchers')->group(function () {
            Route::get('/vouchers/{id}', [AdminOpsController::class, 'vouchersShow'])->whereNumber('id')->name('vouchers.show');
            Route::put('/vouchers/{id}', [AdminOpsController::class, 'vouchersUpdate'])->whereNumber('id')->name('vouchers.update');
            Route::patch('/vouchers/{id}', [AdminOpsController::class, 'vouchersUpdate'])->whereNumber('id');
            Route::delete('/vouchers/{id}', [AdminOpsController::class, 'vouchersDestroy'])->whereNumber('id')->name('vouchers.destroy');
        });
        Route::middleware('permission:manage_announcements')->group(function () {
            Route::get('/announcements', [AdminOpsController::class, 'announcementsIndex'])->name('announcements.index');
            Route::post('/announcements', [AdminOpsController::class, 'announcementsStore'])->name('announcements.store');
            Route::put('/announcements/{id}', [AdminOpsController::class, 'announcementsUpdate'])->whereNumber('id')->name('announcements.update');
            Route::patch('/announcements/{id}', [AdminOpsController::class, 'announcementsUpdate'])->whereNumber('id');
            Route::delete('/announcements/{id}', [AdminOpsController::class, 'announcementsDestroy'])->whereNumber('id')->name('announcements.destroy');
        });
        Route::middleware('permission:manage_reports')->group(function () {
            Route::get('/question-reports', [AdminOpsController::class, 'reportsIndex'])->name('question-reports.index');
            Route::post('/question-reports/{id}/resolve', [AdminOpsController::class, 'reportsResolve'])->whereNumber('id')->name('question-reports.resolve');
        });
        Route::middleware('permission:manage_support')->group(function () {
            Route::get('/support/conversations', [AdminOpsController::class, 'supportInbox'])->name('support.conversations.index');
            Route::post('/support/conversations/{id}/assign', [AdminOpsController::class, 'supportAssign'])->whereNumber('id')->name('support.conversations.assign');
            Route::post('/support/conversations/{id}/close', [AdminOpsController::class, 'supportClose'])->whereNumber('id')->name('support.conversations.close');
            Route::post('/support/conversations/{id}/reopen', [AdminOpsController::class, 'supportReopen'])->whereNumber('id')->name('support.conversations.reopen');
        });
        Route::middleware('permission:manage_settings')->group(function () {
            Route::get('/settings', [AdminOpsController::class, 'settingsIndex'])->name('settings.index');
            Route::get('/settings/{key}', [AdminOpsController::class, 'settingsShow'])->where('key', '[A-Za-z0-9_.-]+')->name('settings.show');
            Route::put('/settings/{key}', [AdminOpsController::class, 'settingsUpdate'])->where('key', '[A-Za-z0-9_.-]+')->name('settings.update');
        });
        Route::get('/audit-logs', [AdminOpsController::class, 'auditLogsIndex'])
            ->middleware('permission:view_audit_logs')->name('audit-logs.index');
    });
});
