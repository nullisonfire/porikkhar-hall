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
        ->middleware('throttle:auth-register')->name('register');
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:auth-login')->name('login');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    // Max-device pending login (token-bound, throttled).
    Route::post('/device-limit/status', [AuthController::class, 'deviceLimitStatus'])
        ->middleware('throttle:30,1')->name('device-limit.status');
    Route::post('/device-limit/logout-device', [AuthController::class, 'deviceLimitLogoutDevice'])
        ->middleware('throttle:30,1')->name('device-limit.logout-device');
    Route::post('/device-limit/continue', [AuthController::class, 'deviceLimitContinue'])
        ->middleware('throttle:30,1')->name('device-limit.continue');
    Route::get('/me', [AuthController::class, 'me'])
        ->middleware('auth')->name('me');

    Route::post('/password/forgot', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:auth-forgot')->name('password.forgot');
    Route::post('/password/reset', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:auth-reset')->name('password.reset');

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
        Route::match(['post', 'put'], '/tracks/reorder', [AdminTaxonomyController::class, 'tracksReorder'])->name('tracks.reorder');
        Route::get('/tracks/{id}', [AdminTaxonomyController::class, 'tracksShow'])->whereNumber('id')->name('tracks.show');
        Route::put('/tracks/{id}', [AdminTaxonomyController::class, 'tracksUpdate'])->whereNumber('id')->name('tracks.update');
        Route::patch('/tracks/{id}', [AdminTaxonomyController::class, 'tracksUpdate'])->whereNumber('id');
        Route::delete('/tracks/{id}', [AdminTaxonomyController::class, 'tracksDestroy'])->whereNumber('id')->name('tracks.destroy');
    });

    Route::middleware('permission:manage_levels')->group(function () {
        Route::get('/levels', [AdminTaxonomyController::class, 'levelsIndex'])->name('levels.index');
        Route::post('/levels', [AdminTaxonomyController::class, 'levelsStore'])->name('levels.store');
        Route::match(['post', 'put'], '/levels/reorder', [AdminTaxonomyController::class, 'levelsReorder'])->name('levels.reorder');
        Route::get('/levels/{id}', [AdminTaxonomyController::class, 'levelsShow'])->whereNumber('id')->name('levels.show');
        Route::put('/levels/{id}', [AdminTaxonomyController::class, 'levelsUpdate'])->whereNumber('id')->name('levels.update');
        Route::patch('/levels/{id}', [AdminTaxonomyController::class, 'levelsUpdate'])->whereNumber('id');
        Route::delete('/levels/{id}', [AdminTaxonomyController::class, 'levelsDestroy'])->whereNumber('id')->name('levels.destroy');
    });

    Route::middleware('permission:manage_subjects')->group(function () {
        Route::get('/subjects', [AdminTaxonomyController::class, 'subjectsIndex'])->name('subjects.index');
        Route::post('/subjects', [AdminTaxonomyController::class, 'subjectsStore'])->name('subjects.store');
        Route::match(['post', 'put'], '/subjects/reorder', [AdminTaxonomyController::class, 'subjectsReorder'])->name('subjects.reorder');
        Route::get('/subjects/{id}', [AdminTaxonomyController::class, 'subjectsShow'])->whereNumber('id')->name('subjects.show');
        Route::put('/subjects/{id}', [AdminTaxonomyController::class, 'subjectsUpdate'])->whereNumber('id')->name('subjects.update');
        Route::patch('/subjects/{id}', [AdminTaxonomyController::class, 'subjectsUpdate'])->whereNumber('id');
        Route::delete('/subjects/{id}', [AdminTaxonomyController::class, 'subjectsDestroy'])->whereNumber('id')->name('subjects.destroy');
    });

    Route::middleware('permission:manage_chapters')->group(function () {
        Route::get('/chapters', [AdminTaxonomyController::class, 'chaptersIndex'])->name('chapters.index');
        Route::post('/chapters', [AdminTaxonomyController::class, 'chaptersStore'])->name('chapters.store');
        Route::match(['post', 'put'], '/chapters/reorder', [AdminTaxonomyController::class, 'chaptersReorder'])->name('chapters.reorder');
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
        Route::post('/exams/{id}/force-close', [AdminExamController::class, 'forceClose'])->whereNumber('id')->name('exams.force-close');
    });

    // Declared after /questions/{id} is safe: {id} is numeric-only, so
    // "import" can never be captured as an id.
    Route::post('/questions/import', [AdminQuestionController::class, 'import'])
        ->middleware(['permission:import_questions', 'throttle:ai-import'])
        ->name('questions.import');
    Route::post('/questions/import/preview', [AdminQuestionController::class, 'importPreview'])
        ->middleware(['permission:import_questions', 'throttle:ai-import'])
        ->name('questions.import.preview');
});

