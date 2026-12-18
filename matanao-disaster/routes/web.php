<?php

use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\AccidentController;
use App\Http\Controllers\AdminAuditTrailController;
use App\Http\Controllers\AdminIncidentManagementController;
use App\Http\Controllers\AdminRecommendationHistoryController;
use App\Http\Controllers\AffectedFamilyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DswdDashboardController;
use App\Http\Controllers\DswdRecommendationController;
use App\Http\Controllers\RecommendationController;
use App\Http\Controllers\ReliefFundingBudgetController;
use App\Http\Controllers\ReliefFundingController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SystemSettingsController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\ValidationController;
use App\Http\Controllers\ValidatorDashboardController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('login'));

Route::get('/evidence/{file}', [\App\Http\Controllers\EvidenceController::class, 'show'])
    ->where('file', '[a-zA-Z0-9]+\.[a-zA-Z0-9]+')
    ->middleware('signed')
    ->name('evidence.show');

Route::get('/login', [LoginController::class, 'create'])->name('login');
Route::get('/login/csrf-token', [LoginController::class, 'csrfToken'])->name('login.csrf-token');
Route::post('/login', [LoginController::class, 'store'])->name('login.store');
Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

Route::get('/forgot-password', [ForgotPasswordController::class, 'create'])->name('password.request');
Route::post('/forgot-password', [ForgotPasswordController::class, 'store'])->name('password.email');
Route::get('/reset-password/{token}', [ResetPasswordController::class, 'create'])->name('password.reset');
Route::post('/reset-password', [ResetPasswordController::class, 'store'])->name('password.update');

Route::middleware('role:mdrrmo')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/reports/print', [ReportController::class, 'print'])->name('reports.print');
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::post('/reports', [ReportController::class, 'store'])->name('reports.store');
    Route::get('/accidents', [AccidentController::class, 'index'])->name('accidents.index');
    Route::post('/accidents', [AccidentController::class, 'store'])->name('accidents.store');
    Route::get('/recommendations', [RecommendationController::class, 'index'])->name('recommendations.index');
    Route::post('/recommendations/reports/{report}', [RecommendationController::class, 'generate'])->name('recommendations.generate');
    Route::delete('/affected-families/{report}', [AffectedFamilyController::class, 'destroy'])->name('affected-families.destroy');
});

Route::middleware('role:mdrrmo,validator')->group(function () {
    Route::get('/validation', [ValidationController::class, 'index'])->name('validation.index');
    Route::get('/validation/report/{report}', [ValidationController::class, 'showReport'])->name('validation.show-report');
    Route::post('/validation/report/{report}/validate', [ValidationController::class, 'validateReport'])->name('validation.validate-report');
    Route::post('/validation/report/{report}/return', [ValidationController::class, 'returnReport'])->name('validation.return-report');
    Route::get('/validation/accident/{accident}', [ValidationController::class, 'showAccident'])->name('validation.show-accident');
    Route::post('/validation/accident/{accident}/validate', [ValidationController::class, 'validateAccident'])->name('validation.validate-accident');
    Route::post('/validation/accident/{accident}/return', [ValidationController::class, 'returnAccident'])->name('validation.return-accident');
});

Route::middleware('role:mdrrmo,dswd')->group(function () {
    Route::get('/affected-families', [AffectedFamilyController::class, 'index'])->name('affected-families.index');
    Route::get('/affected-families/{barangay}', [AffectedFamilyController::class, 'show'])->name('affected-families.show');
});

Route::prefix('dswd')->middleware('role:dswd')->group(function () {
    Route::get('/dashboard', [DswdDashboardController::class, 'index'])->name('dswd.dashboard');
    Route::get('/validated-areas', [DswdDashboardController::class, 'validatedAreas'])->name('dswd.validated-areas');
    Route::get('/recommendations', [DswdRecommendationController::class, 'index'])->name('dswd.recommendations');
});

