<?php

namespace Tests\Feature;

use App\Models\AdLeadEntry;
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
use App\Services\Ea\EaAutonomousFollowUpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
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

        // --- PASS 1: Initial Autonomous Sweep -> Opens all unmet threads ---
        $pass1 = $service->run($now, false, 'morning');
        $this->assertFalse($pass1['skipped_disabled']);
        $this->assertGreaterThanOrEqual(8, $pass1['opened']);
        $this->assertSame(0, $pass1['nudged']);
        $this->assertSame(0, $pass1['auto_resolved']);

        // Laden: missing `What Happened` + Offer Readiness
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

        // Areeba & Zoya: Lead SLA threads opened
        $this->assertTrue(
            EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $this->areeba->id)
                ->where('idempotency_key', EaAutonomousFollowUpService::KEY_CHAT_AGENT_LEADS_PREFIX . $this->areeba->id)
                ->exists()
        );
        $this->assertTrue(
            EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $this->zoya->id)
                ->where('idempotency_key', EaAutonomousFollowUpService::KEY_CHAT_AGENT_LEADS_PREFIX . $this->zoya->id)
                ->exists()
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
        $lastMsg = $ahanaComplaintThread->messages()->reorder('id', 'desc')->first();
        $this->assertNotNull($lastMsg);
        $this->assertTrue((bool) ($lastMsg->metadata['autonomous_auto_resolved'] ?? false));
        $this->assertStringContainsString('Verified live in CRM', $lastMsg->body);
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
}