// === 4. Exam / Commerce / Support / Uploads (Part C) =====================
// Authenticated + active account. Ownership failures are 404, admin
// actions are permission-gated, voucher failures are constant-shape.

Route::middleware(['auth', 'active.account'])->group(function () {
    // --- Exam engine ---
    Route::prefix('exams')->name('exams.')->group(function () {
        Route::post('/attempts', [ExamController::class, 'storeAttempt'])->middleware('throttle:exam-start')->name('attempts.store');
        Route::get('/attempts/{id}', [ExamController::class, 'showAttempt'])
            ->whereNumber('id')->name('attempts.show');
        Route::post('/attempts/{id}/autosave', [ExamController::class, 'autosave'])
            ->whereNumber('id')->name('attempts.autosave');
        Route::post('/attempts/{id}/submit', [ExamController::class, 'submit'])->middleware('throttle:exam-submit')
            ->whereNumber('id')->name('attempts.submit');
        Route::post('/attempts/{id}/practice-check', [ExamController::class, 'practiceCheck'])
            ->whereNumber('id')->middleware('throttle:exam-submit')->name('attempts.practice-check');
        Route::post('/attempts/{id}/abandon', [ExamController::class, 'abandon'])
            ->whereNumber('id')->name('attempts.abandon');
        Route::post('/attempts/{id}/retry-incorrect', [ExamController::class, 'retryIncorrect'])
            ->whereNumber('id')->middleware('throttle:exam-start')->name('attempts.retry-incorrect');
        Route::get('/history', [ExamController::class, 'history'])->name('history');
        Route::get('/available', [ExamController::class, 'available'])->name('available');
        // Scheduled detail + post-window answer review (participants;
        // staff anytime). Answers never leak before the window ends.
        Route::get('/scheduled', [ExamController::class, 'scheduledIndex'])->name('scheduled.index');
        Route::get('/scheduled/{id}', [ExamController::class, 'scheduledShow'])
            ->whereNumber('id')->name('scheduled.show');
        Route::get('/scheduled/{id}/review', [ExamController::class, 'scheduledReview'])
            ->whereNumber('id')->name('scheduled.review');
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
    Route::post('/orders', [CommerceController::class, 'storeOrder'])->middleware('throttle:orders')->name('orders.store');
    Route::get('/orders', [CommerceController::class, 'indexOrders'])->name('orders.index');
    Route::get('/orders/{public_code}', [CommerceController::class, 'showOrder'])
        ->where('public_code', '[A-Za-z0-9-]+')->name('orders.show');
    Route::post('/orders/{public_code}/cancel', [CommerceController::class, 'cancelOrder'])
        ->where('public_code', '[A-Za-z0-9-]+')->name('orders.cancel');
    Route::post('/orders/{public_code}/payments', [CommerceController::class, 'storePayment'])->middleware('throttle:payments')
        ->where('public_code', '[A-Za-z0-9-]+')->name('orders.payments.store');

    Route::post('/vouchers/redeem', [CommerceController::class, 'redeemVoucher'])
        ->middleware(['throttle:voucher-redeem','feature:vouchers'])->name('vouchers.redeem');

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
        Route::post('/conversations', [SupportController::class, 'storeConversation'])->middleware(['throttle:support-create','feature:support'])
            ->name('conversations.store');
        Route::get('/conversations', [SupportController::class, 'indexConversations'])
            ->name('conversations.index');
        Route::get('/conversations/{id}', [SupportController::class, 'showConversation'])
            ->whereNumber('id')->name('conversations.show');
        Route::post('/conversations/{id}/messages', [SupportController::class, 'storeMessage'])->middleware('throttle:support-send')
            ->whereNumber('id')->name('conversations.messages.store');
        Route::get('/conversations/{id}/messages', [SupportController::class, 'indexMessages'])
            ->whereNumber('id')->name('conversations.messages.index');
        Route::post('/chat-token', [SupportController::class, 'chatToken'])
            ->middleware('throttle:30,1')->name('chat-token');
    });

    // --- R2 uploads ---
    Route::post('/uploads/presign', [UploadController::class, 'presign'])
        ->middleware('throttle:uploads')->name('uploads.presign');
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
        });
        // usersUpdate is any-of: manage_students edits student profiles,
        // manage_admins promotes/demotes (controller re-checks role/status
        // changes and admin/root targets against manage_admins, X-2 nit).
        Route::put('/users/{id}', [AdminOpsController::class, 'usersUpdate'])
            ->whereNumber('id')->middleware('permission:manage_students,manage_admins')->name('users.update');
        Route::patch('/users/{id}', [AdminOpsController::class, 'usersUpdate'])
            ->whereNumber('id')->middleware('permission:manage_students,manage_admins');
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

