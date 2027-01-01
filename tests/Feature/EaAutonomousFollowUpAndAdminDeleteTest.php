<?php

namespace Tests\Feature;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\EaExecutiveMemory;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\MonthlyOffer;
use App\Models\ShiftBlock;
use App\Models\ShiftPattern;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\SocialMediaKpiSetting;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaAutonomousFollowUpService;
use App\Services\Ea\EaManagementChatService;
use App\Services\Ea\EaManagementThreadCreator;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\LaleenCommandCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EaAutonomousFollowUpAndAdminDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $afnan;
    private User $sundus;
    private User $laden;
    private User $ahana;
    private User $rhea;
    private User $areeba;
    private User $zoya;
    private User $minal;
    private Staff $oaStylist;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 30 Dec 2026, 10:00 AM AST (past Tue midnight evaluation cutoff, mid-week DM spot check due)
        Carbon::setTestNow(Carbon::create(2026, 12, 30, 10, 0, 0, 'Asia/Qatar'));

        // Keep Gemini disabled by default so tests run deterministic fast fallbacks unless explicitly configured
        config([
            'services.gemini.key' => '',
            'services.gemini.api_key' => '',
        ]);

        $this->afnan = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan@laleen.qa',
            'role' => 'admin',
            'additional_roles' => ['social_media_editor'],
            'is_active' => true,
        ]);

        $this->sundus = User::factory()->create([
            'name' => 'Sundus',
            'email' => 'sundus@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->laden = User::factory()->create([
            'name' => 'Laden Khan',
            'email' => 'laden@laleen.qa',
            'role' => 'sales_coordinator',
            'is_active' => true,
        ]);

        $this->ahana = User::factory()->create([
            'name' => 'Ahana',
            'email' => 'ahana@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
        ]);
        Staff::create([
            'user_id' => $this->ahana->id,
            'name' => 'Ahana',
            'branch' => 'old_airport',
            'is_remote' => false,
            'employment_type' => 'Salon Manager',
            'bookable' => false,
            'working_hours' => ['start' => '10:00', 'end' => '22:00'],
        ]);

        $this->rhea = User::factory()->create([
            'name' => 'Rhea',
            'email' => 'rhea@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
        ]);
        Staff::create([
            'user_id' => $this->rhea->id,
            'name' => 'Rhea',
            'branch' => 'wakrah',
            'is_remote' => false,
            'employment_type' => 'Salon Manager',
            'bookable' => false,
            'working_hours' => ['start' => '10:00', 'end' => '22:00'],
        ]);

        $this->areeba = User::factory()->create([
            'name' => 'Areeba',
            'email' => 'areeba@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        $this->zoya = User::factory()->create([
            'name' => 'Zoya',
            'email' => 'zoya@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        $this->minal = User::factory()->create([
            'name' => 'Minal Abid Hussain',
            'email' => 'minal@laleen.qa',
            'role' => 'social_media_agent',
            'is_active' => true,
        ]);

        // Physical branch salon stylist at Old Airport (no shift pattern, no weekly eval yet)
        $this->oaStylist = Staff::create([
            'name' => 'Priya Stylist',
            'branch' => 'old_airport',
            'is_remote' => false,
            'employment_type' => 'Salon Staff',
            'bookable' => true,
        ]);

        // Remote team member with NO shift pattern — MUST NEVER trigger branch shift follow-ups!
        Staff::create([
            'user_id' => $this->zoya->id,
            'name' => 'Zoya',
            'branch' => 'remote',
            'is_remote' => true,
            'employment_type' => 'Chat Agent',
            'bookable' => false,
        ]);

        // Non-baseline Month 2 setting for Minal so lagging Qualified Inbound Queries triggers cleanly
        SocialMediaKpiSetting::create([
            'month_key' => '2026-12',
            'specialist_id' => $this->minal->id,
            'employment_stage' => 'probation',
            'is_baseline_month' => false,
            'inbound_queries_target' => 20,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_autonomous_followup_opens_threads_for_unmet_crm_checks_deduplicates_nudges_once_past_sla_and_auto_resolves(): void
    {
        $now = Carbon::now('Asia/Qatar');

        // 1. Open complaint at Old Airport missing What Happened, Corrective Action, AND Manager's Feedback
        $complaint = StaffComplaint::create([
            'complaint_date' => '2026-12-29',
            'branch' => 'old_airport',
            'customer_name' => 'Noor Al-Mansoor',
            'customer_phone' => '+97455112233',
            'category' => 'Service Quality',
            'description' => 'Hair treatment issue',
            'what_happened' => '',
            'corrective_action' => '',
            'manager_feedback' => '',
        ]);

        // 2. Active offer missing CRM Workflow readiness (Laden)
        $offer = MonthlyOffer::create([
            'title' => 'December Protein Glow Offer',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'promo_price_qar' => 299,
            'branch_scope' => 'all',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'terms_and_conditions' => 'Valid at Old Airport and Al Wakrah branches.',
            'flyer_status' => MonthlyOffer::FLYER_READY,
            'workflow_status' => MonthlyOffer::WORKFLOW_TO_SETUP,
            'is_active' => true,
        ]);

        // 3. Overdue CRM Lead for Areeba
        $areebaLead = Lead::create([
            'phone' => '+97455001122',
            'assigned_agent_id' => $this->areeba->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'needful_done' => null,
            'next_followup_date' => '2026-12-28',
        ]);

        // 4. Uncontacted Meta Ads Lead for Zoya past SLA
        $zoyaAdLead = AdLeadEntry::create([
            'date' => '2026-12-28',
            'customer_name' => 'Sara Meta Lead',
            'phone' => '+97455009988',
            'category' => 'Hair Treatment',
            'status' => 'pending',
            'follow_up_date' => '2026-12-29',
            'assigned_agent_id' => $this->zoya->id,
        ]);

        /** @var EaAutonomousFollowUpService $service */
        $service = app(EaAutonomousFollowUpService::class);

        // --- PASS 1: Initial Autonomous Sweep -> Opens all unmet threads (STRICT CHAIN OF COMMAND) ---
        $pass1 = $service->run($now, false, 'morning');
        $this->assertFalse($pass1['skipped_disabled']);
        $this->assertGreaterThanOrEqual(8, $pass1['opened']);
        $this->assertSame(0, $pass1['nudged']);
        $this->assertSame(0, $pass1['auto_resolved']);

        // STRICT CHAIN OF COMMAND: ZERO autonomous threads opened directly for Chat Agents (Areeba/Zoya) or Floor Staff!
        $this->assertSame(0, EaManagementThread::query()->production()->where('staff_user_id', $this->areeba->id)->count());
        $this->assertSame(0, EaManagementThread::query()->production()->where('staff_user_id', $this->zoya->id)->count());

        // Laden: missing `What Happened` + Offer Readiness + Consolidated Chat Team Lead Queue (naming Areeba & Zoya!)
        $ladenComplaintThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->laden->id)
            ->where('idempotency_key', EaAutonomousFollowUpService::KEY_LADEN_COMPLAINT_WHAT_HAPPENED)
            ->first();
        $this->assertNotNull($ladenComplaintThread);
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $ladenComplaintThread->status);

        $ladenOfferThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->laden->id)
            ->where('idempotency_key', EaAutonomousFollowUpService::KEY_LADEN_OFFER_READINESS)
            ->first();
        $this->assertNotNull($ladenOfferThread);

        $ladenChatLeadsThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->laden->id)
            ->where('idempotency_key', EaAutonomousFollowUpService::KEY_SALES_TEAM_LEADS_SLA)
            ->first();
        $this->assertNotNull($ladenChatLeadsThread, 'Overdue leads for Areeba & Zoya must route to Laden Khan per Chain of Command.');
        $ladenLeadBody = (string) $ladenChatLeadsThread->messages()->first()?->body;
        $this->assertStringContainsString('Areeba', $ladenLeadBody);
        $this->assertStringContainsString('Zoya', $ladenLeadBody);

        // Ahana (Old Airport): Missing Manager Complaint Fields + Missing Weekly Evals + Missing Upcoming Shifts
        $ahanaComplaintThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->ahana->id)
            ->where('idempotency_key', EaAutonomousFollowUpService::KEY_BRANCH_COMPLAINT_ACTION_PREFIX . 'old_airport')
            ->first();
        $this->assertNotNull($ahanaComplaintThread);

        $ahanaEvalThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->ahana->id)
            ->where('idempotency_key', EaAutonomousFollowUpService::KEY_BRANCH_WEEKLY_EVALS_PREFIX . 'old_airport')
            ->first();
        $this->assertNotNull($ahanaEvalThread);

        $ahanaShiftThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->ahana->id)
            ->where('idempotency_key', EaAutonomousFollowUpService::KEY_BRANCH_UPCOMING_SHIFTS_PREFIX . 'old_airport')
            ->first();
        $this->assertNotNull($ahanaShiftThread);
        $this->assertStringContainsString('Priya Stylist', (string) $ahanaShiftThread->messages()->first()?->body);
        $this->assertStringNotContainsString('Zoya', (string) $ahanaShiftThread->messages()->first()?->body);

        // Rhea (Al Wakrah): Has 0 unscheduled physical branch salon staff (remote Zoya strictly excluded!)
        $this->assertFalse(
            EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $this->rhea->id)
                ->where('idempotency_key', EaAutonomousFollowUpService::KEY_BRANCH_UPCOMING_SHIFTS_PREFIX . 'wakrah')
                ->exists(),
            'Remote staff must NEVER trigger branch Scheduled Shifts follow-ups.'
        );

        // Minal: Missing DM Spot Checks + Lagging Qualified Inbound Queries
        $this->assertTrue(
            EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $this->minal->id)
                ->where('idempotency_key', EaAutonomousFollowUpService::KEY_MINAL_DM_SPOT_CHECKS)
                ->exists()
        );
        $this->assertTrue(
            EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $this->minal->id)
                ->where('idempotency_key', EaAutonomousFollowUpService::KEY_MINAL_INBOUND_QUERIES)
                ->exists()
        );

        $countAfterPass1 = EaManagementThread::query()->production()->count();

        // --- PASS 2: Immediate Re-Run within SLA -> Zero Duplicates, Zero Nudges ---
        $pass2 = $service->run($now->copy()->addMinutes(30), false, 'morning');
        $this->assertSame(0, $pass2['opened']);
        $this->assertSame(0, $pass2['nudged']);
        $this->assertSame($countAfterPass1, EaManagementThread::query()->production()->count());

        // --- PASS 3: Advance Past SLA (`due_at` elapsed) -> Exactly ONE polite nudge per open past-SLA thread ---
        $pastSlaTime = $now->copy()->addHours(5); // 15:00 AST — past all 2h/3h/4h deadlines
        $pass3 = $service->run($pastSlaTime, false, 'midday');
        $this->assertSame(0, $pass3['opened']);
        $this->assertSame($countAfterPass1, EaManagementThread::query()->production()->count());
        $this->assertGreaterThan(0, $pass3['nudged']);
        $this->assertSame(
            2,
            $ahanaComplaintThread->messages()->count(),
            'Past-SLA open thread should receive exactly 1 opening message + 1 polite past-SLA nudge.'
        );

        // --- PASS 4: Second Run Past SLA -> Anti-Spam Guardrail (Zero Additional Nudges!) ---
        $pass4 = $service->run($pastSlaTime->copy()->addHours(2), false, 'evening');
        $this->assertSame(0, $pass4['opened']);
        $this->assertSame(0, $pass4['nudged']);
        $this->assertSame(2, $ahanaComplaintThread->messages()->count());

        // --- FIX EVERY UNDERLYING CRM RECORD LIVE ---
        $complaint->update([
            'what_happened' => 'Client reported uneven root tone during protein gloss.',
            'corrective_action' => 'Scheduled complimentary toning touch-up with senior stylist.',
            'manager_feedback' => 'Spoke with client directly and coached stylist on timing check.',
        ]);

        $offer->update([
            'workflow_status' => MonthlyOffer::WORKFLOW_LIVE,
            'flyer_status' => MonthlyOffer::FLYER_READY,
        ]);

        KpiStaffEvaluation::create([
            'staff_id' => $this->oaStylist->id,
            'evaluator_id' => $this->ahana->id,
            'branch' => 'old_airport',
            'evaluation_date' => '2026-12-30',
            'score_cleanliness' => 5,
            'score_dress_code' => 5,
            'score_attitude' => 5,
            'score_sales' => 5,
            'score_teamwork' => 5,
            'score_communication' => 5,
            'overall_average' => 5.00,
        ]);

        $nextMonday = $now->copy()->startOfWeek(Carbon::MONDAY)->addWeek();
        $pattern = ShiftPattern::create([
            'staff_id' => $this->oaStylist->id,
            'repeat_frequency' => 'weekly',
            'start_date' => $nextMonday->toDateString(),
            'end_date' => $nextMonday->copy()->addDays(6)->toDateString(),
        ]);
        ShiftBlock::create([
            'shift_pattern_id' => $pattern->id,
            'day_of_week' => 1, // Monday
            'start_time' => '10:00:00',
            'end_time' => '20:00:00',
        ]);

        $areebaLead->update(['needful_done' => 'yes']);
        $zoyaAdLead->update(['status' => 'contacted']);

        SocialMediaDmSpotCheck::create([
            'check_date' => '2026-12-29',
            'month_key' => '2026-12',
            'specialist_id' => $this->minal->id,
            'platforms_checked' => ['instagram', 'tiktok'],
            'replied_within_15_min' => true,
            'routed_to_whatsapp_100' => true,
            'checked_by' => $this->afnan->id,
        ]);

        // Seed 20 unique qualified organic leads for Dec so Minal hits 100% of target
        for ($i = 1; $i <= 20; $i++) {
            Lead::create([
                'phone' => sprintf('+9745000%04d', $i),
                'assigned_agent_id' => $this->areeba->id,
                'category' => 'inquiry',
                'source' => 'organic_instagram',
                'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
                'needful_done' => 'yes',
            ]);
        }

        // --- PASS 5: Live CRM Re-Verification -> Auto-Resolves ALL Open Autonomous Threads ---
        $pass5 = $service->run($pastSlaTime->copy()->addHours(3), false, 'evening');
        $this->assertSame(0, $pass5['opened']);
        $this->assertSame($countAfterPass1, $pass5['auto_resolved']);

        $remainingOpen = EaManagementThread::query()
            ->production()
            ->where('status', '!=', EaManagementThread::STATUS_RESOLVED)
            ->count();
        $this->assertSame(0, $remainingOpen, 'All fixed autonomous CRM threads must auto-resolve.');

        $ahanaComplaintThread->refresh();
        $this->assertSame(EaManagementThread::STATUS_RESOLVED, $ahanaComplaintThread->status);
        $this->assertSame(EaManagementThread::STATUS_RESOLVED, $ladenChatLeadsThread->fresh()->status);
        $lastMsg = $ahanaComplaintThread->messages()->reorder('id', 'desc')->first();
        $this->assertNotNull($lastMsg);
        $this->assertTrue((bool) ($lastMsg->metadata['autonomous_auto_resolved'] ?? false));
        $this->assertStringContainsString('Verified live in CRM', $lastMsg->body);
    }

    public function test_strict_chain_of_command_routes_subordinates_to_managers_verifies_laden_done_replies_and_syncs_prompts(): void
    {
        $now = Carbon::now('Asia/Qatar');

        // Seed Al Wakrah salon floor staff WITH a `salon_staff` user login + Ayan & Shaukat direct reports
        $wakrahStylistUser = User::factory()->create([
            'name' => 'Mina Wakrah Stylist',
            'email' => 'mina@laleen.qa',
            'role' => 'salon_staff',
            'is_active' => true,
        ]);
        $wakrahStylist = Staff::create([
            'user_id' => $wakrahStylistUser->id,
            'name' => 'Mina Wakrah Stylist',
            'branch' => 'wakrah',
            'is_remote' => false,
            'employment_type' => 'Salon Staff',
            'bookable' => true,
        ]);

        $ayan = User::factory()->create([
            'name' => 'Ayan',
            'email' => 'ayan@laleen.qa',
            'role' => 'marketing_specialist',
            'is_active' => true,
        ]);
        $shaukat = User::factory()->create([
            'name' => 'Shaukat Ansari',
            'email' => 'shaukat@laleen.qa',
            'role' => 'legal_team',
            'is_active' => true,
        ]);

        /** @var EaManagementThreadCreator $creator */
        $creator = app(EaManagementThreadCreator::class);

        // 1. Tool call targeting Chat Agent `Zoya` -> auto-routes strictly to Laden Khan (0 threads on Zoya!)
        $zoyaRoute = $creator->create(
            staffName: 'Zoya',
            title: 'Clear overdue Meta Ads follow-ups',
            directive: 'Clear all overdue Meta Ads leads before closing.',
            deadlineRaw: 'Today, 6:00 PM AST',
            categoryRaw: EaManagementThread::CATEGORY_LEAD_BACKLOG,
            nowQatar: $now
        );
        $this->assertTrue($zoyaRoute['ok']);
        $this->assertTrue($zoyaRoute['routed_via_chain_of_command']);
        $this->assertSame('Zoya', $zoyaRoute['requested_subject']);
        $this->assertSame($this->laden->id, $zoyaRoute['thread']['staff_user_id']);
        $this->assertStringContainsString('Zoya', $zoyaRoute['thread']['title']);
        $this->assertSame(0, EaManagementThread::where('staff_user_id', $this->zoya->id)->count());

        // 2. Tool call targeting Chat Agent `Areeba` -> auto-routes strictly to Laden Khan (0 threads on Areeba!)
        $areebaRoute = $creator->create(
            staffName: 'Areeba',
            title: 'Follow up on morning feedback calls',
            directive: 'Collect post-service feedback on yesterday bookings.',
            deadlineRaw: 'Today, 5:00 PM AST',
            categoryRaw: EaManagementThread::CATEGORY_OPS_TASK,
            nowQatar: $now
        );
        $this->assertTrue($areebaRoute['ok']);
        $this->assertTrue($areebaRoute['routed_via_chain_of_command']);
        $this->assertSame($this->laden->id, $areebaRoute['thread']['staff_user_id']);
        $this->assertSame(0, EaManagementThread::where('staff_user_id', $this->areeba->id)->count());

        // 3. Tool call targeting Old Airport floor stylist (`Priya Stylist`, no User login) -> routes to Ahana!
        $oaStylistRoute = $creator->create(
            staffName: 'Priya Stylist',
            title: 'Coach on protein treatment timing checklist',
            directive: 'Review strand timing SOP before next shift.',
            deadlineRaw: 'Today, 6:00 PM AST',
            categoryRaw: EaManagementThread::CATEGORY_OPS_TASK,
            nowQatar: $now
        );
        $this->assertTrue($oaStylistRoute['ok']);
        $this->assertTrue($oaStylistRoute['routed_via_chain_of_command']);
        $this->assertSame($this->ahana->id, $oaStylistRoute['thread']['staff_user_id']);
        $this->assertStringContainsString('Priya Stylist', $oaStylistRoute['thread']['title']);

        // 4. Tool call targeting Al Wakrah floor stylist (`Mina Wakrah Stylist`, HAS User login) -> routes to Rhea (0 threads on Mina!)
        $wkStylistRoute = $creator->create(
            staffName: 'Mina Wakrah Stylist',
            title: 'Review Al Wakrah station hygiene audit',
            directive: 'Recalibrate station hygiene checklist before closing.',
            deadlineRaw: 'Today, 6:00 PM AST',
            categoryRaw: EaManagementThread::CATEGORY_OPS_TASK,
            nowQatar: $now
        );
        $this->assertTrue($wkStylistRoute['ok']);
        $this->assertTrue($wkStylistRoute['routed_via_chain_of_command']);
        $this->assertSame($this->rhea->id, $wkStylistRoute['thread']['staff_user_id']);
        $this->assertSame(0, EaManagementThread::where('staff_user_id', $wakrahStylistUser->id)->count());

        // 5. Autonomous branch shift/evaluation/complaint checks route Al Wakrah floor staff (`Mina`) strictly to Rhea (0 threads on Mina!)
        $wkComplaint = StaffComplaint::create([
            'complaint_date' => '2026-12-29',
            'branch' => 'wakrah',
            'customer_name' => 'Latifa',
            'category' => 'Service Quality',
            'description' => 'Blowout concern',
            'what_happened' => 'Client felt blowout dropped too fast.',
            'corrective_action' => '',
            'manager_feedback' => '',
        ]);
        $wkComplaint->staffMembers()->attach($wakrahStylist->id);

        $zoyaOverdueLead = Lead::create([
            'phone' => '+97455889900',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'needful_done' => null,
            'next_followup_date' => '2026-12-28',
        ]);

        /** @var EaAutonomousFollowUpService $autoService */
        $autoService = app(EaAutonomousFollowUpService::class);
        $autoService->run($now, false, 'morning');

        // Zero threads created for floor staff or chat agents
        $this->assertSame(0, EaManagementThread::where('staff_user_id', $wakrahStylistUser->id)->count());
        $this->assertSame(0, EaManagementThread::where('staff_user_id', $this->zoya->id)->count());
        $this->assertSame(0, EaManagementThread::where('staff_user_id', $this->areeba->id)->count());

        // Rhea received the Al Wakrah complaint thread naming Mina Wakrah Stylist
        $rheaComplaintThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->rhea->id)
            ->where('idempotency_key', EaAutonomousFollowUpService::KEY_BRANCH_COMPLAINT_ACTION_PREFIX . 'wakrah')
            ->first();
        $this->assertNotNull($rheaComplaintThread);
        $this->assertStringContainsString('Mina Wakrah Stylist', (string) $rheaComplaintThread->messages()->first()?->body);

        // 6. Live DB verification when Laden replies "Done" on his chat-team leads thread:
        //    - While Zoya's lead is still overdue -> rejects bluff & stays `action_required`
        //    - Once Zoya's lead is cleared -> resolves cleanly!
        $ladenTeamThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->laden->id)
            ->where('idempotency_key', EaAutonomousFollowUpService::KEY_SALES_TEAM_LEADS_SLA)
            ->firstOrFail();

        /** @var EaManagementChatService $chatService */
        $chatService = app(EaManagementChatService::class);
        $bluffRes = $chatService->handleStaffReply($ladenTeamThread, $this->laden, 'All done, Zoya cleared everything.');
        $this->assertFalse((bool) ($bluffRes['db_verification']['verified'] ?? true));
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $bluffRes['thread']->status);
        $this->assertStringContainsString('Zoya', (string) ($bluffRes['db_verification']['detail'] ?? ''));

        $zoyaOverdueLead->update(['needful_done' => 'yes']);
        $verifiedRes = $chatService->handleStaffReply($ladenTeamThread->fresh(), $this->laden, 'All done, Zoya cleared the remaining lead.');
        $this->assertTrue((bool) ($verifiedRes['db_verification']['verified'] ?? false));
        $this->assertSame(EaManagementThread::STATUS_RESOLVED, $verifiedRes['thread']->status);

        // 7. Direct reports Ayan & Shaukat receive direct threads with routed_via_chain_of_command = false
        $ayanRes = $creator->create(staffName: 'Ayan', title: 'Audit ad creative CTR', deadlineRaw: '24h', nowQatar: $now);
        $shaukatRes = $creator->create(staffName: 'Shaukat', title: 'Assign deadlines to undated legal tasks', deadlineRaw: '24h', nowQatar: $now);
        $this->assertTrue($ayanRes['ok']);
        $this->assertFalse($ayanRes['routed_via_chain_of_command']);
        $this->assertSame($ayan->id, $ayanRes['thread']['staff_user_id']);
        $this->assertTrue($shaukatRes['ok']);
        $this->assertFalse($shaukatRes['routed_via_chain_of_command']);
        $this->assertSame($shaukat->id, $shaukatRes['thread']['staff_user_id']);

        // 8. Prompts & Operational Bible enforce Universal Reporting Line (all roles -> Laleen EA -> Owner Afnan)
        //    with 6 department leads / direct reports and accurate capability phrasing (zero middle-manager escalation)
        $bible = app(CrmOperationalBible::class);
        $voiceSvc = app(GeminiLiveVoiceService::class);
        $ccSvc = app(LaleenCommandCenterService::class);

        foreach ([
            $bible->forExecutivePrompt(),
            $bible->forVoicePrompt(),
            $bible->meetStreamSystemPrompt(),
            $bible->forRoutineClassificationPrompt(),
            $voiceSvc->buildVoiceSystemInstruction(['meta' => ['date_label' => '30 Dec 2026', 'time_label' => '10:00 AST']], $this->afnan),
        ] as $promptText) {
            $this->assertStringContainsString('6 direct reports', strtolower($promptText));
            $this->assertStringNotContainsString('never bypass a department manager', strtolower($promptText));
        }

        $ccDecls = json_encode($ccSvc->geminiFunctionDeclarations(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
        $this->assertStringContainsString('UNIVERSAL REPORTING LINE', $ccDecls);
        $this->assertStringContainsString('Team Member → Laleen EA (direct CRM Inbox directive & resolution) → Owner (Afnan', $ccDecls);
        $this->assertStringNotContainsString('automatically routed to their department manager', $ccDecls);
    }

    public function test_autonomous_command_runs_mon_thu_google_reviews_respects_admin_toggle_and_is_scheduled(): void
    {
        // Verify scheduler registrations in routes/console.php (10:00, 14:00, 18:00 AST)
        $consoleSrc = file_get_contents(base_path('routes/console.php')) ?: '';
        $this->assertStringContainsString("Schedule::command('ea:autonomous-followup --checkpoint=morning')", $consoleSrc);
        $this->assertStringContainsString("->dailyAt('10:00')", $consoleSrc);
        $this->assertStringContainsString("Schedule::command('ea:autonomous-followup --checkpoint=midday')", $consoleSrc);
        $this->assertStringContainsString("->dailyAt('14:00')", $consoleSrc);
        $this->assertStringContainsString("Schedule::command('ea:autonomous-followup --checkpoint=evening')", $consoleSrc);
        $this->assertStringContainsString("->dailyAt('18:00')", $consoleSrc);

        // Thursday 31 Dec 2026 at 10:00 AM AST + active hiring memory
        Carbon::setTestNow(Carbon::create(2026, 12, 31, 10, 0, 0, 'Asia/Qatar'));
        EaExecutiveMemory::create([
            'category' => 'operations',
            'subject' => 'Hiring Senior Hair Stylist',
            'content' => 'Actively hiring 2 senior stylists for Old Airport — filter CVs and shortlist for Sundus.',
            'is_active' => true,
            'created_by' => $this->sundus->id,
        ]);

        // Run via Artisan command
        $exitCode = Artisan::call('ea:autonomous-followup', ['--checkpoint' => 'morning']);
        $this->assertSame(0, $exitCode);

        // Google Reviews check-in opened with shared date-scoped key
        $this->assertSame(
            1,
            EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $this->laden->id)
                ->where('idempotency_key', 'google_reviews_checkin:2026-12-31')
                ->count()
        );

        // Hiring check-in opened for Laden
        $this->assertSame(
            1,
            EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $this->laden->id)
                ->where('idempotency_key', EaAutonomousFollowUpService::KEY_LADEN_RECRUITMENT_PREFIX . '2026-W53')
                ->count()
        );

        // Running legacy `ea:google-reviews-checkin` on same date NEVER creates a duplicate
        Artisan::call('ea:google-reviews-checkin', ['--date' => '2026-12-31']);
        $this->assertSame(
            1,
            EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $this->laden->id)
                ->where('idempotency_key', 'google_reviews_checkin:2026-12-31')
                ->count()
        );

        // Non-admin CANNOT toggle Autonomous EA Follow-Ups (403 Forbidden)
        $this->actingAs($this->ahana)
            ->postJson(route('ai-ea.oversight.autonomous-toggle'), ['enabled' => false])
            ->assertForbidden();
        $this->assertTrue(TelegramConfig::isAutonomousFollowupEnabled());

        // Co-Owner Sundus (Admin) pauses Autonomous EA Follow-Ups via toggle endpoint
        $this->actingAs($this->sundus)
            ->postJson(route('ai-ea.oversight.autonomous-toggle'), ['enabled' => false])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'enabled' => false,
                'label' => 'Paused',
            ]);
        $this->assertFalse(TelegramConfig::isAutonomousFollowupEnabled());

        // Seed a brand-new unmet complaint while paused -> command skips cleanly!
        StaffComplaint::create([
            'complaint_date' => '2026-12-31',
            'branch' => 'wakrah',
            'customer_name' => 'Paused Test Client',
            'category' => 'Wait Time',
            'description' => 'Long wait',
            'what_happened' => '',
        ]);

        $beforeCount = EaManagementThread::query()->production()->count();
        $pausedResult = app(EaAutonomousFollowUpService::class)->run(Carbon::now('Asia/Qatar'), false, 'midday');
        $this->assertTrue($pausedResult['skipped_disabled']);
        $this->assertSame(0, $pausedResult['opened']);
        $this->assertSame($beforeCount, EaManagementThread::query()->production()->count());

        // Resume via toggle endpoint
        $this->actingAs($this->afnan)
            ->postJson(route('ai-ea.oversight.autonomous-toggle'), ['enabled' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'enabled' => true, 'label' => 'ON']);
        $this->assertTrue(TelegramConfig::isAutonomousFollowupEnabled());
    }

    public function test_admin_can_delete_thread_from_oversight_and_staff_inbox_while_non_admins_receive_403(): void
    {
        $now = Carbon::now('Asia/Qatar');

        // Thread 1 (Escalated, assigned to Zoya)
        $zoyaThread = EaManagementThread::create([
            'staff_user_id' => $this->zoya->id,
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'title' => 'Overdue Meta Ads Backlog — Zoya Delete QA',
            'status' => EaManagementThread::STATUS_ESCALATED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => $now->copy()->subHours(2),
            'last_ea_message_at' => $now->copy()->subHours(2),
            'escalated_at' => $now->copy()->subHour(),
            'escalation_reason' => 'Past SLA deadline.',
            'is_test' => false,
        ]);
        EaManagementMessage::create([
            'thread_id' => $zoyaThread->id,
            'sender_type' => EaManagementMessage::SENDER_EA,
            'body' => 'Opening directive for Zoya.',
        ]);
        EaManagementMessage::create([
            'thread_id' => $zoyaThread->id,
            'sender_type' => EaManagementMessage::SENDER_STAFF,
            'sender_user_id' => $this->zoya->id,
            'body' => 'Working on clearing these now.',
        ]);

        // Thread 2 (Within SLA, assigned to Ahana — should survive untouched)
        $ahanaThread = EaManagementThread::create([
            'staff_user_id' => $this->ahana->id,
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
            'title' => 'Old Airport POS Check — Keep Alive',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'due_at' => $now->copy()->addHours(3),
            'last_ea_message_at' => $now,
            'is_test' => false,
        ]);
        EaManagementMessage::create([
            'thread_id' => $ahanaThread->id,
            'sender_type' => EaManagementMessage::SENDER_EA,
            'body' => 'Verify afternoon POS checkouts.',
        ]);

        // 1. Before delete: Admin Oversight shows Delete controls, modal copy, and Autonomous toggle;
        //    Zoya sees her thread in her EA Inbox & Profile EA Inbox tab.
        $this->actingAs($this->afnan)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'live', 'thread' => $zoyaThread->id]))
            ->assertOk()
            ->assertSee('Overdue Meta Ads Backlog — Zoya Delete QA')
            ->assertSee('Autonomous EA Follow-Ups')
            ->assertSee('ovHeaderDeleteBtn', false)
            ->assertSee("Delete this thread permanently? This will remove it from both Oversight and the staff member's EA Inbox.", false);

        $this->actingAs($this->zoya)
            ->get(route('ea-management.index'))
            ->assertOk()
            ->assertSee('Overdue Meta Ads Backlog — Zoya Delete QA');

        $this->actingAs($this->zoya)
            ->get(route('portal.profile', ['tab' => 'ea_inbox']))
            ->assertOk()
            ->assertSee('Overdue Meta Ads Backlog — Zoya Delete QA');

        // 2. Non-admin users MUST receive 403 Forbidden on delete endpoint (both web & JSON)
        foreach ([$this->zoya, $this->ahana, $this->laden, $this->minal] as $nonAdmin) {
            $this->actingAs($nonAdmin)
                ->delete(route('ai-ea.oversight.destroy', $zoyaThread))
                ->assertForbidden();

            $this->actingAs($nonAdmin)
                ->deleteJson(route('ai-ea.oversight.destroy', $zoyaThread))
                ->assertForbidden();
        }
        $this->assertDatabaseHas('ea_management_threads', ['id' => $zoyaThread->id]);
        $this->assertSame(2, EaManagementMessage::where('thread_id', $zoyaThread->id)->count());

        // 3. Co-Owner Sundus (Admin) permanently deletes Zoya's thread
        $this->actingAs($this->sundus)
            ->delete(route('ai-ea.oversight.destroy', $zoyaThread), [
                'view' => 'live',
                'status' => 'all',
            ])
            ->assertRedirect(route('command-center.index', [
                'tab' => 'oversight',
                'view' => 'live',
            ]));

        // 4. Thread and ALL its messages are permanently removed from DB; Ahana's thread remains intact
        $this->assertDatabaseMissing('ea_management_threads', ['id' => $zoyaThread->id]);
        $this->assertSame(0, EaManagementMessage::where('thread_id', $zoyaThread->id)->count());
        $this->assertDatabaseHas('ea_management_threads', ['id' => $ahanaThread->id]);

        // 5. Disappears immediately from BOTH Admin Oversight AND Zoya's EA Inbox / Profile EA Inbox
        $this->actingAs($this->afnan)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'live']))
            ->assertOk()
            ->assertDontSee('Overdue Meta Ads Backlog — Zoya Delete QA')
            ->assertSee('Old Airport POS Check — Keep Alive');

        $this->actingAs($this->zoya)
            ->get(route('ea-management.index'))
            ->assertOk()
            ->assertDontSee('Overdue Meta Ads Backlog — Zoya Delete QA');

        $this->actingAs($this->zoya)
            ->get(route('portal.profile', ['tab' => 'ea_inbox']))
            ->assertOk()
            ->assertDontSee('Overdue Meta Ads Backlog — Zoya Delete QA');
    }

    public function test_acknowledgments_do_not_nag_and_simulator_syncs_live_chat_team_lead_counts_and_direct_report_scope(): void
    {
        \Illuminate\Support\Facades\Http::fake();

        $now = Carbon::create(2026, 12, 30, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        // Seed 5 unassigned leads in today's active `Due Today` queue
        // plus 2 overdue CRM leads assigned to Zoya = 7 total live chat-team items matching `/leads` 1:1!
        for ($i = 1; $i <= 5; $i++) {
            $unassigned = Lead::create([
                'phone' => sprintf('+9745512%04d', $i),
                'assigned_agent_id' => null,
                'category' => 'inquiry',
                'source' => 'WhatsApp',
                'needful_done' => null,
                'next_followup_date' => $now->toDateString(),
            ]);
            Lead::where('id', $unassigned->id)->update(['created_at' => $now->copy()->subHours(4)]);
        }

        for ($i = 1; $i <= 2; $i++) {
            Lead::create([
                'phone' => sprintf('+9745522%04d', $i),
                'assigned_agent_id' => $this->zoya->id,
                'category' => 'follow_up',
                'source' => 'WhatsApp',
                'needful_done' => null,
                'next_followup_date' => '2026-12-28',
            ]);
        }

        // 1. Open Simulator view -> staff picker scoped strictly to direct reports (NO Zoya / Areeba!)
        //    and streamlined single-row control bar renders cleanly
        $simViewResp = $this->actingAs($this->afnan)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'simulator']))
            ->assertOk()
            ->assertSee('id="ovSimControlBar"', false)
            ->assertSee('id="ovSimStaffPicker"', false)
            ->assertSee('id="ovSimScenarioPicker"', false)
            ->assertSee('id="ovSimLaunchBtn"', false);

        $simOptions = collect($simViewResp->viewData('simulatorStaffOptions'));
        $simOptionIds = $simOptions->pluck('user_id')->all();
        $this->assertContains($this->laden->id, $simOptionIds);
        $this->assertContains($this->ahana->id, $simOptionIds);
        $this->assertContains($this->rhea->id, $simOptionIds);
        $this->assertContains($this->minal->id, $simOptionIds);
        $this->assertNotContains($this->zoya->id, $simOptionIds);
        $this->assertNotContains($this->areeba->id, $simOptionIds);
        $this->assertNotContains($this->afnan->id, $simOptionIds);

        // 2. Launch `Overdue Lead Backlog` scenario for Laden Khan
        $launchResp = $this->actingAs($this->afnan)
            ->postJson(route('ai-ea.simulator.launch'), [
                'staff_user_id' => $this->laden->id,
                'scenario' => 'lead_backlog',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $simThreadId = (int) $launchResp->json('thread_id');
        $simThread = EaManagementThread::with('messages')->findOrFail($simThreadId);
        $openingBody = (string) $simThread->messages->first()?->body;

        // Opening message MUST reflect exact `/leads`-aligned chat-team + unassigned counts (NEVER "0 unassigned"!)
        $this->assertStringContainsString('2 overdue CRM leads (Zoya: 2)', $openingBody);
        $this->assertStringContainsString('5 due today (5 unassigned)', $openingBody);
        $this->assertStringNotContainsString('0 unassigned', $openingBody);

        // Inspector Role & Scope reflects Chain of Command ownership (Sales & CS + Areeba & Zoya)
        // and Live DB Verification matches exact count (7 remaining)
        $activeSimResp = $this->actingAs($this->afnan)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'simulator', 'sim_thread' => $simThreadId]))
            ->assertOk();

        $inspector = $activeSimResp->viewData('simInspector');
        $this->assertStringContainsString('Areeba & Zoya', (string) ($inspector['role_scope'] ?? ''));
        $this->assertSame(7, (int) ($inspector['db_verification']['remaining_count'] ?? -1));
        $this->assertStringContainsString('I just checked Lead Management in the CRM', (string) ($inspector['db_verification']['detail'] ?? ''));

        // 3. Simple acknowledgments ("Okay", "I just said okay", "Got it", "Working on it")
        //    -> concise natural 1-line confirmation, ZERO nagging, ZERO completion pushback, ZERO robotic "telemetry still shows"
        foreach (['Okay', 'I just said okay', 'Got it', 'Working on it'] as $ackReply) {
            $ackResp = $this->actingAs($this->afnan)
                ->postJson(route('ai-ea.simulator.reply', $simThread), [
                    'body' => $ackReply,
                ])
                ->assertOk()
                ->assertJsonPath('thread.status', EaManagementThread::STATUS_ACTION_REQUIRED)
                ->assertJsonPath('ea_message.guardrail_triggered', 'acknowledged');

            $eaBody = (string) $ackResp->json('ea_message.body');
            $eaLower = strtolower($eaBody);
            $this->assertStringNotContainsString('telemetry still shows', $eaLower);
            $this->assertStringNotContainsString('still open', $eaLower);
            $this->assertStringNotContainsString('not cleared yet', $eaLower);
            $this->assertStringNotContainsString('5 unassigned', $eaLower);
            $this->assertLessThan(200, mb_strlen($eaBody), 'Acknowledgment reply should stay a crisp 1-line confirmation.');
        }

        // 4. Actual completion claim ("Done, all cleared") while 7 leads remain
        //    -> triggers strict live DB verification pushback with natural human phrasing
        $doneResp = $this->actingAs($this->afnan)
            ->postJson(route('ai-ea.simulator.reply', $simThread), [
                'body' => 'Done, all cleared!',
            ])
            ->assertOk()
            ->assertJsonPath('thread.status', EaManagementThread::STATUS_ACTION_REQUIRED)
            ->assertJsonPath('ea_message.guardrail_triggered', 'db_verification_failed')
            ->assertJsonPath('inspector.db_verification.remaining_count', 7);

        $doneBody = (string) $doneResp->json('ea_message.body');
        $this->assertStringContainsString('I just checked Lead Management in the CRM', $doneBody);
        $this->assertStringContainsString('2 overdue CRM leads (Zoya: 2)', $doneBody);
        $this->assertStringContainsString('5 due today (5 unassigned)', $doneBody);
        $this->assertStringNotContainsString('telemetry still shows', strtolower($doneBody));
    }

    public function test_laden_morning_brief_excludes_48h_complaints_kpi_and_simulator_provides_role_aware_kpi_and_non_kpi_scenarios(): void
    {
        \Illuminate\Support\Facades\Http::fake();

        $now = Carbon::create(2026, 12, 30, 9, 30, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        $ayan = User::factory()->create([
            'name' => 'Ayan',
            'email' => 'ayan@laleen.qa',
            'role' => 'marketing_specialist',
            'is_active' => true,
        ]);
        $shaukat = User::factory()->create([
            'name' => 'Shaukat Ansari',
            'email' => 'shaukat@laleen.qa',
            'role' => 'legal_team',
            'is_active' => true,
        ]);

        // Seed an open branch complaint WITH `what_happened` ALREADY filled in -> belongs to Ahana (48h SLA), NOT Laden!
        StaffComplaint::create([
            'complaint_date' => '2026-12-29',
            'branch' => 'old_airport',
            'customer_name' => 'Dana',
            'category' => 'Wait Time',
            'description' => 'Delay',
            'what_happened' => 'Client waited 25 mins past slot.',
            'corrective_action' => '',
            'manager_feedback' => '',
        ]);

        // 1. Laden's Morning Shift Brief (when 0 complaints miss `What Happened` and 0 offers miss readiness):
        //    MUST NEVER mention `<= 48h SLA` or `Open complaints:`!
        $chatService = app(EaManagementChatService::class);
        $ladenBriefClean = $chatService->launchSimulatorScenario($this->laden, 'morning_brief', $now);
        $cleanBody = (string) $ladenBriefClean->messages->first()?->body;

        $this->assertStringNotContainsString('48h SLA', $cleanBody);
        $this->assertStringNotContainsString('Open complaints:', $cleanBody);
        $this->assertStringContainsString('Chat Team Bookings:', $cleanBody);
        $this->assertStringContainsString('/26/day', $cleanBody);
        $this->assertStringContainsString('Chat Team Leads', $cleanBody);
        $this->assertStringContainsString('Agent Chat QA:', $cleanBody);
        $this->assertStringNotContainsString('Complaints missing What Happened:', $cleanBody);
        $this->assertStringNotContainsString('Offers missing readiness:', $cleanBody);

        // 2. Now seed 1 complaint missing `what_happened` AND 1 active offer missing workflow ->
        //    Laden's Morning Shift Brief surfaces those Non-KPI items ONLY when open, STILL zero `48h SLA`!
        $missingWhatHappenedComplaint = StaffComplaint::create([
            'complaint_date' => '2026-12-30',
            'branch' => 'wakrah',
            'customer_name' => 'Reem',
            'category' => 'Service Quality',
            'description' => 'Issue',
            'what_happened' => '',
        ]);
        MonthlyOffer::create([
            'title' => 'January Silk Protein Promo',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'promo_price_qar' => 249,
            'branch_scope' => 'all',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'terms_and_conditions' => 'Salon branches only.',
            'flyer_status' => MonthlyOffer::FLYER_READY,
            'workflow_status' => MonthlyOffer::WORKFLOW_TO_SETUP,
            'is_active' => true,
        ]);

        $ladenBriefWithGaps = $chatService->launchSimulatorScenario($this->laden, 'morning_brief', $now);
        $gapsBody = (string) $ladenBriefWithGaps->messages->first()?->body;
        $this->assertStringNotContainsString('48h SLA', $gapsBody);
        $this->assertStringNotContainsString('Open complaints:', $gapsBody);
        $this->assertStringContainsString('Complaints missing What Happened: 1', $gapsBody);
        $this->assertStringContainsString('Offers missing readiness: 1', $gapsBody);

        // 3. Simulator page returns exact role-aware `KPIs`, `Non-KPI Operational Ownership`, and `General` groups per direct report
        $simResp = $this->actingAs($this->afnan)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'simulator']))
            ->assertOk()
            ->assertSee('<optgroup label="KPIs">', false)
            ->assertSee('<optgroup label="Non-KPI Operational Ownership">', false)
            ->assertSee('<optgroup label="General">', false);

        $byUser = $simResp->viewData('simulatorScenariosByUserId');

        $extractByGroup = static function (array $groups): array {
            $out = [];
            foreach ($groups as $g) {
                $out[$g['group']] = array_column($g['items'], 'key');
            }

            return $out;
        };

        $ladenGroups = $extractByGroup($byUser[$this->laden->id] ?? []);
        $this->assertSame(['lead_backlog', 'laden_daily_bookings', 'laden_agent_chat_qa'], $ladenGroups['kpis'] ?? []);
        $this->assertSame(['laden_complaint_what_happened', 'laden_google_reviews', 'laden_offer_readiness', 'laden_hiring_recruitment'], $ladenGroups['non_kpi'] ?? []);
        $this->assertSame(['morning_brief', 'blocker'], $ladenGroups['general'] ?? []);

        $ahanaGroups = $extractByGroup($byUser[$this->ahana->id] ?? []);
        $this->assertSame(['pos_audit', 'branch_weekly_evaluations', 'kpi_review'], $ahanaGroups['kpis'] ?? []);
        $this->assertSame(['branch_complaint_resolution', 'branch_weekly_shifts'], $ahanaGroups['non_kpi'] ?? []);

        $minalGroups = $extractByGroup($byUser[$this->minal->id] ?? []);
        $this->assertSame(['minal_inbound_queries', 'minal_dm_spot_checks'], $minalGroups['kpis'] ?? []);
        $this->assertArrayNotHasKey('non_kpi', $minalGroups);

        $ayanGroups = $extractByGroup($byUser[$ayan->id] ?? []);
        $this->assertSame(['ayan_paid_ads_roas'], $ayanGroups['kpis'] ?? []);
        $this->assertSame(['ayan_offer_ad_readiness'], $ayanGroups['non_kpi'] ?? []);

        $shaukatGroups = $extractByGroup($byUser[$shaukat->id] ?? []);
        $this->assertSame(['shaukat_legal_sla'], $shaukatGroups['kpis'] ?? []);

        // 4. 1:1 Live DB Parity: Launching `laden_complaint_what_happened` pulls the EXACT missing complaint reference
        //    from live DB and live-verifies it when fixed!
        $cmpSim = $chatService->launchSimulatorScenario($this->laden, 'laden_complaint_what_happened', $now);
        $this->assertSame(EaAutonomousFollowUpService::KEY_LADEN_COMPLAINT_WHAT_HAPPENED, $cmpSim->idempotency_key);
        $this->assertStringContainsString($missingWhatHappenedComplaint->reference_number, (string) $cmpSim->messages->first()?->body);
        $this->assertFalse($chatService->verifyThreadCompletion($cmpSim, $this->laden, $now)['verified']);

        $missingWhatHappenedComplaint->update(['what_happened' => 'Client felt hair wash temperature was too warm.']);
        $this->assertTrue($chatService->verifyThreadCompletion($cmpSim->fresh(), $this->laden, $now)['verified']);
    }

    public function test_natural_gemini_openings_met_target_bookings_and_recent_active_lead_queue_scoping(): void
    {
        $now = Carbon::create(2026, 12, 30, 15, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        /** @var EaAutonomousFollowUpService $autoService */
        $autoService = app(EaAutonomousFollowUpService::class);
        /** @var EaManagementChatService $chatService */
        $chatService = app(EaManagementChatService::class);

        // ---------------------------------------------------------------------
        // 1. Copy Sanitizer: strips `lead(s)`, `((...))`, bolding, and telemetry jargon
        // ---------------------------------------------------------------------
        $sanitized = EaManagementChatService::sanitizeNaturalCopy(
            'Hi Laden — **live CRM telemetry** shows 5 overdue lead(s) (Areeba has 2 lead(s) (2 CRM)) and 3 complaint(s).'
        );
        $this->assertStringNotContainsString('lead(s)', $sanitized);
        $this->assertStringNotContainsString('complaint(s)', $sanitized);
        $this->assertStringNotContainsString('((', $sanitized);
        $this->assertStringNotContainsString('))', $sanitized);
        $this->assertStringNotContainsString('telemetry', strtolower($sanitized));
        $this->assertStringNotContainsString('**', $sanitized);

        // ---------------------------------------------------------------------
        // 2. Already-Met Daily Bookings Target (27/26 bookings):
        //    - Autonomous midday sweep MUST skip opening a daily bookings alert!
        //    - Simulator `laden_daily_bookings` MUST celebrate warmly with NO push plan & NO hard deadline!
        // ---------------------------------------------------------------------
        for ($i = 1; $i <= 27; $i++) {
            $agentId = $i <= 14 ? $this->areeba->id : $this->zoya->id;
            $appt = Appointment::create([
                'customer_name' => "Booking Client {$i}",
                'phone' => sprintf('+9745510%04d', $i),
                'booking_date' => '2026-12-30',
                'start_time' => sprintf('%02d:00', 10 + ($i % 10)),
                'appointment_datetime' => '2026-12-30 12:00:00',
                'branch' => $i % 2 === 0 ? 'old_airport' : 'wakrah',
                'service_name' => 'Blowdry',
                'price' => 180,
                'status' => 'confirmed',
                'booking_agent_id' => $agentId,
                'booking_agent_type' => 'agent',
            ]);
            // Ensure created_at is inside today Qatar bounds
            $appt->forceFill(['created_at' => $now->copy()->subHours(2)])->saveQuietly();
        }

        // Autonomous evening sweep -> MUST skip `KEY_LADEN_DAILY_BOOKINGS` because 27 >= 26
        $eveningSweep = $autoService->run($now->copy()->setTime(18, 0), false, 'evening');
        $this->assertFalse(
            EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $this->laden->id)
                ->where('idempotency_key', EaAutonomousFollowUpService::KEY_LADEN_DAILY_BOOKINGS)
                ->exists(),
            'Autonomous mode must NEVER open a daily bookings pressure alert once target (27/26) is already met.'
        );

        // Simulator mode (human fallback first when Gemini unconfigured) -> celebrates win naturally, due_at is null
        $simBookingsFallback = $chatService->launchSimulatorScenario($this->laden, 'laden_daily_bookings', $now);
        $fallbackBody = (string) $simBookingsFallback->messages->first()?->body;
        $this->assertNull($simBookingsFallback->due_at, 'Met-target Simulator thread must not attach a hard corrective deadline.');
        $this->assertTrue((bool) ($simBookingsFallback->messages->first()?->metadata['target_met'] ?? false));
        $this->assertStringContainsString('27/26', $fallbackBody);
        $this->assertStringNotContainsString('conversion push plan', strtolower($fallbackBody));
        $this->assertStringNotContainsString('remaining to hit', strtolower($fallbackBody));

        // Now enable Gemini API and verify natural AI opening copywriting via `Http::fake()`
        config(['services.gemini.key' => 'TEST_GEMINI_KEY_NATURAL_OPENINGS']);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => 'Great work today, Laden — Areeba and Zoya already pushed past target at 27/26 bookings. Keep the energy steady through the evening shift and flag me if anything slows them down.',
                            ]],
                        ],
                    ]],
                ], 200)
                ->push(['error' => ['message' => 'Temporary 503']], 503),
        ]);

        $simBookingsAi = $chatService->launchSimulatorScenario($this->laden, 'laden_daily_bookings', $now);
        $aiMsg = $simBookingsAi->messages->first();
        $this->assertTrue((bool) ($aiMsg?->metadata['opening_ai_generated'] ?? false));
        $this->assertStringContainsString('27/26', (string) $aiMsg?->body);
        $this->assertStringNotContainsString('lead(s)', (string) $aiMsg?->body);
        $this->assertStringNotContainsString('conversion push plan', strtolower((string) $aiMsg?->body));

        // Second call returns HTTP 503 -> falls back cleanly to warm human opening (no crash, no robotic artifacts)
        $simBookingsGraceful = $chatService->launchSimulatorScenario($this->laden, 'laden_daily_bookings', $now);
        $gracefulMsg = $simBookingsGraceful->messages->first();
        $this->assertFalse((bool) ($gracefulMsg?->metadata['opening_ai_generated'] ?? true));
        $this->assertStringContainsString('27/26', (string) $gracefulMsg?->body);
        $this->assertStringNotContainsString('conversion push plan', strtolower((string) $gracefulMsg?->body));

        // Disable Gemini again for deterministic queue scoping & triage checks
        config(['services.gemini.key' => '']);

        // ---------------------------------------------------------------------
        // 3. Realistic Active Lead Scoping (Exact `/leads` CRM + Last 48h Meta Ads ONLY):
        //    Seed 60 historical unassigned Meta Ads entries from 45 days ago + 20 already-contacted
        //    CRM leads (`needful_done = 'yes'`) from 30 days ago + 2 genuine overdue CRM leads (Zoya)
        //    + 2 recent uncontacted Meta Ads leads within the last 48 hours.
        //    Active queue MUST count ONLY 4 (2 CRM overdue + 2 Meta Ads 48h) — NEVER 84!
        // ---------------------------------------------------------------------
        $oldDate = $now->copy()->subDays(45);
        for ($i = 1; $i <= 60; $i++) {
            $oldAd = AdLeadEntry::create([
                'date' => $oldDate->toDateString(),
                'customer_name' => "Historical Meta {$i}",
                'phone' => sprintf('+9745520%04d', $i),
                'category' => 'Facial',
                'status' => 'pending',
                'assigned_agent_id' => null,
            ]);
            $oldAd->forceFill([
                'created_at' => $oldDate,
                'updated_at' => $oldDate,
            ])->saveQuietly();
        }

        $oldLeadDate = $now->copy()->subDays(30);
        for ($i = 1; $i <= 20; $i++) {
            $oldLead = Lead::create([
                'phone' => sprintf('+9745530%04d', $i),
                'assigned_agent_id' => null,
                'category' => 'inquiry',
                'source' => 'WhatsApp',
                'branch' => 'old_airport',
                'service_interest' => 'Facial',
                'needful_done' => 'yes',
                'next_followup_date' => $oldLeadDate->toDateString(),
            ]);
            $oldLead->forceFill([
                'created_at' => $oldLeadDate,
                'updated_at' => $oldLeadDate,
            ])->saveQuietly();
        }

        // Seed 2 genuine pending overdue CRM leads + 2 recent Meta Ads leads (within last 48 hours)
        for ($i = 1; $i <= 2; $i++) {
            Lead::create([
                'phone' => sprintf('+9745540%04d', $i),
                'assigned_agent_id' => $this->zoya->id,
                'category' => 'follow_up',
                'source' => 'WhatsApp',
                'branch' => 'old_airport',
                'service_interest' => 'Hair Color',
                'needful_done' => null,
                'next_followup_date' => $now->copy()->subDays(2)->toDateString(),
            ]);
        }
        for ($i = 1; $i <= 2; $i++) {
            $recentAd = AdLeadEntry::create([
                'date' => $now->copy()->subDay()->toDateString(),
                'customer_name' => "Recent Meta {$i}",
                'phone' => sprintf('+9745550%04d', $i),
                'category' => 'Hair Treatment',
                'status' => 'pending',
                'assigned_agent_id' => null,
            ]);
            $recentAd->forceFill(['created_at' => $now->copy()->subDay()])->saveQuietly();
        }

        $queue = $autoService->inspectChatTeamLeadQueue($now);
        $this->assertSame(2, $queue['crm_overdue'], 'CRM overdue must match /leads Overdue tab 1:1.');
        $this->assertSame(2, $queue['recent_meta_ads_uncontacted'], 'Only Meta Ads leads within the last 48 hours should be counted.');
        $this->assertSame(4, $queue['total_breaching'], 'Historical Meta Ads older than 48h and already-contacted leads must be excluded.');
        $this->assertSame(2, $queue['unassigned_meta']);
        $this->assertFalse($queue['is_large_backlog']);
        $this->assertStringNotContainsString('lead(s)', $queue['breakdown_text']);
        $this->assertStringNotContainsString('((', $queue['breakdown_text']);
        $this->assertStringNotContainsString('))', $queue['breakdown_text']);

        $recentSim = $chatService->launchSimulatorScenario($this->laden, 'lead_backlog', $now);
        $recentBody = (string) $recentSim->messages->first()?->body;
        $this->assertStringContainsString('2 overdue CRM leads (Zoya: 2)', $recentBody);
        $this->assertStringContainsString('2 uncontacted Meta Ads leads from the last 48 hours', $recentBody);
        $this->assertStringNotContainsString('lead(s)', $recentBody);
        $this->assertStringNotContainsString('((', $recentBody);
        $this->assertStringNotContainsString('60', $recentBody);

        // ---------------------------------------------------------------------
        // 4. Large Active Backlog (50+ Recent Leads):
        //    Must instruct Laden to triage today's newest leads first + realistic batch target
        //    (NEVER demand clearing all 59 to 0 in 2 hours!)
        // ---------------------------------------------------------------------
        for ($i = 1; $i <= 55; $i++) {
            $recentSpikeAd = AdLeadEntry::create([
                'date' => $now->copy()->subDays($i % 2)->toDateString(),
                'customer_name' => "Recent Spike Meta {$i}",
                'phone' => sprintf('+9745560%04d', $i),
                'category' => 'Ramadan Deal',
                'status' => 'pending',
                'assigned_agent_id' => null,
            ]);
            $recentSpikeAd->forceFill(['created_at' => $now->copy()->subHours(4)])->saveQuietly();
        }

        $largeQueue = $autoService->inspectChatTeamLeadQueue($now);
        $this->assertSame(59, $largeQueue['total_breaching']);
        $this->assertTrue($largeQueue['is_large_backlog']);
        $this->assertGreaterThanOrEqual(20, $largeQueue['recommended_batch_target']);
        $this->assertLessThanOrEqual(40, $largeQueue['recommended_batch_target']);

        $largeSim = $chatService->launchSimulatorScenario($this->laden, 'lead_backlog', $now);
        $largeBody = (string) $largeSim->messages->first()?->body;
        $this->assertStringContainsString('59 active leads', $largeBody);
        $this->assertStringContainsString("today's newest", strtolower($largeBody));
        $this->assertStringContainsString('batch', strtolower($largeBody));
        $this->assertStringNotContainsString('cleared to 0', strtolower($largeBody));
        $this->assertStringNotContainsString('lead(s)', $largeBody);
        $this->assertStringNotContainsString('((', $largeBody);
    }

    public function test_ea_lead_counts_match_lead_management_1_to_1_and_never_say_overdue_when_zero(): void
    {
        $now = Carbon::create(2026, 12, 30, 14, 15, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);
        config(['services.gemini.key' => '']);

        $todayStr = $now->toDateString();

        // 1. Seed 29 CRM leads in `/leads` Due Today queue (26 assigned + 3 unassigned)
        for ($i = 1; $i <= 26; $i++) {
            Lead::create([
                'phone' => sprintf('+9745570%04d', $i),
                'assigned_agent_id' => $i % 2 === 0 ? $this->zoya->id : $this->areeba->id,
                'category' => 'follow_up',
                'source' => 'WhatsApp',
                'needful_done' => $i % 3 === 0 ? 'yes' : null,
                'next_followup_date' => $todayStr,
            ]);
        }
        for ($i = 1; $i <= 3; $i++) {
            Lead::create([
                'phone' => sprintf('+9745571%04d', $i),
                'assigned_agent_id' => null,
                'category' => 'inquiry',
                'source' => 'WhatsApp',
                'needful_done' => null,
                'next_followup_date' => $todayStr,
            ]);
        }

        // 2. Seed noise that MUST NOT count as `/leads` Overdue or Due Today:
        //    - 5 past-date leads already Contacted (`needful_done = 'yes'`)
        //    - 3 past-date leads already Booked (`needful_done = 'booked'`)
        //    - 4 future leads (`tomorrow`)
        //    - 6 leads with `next_followup_date = null`
        for ($i = 1; $i <= 5; $i++) {
            Lead::create([
                'phone' => sprintf('+9745572%04d', $i),
                'assigned_agent_id' => $this->zoya->id,
                'category' => 'follow_up',
                'source' => 'WhatsApp',
                'needful_done' => 'yes',
                'next_followup_date' => $now->copy()->subDays(2)->toDateString(),
            ]);
        }
        for ($i = 1; $i <= 3; $i++) {
            Lead::create([
                'phone' => sprintf('+9745573%04d', $i),
                'assigned_agent_id' => $this->areeba->id,
                'category' => 'inquiry',
                'source' => 'WhatsApp',
                'needful_done' => 'booked',
                'next_followup_date' => $now->copy()->subDays(3)->toDateString(),
            ]);
        }
        for ($i = 1; $i <= 4; $i++) {
            Lead::create([
                'phone' => sprintf('+9745574%04d', $i),
                'assigned_agent_id' => $this->zoya->id,
                'category' => 'follow_up',
                'source' => 'WhatsApp',
                'needful_done' => null,
                'next_followup_date' => $now->copy()->addDay()->toDateString(),
            ]);
        }
        for ($i = 1; $i <= 6; $i++) {
            $unscheduled = Lead::create([
                'phone' => sprintf('+9745575%04d', $i),
                'assigned_agent_id' => null,
                'category' => 'inquiry',
                'source' => 'WhatsApp',
                'needful_done' => null,
                'next_followup_date' => null,
            ]);
            Lead::where('id', $unscheduled->id)->update(['created_at' => $now->copy()->subHours(5)]);
        }

        // 3. Seed Meta Ads leads:
        //    - 12 older than 48 hours (50h and 14 days ago) -> MUST be excluded from urgent alerts!
        //    - 4 uncontacted within the last 48 hours (6h ago) -> reported SEPARATELY as `recent_meta_ads_uncontacted`!
        for ($i = 1; $i <= 12; $i++) {
            $oldTs = $i <= 6 ? $now->copy()->subHours(50) : $now->copy()->subDays(14);
            $oldMeta = AdLeadEntry::create([
                'date' => $oldTs->toDateString(),
                'customer_name' => "Old Meta {$i}",
                'phone' => sprintf('+9745576%04d', $i),
                'category' => 'Facial',
                'status' => 'pending',
                'assigned_agent_id' => null,
            ]);
            $oldMeta->forceFill(['created_at' => $oldTs, 'updated_at' => $oldTs])->saveQuietly();
        }
        for ($i = 1; $i <= 4; $i++) {
            $recentTs = $now->copy()->subHours(6);
            $recentMeta = AdLeadEntry::create([
                'date' => $recentTs->toDateString(),
                'customer_name' => "Recent 48h Meta {$i}",
                'phone' => sprintf('+9745577%04d', $i),
                'category' => 'Hair Treatment',
                'status' => 'pending',
                'assigned_agent_id' => null,
            ]);
            $recentMeta->forceFill(['created_at' => $recentTs, 'updated_at' => $recentTs])->saveQuietly();
        }

        // 4. Verify 1:1 parity against the live `/leads` (`LeadController::index()`) viewData counts
        $leadsPageResp = $this->actingAs($this->afnan)
            ->get(route('leads.index'))
            ->assertOk();

        $leadsPageOverdue = (int) $leadsPageResp->viewData('overdueCount');
        $leadsPageDueToday = (int) $leadsPageResp->viewData('dueTodayCount');
        $this->assertSame(0, $leadsPageOverdue);
        $this->assertSame(29, $leadsPageDueToday);

        /** @var EaAutonomousFollowUpService $autoService */
        $autoService = app(EaAutonomousFollowUpService::class);
        $queue = $autoService->inspectChatTeamLeadQueue($now);

        $this->assertSame($leadsPageOverdue, $queue['crm_overdue'], 'EA crm_overdue must match /leads overdueCount 1:1.');
        $this->assertSame($leadsPageDueToday, $queue['crm_due_today'], 'EA crm_due_today must match /leads dueTodayCount 1:1.');
        $this->assertSame(3, $queue['unassigned_today']);
        $this->assertSame(3, $queue['crm_unassigned']);
        $this->assertSame(4, $queue['recent_meta_ads_uncontacted'], 'Only Meta Ads leads within last 48h should be counted.');
        $this->assertSame(7, $queue['total_breaching']);
        $this->assertStringContainsString('29 due today (3 unassigned)', $queue['breakdown_text']);
        $this->assertStringContainsString('4 uncontacted Meta Ads leads from the last 48 hours', $queue['breakdown_text']);
        $this->assertStringNotContainsString('overdue', strtolower($queue['breakdown_text']));

        // 5. Verify Simulator, Autonomous Follow-Up, and Midday SLA Audit NEVER say "overdue leads" when crm_overdue === 0
        /** @var EaManagementChatService $chatService */
        $chatService = app(EaManagementChatService::class);
        $simThread = $chatService->launchSimulatorScenario($this->laden, 'lead_backlog', $now);
        $simBody = (string) $simThread->messages->first()?->body;
        $this->assertStringContainsString('29 due today (3 unassigned)', $simBody);
        $this->assertStringContainsString('4 uncontacted Meta Ads leads from the last 48 hours', $simBody);
        $this->assertStringNotContainsString('overdue', strtolower($simBody));

        $autoService->run($now, 'midday', false);
        $autoLeadThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->laden->id)
            ->where('idempotency_key', EaAutonomousFollowUpService::KEY_SALES_TEAM_LEADS_SLA)
            ->with('messages')
            ->firstOrFail();
        $autoBody = (string) $autoLeadThread->messages->first()?->body;
        $this->assertStringContainsString('29 due today (3 unassigned)', $autoBody);
        $this->assertStringContainsString('4 uncontacted Meta Ads leads from the last 48 hours', $autoBody);
        $this->assertStringNotContainsString('overdue', strtolower($autoBody));

        // Remove the auto thread so Midday SLA trigger creates a fresh one cleanly
        $autoLeadThread->delete();
        /** @var \App\Services\Ea\EaManagementTriggerService $triggerService */
        $triggerService = app(\App\Services\Ea\EaManagementTriggerService::class);
        $triggerService->runMiddaySlaAudit($now);
        $middayThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->laden->id)
            ->where('category', EaManagementThread::CATEGORY_LEAD_BACKLOG)
            ->with('messages')
            ->latest('id')
            ->firstOrFail();
        $middayBody = (string) $middayThread->messages->first()?->body;
        $this->assertStringContainsString('29 due today (3 unassigned)', $middayBody);
        $this->assertStringContainsString('4 uncontacted Meta Ads leads from the last 48 hours', $middayBody);
        $this->assertStringNotContainsString('overdue', strtolower($middayBody));

        // 6. Verify exact separated counts are passed to Gemini AND runtime zero-overdue guardrail blocks
        //    any hallucinated "overdue leads" output in both openings AND staff replies!
        config(['services.gemini.key' => 'test-zero-overdue-guard-key']);
        $capturedPrompts = [];
        \Illuminate\Support\Facades\Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$capturedPrompts) {
            $data = $request->data();
            $capturedPrompts[] = (string) ($data['contents'][0]['parts'][0]['text'] ?? json_encode($data));

            return \Illuminate\Support\Facades\Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => 'Hi Laden — you have 7 overdue leads waiting right now, please clear them.',
                        ]],
                    ],
                ]],
            ], 200);
        });

        $guardedSim = $chatService->launchSimulatorScenario($this->laden, 'lead_backlog', $now);
        $guardedBody = (string) $guardedSim->messages->first()?->body;
        $this->assertNotEmpty($capturedPrompts);
        $this->assertStringContainsString('"crm_overdue":0', $capturedPrompts[0]);
        $this->assertStringContainsString('"crm_due_today":29', $capturedPrompts[0]);
        $this->assertStringContainsString('"crm_unassigned":3', $capturedPrompts[0]);
        $this->assertStringContainsString('"recent_meta_ads_uncontacted":4', $capturedPrompts[0]);
        $this->assertStringNotContainsString('overdue leads', strtolower($guardedBody), 'Zero-overdue guardrail must reject hallucinated "overdue leads" openings.');
        $this->assertStringContainsString('29 due today (3 unassigned)', $guardedBody);

        // Staff reply when Gemini hallucinates "overdue leads" while crm_overdue === 0 -> guardrail falls back cleanly
        $replyResult = $chatService->handleStaffReply($guardedSim, $this->laden, 'What is still open in the queue right now?', false, $now);
        $guardedReplyBody = (string) ($replyResult['ea_message']->body ?? '');
        $this->assertStringNotContainsString('overdue leads', strtolower($guardedReplyBody), 'Zero-overdue guardrail must reject hallucinated "overdue leads" replies.');

        // 7. Add 2 genuine pending overdue CRM leads -> BOTH `/leads` and EA jump to 2 identically!
        Lead::create([
            'phone' => '+97455780001',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'needful_done' => null,
            'next_followup_date' => $now->copy()->subDay()->toDateString(),
        ]);
        Lead::create([
            'phone' => '+97455780002',
            'assigned_agent_id' => null,
            'category' => 'inquiry',
            'source' => 'WhatsApp',
            'needful_done' => null,
            'next_followup_date' => $now->copy()->subDays(2)->toDateString(),
        ]);

        $leadsPageResp2 = $this->actingAs($this->afnan)
            ->get(route('leads.index'))
            ->assertOk();
        $queue2 = $autoService->inspectChatTeamLeadQueue($now);

        $this->assertSame(2, (int) $leadsPageResp2->viewData('overdueCount'));
        $this->assertSame((int) $leadsPageResp2->viewData('overdueCount'), $queue2['crm_overdue']);
        $this->assertSame((int) $leadsPageResp2->viewData('dueTodayCount'), $queue2['crm_due_today']);
        $this->assertSame(4, $queue2['crm_unassigned'], '3 unassigned today + 1 unassigned overdue = 4 crm_unassigned.');
        $this->assertSame(9, $queue2['total_breaching'], '2 overdue CRM + 3 unassigned today + 4 Meta Ads 48h = 9 (zero double-counting).');
    }
}