Route::prefix('dswd/budget-allocation')->name('dswd.budget-allocation.')->group(function () {
    Route::get('/', [ReliefFundingController::class, 'index'])->middleware('role:dswd,admin,super_admin,mdrrmo')->name('index');
    Route::middleware('role:dswd,admin,super_admin')->group(function () {
        Route::get('/{budget}/reports/{report}', [ReliefFundingController::class, 'show'])->whereNumber('report')->name('show');
        Route::get('/{budget}/export', [ReliefFundingController::class, 'export'])->name('export');
    });
    Route::middleware('role:dswd')->group(function () {
        Route::get('/budgets', [ReliefFundingBudgetController::class, 'index'])->name('budgets.index');
        Route::post('/budgets', [ReliefFundingBudgetController::class, 'store'])->name('budgets.store');
        Route::put('/budgets/{budget}', [ReliefFundingBudgetController::class, 'update'])->name('budgets.update');
        Route::post('/budgets/{budget}/reserve', [ReliefFundingBudgetController::class, 'reserve'])->name('budgets.reserve');
        Route::post('/{budget}/generate', [ReliefFundingController::class, 'generate'])->name('generate');
        Route::put('/{budget}/reports/{report}', [ReliefFundingController::class, 'review'])->whereNumber('report')->name('review');
        Route::post('/{budget}/reports/{report}/disposition', [ReliefFundingController::class, 'disposition'])->whereNumber('report')->name('disposition');
        Route::post('/batches/{batch}/approve', [ReliefFundingController::class, 'approve'])->name('approve');
        Route::post('/allocations/{allocation}/release', [ReliefFundingController::class, 'release'])->name('release');
        Route::post('/allocations/{allocation}/cancel', [ReliefFundingController::class, 'cancel'])->name('cancel');
    });
});

Route::prefix('field-officer')->middleware('role:field_officer')->group(function () {
    Route::get('/dashboard', [ValidatorDashboardController::class, 'index'])->name('field-officer.dashboard');
    Route::get('/submissions', [ValidatorDashboardController::class, 'disasterSubmissions'])->name('field-officer.submissions.index');
    Route::get('/submissions/accidents', [ValidatorDashboardController::class, 'accidentSubmissions'])->name('field-officer.submissions.accidents');
    Route::post('/reports', [ValidatorDashboardController::class, 'storeReport'])->name('field-officer.reports.store');
    Route::get('/reports/{report}/edit', [ValidatorDashboardController::class, 'editReport'])->name('field-officer.reports.edit');
    Route::put('/reports/{report}', [ValidatorDashboardController::class, 'updateReport'])->name('field-officer.reports.update');
    Route::post('/accidents', [ValidatorDashboardController::class, 'storeAccident'])->name('field-officer.accidents.store');
    Route::get('/accidents/{accident}/edit', [ValidatorDashboardController::class, 'editAccident'])->name('field-officer.accidents.edit');
    Route::put('/accidents/{accident}', [ValidatorDashboardController::class, 'updateAccident'])->name('field-officer.accidents.update');
});

Route::prefix('admin')->middleware('role:super_admin,admin')->group(function () {
    Route::get('/users', [UserManagementController::class, 'index'])->name('admin.users');
    Route::post('/users', [UserManagementController::class, 'store'])->name('admin.users.store');
    Route::put('/users/{user}', [UserManagementController::class, 'update'])->name('admin.users.update');
    Route::put('/users/{user}/password', [UserManagementController::class, 'updatePassword'])->name('admin.users.password');
    Route::get('/incident-management', [AdminIncidentManagementController::class, 'index'])->name('admin.incident-management');
    Route::put('/incident-management/reports/{report}', [AdminIncidentManagementController::class, 'updateReport'])->name('admin.incident-management.reports.update');
    Route::put('/incident-management/accidents/{accident}', [AdminIncidentManagementController::class, 'updateAccident'])->name('admin.incident-management.accidents.update');
    Route::post('/incident-management/reports/{report}/archive', [AdminIncidentManagementController::class, 'archiveReport'])->name('admin.incident-management.reports.archive');
    Route::post('/incident-management/accidents/{accident}/archive', [AdminIncidentManagementController::class, 'archiveAccident'])->name('admin.incident-management.accidents.archive');
    Route::get('/recommendation-history', [AdminRecommendationHistoryController::class, 'index'])->name('admin.recommendation-history');
    Route::get('/audit-trail', [AdminAuditTrailController::class, 'index'])->name('admin.audit-trail');
    Route::get('/settings', [SystemSettingsController::class, 'index'])->name('admin.settings');
    Route::get('/settings/recommendations', [SystemSettingsController::class, 'showRecommendations'])->name('admin.settings.recommendations');
    Route::get('/settings/barangays/create', [SystemSettingsController::class, 'createBarangay'])->name('admin.settings.barangays.create');
    Route::get('/settings/barangays/{barangay}', [SystemSettingsController::class, 'showBarangay'])->name('admin.settings.barangays.show');
    Route::put('/settings', [SystemSettingsController::class, 'update'])->name('admin.settings.update');
    Route::post('/settings/barangays', [SystemSettingsController::class, 'storeBarangay'])->name('admin.settings.barangays.store');
    Route::put('/settings/barangays/{barangay}', [SystemSettingsController::class, 'updateBarangay'])->name('admin.settings.barangays.update');
});
