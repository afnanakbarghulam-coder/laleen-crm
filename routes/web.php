<?php

use App\Http\Controllers\Admin\AiEaAdminController;
use App\Http\Controllers\Admin\EaExecutiveMemoryController;
use App\Http\Controllers\Admin\AiEaMeetingController;
use App\Http\Controllers\Admin\AiEaVoiceController;
use App\Http\Controllers\Admin\EaOversightController;
use App\Http\Controllers\AiScriptController;
use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\ComboController;
use App\Http\Controllers\CommandCenterController;
use App\Http\Controllers\CrmIdeaController;
use App\Http\Controllers\CrmPresentationController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerImportController;
use App\Http\Controllers\DailyBranchCloseController;
use App\Http\Controllers\EaManagementInboxController;
use App\Http\Controllers\Ecommerce\EcommerceAiAgentController;
use App\Http\Controllers\Ecommerce\EcommerceContentCalendarController;
use App\Http\Controllers\Ecommerce\EcommerceController;
use App\Http\Controllers\Ecommerce\EcommerceCustomerController;
use App\Http\Controllers\Ecommerce\EcommerceExpenseController;
use App\Http\Controllers\Ecommerce\EcommerceInventoryController;
use App\Http\Controllers\Ecommerce\EcommerceMarketingController;
use App\Http\Controllers\Ecommerce\EcommerceMonthlyAdsController;
use App\Http\Controllers\Ecommerce\EcommerceNetProfitController;
use App\Http\Controllers\Ecommerce\EcommercePartnerController;
use App\Http\Controllers\Ecommerce\EcommercePricingController;
use App\Http\Controllers\Ecommerce\EcommerceProductController;
use App\Http\Controllers\Ecommerce\EcommerceProductionController;
use App\Http\Controllers\Ecommerce\EcommerceSalesController;
use App\Http\Controllers\Ecommerce\EcommerceSeoAgentController;
use App\Http\Controllers\Ecommerce\EcommerceStockController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\Kpi\AdCampaignMetricsController;
use App\Http\Controllers\Kpi\AdLeadEntryController;
use App\Http\Controllers\Kpi\AdsConversionController;
use App\Http\Controllers\Kpi\AgentShiftLogController;
use App\Http\Controllers\Kpi\AgentTargetController;
use App\Http\Controllers\Kpi\BranchEvaluationController;
use App\Http\Controllers\Kpi\ChatEvaluationController;
use App\Http\Controllers\Kpi\ContentCalendarController;
use App\Http\Controllers\Kpi\ContentEntryController;
use App\Http\Controllers\Kpi\ContentKpiController;
use App\Http\Controllers\Kpi\KpiHubController;
use App\Http\Controllers\Kpi\MonthlyAdController;
use App\Http\Controllers\Kpi\SocialMediaKpiController;
use App\Http\Controllers\Kpi\StaffEvaluationController;
use App\Http\Controllers\Kpi\StaffSalesController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\LegalTaskController;
use App\Http\Controllers\MonthlyOfferController;
use App\Http\Controllers\OpsActionTrackerController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductRdController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\ServiceCategoryController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\ServiceFreebiePackageController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\StaffAttendanceController;
use App\Http\Controllers\StaffBlockController;
use App\Http\Controllers\StaffComplaintController;
use App\Http\Controllers\StaffContractController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StaffDeductionController;
use App\Http\Controllers\StaffDocumentController;
use App\Http\Controllers\StaffLeaveController;
use App\Http\Controllers\StaffNoticeController;
use App\Http\Controllers\StaffOvertimeController;
use App\Http\Controllers\StaffPortalController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// ---- Secure Staff Contract Portal (Unguessable Token + 4-Digit PIN Gate) ----
Route::prefix('my-contract/{token}')->name('contracts.portal.')->group(function () {
    Route::get('/', [StaffContractController::class, 'showPortal'])->name('show');
    Route::post('/unlock', [StaffContractController::class, 'unlockPortal'])->name('unlock');
    Route::post('/sign', [StaffContractController::class, 'signPortal'])->name('sign');
    Route::get('/pdf', [StaffContractController::class, 'downloadPdf'])->name('pdf');
});

// ---- Admin-Only Staff Contract Direct Preview, PDF, Edit Payload & Update (403 for unauthenticated & non-admin callers) ----
Route::middleware('role:admin')->group(function () {
    Route::get('/staff-contracts/{contract}', [StaffContractController::class, 'showAdmin'])
        ->whereNumber('contract')
        ->name('staff-contracts.show');
    Route::get('/staff-contracts/{contract}/pdf', [StaffContractController::class, 'downloadAdminPdf'])
        ->whereNumber('contract')
        ->name('staff-contracts.pdf');
    Route::get('/staff-contracts/{contract}/edit-payload', [StaffContractController::class, 'editPayload'])
        ->whereNumber('contract')
        ->name('staff-contracts.edit-payload');
    Route::match(['put', 'patch'], '/staff-contracts/{contract}', [StaffContractController::class, 'update'])
        ->whereNumber('contract')
        ->name('staff-contracts.update');
});

Route::middleware(['auth', 'active'])->group(function () {
    // ---- Lightweight Authenticated CSRF Keep-Alive & 419 Recovery Token Endpoint ----
    Route::get('/csrf-token', function () {
        return response()
            ->json(['token' => csrf_token()])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    })->name('csrf.token');

    // ---- Laleen Staff Self-Service Portal (strictly scoped to auth()->user() — never accepts staff_id) ----
    Route::get('/my-profile', [StaffPortalController::class, 'index'])->name('portal.profile');
    Route::get('/my-profile/production-breakdown', [StaffPortalController::class, 'productionBreakdown'])
        ->name('portal.production-breakdown');
    Route::put('/my-profile/password', [StaffPortalController::class, 'updatePassword'])->name('portal.password.update');
    Route::get('/my-profile/contracts/{contract}/pdf', [StaffPortalController::class, 'downloadOwnContractPdf'])
        ->whereNumber('contract')
        ->name('portal.contracts.pdf');
    Route::post('/my-profile/leaves', [StaffLeaveController::class, 'storePortalRequest'])->name('portal.leaves.store');
    Route::post('/my-profile/leaves/{leave}/certificate', [StaffLeaveController::class, 'uploadPortalCertificate'])
        ->whereNumber('leave')
        ->name('portal.leaves.certificate.upload');
    Route::patch('/my-profile/leaves/{leave}/cancel', [StaffLeaveController::class, 'cancelPortalRequest'])
        ->whereNumber('leave')
        ->name('portal.leaves.cancel');
    Route::post('/my-profile/documents', [StaffDocumentController::class, 'storeSelfUpload'])
        ->name('portal.documents.store');
    Route::delete('/my-profile/documents/{document}', [StaffDocumentController::class, 'destroySelfUpload'])
        ->whereNumber('document')
        ->name('portal.documents.destroy');

    // ---- Policy-Protected Private Staff Documents & Leave Certificates (ONLY Admin or exact owner; 403 otherwise) ----
    Route::get('/staff-documents/{document}/download', [StaffDocumentController::class, 'download'])
        ->whereNumber('document')
        ->name('staff-documents.download');
    Route::get('/staff-leaves/{leave}/certificate', [StaffLeaveController::class, 'certificate'])
        ->whereNumber('leave')
        ->name('staff-leaves.certificate');

    // ---- Universal Read-Only Company-Wide Monthly Offers Board (All operational roles incl. Salon Staff; 403 for Legal Team) ----
    Route::get('/monthly-offers', [MonthlyOfferController::class, 'index'])->name('offers.index');
    Route::get('/offers', [MonthlyOfferController::class, 'index']);
    Route::get('/monthly-offers/{monthlyOffer}/graphic/download', [MonthlyOfferController::class, 'downloadGraphic'])
        ->whereNumber('monthlyOffer')
        ->name('offers.graphic.download');
    Route::post('/monthly-offers/{monthlyOffer}/graphic', [MonthlyOfferController::class, 'uploadGraphic'])
        ->whereNumber('monthlyOffer')
        ->name('offers.graphic.upload');
    Route::delete('/monthly-offers/{monthlyOffer}/graphic', [MonthlyOfferController::class, 'deleteGraphic'])
        ->whereNumber('monthlyOffer')
        ->name('offers.graphic.destroy');
    Route::patch('/monthly-offers/{monthlyOffer}/plan', [MonthlyOfferController::class, 'updatePlan'])
        ->whereNumber('monthlyOffer')
        ->name('offers.plan.update');
    Route::get('/monthly-offers/{monthlyOffer}/flyer', [MonthlyOfferController::class, 'showFlyer'])
        ->whereNumber('monthlyOffer')
        ->name('offers.flyer.show');
    Route::post('/monthly-offers/{monthlyOffer}/flyer', [MonthlyOfferController::class, 'uploadFlyer'])
        ->whereNumber('monthlyOffer')
        ->name('offers.flyer.upload');
    Route::delete('/monthly-offers/{monthlyOffer}/flyer', [MonthlyOfferController::class, 'deleteFlyer'])
        ->whereNumber('monthlyOffer')
        ->name('offers.flyer.destroy');
});