// === 6. Slice D control plane ============================================
// Site/policies/contact (public), learning, security, email, ops, results,
// subscriptions, exports, AI import. Dead permissions now gate real routes.
use App\Http\Controllers\Api\AdminCommerceControlController;
use App\Http\Controllers\Api\AdminControlController;
use App\Http\Controllers\Api\AiImportController;
use App\Http\Controllers\Api\EmailCenterController;
use App\Http\Controllers\Api\LearningController;
use App\Http\Controllers\Api\OpsController;
use App\Http\Controllers\Api\SecurityController;
use App\Http\Controllers\Api\SiteController;

Route::get('/site', [SiteController::class, 'site'])->name('site');
Route::get('/public/settings', [SiteController::class, 'site'])->name('public.settings');
Route::get('/feature-flags', [SiteController::class, 'featureFlags'])->name('feature-flags');
Route::get('/content-blocks', [SiteController::class, 'contentBlocks'])->name('content-blocks');
Route::get('/policies', [SiteController::class, 'policiesIndex'])->name('policies.index');
Route::post('/contact', [SiteController::class, 'contactStore'])
    ->middleware(['feature:contact_form', 'throttle:contact'])->name('contact.store');
Route::post('/client-errors', [SiteController::class, 'clientErrorStore'])
    ->middleware('throttle:client-errors')->name('client-errors.store');
Route::post('/auth/email/verify', [AuthController::class, 'verifyEmail'])
    ->middleware('throttle:auth-reset')->name('auth.email.verify');
// Public: unverified users cannot log in yet (S-08); generic response.
Route::post('/auth/email/resend', [AuthController::class, 'resendVerification'])
    ->middleware('throttle:auth-forgot')->name('auth.email.resend');

Route::prefix('catalog')->name('catalog.')->group(function () {
    Route::get('/tracks/{id}', [CatalogController::class, 'trackDetail'])->whereNumber('id')->name('tracks.show');
    Route::get('/levels/{id}', [CatalogController::class, 'levelDetail'])->whereNumber('id')->name('levels.show');
    Route::get('/subjects/{id}', [CatalogController::class, 'subjectDetail'])->whereNumber('id')->name('subjects.show');
    Route::get('/chapters/{id}', [CatalogController::class, 'chapterDetail'])->whereNumber('id')->name('chapters.show');
});

Route::middleware(['auth', 'active.account'])->group(function () {
    Route::get('/policies/status', [SiteController::class, 'policyStatus'])->name('policies.status');
    Route::post('/policies/accept', [SiteController::class, 'policyAccept'])->name('policies.accept');
    Route::post('/announcements/{id}/dismiss', [StudentController::class, 'dismissAnnouncement'])
        ->whereNumber('id')->name('announcements.dismiss');

    // Learning
    Route::get('/dashboard', [LearningController::class, 'dashboard'])->name('dashboard');
    Route::get('/wrong-questions', [LearningController::class, 'wrongQuestions'])->name('wrong-questions.index');
    Route::post('/wrong-questions/drill', [LearningController::class, 'wrongDrill'])
        ->middleware('throttle:exam-start')->name('wrong-questions.drill');
    Route::get('/question-bank', [LearningController::class, 'questionBank'])
        ->middleware('feature:question_bank')->name('question-bank.index');
    Route::post('/question-bank/reveal', [LearningController::class, 'questionBankReveal'])
        ->middleware('feature:question_bank')->name('question-bank.reveal');
    Route::get('/question-bank/{id}', [LearningController::class, 'questionBankShow'])
        ->whereNumber('id')->middleware('feature:question_bank')->name('question-bank.show');
    Route::get('/exams/eligible-count', [LearningController::class, 'eligibleCount'])->name('exams.eligible-count');

    // Student security
    Route::get('/security/overview', [SecurityController::class, 'studentOverview'])->name('security.overview');
    Route::get('/security/events', [SecurityController::class, 'studentEvents'])->name('security.events');
    Route::post('/security/hijack-reports', [SecurityController::class, 'studentHijackReport'])
        ->middleware('throttle:support-create')->name('security.hijack-reports.store');
    Route::post('/security/incidents/{id}/acknowledge', [SecurityController::class, 'acknowledgeIncident'])
        ->whereNumber('id')->name('security.incidents.acknowledge');

    // Uploads management
    Route::get('/uploads', [UploadController::class, 'index'])->name('uploads.index');
    Route::get('/uploads/{id}/download-url', [UploadController::class, 'downloadUrl'])
        ->whereNumber('id')->name('uploads.download-url');
    Route::delete('/uploads/{id}', [UploadController::class, 'destroy'])
        ->whereNumber('id')->name('uploads.destroy');

    Route::prefix('admin')->name('admin.')->group(function () {
        // Site settings + flags (manage_settings)
        Route::middleware('permission:manage_settings')->group(function () {
            Route::get('/site-settings', [AdminControlController::class, 'siteSettingsIndex'])->name('site-settings.index');
            Route::put('/site-settings', [AdminControlController::class, 'siteSettingsUpdate'])->name('site-settings.update');
            Route::get('/feature-flags', [AdminControlController::class, 'flagsIndex'])->name('feature-flags.index');
            Route::post('/feature-flags', [AdminControlController::class, 'flagsStore'])->name('feature-flags.store');
            Route::put('/feature-flags/{id}', [AdminControlController::class, 'flagsUpdate'])->whereNumber('id')->name('feature-flags.update');
            Route::patch('/feature-flags/{id}', [AdminControlController::class, 'flagsUpdate'])->whereNumber('id');
            Route::delete('/feature-flags/{id}', [AdminControlController::class, 'flagsDestroy'])->whereNumber('id')->name('feature-flags.destroy');
        });
        // Maintenance (manage_maintenance)
        Route::middleware('permission:manage_maintenance')->group(function () {
            Route::get('/maintenance', [AdminControlController::class, 'maintenanceShow'])->name('maintenance.show');
            Route::put('/maintenance', [AdminControlController::class, 'maintenanceUpdate'])->name('maintenance.update');
        });
        // Content + contact inbox (manage_content)
        Route::middleware('permission:manage_content')->group(function () {
            Route::get('/content-blocks', [AdminControlController::class, 'contentIndex'])->name('content-blocks.index');
            Route::post('/content-blocks', [AdminControlController::class, 'contentStore'])->name('content-blocks.store');
            Route::put('/content-blocks/{id}', [AdminControlController::class, 'contentUpdate'])->whereNumber('id')->name('content-blocks.update');
            Route::patch('/content-blocks/{id}', [AdminControlController::class, 'contentUpdate'])->whereNumber('id');
            Route::delete('/content-blocks/{id}', [AdminControlController::class, 'contentDestroy'])->whereNumber('id')->name('content-blocks.destroy');
            Route::get('/contact-messages', [AdminControlController::class, 'contactIndex'])->name('contact-messages.index');
            Route::get('/contact-messages/{id}', [AdminControlController::class, 'contactShow'])->whereNumber('id')->name('contact-messages.show');
            Route::patch('/contact-messages/{id}', [AdminControlController::class, 'contactUpdate'])->whereNumber('id')->name('contact-messages.update');
            Route::post('/contact-messages/{id}/reply', [AdminControlController::class, 'contactReply'])->whereNumber('id')->name('contact-messages.reply');
        });
        // Policies (manage_policies)
        Route::middleware('permission:manage_policies')->group(function () {
            Route::get('/policies', [AdminControlController::class, 'policiesIndex'])->name('policies.index');
            Route::post('/policies', [AdminControlController::class, 'policiesStore'])->name('policies.store');
            Route::put('/policies/{id}', [AdminControlController::class, 'policiesUpdate'])->whereNumber('id')->name('policies.update');
            Route::patch('/policies/{id}', [AdminControlController::class, 'policiesUpdate'])->whereNumber('id');
            Route::post('/policies/{id}/publish', [AdminControlController::class, 'policiesPublish'])->whereNumber('id')->name('policies.publish');
            Route::delete('/policies/{id}', [AdminControlController::class, 'policiesDestroy'])->whereNumber('id')->name('policies.destroy');
            Route::get('/policy-acceptances', [AdminControlController::class, 'policyAcceptances'])->name('policy-acceptances.index');
        });
        // Email center (manage_email)
        Route::middleware('permission:manage_email')->group(function () {
            Route::get('/email/templates', [EmailCenterController::class, 'templatesIndex'])->name('email.templates.index');
            Route::post('/email/templates', [EmailCenterController::class, 'templatesStore'])->name('email.templates.store');
            Route::get('/email/templates/{id}', [EmailCenterController::class, 'templatesShow'])->whereNumber('id')->name('email.templates.show');
            Route::put('/email/templates/{id}', [EmailCenterController::class, 'templatesUpdate'])->whereNumber('id')->name('email.templates.update');
            Route::patch('/email/templates/{id}', [EmailCenterController::class, 'templatesUpdate'])->whereNumber('id');
            Route::delete('/email/templates/{id}', [EmailCenterController::class, 'templatesDestroy'])->whereNumber('id')->name('email.templates.destroy');
            Route::get('/email/logs', [EmailCenterController::class, 'logsIndex'])->name('email.logs.index');
            Route::get('/email/logs/{id}', [EmailCenterController::class, 'logsShow'])->whereNumber('id')->name('email.logs.show');
            Route::get('/email/verify-config', [EmailCenterController::class, 'verifyConfig'])->name('email.verify-config');
            Route::post('/email/test-send', [EmailCenterController::class, 'testSend'])->middleware('throttle:email-send')->name('email.test-send');
            Route::post('/email/send', [EmailCenterController::class, 'send'])->middleware('throttle:email-send')->name('email.send');
            Route::post('/email/broadcast', [EmailCenterController::class, 'broadcast'])->middleware('throttle:email-send')->name('email.broadcast');
        });
        // Subscriptions (manage_subscriptions)
        Route::middleware('permission:manage_subscriptions')->group(function () {
            Route::get('/subscriptions', [AdminCommerceControlController::class, 'subscriptionsIndex'])->name('subscriptions.index');
            Route::post('/subscriptions', [AdminCommerceControlController::class, 'subscriptionsStore'])->name('subscriptions.store');
            Route::get('/subscriptions/{id}', [AdminCommerceControlController::class, 'subscriptionsShow'])->whereNumber('id')->name('subscriptions.show');
            Route::post('/subscriptions/{id}/extend', [AdminCommerceControlController::class, 'subscriptionsExtend'])->whereNumber('id')->name('subscriptions.extend');
            Route::post('/subscriptions/{id}/cancel', [AdminCommerceControlController::class, 'subscriptionsCancel'])->whereNumber('id')->name('subscriptions.cancel');
            Route::post('/subscriptions/{id}/reactivate', [AdminCommerceControlController::class, 'subscriptionsReactivate'])->whereNumber('id')->name('subscriptions.reactivate');
        });
        // Results: view_results is read-only; invalidate/regrade are
        // mutations and need manage_results (V-8).
        Route::middleware('permission:view_results')->group(function () {
            Route::get('/results', [AdminCommerceControlController::class, 'resultsIndex'])->name('results.index');
            Route::get('/results/{id}', [AdminCommerceControlController::class, 'resultsShow'])->whereNumber('id')->name('results.show');
        });
        Route::middleware('permission:manage_results')->group(function () {
            Route::post('/results/{id}/invalidate', [AdminCommerceControlController::class, 'resultsInvalidate'])->whereNumber('id')->name('results.invalidate');
            Route::post('/results/{id}/regrade', [AdminCommerceControlController::class, 'resultsRegrade'])->whereNumber('id')->name('results.regrade');
        });
        Route::post('/payments/{id}/refund', [AdminCommerceControlController::class, 'refundPayment'])
            ->whereNumber('id')->middleware('permission:approve_payments')->name('payments.refund');
        // CSV exports: per-type permission enforced in controller.
        Route::get('/exports/{type}', [AdminCommerceControlController::class, 'export'])
            ->where('type', '[a-z-]+')->name('exports');
        // Security center + ops health/cache/jobs (manage_security)
        Route::middleware('permission:manage_security')->group(function () {
            Route::get('/security/overview', [SecurityController::class, 'overview'])->name('security.overview');
            Route::get('/security/events', [SecurityController::class, 'eventsIndex'])->name('security.events.index');
            Route::get('/security/login-attempts', [SecurityController::class, 'loginAttemptsIndex'])->name('security.login-attempts.index');
            Route::get('/security/ip-restrictions', [SecurityController::class, 'ipIndex'])->name('security.ip-restrictions.index');
            Route::post('/security/ip-restrictions', [SecurityController::class, 'ipStore'])->name('security.ip-restrictions.store');
            Route::put('/security/ip-restrictions/{id}', [SecurityController::class, 'ipUpdate'])->whereNumber('id')->name('security.ip-restrictions.update');
            Route::patch('/security/ip-restrictions/{id}', [SecurityController::class, 'ipUpdate'])->whereNumber('id');
            Route::delete('/security/ip-restrictions/{id}', [SecurityController::class, 'ipDestroy'])->whereNumber('id')->name('security.ip-restrictions.destroy');
            Route::get('/security/hijack-reports', [SecurityController::class, 'hijackIndex'])->name('security.hijack-reports.index');
            Route::get('/security/hijack-reports/{id}', [SecurityController::class, 'hijackShow'])->whereNumber('id')->name('security.hijack-reports.show');
            Route::post('/security/hijack-reports/{id}/resolve', [SecurityController::class, 'hijackResolve'])->whereNumber('id')->name('security.hijack-reports.resolve');
            Route::get('/security/sessions', [SecurityController::class, 'sessionsIndex'])->name('security.sessions.index');
            Route::delete('/security/sessions/{fingerprint}', [SecurityController::class, 'sessionRevoke'])->name('security.sessions.destroy');
            Route::post('/security/users/{id}/revoke-sessions', [SecurityController::class, 'revokeUserSessions'])->whereNumber('id')->name('security.users.revoke-sessions');
            Route::post('/security/sessions/revoke-all', [SecurityController::class, 'revokeAllSessions'])->name('security.sessions.revoke-all');
            Route::get('/security/client-errors', [SecurityController::class, 'clientErrorsIndex'])->name('security.client-errors.index');
            Route::get('/ops/health', [OpsController::class, 'healthDetail'])->name('ops.health');
            Route::get('/ops/cache', [OpsController::class, 'cacheStatus'])->name('ops.cache.status');
            Route::post('/ops/cache/clear', [OpsController::class, 'cacheClear'])->name('ops.cache.clear');
            Route::get('/ops/failed-jobs', [OpsController::class, 'failedJobsIndex'])->name('ops.failed-jobs.index');
            Route::post('/ops/failed-jobs/{id}/retry', [OpsController::class, 'failedJobsRetry'])->where('id', '[A-Za-z0-9-]+')->name('ops.failed-jobs.retry');
            Route::delete('/ops/failed-jobs/{id}', [OpsController::class, 'failedJobsForget'])->where('id', '[A-Za-z0-9-]+')->name('ops.failed-jobs.destroy');
        });
        // Backups (manage_backups)
        Route::middleware('permission:manage_backups')->group(function () {
            Route::get('/backups', [OpsController::class, 'backupsIndex'])->name('backups.index');
            Route::post('/backups', [OpsController::class, 'backupsStore'])->name('backups.store');
            Route::get('/backups/{id}', [OpsController::class, 'backupsShow'])->whereNumber('id')->name('backups.show');
            Route::get('/backups/{id}/download', [OpsController::class, 'backupsDownload'])->whereNumber('id')->name('backups.download');
        });
        Route::post('/platform/reset', [OpsController::class, 'platformReset'])->name('platform.reset');
        // Root-only appearance: platform fonts + snowfall. No permission
        // gate here on purpose — the controller re-checks role=root, so
        // no admin grant can ever reach these.
        Route::prefix('root')->name('root.')->group(function () {
            Route::get('/fonts', [\App\Http\Controllers\Api\RootAppearanceController::class, 'fontsIndex'])->name('fonts.index');
            Route::post('/fonts', [\App\Http\Controllers\Api\RootAppearanceController::class, 'fontsStore'])
                ->middleware('throttle:uploads')->name('fonts.store');
            Route::post('/fonts/{id}/activate', [\App\Http\Controllers\Api\RootAppearanceController::class, 'fontsActivate'])
                ->whereNumber('id')->name('fonts.activate');
            Route::post('/fonts/{id}/deactivate', [\App\Http\Controllers\Api\RootAppearanceController::class, 'fontsDeactivate'])
                ->whereNumber('id')->name('fonts.deactivate');
            Route::delete('/fonts/{id}', [\App\Http\Controllers\Api\RootAppearanceController::class, 'fontsDestroy'])
                ->whereNumber('id')->name('fonts.destroy');
            Route::get('/appearance', [\App\Http\Controllers\Api\RootAppearanceController::class, 'appearanceShow'])->name('appearance.show');
            Route::put('/appearance', [\App\Http\Controllers\Api\RootAppearanceController::class, 'appearanceUpdate'])->name('appearance.update');
        });
        Route::get('/analytics/deep', [OpsController::class, 'analyticsDeep'])
            ->middleware('permission:view_analytics')->name('analytics.deep');
        // AI import (async: POST queues a batch, GET /imports/{id}
        // polls, cancel/retry alongside) + import history. Legacy
        // question AI import needs import_questions; generalized
        // kinds and history enforce per-kind permission (poll/cancel/
        // retry also allow the batch owner) inside AiImportController.
        Route::post('/questions/ai-import', [AiImportController::class, 'aiImport'])
            ->middleware(['permission:import_questions', 'throttle:ai-import'])->name('questions.ai-import');
        Route::post('/ai-import/{kind}', [AiImportController::class, 'aiImportKind'])
            ->where('kind', '[a-z-]+')->middleware('throttle:ai-import')->name('ai-import.kind');
        Route::get('/imports', [AiImportController::class, 'importsIndex'])->name('imports.index');
        Route::get('/imports/{id}', [AiImportController::class, 'importsShow'])->whereNumber('id')->name('imports.show');
        Route::post('/imports/{id}/approve', [AiImportController::class, 'importsApprove'])->whereNumber('id')->name('imports.approve');
        Route::post('/imports/{id}/reject', [AiImportController::class, 'importsReject'])->whereNumber('id')->name('imports.reject');
        Route::post('/imports/{id}/cancel', [AiImportController::class, 'importsCancel'])->whereNumber('id')->name('imports.cancel');
        Route::post('/imports/{id}/retry', [AiImportController::class, 'importsRetry'])->whereNumber('id')->middleware('throttle:ai-import')->name('imports.retry');
        // Users: create/bulk/force-logout/root admins/presets
        Route::middleware('permission:manage_students')->group(function () {
            Route::post('/users', [AdminOpsController::class, 'usersStore'])->name('users.store');
            Route::post('/users/bulk-status', [AdminOpsController::class, 'usersBulkStatus'])->name('users.bulk-status');
            Route::post('/users/{id}/force-logout', [AdminOpsController::class, 'userForceLogout'])->whereNumber('id')->name('users.force-logout');
        });
        Route::middleware('permission:manage_permissions')->group(function () {
            Route::get('/permission-presets', [AdminOpsController::class, 'permissionPresets'])->name('permission-presets.index');
            Route::post('/users/{id}/permission-preset', [AdminOpsController::class, 'applyPermissionPreset'])->whereNumber('id')->name('users.permission-preset');
        });
        Route::get('/root/admins', [AdminOpsController::class, 'rootAdmins'])
            ->middleware('permission:manage_admins')->name('root.admins');
        // Vouchers batch/redemptions
        Route::middleware('permission:manage_vouchers')->group(function () {
            Route::post('/vouchers/batch', [CommerceController::class, 'adminBatchVouchers'])->name('vouchers.batch');
            Route::get('/vouchers/{id}/redemptions', [CommerceController::class, 'adminVoucherRedemptions'])->whereNumber('id')->name('vouchers.redemptions');
        });
        // Support canned replies + internal note
        Route::middleware('permission:manage_support')->group(function () {
            Route::get('/support/canned-replies', [AdminOpsController::class, 'cannedRepliesIndex'])->name('support.canned-replies.index');
            Route::post('/support/canned-replies', [AdminOpsController::class, 'cannedRepliesStore'])->name('support.canned-replies.store');
            Route::put('/support/canned-replies/{id}', [AdminOpsController::class, 'cannedRepliesUpdate'])->whereNumber('id')->name('support.canned-replies.update');
            Route::patch('/support/canned-replies/{id}', [AdminOpsController::class, 'cannedRepliesUpdate'])->whereNumber('id');
            Route::delete('/support/canned-replies/{id}', [AdminOpsController::class, 'cannedRepliesDestroy'])->whereNumber('id')->name('support.canned-replies.destroy');
            Route::put('/support/conversations/{id}/internal-note', [AdminOpsController::class, 'supportInternalNote'])->whereNumber('id')->name('support.conversations.internal-note');
        });
        // Question bulk
        Route::post('/questions/bulk-status', [AdminQuestionController::class, 'bulkStatus'])
            ->middleware('permission:manage_questions')->name('questions.bulk-status');
    });
});

// Public policy by kind (after authenticated /policies/status above).
Route::get('/policies/{kind}', [SiteController::class, 'policyShow'])
    ->where('kind', '[a-z-]+')->name('policies.show');

// === 7. Bulk JSON imports =================================================
// Per-kind permission enforced in the controller (taxonomy needs all
// four taxonomy grants; templates are admin/root readable).
use App\Http\Controllers\Api\AdminBulkImportController;

Route::middleware(['auth', 'active.account'])->prefix('admin/bulk-import')->name('admin.bulk-import.')->group(function () {
    Route::get('/templates', [AdminBulkImportController::class, 'templates'])->name('templates');
    Route::get('/templates/{kind}', [AdminBulkImportController::class, 'template'])
        ->where('kind', '[a-z-]+')->name('templates.show');
    Route::post('/{kind}/preview', [AdminBulkImportController::class, 'preview'])
        ->where('kind', '[a-z-]+')->middleware('throttle:ai-import')->name('preview');
    Route::post('/{kind}', [AdminBulkImportController::class, 'import'])
        ->where('kind', '[a-z-]+')->middleware('throttle:ai-import')->name('import');
});