Route::middleware(['auth', 'active', 'portal-isolated'])->group(function () {
    Route::middleware('module:dashboard')->get('/dashboard', [UserController::class, 'dashboard'])->name('dashboard');
    Route::middleware(['active', 'module:guide'])->group(function () {
        Route::get('/guide', [GuideController::class, 'index'])->name('guide.index');
        Route::get('/guide/presentations', [GuideController::class, 'presentations'])->name('guide.presentations.index');
        Route::post('/guide/presentations', [CrmPresentationController::class, 'store'])->name('guide.presentations.store');
        Route::post('/guide/presentations/import', [CrmPresentationController::class, 'importJson'])->name('guide.presentations.import');
        Route::match(['put', 'patch'], '/guide/presentations/{presentation}', [CrmPresentationController::class, 'update'])
            ->whereNumber('presentation')
            ->name('guide.presentations.update');
        Route::delete('/guide/presentations/{presentation}', [CrmPresentationController::class, 'destroy'])
            ->whereNumber('presentation')
            ->name('guide.presentations.destroy');

        Route::get('/guide/ideas', [GuideController::class, 'ideas'])->name('guide.ideas.index');
        Route::post('/guide/ideas', [CrmIdeaController::class, 'store'])->name('guide.ideas.store');
        Route::match(['put', 'patch'], '/guide/ideas/{idea}', [CrmIdeaController::class, 'update'])
            ->whereNumber('idea')
            ->name('guide.ideas.update');
        Route::delete('/guide/ideas/{idea}', [CrmIdeaController::class, 'destroy'])
            ->whereNumber('idea')
            ->name('guide.ideas.destroy');
        Route::post('/guide/ideas/{idea}/vote', [CrmIdeaController::class, 'toggleVote'])
            ->whereNumber('idea')
            ->name('guide.ideas.vote');
        Route::post('/guide/ideas/{idea}/comments', [CrmIdeaController::class, 'storeComment'])
            ->whereNumber('idea')
            ->name('guide.ideas.comments.store');
        Route::match(['put', 'patch'], '/guide/ideas/{idea}/status', [CrmIdeaController::class, 'updateStatus'])
            ->whereNumber('idea')
            ->name('guide.ideas.status');
        Route::post('/guide/ideas/{idea}/convert-to-ops', [CrmIdeaController::class, 'convertToOps'])
            ->whereNumber('idea')
            ->name('guide.ideas.convert');
    });
    // ---- AI Chief of Staff (Command Center, Live Voice, Google Meet & @Laleen_bot) — Strict Admin-Only ----
    Route::middleware('role:admin')->group(function () {
        Route::get('/command-center', [CommandCenterController::class, 'index'])->name('command-center.index');
        Route::get('/command-center/telemetry', [CommandCenterController::class, 'telemetry'])->name('command-center.telemetry');
        Route::post('/command-center/ask', [CommandCenterController::class, 'ask'])->middleware('throttle:20,1')->name('command-center.ask');

        // Phase 2: Real-Time Live Voice (`gemini-live-1` + `Nika`)
        Route::post('/ai-ea/voice/session', [AiEaVoiceController::class, 'createSession'])->middleware('throttle:20,1')->name('ai-ea.voice.session');
        Route::post('/ai-ea/voice/tool', [AiEaVoiceController::class, 'executeTool'])->middleware('throttle:60,1')->name('ai-ea.voice.tool');
        Route::post('/ai-ea/voice/sessions/{voiceSession}/complete', [AiEaVoiceController::class, 'completeSession'])->whereNumber('voiceSession')->name('ai-ea.voice.complete');
        Route::post('/ai-ea/voice/sessions/{voiceSession}/send-owner-dm', [AiEaVoiceController::class, 'sendSummaryToOwnerDm'])->whereNumber('voiceSession')->name('ai-ea.voice.send-dm');
        Route::post('/ai-ea/voice/sessions/{voiceSession}/create-ops-tasks', [AiEaVoiceController::class, 'createOpsTasks'])->whereNumber('voiceSession')->name('ai-ea.voice.create-ops');

        // Phase 2: Google Meet Live Participant (MeetStream.ai)
        Route::post('/ai-ea/meetings', [AiEaMeetingController::class, 'store'])->name('ai-ea.meetings.store');
        Route::post('/ai-ea/meetings/{meeting}/leave', [AiEaMeetingController::class, 'leave'])->whereNumber('meeting')->name('ai-ea.meetings.leave');
        Route::post('/ai-ea/meetings/{meeting}/send-summary', [AiEaMeetingController::class, 'sendSummary'])->whereNumber('meeting')->name('ai-ea.meetings.send-summary');
        Route::post('/ai-ea/meetings/{meeting}/create-ops-tasks', [AiEaMeetingController::class, 'createOpsTasks'])->whereNumber('meeting')->name('ai-ea.meetings.create-ops');
        Route::delete('/ai-ea/meetings/{meeting}', [AiEaMeetingController::class, 'destroy'])->whereNumber('meeting')->name('ai-ea.meetings.destroy');

        // Phase 3: Owner Team Oversight & Admin-Only Role Simulator (Test Mode)
        Route::post('/ai-ea/oversight/threads/{thread}/owner-reply', [EaOversightController::class, 'ownerReply'])->whereNumber('thread')->name('ai-ea.oversight.owner-reply');
        Route::post('/ai-ea/oversight/threads/{thread}/resolve', [EaOversightController::class, 'markResolved'])->whereNumber('thread')->name('ai-ea.oversight.resolve');
        Route::post('/ai-ea/oversight/triggers/{action}', [EaOversightController::class, 'runTrigger'])->name('ai-ea.oversight.run-trigger');

        Route::post('/ai-ea/simulator/launch', [EaOversightController::class, 'launchSimulator'])->name('ai-ea.simulator.launch');
        Route::post('/ai-ea/simulator/threads/{thread}/reply', [EaOversightController::class, 'simulatorReply'])->whereNumber('thread')->middleware('throttle:30,1')->name('ai-ea.simulator.reply');
        Route::post('/ai-ea/simulator/threads/{thread}/reset', [EaOversightController::class, 'resetSimulatorThread'])->whereNumber('thread')->name('ai-ea.simulator.reset');
        Route::delete('/ai-ea/simulator/clear-all', [EaOversightController::class, 'clearAllTestThreads'])->name('ai-ea.simulator.clear-all');

        // Structured Executive Memory (`ea_executive_memories`, Live Voice auto-capture) — Strict Admin-Only
        Route::get('/ai-ea/memories', [EaExecutiveMemoryController::class, 'index'])->name('ai-ea.memories.index');
        Route::patch('/ai-ea/memories/{memory}/expire', [EaExecutiveMemoryController::class, 'expire'])->whereNumber('memory')->name('ai-ea.memories.expire');
        Route::delete('/ai-ea/memories/{memory}', [EaExecutiveMemoryController::class, 'destroy'])->whereNumber('memory')->name('ai-ea.memories.destroy');
    });

    // ---- Staff-Facing EA Management Accountability Inbox (Strictly Own Production Threads Only) ----
    Route::prefix('ea-management')->name('ea-management.')->group(function () {
        Route::get('/', [EaManagementInboxController::class, 'index'])->name('index');
        Route::get('/threads/{thread}', [EaManagementInboxController::class, 'show'])->whereNumber('thread')->name('show');
        Route::post('/threads/{thread}/reply', [EaManagementInboxController::class, 'reply'])->whereNumber('thread')->middleware('throttle:30,1')->name('reply');
        Route::post('/blockers', [EaManagementInboxController::class, 'storeBlocker'])->middleware('throttle:15,1')->name('blockers.store');
    });
    Route::post('/ai-script/{leadId?}', [AiScriptController::class, 'generate'])->middleware('throttle:20,1')->name('ai-script.generate');

    Route::get('/profile', [UserController::class, 'profile_edit'])->name('profile.edit');
    Route::put('/profile', [UserController::class, 'profile_update'])->name('profile.update');

    // ---- Leads ----
    // NOTE: literal paths ('create') must be registered before the '{lead}'
    // wildcard (show), or Laravel will match "create" as a lead id.
    Route::middleware('module:leads')->group(function () {
        Route::get('/leads-analytics', [LeadController::class, 'analytics'])->name('leads.analytics');
        Route::get('/leads/analytics', [LeadController::class, 'analytics']);
        Route::post('/leads/analytics/ai-diagnosis', [AiScriptController::class, 'generateAnalyticsDiagnosis'])->middleware('throttle:20,1')->name('leads.analytics.ai-diagnosis');
        Route::post('/leads/ai-morning-brief', [AiScriptController::class, 'generateMorningBrief'])->middleware('throttle:20,1')->name('leads.ai-morning-brief');
        Route::get('/leads-check-followups', [LeadController::class, 'checkTodaysFollowUps'])->name('leads.check.followups');
        Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
    });
    Route::middleware('module:leads,edit')->group(function () {
        Route::get('/leads/create', [LeadController::class, 'create'])->name('leads.create');
        Route::post('/leads', [LeadController::class, 'store'])->name('leads.store');
        Route::post('/leads/social', [LeadController::class, 'storeSocial'])->name('leads.social.store');
        Route::delete('/leads/bulk-destroy', [LeadController::class, 'bulkDestroy'])
            ->middleware('role:admin,owner,super_admin')
            ->name('leads.bulk-destroy');
        Route::get('/leads/{lead}/edit', [LeadController::class, 'edit'])->name('leads.edit');
        Route::put('/leads/{lead}', [LeadController::class, 'update'])->name('leads.update');
        Route::patch('/leads/{lead}/needful-done', [LeadController::class, 'updateNeedfulDone'])->name('leads.needful-done');
        Route::delete('/leads/{lead}', [LeadController::class, 'destroy'])->name('leads.destroy');
    });
    Route::middleware('module:leads')->group(function () {
        Route::post('/leads/{lead}/ai-script', [AiScriptController::class, 'generateForLead'])->middleware('throttle:20,1')->name('leads.ai-script');
        Route::get('/leads/{lead}', [LeadController::class, 'show'])->name('leads.show');
    });

    // ---- Bookings & Enhanced Calendar ----
    Route::middleware('module:bookings')->group(function () {
        Route::get('/appointments', [AppointmentController::class, 'index'])->name('appointments.index');
    });
    Route::middleware('module:calendar')->group(function () {
        Route::get('/appointments-calendar', [AppointmentController::class, 'calendar'])->name('appointments.calendar');
        Route::get('/appointments-calendar-data', [AppointmentController::class, 'calendarData'])->name('appointments.calendar_data');
        Route::get('/appointments-calendar/search', [AppointmentController::class, 'calendarSearch'])->name('appointments.calendar_search');
    });
    Route::middleware('module:bookings|calendar')->group(function () {
        Route::get('/appointments/customer-profile/{phone}', [AppointmentController::class, 'customerProfile'])->name('appointments.customerProfile');
        Route::get('/appointments-available-staff', [AppointmentController::class, 'availableStaff'])->name('appointments.availableStaff');
        Route::get('/appointments/{appointment}', [AppointmentController::class, 'show'])->name('appointments.show');
    });
    Route::middleware('module:bookings|calendar,edit')->group(function () {
        Route::post('/appointments', [AppointmentController::class, 'store'])->name('appointments.store');
        Route::put('/appointments/{appointment}', [AppointmentController::class, 'update'])->name('appointments.update');
        Route::match(['put', 'patch'], '/appointments/{appointment}/full-edit', [AppointmentController::class, 'fullUpdate'])->name('appointments.fullUpdate');
        Route::delete('/appointments/{appointment}', [AppointmentController::class, 'destroy'])->name('appointments.destroy');
        Route::patch('/appointments/{appointment}/status', [AppointmentController::class, 'updateStatus'])->name('appointments.updateStatus');
        Route::post('/appointments/{appointment}/services', [AppointmentController::class, 'addService'])->name('appointments.services.store');
        Route::patch('/appointments/{appointment}/services/{appointmentService}', [AppointmentController::class, 'updateService'])->name('appointments.services.update');
        Route::delete('/appointments/{appointment}/services/{appointmentService}', [AppointmentController::class, 'destroyService'])->name('appointments.services.destroy');
        Route::match(['put', 'patch'], '/appointments/{appointment}/combo-services', [AppointmentController::class, 'updateComboServices'])->name('appointments.comboServices.update');
        Route::match(['put', 'patch'], '/appointments/{appointment}/slices', [AppointmentController::class, 'syncSlices'])->name('appointments.slices.sync');
        Route::post('/appointments/{appointment}/redeem-package', [AppointmentController::class, 'redeemPackageServices'])->name('appointments.redeemPackage');
        Route::post('/appointments/{appointment}/upsells', [AppointmentController::class, 'addUpsell'])->name('appointments.upsells.store');
        Route::patch('/appointments/{appointment}/upsells/{appointmentUpsell}', [AppointmentController::class, 'updateUpsell'])->name('appointments.upsells.update');
        Route::delete('/appointments/{appointment}/upsells/{appointmentUpsell}', [AppointmentController::class, 'destroyUpsell'])->name('appointments.upsells.destroy');
    });
    Route::middleware('module:calendar,edit')->group(function () {
        Route::patch('/appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule'])->name('appointments.reschedule');
        Route::post('/staff-blocks', [StaffBlockController::class, 'store'])->name('staff-blocks.store');
        Route::delete('/staff-blocks/{staffBlock}', [StaffBlockController::class, 'destroy'])->name('staff-blocks.destroy');
    });

    // ---- Finance & Blind End-of-Day (EOD) Close ----
    // Controller allows `finance` viewers AND branch-scoped `Salon Manager` (blind close only when finance = none).
    Route::get('/revenue', [FinanceController::class, 'index'])->name('appointments.revenue.index');
    Route::post('/finance/eod-close', [DailyBranchCloseController::class, 'store'])->name('finance.eod-close.store');
    Route::get('/finance/eod-close/{dailyBranchClose}/z-report', [DailyBranchCloseController::class, 'zReport'])
        ->whereNumber('dailyBranchClose')
        ->name('finance.eod-close.z-report');
    Route::middleware('role:admin')->group(function () {
        Route::post('/finance/eod-close/{dailyBranchClose}/verify', [DailyBranchCloseController::class, 'verify'])
            ->whereNumber('dailyBranchClose')
            ->name('finance.eod-close.verify');
        Route::post('/finance/eod-close/{dailyBranchClose}/unlock', [DailyBranchCloseController::class, 'unlock'])
            ->whereNumber('dailyBranchClose')
            ->name('finance.eod-close.unlock');
    });
    Route::middleware('module:finance,edit')->group(function () {
        Route::get('/appointments/{appointment}/payment', [AppointmentController::class, 'payment'])->name('appointments.payment');
        Route::get('/appointments/{appointment}/payment', [AppointmentController::class, 'payment'])->name('appointments.revenue.payment');
        Route::post('/appointments/{appointment}/payment', [AppointmentController::class, 'storePayment'])->name('appointments.revenue.storePayment');
        Route::post('/expenses', [FinanceController::class, 'storeExpense'])->name('expenses.store');
        Route::delete('/expenses/{expense}', [FinanceController::class, 'destroyExpense'])->name('expenses.destroy');
        Route::get('/sales/new', [SaleController::class, 'create'])->name('sales.create');
        Route::post('/sales', [SaleController::class, 'store'])->name('sales.store');
    });

    // ---- Staff Management (team members + scheduled shifts + ops & action tracker) ----
    Route::middleware('module:staff_management')->group(function () {
        Route::get('/staffs', [StaffController::class, 'index'])->name('staffs.index');
        Route::get('/scheduled-shifts', [ShiftController::class, 'index'])->name('shifts.index');
        Route::get('/staff/ops-tracker', [OpsActionTrackerController::class, 'index'])->name('staff.ops-tracker.index');

        Route::middleware('throttle:60,1')->group(function () {
            Route::match(['post', 'patch', 'put'], '/staff/ops-tracker/{opsActionItem}/toggle', [OpsActionTrackerController::class, 'toggle'])->name('staff.ops-tracker.toggle');
            Route::match(['post', 'patch', 'put'], '/staff/ops-tracker/{opsActionItem}/complete', [OpsActionTrackerController::class, 'complete'])->name('staff.ops-tracker.complete');
            Route::match(['post', 'patch', 'put'], '/staff/ops-tracker/{opsActionItem}/reopen', [OpsActionTrackerController::class, 'reopen'])->name('staff.ops-tracker.reopen');
        });
    });
    Route::middleware('module:staff_management,edit')->group(function () {
        Route::middleware('throttle:60,1')->group(function () {
            Route::post('/staff/ops-tracker', [OpsActionTrackerController::class, 'store'])->name('staff.ops-tracker.store');
            Route::match(['put', 'patch', 'post'], '/staff/ops-tracker/{opsActionItem}', [OpsActionTrackerController::class, 'update'])->name('staff.ops-tracker.update');
            Route::match(['post', 'patch', 'put'], '/staff/ops-tracker/{opsActionItem}/approve-owner', [OpsActionTrackerController::class, 'approveOwner'])->name('staff.ops-tracker.approve-owner');
            Route::delete('/staff/ops-tracker/{opsActionItem}', [OpsActionTrackerController::class, 'destroy'])->name('staff.ops-tracker.destroy');
        });

        Route::post('/staffs', [StaffController::class, 'store'])->name('staffs.store');
        Route::put('/staffs/{staff}', [StaffController::class, 'update'])->name('staffs.update');
        Route::put('/staffs/{staff}/wages', [StaffController::class, 'updateWages'])->name('staffs.wages.update');
        Route::put('/staffs/{staff}/workspace', [StaffController::class, 'updateWorkspace'])->name('staffs.workspace.update');
        Route::delete('/staffs/{staff}', [StaffController::class, 'destroy'])->name('staffs.destroy');
        Route::post('/staff-payroll/post-to-finance', [StaffController::class, 'postPayrollToFinance'])->middleware('module:finance,edit')->name('staff.payroll.post-to-finance');

        // ---- Admin-Only Staff Portal Access, Private Documents & Leave Approval Controls ----
        Route::middleware('role:admin')->group(function () {
            Route::post('/staffs/{staff}/portal-access', [StaffController::class, 'createPortalLogin'])->name('staffs.portal-access.store');
            Route::patch('/staffs/{staff}/portal-access/toggle', [StaffController::class, 'togglePortalAccess'])->name('staffs.portal-access.toggle');
            Route::patch('/staffs/{staff}/portal-access/reset-password', [StaffController::class, 'resetPortalPassword'])->name('staffs.portal-access.reset-password');

            Route::get('/staffs/{staff}/documents', [StaffDocumentController::class, 'index'])->whereNumber('staff')->name('staff-documents.index');
            Route::post('/staffs/{staff}/documents', [StaffDocumentController::class, 'store'])->whereNumber('staff')->name('staff-documents.store');
            Route::post('/staff-documents/{document}/verify', [StaffDocumentController::class, 'verify'])->whereNumber('document')->name('staff-documents.verify');
            Route::delete('/staff-documents/{document}', [StaffDocumentController::class, 'destroy'])->whereNumber('document')->name('staff-documents.destroy');

            Route::get('/staff-leaves/{leave}/conflicts', [StaffLeaveController::class, 'conflicts'])->whereNumber('leave')->name('staff-leaves.conflicts');
            Route::post('/staff-leaves/manual', [StaffLeaveController::class, 'storeAdminManual'])->name('staff-leaves.manual.store');
            Route::patch('/staff-leaves/{leave}/review', [StaffLeaveController::class, 'review'])->whereNumber('leave')->name('staff-leaves.review');

            // Admin-only attendance override & reset controls (anti-tamper lock enforcement)
            Route::patch('/staff-attendance/{attendance}/admin-override', [StaffAttendanceController::class, 'adminOverride'])->whereNumber('attendance')->name('staff-attendance.admin-override');
            Route::delete('/staff-attendance/{attendance}/reset', [StaffAttendanceController::class, 'adminReset'])->whereNumber('attendance')->name('staff-attendance.admin-reset');
        });

        // ---- Attendance Log & Tamper-Proof Salon Check-In Terminal ----
        Route::get('/staff-attendance/absent-preview', [StaffAttendanceController::class, 'absentPreview'])->name('staff-attendance.absent-preview');
        Route::post('/staff-attendance', [StaffAttendanceController::class, 'store'])->name('staff-attendance.store');
        Route::post('/staff-attendance/check-in', [StaffAttendanceController::class, 'checkIn'])->name('staff-attendance.check-in');
        Route::post('/staff-attendance/check-out', [StaffAttendanceController::class, 'checkOut'])->name('staff-attendance.check-out');

        // ---- Native Staff Contracts Engine (Admin Only) ----
        Route::post('/staff-contracts', [StaffContractController::class, 'store'])->name('staff-contracts.store');
        Route::post('/staff-contract-categories', [StaffContractController::class, 'storeCategory'])->name('staff-contracts.categories.store');
        Route::patch('/staff-contracts/{contract}/status', [StaffContractController::class, 'updateStatus'])->name('staff-contracts.update-status');
        Route::post('/staff-contracts/{contract}/regenerate-token', [StaffContractController::class, 'regenerateToken'])->name('staff-contracts.regenerate-token');
        Route::delete('/staff-contracts/{contract}', [StaffContractController::class, 'destroy'])->name('staff-contracts.destroy');
        Route::match(['patch', 'post', 'put'], '/staffs/{staff}/contract-pin', [StaffContractController::class, 'updatePin'])->name('staff-contracts.update-pin');
        Route::match(['patch', 'post', 'put'], '/users/{user}/contract-pin', [StaffContractController::class, 'updateUserPin'])->name('staff-contracts.update-user-pin');
        Route::match(['patch', 'post', 'put'], '/staff-contracts/member-pin', [StaffContractController::class, 'updateMemberPin'])->name('staff-contracts.update-member-pin');
        Route::post('/scheduled-shifts/{staff}/pattern', [ShiftController::class, 'savePattern'])->name('shifts.pattern.store');
        Route::post('/scheduled-shifts/{staff}/time-off', [ShiftController::class, 'storeTimeOff'])->name('shifts.timeoff.store');
        Route::delete('/scheduled-shifts/time-off/{timeOff}', [ShiftController::class, 'destroyTimeOff'])->name('shifts.timeoff.destroy');

        Route::post('/staff-overtime', [StaffOvertimeController::class, 'store'])->name('staff-overtime.store');
        Route::put('/staff-overtime/{staffOvertimeEntry}', [StaffOvertimeController::class, 'update'])->name('staff-overtime.update');
        Route::delete('/staff-overtime/{staffOvertimeEntry}', [StaffOvertimeController::class, 'destroy'])->name('staff-overtime.destroy');

        Route::post('/staff-complaints', [StaffComplaintController::class, 'store'])->name('staff-complaints.store');
        Route::put('/staff-complaints/{staffComplaint}', [StaffComplaintController::class, 'update'])->name('staff-complaints.update');
        Route::delete('/staff-complaints/{staffComplaint}', [StaffComplaintController::class, 'destroy'])->name('staff-complaints.destroy');
        Route::middleware('role:admin')->group(function () {
            Route::post('/staff-complaints/{staffComplaint}/resolve', [StaffComplaintController::class, 'resolve'])->name('staff-complaints.resolve');
            Route::post('/complaints/{staffComplaint}/resolve', [StaffComplaintController::class, 'resolve'])->name('complaints.resolve');
            Route::post('/staff-complaints/{staffComplaint}/generate-notice', [StaffComplaintController::class, 'generateNotice'])->name('staff-complaints.generate-notice');
            Route::post('/staff-complaints/{staffComplaint}/draft-notice-ai', [StaffComplaintController::class, 'draftNoticeAi'])->middleware('throttle:20,1')->name('staff-complaints.draft-notice-ai');
        });

        Route::post('/staff-deductions', [StaffDeductionController::class, 'store'])->name('staff-deductions.store');
        Route::match(['put', 'patch'], '/staff-deductions/{staffDeduction}', [StaffDeductionController::class, 'update'])->name('staff-deductions.update');
        Route::delete('/staff-deductions/{staffDeduction}', [StaffDeductionController::class, 'destroy'])->name('staff-deductions.destroy');

        Route::match(['post', 'put', 'patch'], '/staff-notices/{staffNotice}/acknowledge', [StaffNoticeController::class, 'acknowledge'])->name('staff-notices.acknowledge');
        Route::put('/staff-notices/{staffNotice}', [StaffNoticeController::class, 'update'])->name('staff-notices.update');
        Route::delete('/staff-notices/{staffNotice}', [StaffNoticeController::class, 'destroy'])->name('staff-notices.destroy');
    });

    // ---- Services ----
    Route::middleware('module:services')->group(function () {
        Route::get('/services', [ServiceController::class, 'index'])->name('services.index');
        Route::get('/combos', [ComboController::class, 'index'])->name('combos.index');
        Route::get('/service-freebie-packages', [ServiceFreebiePackageController::class, 'index'])->name('service-freebies.index');
    });
    Route::patch('/services/{service}/steps', [ServiceController::class, 'updateSteps'])->name('services.steps.update');
    Route::middleware('module:services,edit')->group(function () {
        Route::post('/services/bulk-category', [ServiceController::class, 'bulkUpdateCategory'])->name('services.bulk-category');
        Route::post('/services', [ServiceController::class, 'store'])->name('services.store');
        Route::put('/services/{service}', [ServiceController::class, 'update'])->name('services.update');
        Route::delete('/services/{service}', [ServiceController::class, 'destroy'])->name('services.destroy');
        Route::post('/service-categories', [ServiceCategoryController::class, 'store'])->name('service-categories.store');
        Route::delete('/service-categories/{serviceCategory}', [ServiceCategoryController::class, 'destroy'])->name('service-categories.destroy');

        Route::post('/combos', [ComboController::class, 'store'])->name('combos.store');
        Route::put('/combos/{combo}', [ComboController::class, 'update'])->name('combos.update');
        Route::delete('/combos/{combo}', [ComboController::class, 'destroy'])->name('combos.destroy');

        Route::post('/service-freebie-packages', [ServiceFreebiePackageController::class, 'store'])->name('service-freebies.store');
        Route::match(['put', 'patch'], '/service-freebie-packages/{serviceFreebiePackage}', [ServiceFreebiePackageController::class, 'update'])
            ->whereNumber('serviceFreebiePackage')
            ->name('service-freebies.update');
        Route::delete('/service-freebie-packages/{serviceFreebiePackage}', [ServiceFreebiePackageController::class, 'destroy'])
            ->whereNumber('serviceFreebiePackage')
            ->name('service-freebies.destroy');

        Route::post('/monthly-offers', [MonthlyOfferController::class, 'store'])->name('offers.store');
        Route::match(['put', 'patch'], '/monthly-offers/{monthlyOffer}', [MonthlyOfferController::class, 'update'])
            ->whereNumber('monthlyOffer')
            ->name('offers.update');
        Route::patch('/monthly-offers/{monthlyOffer}/toggle', [MonthlyOfferController::class, 'toggle'])
            ->whereNumber('monthlyOffer')
            ->name('offers.toggle');
        Route::patch('/monthly-offers/{monthlyOffer}/category', [MonthlyOfferController::class, 'moveCategory'])
            ->whereNumber('monthlyOffer')
            ->name('offers.move-category');
        Route::delete('/monthly-offers/{monthlyOffer}', [MonthlyOfferController::class, 'destroy'])
            ->middleware('role:admin')
            ->whereNumber('monthlyOffer')
            ->name('offers.destroy');
    });

    // ---- Stock Module (Saturday–Friday Weekly Audit Cycle) ----
    Route::prefix('stock')->name('stock.')->group(function () {
        Route::middleware('module:stock')->group(function () {
            Route::get('/', [StockController::class, 'index'])->name('index');
        });
        Route::middleware('module:stock,edit')->group(function () {
            Route::post('/movements', [StockController::class, 'storeMovement'])->name('movements.store');
            Route::post('/transfer', [StockController::class, 'transfer'])->name('transfer');
            Route::patch('/weeks/{stockWeek}/entries/{stockWeekEntry}', [StockController::class, 'updateEntry'])
                ->whereNumber(['stockWeek', 'stockWeekEntry'])
                ->name('weeks.entries.update');
            Route::post('/weeks/{stockWeek}/save-counts', [StockController::class, 'saveCounts'])
                ->whereNumber('stockWeek')
                ->name('weeks.save-counts');
            Route::post('/weeks/{stockWeek}/submit', [StockController::class, 'submit'])
                ->whereNumber('stockWeek')
                ->name('weeks.submit');
        });
        Route::middleware('role:admin')->group(function () {
            Route::post('/weeks/{stockWeek}/approve', [StockController::class, 'approve'])
                ->whereNumber('stockWeek')
                ->name('weeks.approve');
            Route::post('/weeks/{stockWeek}/request-revision', [StockController::class, 'requestRevision'])
                ->whereNumber('stockWeek')
                ->name('weeks.request-revision');
            Route::post('/weeks/{stockWeek}/unlock', [StockController::class, 'unlock'])
                ->whereNumber('stockWeek')
                ->name('weeks.unlock');

            Route::post('/items', [StockController::class, 'storeItem'])->name('items.store');
            Route::match(['put', 'patch'], '/items/{stockItem}', [StockController::class, 'updateItem'])
                ->whereNumber('stockItem')
                ->name('items.update');
            Route::delete('/items/{stockItem}', [StockController::class, 'destroyItem'])
                ->whereNumber('stockItem')
                ->name('items.destroy');
        });
    });

    // ---- Products ----
    Route::middleware('module:products')->group(function () {
        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::get('/products/rd-sourcing', [ProductRdController::class, 'index'])->name('products.rd.index');
        Route::get('/products/rd-sourcing/items/{item}/regional/{market}/designs/{type}', [ProductRdController::class, 'showPackagingDesign'])
            ->whereIn('market', ['qatar', 'pakistan'])
            ->whereIn('type', ['sticker', 'thank_you_card'])
            ->name('products.rd.items.designs.show');
        Route::get('/products/rd-sourcing/items/{item}/regional/{market}/sticker-design', [ProductRdController::class, 'showStickerDesign'])
            ->whereIn('market', ['qatar', 'pakistan'])
            ->name('products.rd.items.sticker-design.show');
        Route::get('/products/rd-sourcing/orders/{order}/receipt', [ProductRdController::class, 'showOrderReceipt'])
            ->name('products.rd.orders.receipt.show');
    });
    Route::middleware('module:products,edit')->group(function () {
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::delete('/products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');

        Route::post('/products/rd-sourcing/items', [ProductRdController::class, 'storeItem'])->name('products.rd.items.store');
        Route::match(['put', 'patch'], '/products/rd-sourcing/items/{item}', [ProductRdController::class, 'updateItem'])->name('products.rd.items.update');
        Route::delete('/products/rd-sourcing/items/{item}/regional/{market}', [ProductRdController::class, 'destroyRegionalRow'])->name('products.rd.items.regional.destroy');
        Route::post('/products/rd-sourcing/items/{item}/regional/{market}/designs/{type}', [ProductRdController::class, 'uploadPackagingDesign'])
            ->whereIn('market', ['qatar', 'pakistan'])
            ->whereIn('type', ['sticker', 'thank_you_card'])
            ->name('products.rd.items.designs.upload');
        Route::delete('/products/rd-sourcing/items/{item}/regional/{market}/designs/{type}', [ProductRdController::class, 'destroyPackagingDesign'])
            ->whereIn('market', ['qatar', 'pakistan'])
            ->whereIn('type', ['sticker', 'thank_you_card'])
            ->name('products.rd.items.designs.destroy');
        Route::post('/products/rd-sourcing/items/{item}/regional/{market}/sticker-design', [ProductRdController::class, 'uploadStickerDesign'])
            ->whereIn('market', ['qatar', 'pakistan'])
            ->name('products.rd.items.sticker-design.upload');
        Route::delete('/products/rd-sourcing/items/{item}/regional/{market}/sticker-design', [ProductRdController::class, 'destroyStickerDesign'])
            ->whereIn('market', ['qatar', 'pakistan'])
            ->name('products.rd.items.sticker-design.destroy');
        Route::delete('/products/rd-sourcing/items/{item}', [ProductRdController::class, 'destroyItem'])->name('products.rd.items.destroy');
        Route::patch('/products/rd-sourcing/items/{item}/packaging-status', [ProductRdController::class, 'cyclePackagingStatus'])->name('products.rd.items.packaging-status');
        Route::match(['put', 'patch'], '/products/rd-sourcing/items/{item}/battlecard', [ProductRdController::class, 'saveBattlecard'])->name('products.rd.items.battlecard');
        Route::match(['put', 'patch'], '/products/rd-sourcing/samples/{sample}', [ProductRdController::class, 'updateSample'])->name('products.rd.samples.update');
        Route::delete('/products/rd-sourcing/samples/{sample}', [ProductRdController::class, 'destroySample'])->name('products.rd.samples.destroy');
        Route::post('/products/rd-sourcing/suppliers', [ProductRdController::class, 'storeSupplier'])->name('products.rd.suppliers.store');
        Route::match(['put', 'patch'], '/products/rd-sourcing/suppliers/{supplier}', [ProductRdController::class, 'updateSupplier'])->name('products.rd.suppliers.update');
        Route::delete('/products/rd-sourcing/suppliers/{supplier}', [ProductRdController::class, 'destroySupplier'])->name('products.rd.suppliers.destroy');

        Route::post('/products/rd-sourcing/orders', [ProductRdController::class, 'storeOrder'])->name('products.rd.orders.store');
        Route::match(['put', 'patch'], '/products/rd-sourcing/orders/{order}', [ProductRdController::class, 'updateOrder'])->name('products.rd.orders.update');
        Route::delete('/products/rd-sourcing/orders/{order}', [ProductRdController::class, 'destroyOrder'])->name('products.rd.orders.destroy');
        Route::post('/products/rd-sourcing/orders/{order}/receipt', [ProductRdController::class, 'uploadOrderReceipt'])->name('products.rd.orders.receipt.upload');
        Route::delete('/products/rd-sourcing/orders/{order}/receipt', [ProductRdController::class, 'destroyOrderReceipt'])->name('products.rd.orders.receipt.destroy');
    });

    // ---- Clients ----
    Route::match(['patch', 'post', 'put'], '/enhanced-calendar/clients/{customer}/update-name', [CustomerController::class, 'quickRename'])->name('enhanced-calendar.clients.update-name');
    Route::match(['patch', 'post', 'put'], '/clients/{customer}/quick-rename', [CustomerController::class, 'quickRename'])->name('clients.quick-rename');
    Route::match(['patch', 'post', 'put'], '/customers/{customer}/quick-rename', [CustomerController::class, 'quickRename'])->name('customers.quick-rename');

    Route::post('/customers/sync-retention-leads', [CustomerController::class, 'syncRetentionToLeads'])->middleware('throttle:20,1')->name('customers.sync-retention-leads');

    Route::middleware('module:clients|bookings|calendar')->group(function () {
        Route::get('/customers/{customer}/freebie-credits', [CustomerController::class, 'freebieCredits'])
            ->whereNumber('customer')
            ->name('customers.freebieCredits');
    });

    // Admin-only chunked CSV Client Importer (registered before /customers/{customer} wildcard)
    Route::middleware(['role:admin,owner,super_admin'])
        ->prefix('customers/import')
        ->name('customers.import.')
        ->group(function () {
            Route::get('/', [CustomerImportController::class, 'index'])->name('index');
            Route::post('/dry-run', [CustomerImportController::class, 'dryRun'])->name('dry-run');
            Route::post('/normalize', [CustomerImportController::class, 'normalizeExisting'])->name('normalize');
            Route::post('/chunk', [CustomerImportController::class, 'processChunk'])->name('chunk');
            Route::delete('/cancel', [CustomerImportController::class, 'cancel'])->name('cancel');
        });

    // Admin-only Outbound Outreach CSV Export (registered before /customers/{customer} wildcard)
    Route::middleware(['role:admin,owner,super_admin'])
        ->get('/customers/export-outreach-csv', [CustomerController::class, 'exportOutreachCsv'])
        ->name('customers.export-outreach-csv');

    Route::middleware('module:clients')->group(function () {
        Route::get('/customers-lookup', [CustomerController::class, 'lookup'])->name('customers.lookup');
        Route::get('/customers-search', [CustomerController::class, 'search'])->name('customers.search');
        Route::post('/customers/{customer}/ai-retention-script', [AiScriptController::class, 'generateForMaintenance'])->middleware('throttle:20,1')->name('customers.ai-retention-script');
        Route::get('/customers/{customer}/pending-packages', [CustomerController::class, 'pendingPackages'])->name('customers.pendingPackages');
        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('/clients', [CustomerController::class, 'index'])->name('clients.index');
        Route::get('/customers/beauty-planning', [CustomerController::class, 'beautyPlanning'])->name('customers.beauty-planning');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
    });
    Route::middleware('module:clients,edit')->group(function () {
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::put('/customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])->name('customers.destroy');
        Route::patch('/customers/{customer}/notes', [CustomerController::class, 'updateNotes'])->name('customers.notes.update');
        Route::patch('/customers/{customer}/allergies', [CustomerController::class, 'updateAllergies'])->name('customers.allergies.update');
        Route::post('/customers/{customer}/redeem', [CustomerController::class, 'redeemPoints'])->name('customers.loyalty.redeem');
        Route::post('/customers/{customer}/outreach-logs', [CustomerController::class, 'storeOutreachLog'])->name('customers.outreach-logs.store');
        Route::patch('/customers/{customer}/dnd', [CustomerController::class, 'toggleDnd'])->name('customers.dnd.toggle');
        Route::post('/customers/{customer}/promote-to-lead', [CustomerController::class, 'promoteToLead'])->name('customers.promote-to-lead');
    });
    Route::middleware(['role:admin,owner,super_admin'])
        ->patch('/customers/{customer}/packages/{clientPackage}', [CustomerController::class, 'updateClientPackage'])
        ->name('customers.packages.update');

    // ---- Roles & Access (Unified Admin Access Hub + Staff Portal Preview) ----
    Route::middleware('role:admin')->group(function () {
        Route::resource('users', UserController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::patch('/users/{user}/toggle-active', [UserController::class, 'toggleActive'])->name('users.toggle-active');
        Route::patch('/users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');
        Route::patch('/users/{user}/link-staff', [UserController::class, 'linkStaff'])->name('users.link-staff');
        Route::post('/users/{user}/create-staff-profile', [UserController::class, 'createStaffProfile'])->name('users.create-staff-profile');
        Route::get('/staff-portal-preview/{staff}', [StaffPortalController::class, 'adminPreview'])
            ->whereNumber('staff')
            ->name('portal.admin-preview');
        Route::get('/staff-portal-preview/user/{user}', [StaffPortalController::class, 'adminPreviewByUser'])
            ->whereNumber('user')
            ->name('portal.admin-preview-user');
        Route::get('/staff-portal-preview/{staff}/production-breakdown', [StaffPortalController::class, 'adminPreviewProductionBreakdown'])
            ->whereNumber('staff')
            ->name('portal.admin-preview.production-breakdown');

        // ---- AI Chief of Staff (@Laleen_bot) Admin Settings ----
        Route::prefix('admin/ai-ea')->name('admin.ai-ea.')->group(function () {
            Route::get('/', [AiEaAdminController::class, 'index'])->name('index');
            Route::put('/config', [AiEaAdminController::class, 'updateConfig'])->name('config.update');
            Route::post('/mappings', [AiEaAdminController::class, 'storeStaffMapping'])->name('mappings.store');
            Route::put('/mappings/{mapping}', [AiEaAdminController::class, 'updateStaffMapping'])->whereNumber('mapping')->name('mappings.update');
            Route::delete('/mappings/{mapping}', [AiEaAdminController::class, 'destroyStaffMapping'])->whereNumber('mapping')->name('mappings.destroy');
            Route::post('/mappings/seed-defaults', [AiEaAdminController::class, 'seedDefaultRoster'])->name('mappings.seed-defaults');
            Route::post('/test-brief', [AiEaAdminController::class, 'sendTestBrief'])->name('test-brief');
            Route::post('/set-webhook', [AiEaAdminController::class, 'registerWebhook'])->name('set-webhook');
        });
    });

    // ---- Standalone Operations Module ----
    Route::middleware('module:operations')->group(function () {
        Route::get('/operations', [KpiHubController::class, 'operations'])->name('operations.index');
    });

    // ---- Direct Marketing Hub, Ads Hub & Content Workspace URL Aliases ----
    Route::middleware('module:operations|kpis')->get('/marketing', [KpiHubController::class, 'marketing']);
    Route::middleware(['module:operations|kpis', 'deny-social-media'])->get('/marketing/ads', [KpiHubController::class, 'marketingAds'])->name('marketing.ads.index');
    Route::prefix('marketing/content')->group(function () {
        Route::get('/', [SocialMediaKpiController::class, 'index'])->name('marketing.content.index');
        Route::get('/graphic-posts', [SocialMediaKpiController::class, 'contentExecution'])->name('marketing.content.graphic-posts');
        Route::get('/asset-management', [SocialMediaKpiController::class, 'assetManagement']);
        Route::get('/dm-management', [SocialMediaKpiController::class, 'dmManagement']);
        Route::get('/influencers', [SocialMediaKpiController::class, 'influencers']);
        Route::get('/influencers/create', [SocialMediaKpiController::class, 'createInfluencer']);
        Route::get('/influencers/{collab}', [SocialMediaKpiController::class, 'showInfluencer'])->whereNumber('collab');
        Route::get('/influencers/{collab}/edit', [SocialMediaKpiController::class, 'editInfluencer'])->whereNumber('collab');
        Route::get('/inbound-queries', [SocialMediaKpiController::class, 'inboundQueries']);
        Route::get('/content-calendar', [ContentCalendarController::class, 'index']);
    });
    Route::prefix('marketing/social-media-management')->group(function () {
        Route::get('/', [SocialMediaKpiController::class, 'socialMediaManagement'])->name('marketing.social-media-management.index');
        Route::get('/influencers', [SocialMediaKpiController::class, 'influencers']);
        Route::get('/influencers/create', [SocialMediaKpiController::class, 'createInfluencer']);
        Route::get('/influencers/{collab}', [SocialMediaKpiController::class, 'showInfluencer'])->whereNumber('collab');
        Route::get('/influencers/{collab}/edit', [SocialMediaKpiController::class, 'editInfluencer'])->whereNumber('collab');
        Route::get('/dm-management', [SocialMediaKpiController::class, 'dmManagement']);
        Route::get('/inbound-queries', [SocialMediaKpiController::class, 'inboundQueries']);
    });
    Route::prefix('marketing/social-media-kpis')->group(function () {
        Route::get('/', [SocialMediaKpiController::class, 'index']);
        Route::get('/asset-management', [SocialMediaKpiController::class, 'assetManagement']);
        Route::get('/content-execution', [SocialMediaKpiController::class, 'contentExecution']);
        Route::get('/graphic-posts', [SocialMediaKpiController::class, 'contentExecution']);
        Route::get('/dm-management', [SocialMediaKpiController::class, 'dmManagement']);
        Route::get('/influencers', [SocialMediaKpiController::class, 'influencers']);
        Route::get('/inbound-queries', [SocialMediaKpiController::class, 'inboundQueries']);
        Route::get('/content-calendar', [ContentCalendarController::class, 'index']);
    });

    // ---- KPIs & Operational Sub-Views ----
    // NOTE: each subresource's literal 'create' path is registered before its
    // '{report}' wildcard (show), same reasoning as the Leads section above.
    Route::prefix('kpis')->name('kpi.')->group(function () {
        Route::middleware('module:kpis')->get('/', [KpiHubController::class, 'index'])->name('hub');
        Route::middleware('module:operations')->get('/operations', fn () => redirect()->route('operations.index'))->name('operations');
        Route::middleware(['module:kpis,edit', 'role:admin,owner,super_admin'])->post('/late-replies', [KpiHubController::class, 'updateLateReplies'])->name('late-replies.update');
        Route::middleware(['module:kpis,edit', 'role:admin,owner,super_admin'])->delete('/late-replies/{lateReplyLog}', [KpiHubController::class, 'destroyLateReply'])->name('late-replies.destroy');
        Route::middleware('module:kpis')->get('/late-replies/{lateReplyLog}/screenshot', [KpiHubController::class, 'lateReplyScreenshot'])->name('late-replies.screenshot');
        Route::middleware('module:operations|kpis')->get('/marketing', [KpiHubController::class, 'marketing'])->name('marketing.index');
        Route::get('/social-media-management', [SocialMediaKpiController::class, 'socialMediaManagement'])->name('social-media-management.index');

        Route::prefix('social-media-kpis')->name('social-media.')->group(function () {
            Route::get('/', [SocialMediaKpiController::class, 'index'])->name('index');
            Route::get('/asset-management', [SocialMediaKpiController::class, 'assetManagement'])->name('asset-management');
            Route::get('/content-execution', [SocialMediaKpiController::class, 'contentExecution'])->name('content-execution');
            Route::get('/graphic-posts', [SocialMediaKpiController::class, 'contentExecution'])->name('graphic-posts');
            Route::get('/dm-management', [SocialMediaKpiController::class, 'dmManagement'])->name('dm-management');
            Route::get('/influencers', [SocialMediaKpiController::class, 'influencers'])->name('influencers');
            Route::get('/influencers/create', [SocialMediaKpiController::class, 'createInfluencer'])->name('influencers.create');
            Route::get('/influencers/{collab}', [SocialMediaKpiController::class, 'showInfluencer'])->whereNumber('collab')->name('influencers.show');
            Route::get('/influencers/{collab}/edit', [SocialMediaKpiController::class, 'editInfluencer'])->whereNumber('collab')->name('influencers.edit');
            Route::get('/inbound-queries', [SocialMediaKpiController::class, 'inboundQueries'])->name('inbound-queries');
            Route::get('/content-calendar', [ContentCalendarController::class, 'index'])->name('content-calendar');

            Route::post('/settings', [SocialMediaKpiController::class, 'saveSettings'])->name('settings.save');
            Route::post('/drive-audits', [SocialMediaKpiController::class, 'storeDriveAudit'])->name('drive-audits.store');
            Route::delete('/drive-audits/{audit}', [SocialMediaKpiController::class, 'destroyDriveAudit'])->name('drive-audits.destroy');
            Route::post('/content-logs', [SocialMediaKpiController::class, 'storeContentLog'])->name('content-logs.store');
            Route::match(['put', 'patch'], '/content-logs/{log}', [SocialMediaKpiController::class, 'updateContentLog'])->name('content-logs.update');
            Route::delete('/content-logs/{log}', [SocialMediaKpiController::class, 'destroyContentLog'])->name('content-logs.destroy');
            Route::post('/graphic-posts', [SocialMediaKpiController::class, 'storeGraphicRequest'])->name('graphic-posts.store');
            Route::patch('/graphic-posts/{graphicRequest}', [SocialMediaKpiController::class, 'updateGraphicRequest'])->name('graphic-posts.update');
            Route::post('/graphic-posts/{graphicRequest}/complete', [SocialMediaKpiController::class, 'completeGraphicRequest'])->name('graphic-posts.complete');
            Route::post('/graphic-posts/{graphicRequest}/revision', [SocialMediaKpiController::class, 'requestGraphicRevision'])->name('graphic-posts.revision');
            Route::patch('/graphic-posts/{graphicRequest}/crm-upload', [SocialMediaKpiController::class, 'toggleGraphicCrmUpload'])->name('graphic-posts.crm-upload');
            Route::delete('/graphic-posts/{graphicRequest}', [SocialMediaKpiController::class, 'destroyGraphicRequest'])->name('graphic-posts.destroy');
            Route::get('/graphic-posts/{graphicRequest}/files/{index}', [SocialMediaKpiController::class, 'serveGraphicFile'])
                ->whereNumber('index')
                ->name('graphic-posts.file');
            Route::post('/dm-checks', [SocialMediaKpiController::class, 'storeDmSpotCheck'])->name('dm-checks.store');
            Route::delete('/dm-checks/{check}', [SocialMediaKpiController::class, 'destroyDmSpotCheck'])->name('dm-checks.destroy');
            Route::post('/influencers', [SocialMediaKpiController::class, 'storeInfluencer'])->name('influencers.store');
            Route::match(['put', 'patch'], '/influencers/{collab}', [SocialMediaKpiController::class, 'updateInfluencer'])->whereNumber('collab')->name('influencers.update');
            Route::patch('/influencers/{collab}/approve', [SocialMediaKpiController::class, 'toggleInfluencerApproval'])->whereNumber('collab')->name('influencers.approve');
            Route::post('/influencers/{collab}/decision', [SocialMediaKpiController::class, 'decideInfluencerApproval'])->whereNumber('collab')->name('influencers.decision');
            Route::delete('/influencers/{collab}', [SocialMediaKpiController::class, 'destroyInfluencer'])->whereNumber('collab')->name('influencers.destroy');
            Route::post('/inbound-queries', [SocialMediaKpiController::class, 'storeInboundQuery'])->name('inbound-queries.store');
            Route::delete('/inbound-queries/{query}', [SocialMediaKpiController::class, 'destroyInboundQuery'])->name('inbound-queries.destroy');
        });
        Route::middleware('module:operations|kpis')->get('/customer-service', [KpiHubController::class, 'customerService'])->name('customer-service.index');
        Route::middleware('module:operations|kpis')->get('/salon-staff', [KpiHubController::class, 'salonStaff'])->name('salon-staff.index');

        Route::middleware('deny-social-media')->group(function () {
            Route::middleware('module:operations|kpis')->get('/ads', [AdsConversionController::class, 'index'])->name('ads.index');
            Route::middleware('module:operations|kpis,edit')->post('/ads', [AdsConversionController::class, 'store'])->name('ads.store');
            Route::middleware('module:operations|kpis')->get('/ads/{report}', [AdsConversionController::class, 'show'])->name('ads.show');
            Route::middleware('module:operations|kpis,edit')->delete('/ads/{report}', [AdsConversionController::class, 'destroy'])->name('ads.destroy');

            Route::middleware('throttle:30,1')->post('/ad-metrics/upload-csv', [AdCampaignMetricsController::class, 'uploadCsv'])->name('ad-metrics.upload-csv');
            Route::middleware('throttle:30,1')->post('/ad-metrics/extract', [AdCampaignMetricsController::class, 'extractPreview'])->name('ad-metrics.extract');
            Route::post('/ad-metrics/confirm', [AdCampaignMetricsController::class, 'confirmImport'])->name('ad-metrics.confirm');
            Route::delete('/ad-metrics/{adCampaignMetric}', [AdCampaignMetricsController::class, 'destroy'])->name('ad-metrics.destroy');

            Route::middleware('module:operations|kpis')->get('/ads-plan', [MonthlyAdController::class, 'index'])->name('ads-plan.index');
            Route::middleware('module:operations|kpis,edit')->post('/ads-plan', [MonthlyAdController::class, 'store'])->name('ads-plan.store');
            Route::middleware('module:operations|kpis,edit')->match(['put', 'patch'], '/ads-plan/{monthlyAd}', [MonthlyAdController::class, 'update'])->name('ads-plan.update');
            Route::middleware('module:operations|kpis,edit')->patch('/ads-plan/{monthlyAd}/complete-planning', [MonthlyAdController::class, 'completePlanning'])->name('ads-plan.complete-planning');
            Route::middleware('module:operations|kpis,edit')->patch('/ads-plan/{monthlyAd}/complete-production', [MonthlyAdController::class, 'completeProduction'])->name('ads-plan.complete-production');
            Route::middleware('module:operations|kpis,edit')->patch('/ads-plan/{monthlyAd}/scale', [MonthlyAdController::class, 'scaleAd'])->name('ads-plan.scale');
            Route::middleware('module:operations|kpis,edit')->patch('/ads-plan/{monthlyAd}/kill', [MonthlyAdController::class, 'killAd'])->name('ads-plan.kill');
            Route::middleware('module:operations|kpis,edit')->delete('/ads-plan/{monthlyAd}', [MonthlyAdController::class, 'destroy'])->name('ads-plan.destroy');

            Route::middleware('module:operations|kpis')->get('/ad-leads/suggestions', [AdLeadEntryController::class, 'suggestions'])->name('ad-leads.suggestions');
            Route::middleware('module:operations|kpis|leads')->get('/ad-leads/categories', [AdLeadEntryController::class, 'categories'])->name('ad-leads.categories');
            Route::middleware('module:operations|kpis|leads,edit')->post('/ad-leads', [AdLeadEntryController::class, 'store'])->name('ad-leads.store');
            Route::middleware(['module:operations|kpis|leads', 'throttle:20,1'])->post('/ad-leads/ai-script', [AiScriptController::class, 'generate'])->name('ad-leads.ai-script.inline');
            Route::middleware(['module:operations|kpis|leads', 'throttle:20,1'])->post('/ad-leads/{adLeadEntry}/ai-script', [AiScriptController::class, 'generate'])->name('ad-leads.ai-script');
            Route::middleware('module:operations|kpis|leads,edit')->post('/ad-leads/{adLeadEntry}/send-to-followups', [AdLeadEntryController::class, 'sendToFollowUps'])->name('ad-leads.send-to-followups');
            Route::middleware('module:operations|kpis,edit')->put('/ad-leads/{adLeadEntry}', [AdLeadEntryController::class, 'update'])->name('ad-leads.update');
            Route::middleware('module:operations|kpis,edit')->delete('/ad-leads/{adLeadEntry}', [AdLeadEntryController::class, 'destroy'])->name('ad-leads.destroy');
        });

        Route::middleware('module:operations|kpis')->get('/agents', [AgentTargetController::class, 'index'])->name('agents.index');
        Route::middleware(['module:operations|kpis,edit', 'role:admin,owner,super_admin'])->post('/agents', [AgentTargetController::class, 'store'])->name('agents.store');
        Route::middleware('module:operations|kpis')->get('/agents/{report}', [AgentTargetController::class, 'show'])->name('agents.show');
        Route::middleware(['module:operations|kpis,edit', 'role:admin,owner,super_admin'])->delete('/agents/{report}', [AgentTargetController::class, 'destroy'])->name('agents.destroy');

        Route::middleware(['module:operations|kpis', 'role:admin,owner,super_admin,sales_coordinator,agent'])->post('/agent-shift-logs', [AgentShiftLogController::class, 'store'])->name('agent-shift-logs.store');
        Route::middleware(['module:operations|kpis', 'role:admin,owner,super_admin,sales_coordinator,agent'])->post('/agent-shift-logs/check-in', [AgentShiftLogController::class, 'checkIn'])->name('agent-shift-logs.check-in');
        Route::middleware(['module:operations|kpis', 'role:admin,owner,super_admin,sales_coordinator,agent'])->post('/agent-shift-logs/{agentShiftLog}/check-out', [AgentShiftLogController::class, 'checkOut'])->name('agent-shift-logs.check-out');
        Route::middleware(['module:operations|kpis', 'role:admin,owner,super_admin,sales_coordinator'])->put('/agent-shift-logs/{agentShiftLog}', [AgentShiftLogController::class, 'update'])->name('agent-shift-logs.update');
        Route::middleware(['module:operations|kpis', 'role:admin,owner,super_admin,sales_coordinator'])->delete('/agent-shift-logs/{agentShiftLog}', [AgentShiftLogController::class, 'destroy'])->name('agent-shift-logs.destroy');

        Route::middleware('module:operations|kpis')->get('/staff-sales', [StaffSalesController::class, 'index'])->name('staff-sales.index');

        Route::middleware('module:operations|kpis')->get('/chat-eval', [ChatEvaluationController::class, 'index'])->name('chat-eval.index');
        Route::middleware(['module:operations|kpis,edit', 'role:admin,owner,super_admin'])->get('/chat-eval/create', [ChatEvaluationController::class, 'create'])->name('chat-eval.create');
        Route::middleware(['module:operations|kpis,edit', 'role:admin,owner,super_admin'])->post('/chat-eval', [ChatEvaluationController::class, 'store'])->name('chat-eval.store');
        Route::middleware('module:operations|kpis')->get('/chat-eval/{report}/download', [ChatEvaluationController::class, 'download'])->name('chat-eval.download');
        Route::middleware('module:operations|kpis')->get('/chat-eval/{report}', [ChatEvaluationController::class, 'show'])->name('chat-eval.show');
        Route::middleware(['module:operations|kpis,edit', 'role:admin,owner,super_admin'])->get('/chat-eval/{report}/edit', [ChatEvaluationController::class, 'edit'])->name('chat-eval.edit');
        Route::middleware(['module:operations|kpis,edit', 'role:admin,owner,super_admin'])->put('/chat-eval/{report}', [ChatEvaluationController::class, 'update'])->name('chat-eval.update');
        Route::middleware(['module:operations|kpis,edit', 'role:admin,owner,super_admin'])->delete('/chat-eval/{report}', [ChatEvaluationController::class, 'destroy'])->name('chat-eval.destroy');

        Route::get('/content', [ContentKpiController::class, 'index'])->name('content.index');
        Route::middleware('module:operations|kpis,edit')->post('/content', [ContentKpiController::class, 'store'])->name('content.store');
        Route::middleware('module:operations|kpis')->get('/content/{report}', [ContentKpiController::class, 'show'])->name('content.show');
        Route::middleware('module:operations|kpis,edit')->delete('/content/{report}', [ContentKpiController::class, 'destroy'])->name('content.destroy');

        Route::middleware('module:operations|kpis,edit')->post('/content-entries', [ContentEntryController::class, 'store'])->name('content-entries.store');
        Route::middleware('module:operations|kpis,edit')->put('/content-entries/{contentEntry}', [ContentEntryController::class, 'update'])->name('content-entries.update');
        Route::middleware('module:operations|kpis,edit')->delete('/content-entries/{contentEntry}', [ContentEntryController::class, 'destroy'])->name('content-entries.destroy');

        Route::get('/content-calendar', [ContentCalendarController::class, 'index'])->name('content-calendar.index');
        Route::middleware('module:operations|kpis,edit')->post('/content-calendar', [ContentCalendarController::class, 'updateWeek'])->name('content-calendar.update');
        Route::middleware('module:operations|kpis,edit')->delete('/content-calendar', [ContentCalendarController::class, 'destroyWeek'])->name('content-calendar.destroy-week');
        Route::middleware('module:operations|kpis,edit')->post('/content-calendar/import-pdf', [ContentCalendarController::class, 'importPdf'])->name('content-calendar.import-pdf');
        Route::middleware('module:operations|kpis,edit')->post('/content-calendar/pdf/analyze', [ContentCalendarController::class, 'analyzePlanPdf'])->name('content-calendar.pdf.analyze');
        Route::middleware('module:operations|kpis,edit')->post('/content-calendar/pdf/import', [ContentCalendarController::class, 'applyPlanPdf'])->name('content-calendar.pdf.import');
        Route::middleware('module:operations|kpis,edit')->post('/content-calendar/monthly/stories', [ContentCalendarController::class, 'storeStorySlot'])->name('content-calendar.monthly.stories.store');
        Route::middleware('module:operations|kpis,edit')->patch('/content-calendar/monthly/stories/{slot}', [ContentCalendarController::class, 'updateStorySlot'])->whereNumber('slot')->name('content-calendar.monthly.stories.update');
        Route::middleware('module:operations|kpis,edit')->delete('/content-calendar/monthly/stories/{slot}', [ContentCalendarController::class, 'destroyStorySlot'])->whereNumber('slot')->name('content-calendar.monthly.stories.destroy');
        Route::middleware('module:operations|kpis,edit')->post('/content-calendar/monthly/reels', [ContentCalendarController::class, 'storeReelItem'])->name('content-calendar.monthly.reels.store');
        Route::middleware('module:operations|kpis,edit')->patch('/content-calendar/monthly/reels/{reel}', [ContentCalendarController::class, 'updateReelItem'])->whereNumber('reel')->name('content-calendar.monthly.reels.update');
        Route::middleware('module:operations|kpis,edit')->delete('/content-calendar/monthly/reels/{reel}', [ContentCalendarController::class, 'destroyReelItem'])->whereNumber('reel')->name('content-calendar.monthly.reels.destroy');
        Route::middleware(['role:admin', 'module:operations|kpis,edit'])->delete('/content-calendar/monthly/plan', [ContentCalendarController::class, 'destroyMonthlyPlan'])->name('content-calendar.monthly.plan.destroy');
        Route::get('/content-calendar/monthly/blueprint/{blueprint}/pdf', [ContentCalendarController::class, 'streamBlueprintPdf'])->whereNumber('blueprint')->name('content-calendar.monthly.blueprint.pdf');
        Route::get('/content-calendar/monthly/blueprint/{blueprint}/visual', [ContentCalendarController::class, 'streamBlueprintVisual'])->whereNumber('blueprint')->name('content-calendar.monthly.blueprint.visual');
        Route::middleware('module:operations|kpis,edit')->patch('/content-calendar/week-meta', [ContentCalendarController::class, 'updateWeekMeta'])->name('content-calendar.update-meta');
        Route::middleware('module:operations|kpis,edit')->patch('/content-calendar/daily-stories', [ContentCalendarController::class, 'updateDailyStories'])->name('content-calendar.daily-stories');
        Route::middleware('module:operations|kpis,edit')->post('/content-calendar/add-item', [ContentCalendarController::class, 'addDayItem'])->name('content-calendar.add-item');
        Route::middleware('module:operations|kpis,edit')->patch('/content-calendar/{plan}/inline', [ContentCalendarController::class, 'updateDayInline'])->whereNumber('plan')->name('content-calendar.inline-update');
        Route::middleware('module:operations|kpis,edit')->patch('/content-calendar/{plan}/toggle-status', [ContentCalendarController::class, 'toggleStatus'])->whereNumber('plan')->name('content-calendar.toggle-status');
        Route::middleware('module:operations|kpis,edit')->delete('/content-calendar/{plan}', [ContentCalendarController::class, 'destroyItem'])->whereNumber('plan')->name('content-calendar.destroy-item');

        Route::middleware('module:operations|kpis')->get('/evaluations', [StaffEvaluationController::class, 'index'])->name('evaluations.index');
        Route::middleware('module:operations|kpis,edit')->post('/evaluations', [StaffEvaluationController::class, 'store'])->name('evaluations.store');
        Route::middleware(['role:admin,owner,super_admin', 'module:operations|kpis,edit'])
            ->delete('/evaluations/{staffEvaluation}', [StaffEvaluationController::class, 'destroy'])
            ->name('evaluations.destroy');

        Route::middleware('module:operations|kpis')->get('/salon-staff/branch-evaluation', [BranchEvaluationController::class, 'index'])->name('branch-evaluation.index');
        Route::middleware(['role:admin,owner,super_admin', 'module:operations|kpis,edit'])->group(function () {
            Route::get('/salon-staff/branch-evaluation/create', [BranchEvaluationController::class, 'create'])->name('branch-evaluation.create');
            Route::post('/salon-staff/branch-evaluation', [BranchEvaluationController::class, 'store'])->name('branch-evaluation.store');
            Route::get('/salon-staff/branch-evaluation/{branchEvaluation}/edit', [BranchEvaluationController::class, 'edit'])->name('branch-evaluation.edit');
            Route::put('/salon-staff/branch-evaluation/{branchEvaluation}', [BranchEvaluationController::class, 'update'])->name('branch-evaluation.update');
            Route::delete('/salon-staff/branch-evaluation/{branchEvaluation}', [BranchEvaluationController::class, 'destroy'])->name('branch-evaluation.destroy');
        });
        Route::middleware('module:operations|kpis')->get('/salon-staff/branch-evaluation/{branchEvaluation}', [BranchEvaluationController::class, 'show'])->name('branch-evaluation.show');
    });

    // ---- Ecommerce ----
    Route::prefix('ecommerce')->name('ecommerce.')->group(function () {
        Route::middleware('module:ecommerce')->group(function () {
            Route::get('/', [EcommerceController::class, 'hub'])->name('index');
            Route::get('/dashboard', [EcommerceController::class, 'dashboard'])->name('dashboard');
            Route::get('/financials', [EcommerceController::class, 'financials'])->name('financials');
            Route::get('/marketing', [EcommerceController::class, 'marketing'])->name('marketing');
            Route::get('/marketing/ad-metrics', [AdCampaignMetricsController::class, 'ecommerceIndex'])->name('marketing.ad-metrics');
            Route::get('/marketing/ads-plan', [EcommerceMonthlyAdsController::class, 'index'])->name('marketing.ads-plan.index');
            Route::get('/marketing/content-calendar', [EcommerceContentCalendarController::class, 'index'])->name('marketing.content.index');

            // Financials & Inventory group
            Route::get('/partners', [EcommercePartnerController::class, 'index'])->name('partners.index');
            Route::get('/products', [EcommerceProductController::class, 'index'])->name('products.index');
            Route::get('/expenses', [EcommerceExpenseController::class, 'index'])->name('expenses.index');
            Route::get('/inventory', [EcommerceInventoryController::class, 'index'])->name('inventory.index');
            Route::get('/pricing', [EcommercePricingController::class, 'index'])->name('pricing.index');
            Route::get('/stock', [EcommerceStockController::class, 'index'])->name('stock.index');
            Route::get('/seo-agent/articles/{article}/image', [EcommerceSeoAgentController::class, 'viewArticleImage'])->name('seo-agent.articles.view-image');

            // Customers & Unified LTV Hub group (/ecommerce/hub/...)
            Route::prefix('hub')->group(function () {
                Route::get('/', fn () => redirect()->route('ecommerce.customers.index'))->name('hub.index');
                Route::get('/customers/suggestions', [EcommerceCustomerController::class, 'searchSuggestions'])->name('customers.suggestions');
                Route::get('/customers', [EcommerceCustomerController::class, 'index'])->name('customers.index');
                Route::get('/customers/{customer}', [EcommerceCustomerController::class, 'show'])->name('customers.show');
                Route::get('/sales/customer-search', [EcommerceSalesController::class, 'searchCustomer'])->name('sales.customer-search');
                Route::get('/sales', [EcommerceSalesController::class, 'index'])->name('sales.index');
                Route::get('/profit', [EcommerceNetProfitController::class, 'index'])->name('net-profit.index');
                Route::get('/profit/transactions', [EcommerceNetProfitController::class, 'transactions'])->name('profit.transactions');
                Route::get('/ai-agent', [EcommerceAiAgentController::class, 'index'])->name('ai-agent.index');
                Route::get('/seo-agent', [EcommerceSeoAgentController::class, 'index'])->name('seo-agent.index');
                Route::get('/seo-agent/articles/{article}/image', [EcommerceSeoAgentController::class, 'viewArticleImage'])->name('seo-agent.hub.articles.view-image');
                Route::get('/marketing', [EcommerceMarketingController::class, 'index'])->name('hub.marketing');
            });
        });
        Route::middleware('module:ecommerce,edit')->group(function () {
            Route::post('/partners', [EcommercePartnerController::class, 'storePartner'])->name('partners.store');
            Route::post('/partners/categories', [EcommercePartnerController::class, 'storeCategory'])->name('partners.categories.store');
            Route::delete('/partners/{partner}', [EcommercePartnerController::class, 'destroyPartner'])->name('partners.destroy');
            Route::post('/partners/{partner}/transactions', [EcommercePartnerController::class, 'storeTransaction'])->name('partners.transactions.store');
            Route::delete('/transactions/{transaction}', [EcommercePartnerController::class, 'destroyTransaction'])->name('transactions.destroy');

            Route::post('/products', [EcommerceProductController::class, 'store'])->name('products.store');
            Route::put('/products/{ecommerceProduct}', [EcommerceProductController::class, 'update'])->name('products.update');
            Route::delete('/products/{ecommerceProduct}', [EcommerceProductController::class, 'destroy'])->name('products.destroy');

            Route::post('/expenses', [EcommerceExpenseController::class, 'store'])->name('expenses.store');
            Route::delete('/expenses/{ecommerceExpense}', [EcommerceExpenseController::class, 'destroy'])->name('expenses.destroy');

            Route::delete('/raw-materials/{ecommerceRawMaterial}', [EcommerceInventoryController::class, 'destroyRawMaterial'])->name('raw-materials.destroy');

            Route::post('/production-runs', [EcommerceProductionController::class, 'store'])->name('production.store');

            Route::post('/pricing', [EcommercePricingController::class, 'store'])->name('pricing.store');
            Route::delete('/pricing/{pricingModel}', [EcommercePricingController::class, 'destroy'])->name('pricing.destroy');
            Route::post('/pricing/bundles', [EcommercePricingController::class, 'storeBundle'])->name('bundles.store');
            Route::delete('/pricing/bundles/{bundle}', [EcommercePricingController::class, 'destroyBundle'])->name('bundles.destroy');

            Route::post('/stock/transfer', [EcommerceStockController::class, 'transfer'])->name('stock.transfer');

            // Customers & Sales Hub write routes
            Route::prefix('hub')->group(function () {
                Route::post('/sales', [EcommerceSalesController::class, 'store'])->name('sales.store');
                Route::patch('/sales/{orderGroupId}/status', [EcommerceSalesController::class, 'updateStatus'])->name('sales.update-status');
                Route::delete('/sales/{sale}', [EcommerceSalesController::class, 'destroy'])->name('sales.destroy');
                Route::post('/customers/{customer}/mark-contacted', [EcommerceCustomerController::class, 'markContacted'])->name('customers.mark-contacted');
                Route::match(['post', 'patch'], '/customers/flows/{flow}/toggle', [EcommerceCustomerController::class, 'toggleFlow'])->name('customers.flows.toggle');
                Route::match(['post', 'patch'], '/customers/toggle-flow', [EcommerceCustomerController::class, 'toggleFlow'])->name('customers.toggle-flow');
                Route::post('/customers/run-flows', [EcommerceCustomerController::class, 'runDueFlows'])->middleware('throttle:20,1')->name('customers.run-flows');
                Route::post('/customers/run-due-flows', [EcommerceCustomerController::class, 'runDueFlows'])->middleware('throttle:20,1')->name('customers.run-due-flows');
                Route::post('/customers/{customer}/send-ping', [EcommerceCustomerController::class, 'sendLifecyclePing'])->middleware('throttle:20,1')->name('customers.send-ping');
                Route::post('/customers/send-ping', [EcommerceCustomerController::class, 'sendLifecyclePing'])->middleware('throttle:20,1')->name('customers.send-ping-form');
                Route::post('/customers/send-newsletter', [EcommerceCustomerController::class, 'sendBlogNewsletter'])->middleware('throttle:20,1')->name('customers.send-newsletter');
                Route::post('/customers/send-blog-newsletter', [EcommerceCustomerController::class, 'sendBlogNewsletter'])->middleware('throttle:20,1')->name('customers.send-blog-newsletter');

                // AI Sales & Retention Agent write routes
                Route::post('/ai-agent/settings', [EcommerceAiAgentController::class, 'updateSettings'])->name('ai-agent.settings');
                Route::post('/ai-agent/run-scan', [EcommerceAiAgentController::class, 'runOutreachScan'])->middleware('throttle:20,1')->name('ai-agent.run-scan');
                Route::post('/ai-agent/start-cold-chat', [EcommerceAiAgentController::class, 'startColdCustomerChat'])->middleware('throttle:20,1')->name('ai-agent.start-cold-chat');
                Route::post('/ai-agent/trigger-cod', [EcommerceAiAgentController::class, 'triggerCod'])->name('ai-agent.trigger-cod-order');
                Route::post('/ai-agent/threads/{thread}/Trigger-cod', [EcommerceAiAgentController::class, 'triggerCod'])->name('ai-agent.trigger-cod');
                Route::post('/ai-agent/threads/{thread}/trigger-cod', [EcommerceAiAgentController::class, 'triggerCod'])->name('ai-agent.trigger-cod.lower');
                Route::post('/ai-agent/threads/{thread}/reset-chat', [EcommerceAiAgentController::class, 'resetThreadChat'])->name('ai-agent.threads.reset-chat');
                Route::post('/ai-agent/messages/{message}/approve', [EcommerceAiAgentController::class, 'approveMessage'])->name('ai-agent.messages.approve');
                Route::post('/ai-agent/threads/{thread}/send-manual', [EcommerceAiAgentController::class, 'sendManual'])->name('ai-agent.threads.send-manual');
                Route::post('/ai-agent/threads/{thread}/simulate-inbound', [EcommerceAiAgentController::class, 'simulateInbound'])->middleware('throttle:20,1')->name('ai-agent.threads.simulate-inbound');
                Route::post('/ai-agent/threads/{thread}/toggle-handoff', [EcommerceAiAgentController::class, 'toggleHandoff'])->name('ai-agent.threads.toggle-handoff');

                // AI Ad Script (20-Video Kanban) & 4x7 Content Calendar Generator routes
                Route::post('/marketing/ai-generate-ads', [EcommerceMarketingController::class, 'generateMonthlyAdsWithAi'])->middleware('throttle:20,1')->name('hub.marketing.ai-generate-ads');
                Route::post('/marketing/ai-generate-calendar', [EcommerceMarketingController::class, 'generateContentCalendarWithAi'])->middleware('throttle:20,1')->name('hub.marketing.ai-generate-calendar');

                // SEO Command Center & AI Agent write routes
                Route::post('/seo-agent/optimize', [EcommerceSeoAgentController::class, 'optimizeTarget'])->middleware('throttle:20,1')->name('seo-agent.optimize');
                Route::post('/seo-agent/optimize-all', [EcommerceSeoAgentController::class, 'optimizeAll'])->middleware('throttle:20,1')->name('seo-agent.optimize-all');
                Route::post('/seo-agent/topical-map', [EcommerceSeoAgentController::class, 'generateTopicalMap'])->middleware('throttle:20,1')->name('seo-agent.topical-map');
                Route::post('/seo-agent/articles/{article}/generate', [EcommerceSeoAgentController::class, 'generateArticle'])->middleware('throttle:20,1')->name('seo-agent.articles.generate');
                Route::post('/seo-agent/generate-article', [EcommerceSeoAgentController::class, 'generateArticle'])->middleware('throttle:20,1')->name('seo-agent.generate-article');
                Route::post('/seo-agent/articles/{article}/generate-image', [EcommerceSeoAgentController::class, 'generateArticleImage'])->middleware('throttle:20,1')->name('seo-agent.articles.generate-image');
                Route::post('/seo-agent/generate-article-image', [EcommerceSeoAgentController::class, 'generateArticleImage'])->middleware('throttle:20,1')->name('seo-agent.generate-article-image');
                Route::post('/seo-agent/sync-gsc', [EcommerceSeoAgentController::class, 'syncSearchConsole'])->middleware('throttle:20,1')->name('seo-agent.sync-gsc');
                Route::post('/seo-agent/create-from-query', [EcommerceSeoAgentController::class, 'createArticleFromQuery'])->middleware('throttle:20,1')->name('seo-agent.create-from-query');
                Route::post('/seo-agent/queries/{searchQuery}/create-article', [EcommerceSeoAgentController::class, 'createArticleFromQuery'])->middleware('throttle:20,1')->name('seo-agent.queries.create-article');
                Route::post('/seo-agent/publish-product', [EcommerceSeoAgentController::class, 'publishProduct'])->middleware('throttle:20,1')->name('seo-agent.publish-product');
                Route::post('/seo-agent/audits/{audit}/publish', [EcommerceSeoAgentController::class, 'publishProduct'])->middleware('throttle:20,1')->name('seo-agent.audits.publish');
                Route::post('/seo-agent/publish-article', [EcommerceSeoAgentController::class, 'publishArticle'])->middleware('throttle:20,1')->name('seo-agent.publish-article');
                Route::post('/seo-agent/articles/{article}/publish', [EcommerceSeoAgentController::class, 'publishArticle'])->middleware('throttle:20,1')->name('seo-agent.articles.publish');
                Route::match(['post', 'delete'], '/seo-agent/delete-article', [EcommerceSeoAgentController::class, 'deleteArticle'])->name('seo-agent.delete-article');
                Route::match(['post', 'delete'], '/seo-agent/articles/{article}', [EcommerceSeoAgentController::class, 'deleteArticle'])->name('seo-agent.articles.destroy');
                Route::match(['post', 'delete'], '/seo-agent/delete-query', [EcommerceSeoAgentController::class, 'deleteSearchQuery'])->name('seo-agent.delete-query');
                Route::match(['post', 'delete'], '/seo-agent/queries/{searchQuery}', [EcommerceSeoAgentController::class, 'deleteSearchQuery'])->name('seo-agent.queries.destroy');
            });

            Route::post('/marketing/ai-generate-ads', [EcommerceMarketingController::class, 'generateMonthlyAdsWithAi'])->middleware('throttle:20,1')->name('marketing.ai-generate-ads');
            Route::post('/marketing/ai-generate-calendar', [EcommerceMarketingController::class, 'generateContentCalendarWithAi'])->middleware('throttle:20,1')->name('marketing.ai-generate-calendar');

            Route::post('/kpis', [EcommerceController::class, 'storeKpi'])->name('kpis.store');
            Route::delete('/kpis/{kpi}', [EcommerceController::class, 'destroyKpi'])->name('kpis.destroy');

            Route::post('/marketing/content-calendar', [EcommerceContentCalendarController::class, 'updateWeek'])->name('marketing.content.update-week');
            Route::patch('/marketing/content-calendar/{content}/toggle-status', [EcommerceContentCalendarController::class, 'toggleStatus'])->name('marketing.content.toggle-status');

            Route::post('/marketing/ads-plan', [EcommerceMonthlyAdsController::class, 'store'])->name('marketing.ads-plan.store');
            Route::match(['put', 'patch'], '/marketing/ads-plan/{ad}', [EcommerceMonthlyAdsController::class, 'update'])->name('marketing.ads-plan.update');
            Route::delete('/marketing/ads-plan/{ad}', [EcommerceMonthlyAdsController::class, 'destroy'])->name('marketing.ads-plan.destroy');
            Route::patch('/marketing/ads-plan/{ad}/complete-planning', [EcommerceMonthlyAdsController::class, 'completePlanning'])->name('marketing.ads-plan.complete-planning');
            Route::patch('/marketing/ads-plan/{ad}/complete-production', [EcommerceMonthlyAdsController::class, 'completeProduction'])->name('marketing.ads-plan.complete-production');
            Route::patch('/marketing/ads-plan/{ad}/scale', [EcommerceMonthlyAdsController::class, 'scale'])->name('marketing.ads-plan.scale');
            Route::patch('/marketing/ads-plan/{ad}/kill', [EcommerceMonthlyAdsController::class, 'kill'])->name('marketing.ads-plan.kill');
        });
    });

    // ---- Legal Tasks & Legal Documents Vault ----
    Route::middleware('module:legal_tasks')->group(function () {
        Route::get('/legal-tasks', [LegalTaskController::class, 'index']);
        Route::get('/legal-documents/{legalDocument}/download', [LegalTaskController::class, 'downloadDocument'])
            ->whereNumber('legalDocument')
            ->name('legal-documents.download');
    });

    Route::prefix('legal')->name('legal.')->group(function () {
        Route::middleware('module:legal_tasks')->group(function () {
            Route::get('/', [LegalTaskController::class, 'index'])->name('index');
            Route::get('/tasks', [LegalTaskController::class, 'index'])->name('tasks.index');
        });
        Route::middleware('module:legal_tasks,edit')->group(function () {
            Route::post('/tasks', [LegalTaskController::class, 'store'])->name('tasks.store');
            Route::match(['put', 'patch'], '/tasks/{legalTask}', [LegalTaskController::class, 'update'])->name('tasks.update');
            Route::delete('/tasks/{legalTask}', [LegalTaskController::class, 'destroy'])->name('tasks.destroy');

            Route::post('/documents', [LegalTaskController::class, 'storeDocument'])->name('documents.store');
            Route::delete('/documents/{legalDocument}', [LegalTaskController::class, 'destroyDocument'])
                ->whereNumber('legalDocument')
                ->name('documents.destroy');

            Route::post('/staff-documents', [LegalTaskController::class, 'storeStaffDocument'])->name('staff-documents.store');
            Route::delete('/staff-documents/{document}', [LegalTaskController::class, 'destroyStaffDocument'])
                ->whereNumber('document')
                ->name('staff-documents.destroy');
        });
    });
});

// Ensure `salon_staff` users manually hitting any non-portal URL alias (e.g., /enhanced-calendar, /finance, /bookings, /staff-management)
// receive strict HTTP 403 rather than leaking route existence, while normal users get standard 404.
Route::fallback(function (\Illuminate\Http\Request $request) {
    $user = $request->user();
    if ($user && !$user->is_active) {
        return \App\Http\Middleware\EnsureActiveUser::logoutDeactivated($request);
    }
    if ($user && $user->isSalonStaff()) {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => 'Access restricted to the Staff Self-Service Portal.'], 403);
        }
        abort(403, 'Access restricted to the Staff Self-Service Portal.');
    }
    abort(404);
});
