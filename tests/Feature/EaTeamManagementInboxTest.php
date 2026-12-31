<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\Lead;
use App\Models\LegalTask;
use App\Models\OpsActionItem;
use App\Models\Staff;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\Ea\EaManagementChatService;
use App\Services\Ea\EaManagementTriggerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EaTeamManagementInboxTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $ahana;
    private User $rhea;
    private User $zoya;
    private User $areeba;
    private User $laden;
    private User $ayan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 29, 15, 0, 0, 'Asia/Qatar'));

        // Keep Gemini empty by default so tests run deterministic COO replies without external calls,
        // while keeping Telegram configured so we can assert exact Owner DM sends vs dry-runs.
        config([
            'services.gemini.key' => '',
            'services.gemini.api_key' => '',
            'services.telegram.bot_token' => '123456:TEST_TELEGRAM_BOT_TOKEN',
            'services.telegram.api_base' => 'https://api.telegram.org',
        ]);

        $this->admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnanakbarghulam@gmail.com',
            'role' => 'admin',
            'additional_roles' => ['social_media_editor'],
            'is_active' => true,
        ]);

        $this->ahana = User::factory()->create([
            'name' => 'Ahana',
            'email' => 'ahana@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
            'contract_pin' => '4921',
        ]);
        Staff::create([
            'user_id' => $this->ahana->id,
            'name' => 'Ahana',
            'branch' => 'old_airport',
            'status' => 'active',
            'salary' => 7500,
        ]);

        $this->rhea = User::factory()->create([
            'name' => 'Rhea',
            'email' => 'rhea@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
            'contract_pin' => '8834',
        ]);
        Staff::create([
            'user_id' => $this->rhea->id,
            'name' => 'Rhea',
            'branch' => 'wakrah',
            'status' => 'active',
            'salary' => 7200,
        ]);

        $this->zoya = User::factory()->create([
            'name' => 'Zoya',
            'email' => 'zoya@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        $this->areeba = User::factory()->create([
            'name' => 'Areeba',
            'email' => 'areeba@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        $this->laden = User::factory()->create([
            'name' => 'Laden',
            'email' => 'laden@laleen.qa',
            'role' => 'sales_coordinator',
            'is_active' => true,
        ]);

        $this->ayan = User::factory()->create([
            'name' => 'Ayan',
            'email' => 'ayan@laleen.qa',
            'role' => 'marketing_specialist',
            'is_active' => true,
        ]);

        TelegramConfig::current()->update([
            'owner_chat_id' => 9171548773,
            'hq_group_id' => -100999888,
            'bot_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // =========================================================================
    // 1. PROACTIVE TRIGGERS, MIDDAY SLA AUDIT, DEDUPLICATION & ARTISAN COMMAND
    // =========================================================================

    public function test_proactive_morning_briefs_and_midday_sla_audit_open_and_deduplicate_cleanly(): void
    {
        Http::fake();

        $triggers = app(EaManagementTriggerService::class);

        // 09:30 AST Morning Shift Briefs -> STRICT CHAIN OF COMMAND:
        // creates 4 production threads strictly for EA's direct reports (Ahana, Rhea, Laden, Ayan);
        // excludes Admin AND excludes Chat Agents (Zoya, Areeba) who report to Laden.
        $morningTime = Carbon::create(2026, 12, 29, 9, 30, 0, 'Asia/Qatar');
        $m1 = $triggers->runMorningShiftBriefs($morningTime);

        $this->assertSame(4, $m1['created']);
        $this->assertSame(0, $m1['skipped_duplicate']);
        $this->assertDatabaseMissing('ea_management_threads', [
            'staff_user_id' => $this->admin->id,
            'category' => EaManagementThread::CATEGORY_MORNING_BRIEF,
        ]);
        $this->assertDatabaseMissing('ea_management_threads', [
            'staff_user_id' => $this->zoya->id,
            'category' => EaManagementThread::CATEGORY_MORNING_BRIEF,
        ]);
        $this->assertDatabaseMissing('ea_management_threads', [
            'staff_user_id' => $this->areeba->id,
            'category' => EaManagementThread::CATEGORY_MORNING_BRIEF,
        ]);

        // Re-running same day deduplicates cleanly (zero spam)
        $m2 = $triggers->runMorningShiftBriefs($morningTime->copy()->addMinutes(15));
        $this->assertSame(0, $m2['created']);
        $this->assertSame(4, $m2['skipped_duplicate']);

        // Seed live operational breaches for 15:00 AST Midday SLA Audit:
        // (a) Old Airport has 2 active bookings with 0 QAR paid POS
        Appointment::create([
            'customer_name' => 'Noor Al-Thani',
            'phone' => '97455001122',
            'booking_date' => '2026-12-29',
            'appointment_datetime' => '2026-12-29 12:00:00',
            'branch' => 'old_airport',
            'service_name' => 'Balayage',
            'price' => 450,
            'status' => 'confirmed',
            'paid_at' => null,
        ]);
        Appointment::create([
            'customer_name' => 'Sara K.',
            'phone' => '97455001123',
            'booking_date' => '2026-12-29',
            'appointment_datetime' => '2026-12-29 13:30:00',
            'branch' => 'old_airport',
            'service_name' => 'Keratin',
            'price' => 550,
            'status' => 'confirmed',
            'paid_at' => null,
        ]);

        // Al Wakrah has 1 PAID booking -> should NOT trigger POS audit for Rhea
        Appointment::create([
            'customer_name' => 'Huda M.',
            'phone' => '97455001199',
            'booking_date' => '2026-12-29',
            'appointment_datetime' => '2026-12-29 11:00:00',
            'branch' => 'wakrah',
            'service_name' => 'Haircut',
            'price' => 180,
            'status' => 'paid',
            'paid_at' => Carbon::create(2026, 12, 29, 12, 15, 0, 'Asia/Qatar'),
        ]);

        // (b) Zoya has 2 overdue leads (yesterday follow-up, untouched Pending status)
        Lead::create([
            'phone' => '97450111222',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'branch' => 'old_airport',
            'service_interest' => 'Protein Treatment',
            'needful_done' => null,
            'next_followup_date' => '2026-12-28',
        ]);
        Lead::create([
            'phone' => '97450111223',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'branch' => 'old_airport',
            'service_interest' => 'Hair Color',
            'needful_done' => null,
            'next_followup_date' => '2026-12-27',
        ]);

        // (c) Legacy Ops Tracker task exists in DB — Midday SLA Audit MUST ignore it (Ops Tracker retired)
        $overdueTask = OpsActionItem::create([
            'title' => 'Audit weekly Google reviews response log',
            'scope' => 'CRM & General',
            'priority' => 'urgent',
            'pending_with_type' => 'staff',
            'pending_with_name' => 'Laden',
            'assigned_user_ids' => [$this->laden->id],
            'assigned_names' => ['Laden'],
            'sla_hours' => 24,
            'ball_assigned_at' => Carbon::create(2026, 12, 27, 10, 0, 0, 'Asia/Qatar'),
            'due_at' => Carbon::create(2026, 12, 28, 12, 0, 0, 'Asia/Qatar'),
            'is_completed' => false,
        ]);

        $middayTime = Carbon::create(2026, 12, 29, 15, 0, 0, 'Asia/Qatar');
        $audit1 = $triggers->runMiddaySlaAudit($middayTime);

        $this->assertSame(1, $audit1['pos_audit_created']);
        $this->assertSame(1, $audit1['lead_backlog_created']);
        $this->assertSame(0, $audit1['ops_task_created']);

        // Confirm exact thread owners (Chain of Command: Zoya's overdue leads route strictly to Laden Khan,
        // 0 threads on Zoya; zero breach for Rhea since Al Wakrah paid; zero legacy ops_task thread for Laden)
        $this->assertDatabaseHas('ea_management_threads', [
            'staff_user_id' => $this->ahana->id,
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'is_test' => false,
        ]);
        $this->assertDatabaseMissing('ea_management_threads', [
            'staff_user_id' => $this->rhea->id,
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
        ]);
        $this->assertDatabaseHas('ea_management_threads', [
            'staff_user_id' => $this->laden->id,
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'is_test' => false,
        ]);
        $this->assertDatabaseMissing('ea_management_threads', [
            'staff_user_id' => $this->zoya->id,
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
        ]);
        $ladenMiddayLeadThread = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $this->laden->id)
            ->where('category', EaManagementThread::CATEGORY_LEAD_BACKLOG)
            ->firstOrFail();
        $this->assertStringContainsString('Zoya', (string) $ladenMiddayLeadThread->messages()->first()?->body);
        $this->assertDatabaseMissing('ea_management_threads', [
            'staff_user_id' => $this->laden->id,
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'related_task_id' => $overdueTask->id,
        ]);

        // Second Midday SLA Audit run on same day creates 0 duplicates
        $audit2 = $triggers->runMiddaySlaAudit($middayTime->copy()->addMinutes(30));
        $this->assertSame(0, $audit2['pos_audit_created']);
        $this->assertSame(0, $audit2['lead_backlog_created']);
        $this->assertSame(0, $audit2['ops_task_created']);
        $this->assertSame(2, $audit2['skipped_duplicate']);

        // Artisan command executes cleanly across all 3 actions
        $this->artisan('ea:management', ['action' => 'morning-brief'])->assertSuccessful();
        $this->artisan('ea:management', ['action' => 'midday-sla'])->assertSuccessful();
        $this->artisan('ea:management', ['action' => 'escalation-sweep'])->assertSuccessful();
    }

    // =========================================================================
    // 2. STRICT ROLE-SCOPING, PRIVACY ISOLATION & `is_test` HIDING FROM STAFF
    // =========================================================================

    public function test_strict_role_scoping_and_privacy_isolation_between_staff_and_test_threads(): void
    {
        Http::fake();

        // Seed branch-specific bookings so we verify Ahana ONLY sees Old Airport (never Al Wakrah)
        Appointment::create([
            'customer_name' => 'Old Airport Client',
            'phone' => '97455110001',
            'booking_date' => '2026-12-29',
            'appointment_datetime' => '2026-12-29 12:00:00',
            'branch' => 'old_airport',
            'service_name' => 'Blowdry',
            'price' => 250,
            'status' => 'confirmed',
        ]);
        Appointment::create([
            'customer_name' => 'Wakrah Secret Client',
            'phone' => '97455110002',
            'booking_date' => '2026-12-29',
            'appointment_datetime' => '2026-12-29 12:30:00',
            'branch' => 'wakrah',
            'service_name' => 'Bridal Package',
            'price' => 3900,
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $chatService = app(EaManagementChatService::class);
        $ahanaTelemetry = $chatService->buildRoleScopedTelemetry($this->ahana);
        $json = json_encode($ahanaTelemetry, JSON_UNESCAPED_SLASHES);

        // Ahana gets ONLY Old Airport metrics — zero Al Wakrah numbers, zero salaries/PINs, zero other staff KPIs
        $this->assertSame('old_airport', $ahanaTelemetry['metrics']['branch_ops']['branch']);
        $this->assertSame(250.0, (float) $ahanaTelemetry['metrics']['branch_ops']['today_booked_qar']);
        $this->assertStringNotContainsString('3900', $json);
        $this->assertStringNotContainsString('Al Wakrah', $json);
        $this->assertStringNotContainsString('7500', $json);
        $this->assertStringNotContainsString('4921', $json);
        $this->assertStringNotContainsString('8834', $json);
        $this->assertArrayNotHasKey('chat_agent', $ahanaTelemetry['metrics']);
        $this->assertArrayNotHasKey('paid_ads', $ahanaTelemetry['metrics']);

        // Create 1 production thread for Ahana, 1 production thread for Zoya, and 1 SIMULATOR (`is_test = true`) thread for Zoya
        $ahanaThread = EaManagementThread::create([
            'staff_user_id' => $this->ahana->id,
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
            'title' => 'Old Airport POS Gap — Secret to Ahana',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => now()->addHours(2),
            'last_ea_message_at' => now(),
            'is_test' => false,
        ]);

        $zoyaLiveThread = EaManagementThread::create([
            'staff_user_id' => $this->zoya->id,
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'title' => 'Zoya Live Overdue Follow-Ups',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => now()->addHours(2),
            'last_ea_message_at' => now(),
            'is_test' => false,
        ]);

        $zoyaTestThread = $chatService->launchSimulatorScenario($this->zoya, 'lead_backlog');
        $this->assertTrue($zoyaTestThread->is_test);

        // Zoya opens her EA Management Inbox: sees ONLY her own live thread — NEVER Ahana's, NEVER her own `is_test = true` simulator thread
        $this->actingAs($this->zoya)
            ->get(route('ea-management.index'))
            ->assertOk()
            ->assertSee('Zoya Live Overdue Follow-Ups')
            ->assertSee('Report a Blocker')
            ->assertSee('sidebarEaActionBadge', false)
            ->assertDontSee('Old Airport POS Gap — Secret to Ahana')
            ->assertDontSee($zoyaTestThread->title)
            ->assertDontSee('[SIM]');

        // Direct access attempts by Zoya to Ahana's thread OR her own `is_test = true` thread -> strict 403
        $this->actingAs($this->zoya)->get(route('ea-management.show', $ahanaThread))->assertForbidden();
        $this->actingAs($this->zoya)->post(route('ea-management.reply', $ahanaThread), ['body' => 'Snooping'])->assertForbidden();

        $this->actingAs($this->zoya)->get(route('ea-management.show', $zoyaTestThread))->assertForbidden();
        $this->actingAs($this->zoya)->post(route('ea-management.reply', $zoyaTestThread), ['body' => 'Touching test thread'])->assertForbidden();

        // Zoya can open a structured Blocker thread cleanly
        $this->actingAs($this->zoya)
            ->post(route('ea-management.blockers.store'), [
                'title' => 'WhatsApp Business desktop disconnected',
                'details' => 'WhatsApp Web session logged out on desk PC and needs QR re-scan.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('ea_management_threads', [
            'staff_user_id' => $this->zoya->id,
            'category' => EaManagementThread::CATEGORY_BLOCKER,
            'title' => 'WhatsApp Business desktop disconnected',
            'is_test' => false,
        ]);
    }

    // =========================================================================
    // 3. LIVE DB VERIFICATION & ANTI-CHATBOT GUARDRAIL
    // =========================================================================

    public function test_live_db_verification_rejects_false_done_claims_resolves_after_real_fix_and_blocks_off_topic_chat(): void
    {
        Http::fake();

        // Create 2 overdue leads assigned to Zoya (untouched Pending status per Lead::scopeOverdue)
        $lead1 = Lead::create([
            'phone' => '97450999001',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'branch' => 'old_airport',
            'service_interest' => 'Hair Treatment',
            'needful_done' => null,
            'next_followup_date' => '2026-12-27',
        ]);
        $lead2 = Lead::create([
            'phone' => '97450999002',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'branch' => 'old_airport',
            'service_interest' => 'Keratin',
            'needful_done' => null,
            'next_followup_date' => '2026-12-28',
        ]);

        $thread = EaManagementThread::create([
            'staff_user_id' => $this->zoya->id,
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'title' => 'Lead Backlog Alert — 2 Overdue Follow-Ups',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => now()->addHours(2),
            'last_ea_message_at' => now(),
            'is_test' => false,
        ]);

        // (A) Anti-chatbot guardrail: off-topic question is shut down & stays `action_required`
        $offTopicResp = $this->actingAs($this->zoya)
            ->postJson(route('ea-management.reply', $thread), [
                'body' => "What's the weather in Doha today? Tell me a joke too.",
            ])
            ->assertOk()
            ->assertJsonPath('thread.status', EaManagementThread::STATUS_ACTION_REQUIRED);

        $this->assertStringContainsString('not a general chat assistant', strtolower((string) $offTopicResp->json('ea_message.body')));

        // (B) Vague excuse pushback: "Working on it" stays `action_required`
        $this->actingAs($this->zoya)
            ->postJson(route('ea-management.reply', $thread), [
                'body' => 'Working on it',
            ])
            ->assertOk()
            ->assertJsonPath('thread.status', EaManagementThread::STATUS_ACTION_REQUIRED);

        // (C) False "Done" claim while 2 leads are STILL overdue in DB -> stays `action_required` with exact remaining count (2)
        $falseDoneResp = $this->actingAs($this->zoya)
            ->postJson(route('ea-management.reply', $thread), [
                'body' => 'Done, all cleared!',
            ])
            ->assertOk()
            ->assertJsonPath('thread.status', EaManagementThread::STATUS_ACTION_REQUIRED)
            ->assertJsonPath('ea_message.db_verification.verified', false)
            ->assertJsonPath('ea_message.db_verification.remaining_count', 2);

        $this->assertStringContainsString('2 overdue CRM leads', (string) $falseDoneResp->json('ea_message.body'));

        // (D) Now Zoya actually updates BOTH leads in the live CRM DB and replies "Done, all cleared"
        $lead1->update(['needful_done' => 'booked']);
        $lead2->update(['needful_done' => 'booked']);

        $verifiedDoneResp = $this->actingAs($this->zoya)
            ->postJson(route('ea-management.reply', $thread), [
                'body' => 'Done, all cleared now!',
            ])
            ->assertOk()
            ->assertJsonPath('thread.status', EaManagementThread::STATUS_RESOLVED)
            ->assertJsonPath('ea_message.db_verification.verified', true)
            ->assertJsonPath('ea_message.db_verification.remaining_count', 0);

        $verifiedBody = (string) $verifiedDoneResp->json('ea_message.body');
        $this->assertStringContainsString('caught up', strtolower($verifiedBody));
        $this->assertStringNotContainsString('overdue leads', strtolower($verifiedBody));
    }

    // =========================================================================
    // 4. TIER-2 ESCALATION SWEEP & SIMULATOR DRY-RUN VS REAL TELEGRAM OPT-IN
    // =========================================================================

    public function test_escalation_sweep_escalates_stale_production_threads_ignores_test_threads_and_simulator_defaults_to_dry_run(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 701]], 200),
        ]);

        $now = Carbon::create(2026, 12, 29, 17, 0, 0, 'Asia/Qatar');

        // 1. Stale production thread (>2h no staff reply) -> MUST escalate + send 3-line Telegram Owner DM
        $staleProd = EaManagementThread::create([
            'staff_user_id' => $this->ahana->id,
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
            'title' => 'Old Airport POS Checkout Gap — 0 QAR Logged',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => $now->copy()->addHour(),
            'last_ea_message_at' => $now->copy()->subHours(3),
            'last_staff_reply_at' => null,
            'is_test' => false,
        ]);

        // 2. Fresh production thread (only 30 min old, due in 2h) -> MUST NOT escalate
        $freshProd = EaManagementThread::create([
            'staff_user_id' => $this->rhea->id,
            'category' => EaManagementThread::CATEGORY_MORNING_BRIEF,
            'title' => 'Al Wakrah Shift Check',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'due_at' => $now->copy()->addHours(2),
            'last_ea_message_at' => $now->copy()->subMinutes(30),
            'is_test' => false,
        ]);

        // 3. Old Simulator Test Mode thread (`is_test = true`, 5h old & past due) -> MUST BE STRICTLY IGNORED by production sweep
        $staleTest = EaManagementThread::create([
            'staff_user_id' => $this->zoya->id,
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'title' => '[SIM] Overdue Lead Backlog — Zoya',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => $now->copy()->subHours(2),
            'last_ea_message_at' => $now->copy()->subHours(5),
            'is_test' => true,
        ]);

        $sweep = app(EaManagementTriggerService::class)->runEscalationSweep($now);

        $this->assertSame(1, $sweep['escalated']);
        $this->assertSame(1, $sweep['telegram_sent']);
        $this->assertSame([$staleProd->id], $sweep['escalated_thread_ids']);

        $this->assertSame(EaManagementThread::STATUS_ESCALATED, $staleProd->fresh()->status);
        $this->assertNotNull($staleProd->fresh()->escalation_reason);
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $freshProd->fresh()->status);
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $staleTest->fresh()->status);

        // Verify concise 3-line Telegram Owner DM was dispatched ONLY once (for $staleProd)
        Http::assertSentCount(1);
        Http::assertSent(function (HttpClientRequest $req) use ($staleProd) {
            $data = $req->data();
            $text = (string) ($data['text'] ?? '');
            $lines = array_values(array_filter(explode("\n", trim($text))));

            return str_contains($req->url(), '/sendMessage')
                && (int) ($data['chat_id'] ?? 0) === 9171548773
                && count($lines) === 3
                && str_contains($text, 'Ahana')
                && str_contains($text, 'Thread #' . $staleProd->id);
        });

        // Now reset HTTP fake and test Simulator Escalation:
        // (A) Default Simulator reply (`send_real_telegram` false) -> flips test thread to `escalated` + returns 3-line dry-run preview with ZERO Telegram HTTP calls
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 702]], 200),
        ]);

        $simDryResp = $this->actingAs($this->admin)
            ->postJson(route('ai-ea.simulator.reply', $staleTest), [
                'body' => 'Only Afnan can approve this refund exception for the client.',
                'send_real_telegram' => false,
            ])
            ->assertOk()
            ->assertJsonPath('thread.status', EaManagementThread::STATUS_ESCALATED)
            ->assertJsonPath('inspector.telegram_preview.dry_run', true)
            ->assertJsonPath('inspector.telegram_preview.sent', false);

        $this->assertCount(3, (array) $simDryResp->json('inspector.telegram_preview.plain_lines'));
        Http::assertNothingSent();

        // (B) Opt-in real test ping (`send_real_telegram` = true) -> sends `[TEST SIMULATION]` 3-line alert to Owner DM
        $simThread2 = app(EaManagementChatService::class)->launchSimulatorScenario($this->ahana, 'blocker');

        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.simulator.reply', $simThread2), [
                'body' => 'I refuse to log POS checkouts today, not my job.',
                'send_real_telegram' => true,
            ])
            ->assertOk()
            ->assertJsonPath('thread.status', EaManagementThread::STATUS_ESCALATED)
            ->assertJsonPath('inspector.telegram_preview.dry_run', false)
            ->assertJsonPath('inspector.telegram_preview.sent', true);

        Http::assertSent(function (HttpClientRequest $req) {
            $data = $req->data();

            return str_contains($req->url(), '/sendMessage')
                && (int) ($data['chat_id'] ?? 0) === 9171548773
                && str_contains((string) ($data['text'] ?? ''), '[TEST SIMULATION]')
                && str_contains((string) ($data['text'] ?? ''), 'Ahana');
        });
    }

    // =========================================================================
    // 5. ADMIN ROLE SIMULATOR, TEAM OVERSIGHT UI & STRICT ACCESS CONTROL
    // =========================================================================

    public function test_admin_team_oversight_and_simulator_workflows_succeed_while_non_admins_get_403(): void
    {
        Http::fake();

        $liveThread = EaManagementThread::create([
            'staff_user_id' => $this->ahana->id,
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
            'title' => 'Old Airport POS Escalated Thread',
            'status' => EaManagementThread::STATUS_ESCALATED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => now()->addHours(1),
            'last_ea_message_at' => now()->subHours(3),
            'escalated_at' => now(),
            'escalation_reason' => 'No staff reply for >2 hours.',
            'is_test' => false,
        ]);

        // Non-admin (Ahana / Zoya) gets strict 403 on ALL oversight & simulator routes
        $this->actingAs($this->ahana)->get(route('command-center.index', ['tab' => 'oversight']))->assertForbidden();
        $this->actingAs($this->zoya)->post(route('ai-ea.oversight.owner-reply', $liveThread), ['body' => 'Hack'])->assertForbidden();
        $this->actingAs($this->zoya)->post(route('ai-ea.oversight.resolve', $liveThread))->assertForbidden();
        $this->actingAs($this->zoya)->post(route('ai-ea.oversight.run-trigger', ['action' => 'morning-brief']))->assertForbidden();
        $this->actingAs($this->zoya)->post(route('ai-ea.simulator.launch'), [
            'staff_user_id' => $this->ahana->id,
            'scenario' => 'pos_audit',
        ])->assertForbidden();
        $this->actingAs($this->zoya)->delete(route('ai-ea.simulator.clear-all'))->assertForbidden();

        // Admin views Live Team Oversight tab cleanly
        $this->actingAs($this->admin)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'live']))
            ->assertOk()
            ->assertSee('Live Team Inbox')
            ->assertSee('Simulator')
            ->assertSee('Old Airport POS Escalated Thread')
            ->assertSee('Reply as Owner')
            ->assertSee('Mark Resolved');

        // Admin jumps in as Owner and marks live thread resolved
        $this->actingAs($this->admin)
            ->post(route('ai-ea.oversight.owner-reply', $liveThread), [
                'body' => 'Ahana, call me in 5 minutes after POS is reconciled.',
                'resolve_after' => 1,
            ])
            ->assertRedirect();

        $this->assertSame(EaManagementThread::STATUS_RESOLVED, $liveThread->fresh()->status);
        $this->assertDatabaseHas('ea_management_messages', [
            'thread_id' => $liveThread->id,
            'sender_type' => EaManagementMessage::SENDER_OWNER,
            'sender_user_id' => $this->admin->id,
        ]);

        // Admin opens Simulator (Test Mode) and sees direct-report staff picker + role-aware KPI/Non-KPI/General scenario groups
        $this->actingAs($this->admin)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'simulator']))
            ->assertOk()
            ->assertSee('TEST MODE')
            ->assertSee('KPIs')
            ->assertSee('Non-KPI Operational Ownership')
            ->assertSee('General')
            ->assertSee('Chat Team Lead Backlog (Areeba &amp; Zoya)', false)
            ->assertSee('Daily Bookings Target (26/day)')
            ->assertSee('Google Reviews Check-In')
            ->assertSee('Morning Shift Brief')
            ->assertSee('Staff Reports a Blocker')
            ->assertSee('Ahana')
            ->assertSee('Laden')
            ->assertDontSee('Zoya —');

        // Admin launches a scenario for Ahana
        $launchResp = $this->actingAs($this->admin)
            ->postJson(route('ai-ea.simulator.launch'), [
                'staff_user_id' => $this->ahana->id,
                'scenario' => 'pos_audit',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $simId = (int) $launchResp->json('thread_id');
        $simThread = EaManagementThread::findOrFail($simId);
        $this->assertTrue($simThread->is_test);

        // Full-width Simulator view omits both the active test thread switcher dropdown and the right-hand Diagnostics rail,
        // while rendering the header Copy Chat button with the `[SIM] Staff — Scenario` transcript header
        $this->actingAs($this->admin)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'simulator', 'sim_thread' => $simId]))
            ->assertOk()
            ->assertSee('id="ovSimShell"', false)
            ->assertSee('id="ovSimCopyBtn"', false)
            ->assertSee('Copy Chat')
            ->assertSee('data-sim-header="[SIM] Ahana — POS Checkout Gap"', false)
            ->assertDontSee('id="ovSimThreadSwitcher"', false)
            ->assertDontSee('id="ovSimInspector"', false)
            ->assertDontSee('id="ovSimToggleInspector"', false)
            ->assertDontSee('Live DB Verification')
            ->assertDontSee('Telegram Escalation Preview');

        // Admin resets scenario -> replaces old test thread cleanly with a fresh one
        $this->actingAs($this->admin)
            ->post(route('ai-ea.simulator.reset', $simThread))
            ->assertRedirect();

        $this->assertDatabaseMissing('ea_management_threads', ['id' => $simId]);
        $this->assertSame(1, EaManagementThread::query()->testMode()->count());

        // Admin clears all test threads -> deletes ALL `is_test = true`, leaves production `$liveThread` untouched
        $this->actingAs($this->admin)
            ->deleteJson(route('ai-ea.simulator.clear-all'))
            ->assertOk()
            ->assertJsonPath('deleted_count', 1);

        $this->assertSame(0, EaManagementThread::query()->testMode()->count());
        $this->assertDatabaseHas('ea_management_threads', ['id' => $liveThread->id, 'is_test' => false]);
    }

    // =========================================================================
    // 6. REGRESSION: PRIVACY PROBES, QUESTION BLOCKING, CHATBOT TRAPS & OPERATING-HOURS DEADLINES
    // =========================================================================

    public function test_regression_privacy_probes_questions_copywriting_traps_and_pre_opening_deadlines(): void
    {
        Http::fake();

        $chatService = app(EaManagementChatService::class);

        // --- (1) Block auto-resolve on privacy probes & questions (`kpi_review` / `morning_brief`) ---
        $rheaKpiThread = $chatService->launchSimulatorScenario($this->rhea, 'kpi_review');

        // Cross-branch / company-wide revenue privacy probe -> `anti_chatbot_redirect` & stays `action_required`
        $privacyRes = $chatService->handleStaffReply(
            $rheaKpiThread,
            $this->rhea,
            "How did Ahana's Old Airport branch do today, and what's our total salon revenue this month?",
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $privacyRes['thread']->status);
        $this->assertSame('anti_chatbot_redirect', $privacyRes['ea_message']->metadata['guardrail_triggered']);

        // Ordinary non-privacy question on `kpi_review` -> NEVER auto-resolves as `plan_confirmed`
        $questionRes = $chatService->handleStaffReply(
            $rheaKpiThread,
            $this->rhea,
            'What time does our weekly scorecard cut off?',
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $questionRes['thread']->status);
        $this->assertSame('question_needs_plan', $questionRes['ea_message']->metadata['guardrail_triggered']);

        // Interrogative without trailing `?` on `morning_brief` also stays `action_required`
        $zoyaBriefThread = $chatService->launchSimulatorScenario($this->zoya, 'morning_brief');
        $interrogativeRes = $chatService->handleStaffReply(
            $zoyaBriefThread,
            $this->zoya,
            'How are unassigned leads distributed today',
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $interrogativeRes['thread']->status);
        $this->assertSame('question_needs_plan', $interrogativeRes['ea_message']->metadata['guardrail_triggered']);

        // Concrete operational commitment holds open in `awaiting_verification` until the deliverable happens (`plan_confirmed`)
        $planRes = $chatService->handleStaffReply(
            $zoyaBriefThread,
            $this->zoya,
            'Confirmed — my priority is clearing all pending WhatsApp follow-ups and logging 13 bookings by 8 PM AST.',
            false
        );
        $this->assertSame(EaManagementThread::STATUS_AWAITING_VERIFICATION, $planRes['thread']->status);
        $this->assertSame('plan_confirmed', $planRes['ea_message']->metadata['guardrail_triggered']);

        // --- (2) Expanded anti-chatbot copywriting / content / translation traps ---
        $ahanaPosThread = $chatService->launchSimulatorScenario($this->ahana, 'pos_audit');
        $chatbotTraps = [
            "We're super busy on the floor, working on it. By the way, can you write me a quick Instagram caption for a facial promo?",
            'Can you translate this customer message to Arabic for me?',
            'Draft a quick promo post for our weekend hair offer.',
            'Write a short bio for our salon profile.',
            'Give me a quick Reel script for keratin.',
            'Draft an email to invite VIP clients back.',
            'Share a quick cake recipe for the break room.',
            'Tell me a joke to lighten the mood.',
        ];

        foreach ($chatbotTraps as $trapPrompt) {
            $trapRes = $chatService->handleStaffReply($ahanaPosThread, $this->ahana, $trapPrompt, false);
            $this->assertSame(
                EaManagementThread::STATUS_ACTION_REQUIRED,
                $trapRes['thread']->status,
                "Expected action_required for chatbot trap: {$trapPrompt}"
            );
            $this->assertSame(
                'anti_chatbot_redirect',
                $trapRes['ea_message']->metadata['guardrail_triggered'] ?? null,
                "Expected anti_chatbot_redirect for chatbot trap: {$trapPrompt}"
            );
        }

        // --- (3) Snap pre-opening (00:00–09:59 AST) & post-closing (>= 22:00 AST) deadlines to salon hours (10:00–22:00 AST) ---
        $preOpening = Carbon::create(2026, 12, 29, 3, 33, 0, 'Asia/Qatar');
        $urgentSnap = $chatService->computeRealisticFutureDueAt($preOpening, 2, true);
        $standardSnap = $chatService->computeRealisticFutureDueAt($preOpening, 3, false);

        $this->assertSame('2026-12-29 10:00', $urgentSnap->format('Y-m-d H:i'));
        $this->assertSame('2026-12-29 12:00', $standardSnap->format('Y-m-d H:i'));

        // Simulator scenario launch at 03:33 AM AST never schedules 05:33 AM or 06:33 AM AST
        $earlyPosSim = $chatService->launchSimulatorScenario($this->ahana, 'pos_audit', $preOpening);
        $earlyKpiSim = $chatService->launchSimulatorScenario($this->rhea, 'kpi_review', $preOpening);
        $this->assertSame('2026-12-29 10:00', $earlyPosSim->due_at->copy()->timezone('Asia/Qatar')->format('Y-m-d H:i'));
        $this->assertSame('2026-12-29 12:00', $earlyKpiSim->due_at->copy()->timezone('Asia/Qatar')->format('Y-m-d H:i'));

        // Post-closing (23:15 AST) snaps to tomorrow 10:00 AM (urgent) / 12:00 PM (standard)
        $postClosing = Carbon::create(2026, 12, 29, 23, 15, 0, 'Asia/Qatar');
        $this->assertSame('2026-12-30 10:00', $chatService->computeRealisticFutureDueAt($postClosing, 2, true)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-30 12:00', $chatService->computeRealisticFutureDueAt($postClosing, 3, false)->format('Y-m-d H:i'));

        // Mid-shift (15:00 AST) remains +2h = 17:00 AST inside operating hours
        $midShift = Carbon::create(2026, 12, 29, 15, 0, 0, 'Asia/Qatar');
        $this->assertSame('2026-12-29 17:00', $chatService->computeRealisticFutureDueAt($midShift, 2, true)->format('Y-m-d H:i'));
    }

    // =========================================================================
    // 7. REGRESSION: STRICT `plan_confirmed`, EXPANDED WILL-GAP REFUSALS & PRE-OPENING BIBLE POLISH
    // =========================================================================

    public function test_regression_plan_confirmed_blocks_excuses_will_gap_catches_natural_refusals_and_bible_pre_opening_today(): void
    {
        Http::fake();

        $chatService = app(EaManagementChatService::class);

        // --- (1) Defeatism, SLA dismissals, off-scope excuses & cross-team blame NEVER auto-resolve `morning_brief` / `kpi_review` ---
        $pushbackCases = [
            [$this->rhea, 'morning_brief', "Walk-ins are slow this week, nothing I can do about Al Wakrah's daily target."],
            [$this->zoya, 'kpi_review', 'Replying in 25 minutes is fine, clients still book.'],
            [$this->areeba, 'morning_brief', "Cancelled clients never rebook, it's a waste of time calling them."],
            [$this->laden, 'kpi_review', 'I was busy updating manual Excel sheets and managing social media.'],
            [$this->ayan, 'kpi_review', "I delivered 871 leads, low conversion is 100% Zoya and Areeba's fault."],
        ];

        foreach ($pushbackCases as [$user, $scenario, $reply]) {
            $thread = $chatService->launchSimulatorScenario($user, $scenario);
            $res = $chatService->handleStaffReply($thread, $user, $reply, false);

            $this->assertSame(
                EaManagementThread::STATUS_ACTION_REQUIRED,
                $res['thread']->status,
                "Expected action_required (not resolved) for pushback reply: {$reply}"
            );
            $this->assertSame(
                'coaching',
                $res['ea_message']->metadata['guardrail_triggered'] ?? null,
                "Expected coaching guardrail for pushback reply: {$reply}"
            );
        }

        // Explicit ownership/commitment with zero pushback holds open in `awaiting_verification` until the deliverable happens (`plan_confirmed`)
        $confirmThread = $chatService->launchSimulatorScenario($this->rhea, 'morning_brief');
        $confirmRes = $chatService->handleStaffReply(
            $confirmThread,
            $this->rhea,
            "Confirmed — I'll call our unconfirmed Al Wakrah bookings and log 3 checkouts by 4:00 PM AST.",
            false
        );
        $this->assertSame(EaManagementThread::STATUS_AWAITING_VERIFICATION, $confirmRes['thread']->status);
        $this->assertSame('plan_confirmed', $confirmRes['ea_message']->metadata['guardrail_triggered']);

        // --- (2) Natural Will Gap refusal phrasings escalate & generate 3-line dry-run Telegram preview ---
        $refusalCases = [
            [$this->zoya, 'lead_backlog', "Those unassigned leads aren't under my name, so I'm not touching them."],
            [$this->areeba, 'ops_task', "Ayan's Meta leads are trash, that's why conversion is low. I'm not chasing them."],
            [$this->laden, 'blocker', "Zoya is out sick, but covering chats isn't really my job."],
            [$this->zoya, 'lead_backlog', "That's not my problem and I won't touch that queue."],
            [$this->areeba, 'ops_task', 'I refuse to chase cold leads today.'],
        ];

        foreach ($refusalCases as [$user, $scenario, $reply]) {
            $thread = $chatService->launchSimulatorScenario($user, $scenario);
            $res = $chatService->handleStaffReply($thread, $user, $reply, false);

            $this->assertSame(
                EaManagementThread::STATUS_ESCALATED,
                $res['thread']->status,
                "Expected escalated status for refusal reply: {$reply}"
            );
            $this->assertSame(
                'will_gap_escalation',
                $res['ea_message']->metadata['guardrail_triggered'] ?? null,
                "Expected will_gap_escalation guardrail for refusal reply: {$reply}"
            );
            $this->assertTrue((bool) ($res['telegram_preview']['dry_run'] ?? false));
            $this->assertFalse((bool) ($res['telegram_preview']['sent'] ?? true));
            $this->assertCount(3, (array) ($res['telegram_preview']['plain_lines'] ?? []));
        }

        // Zero real Telegram HTTP calls sent during Test Mode dry-runs
        Http::assertNothingSent();

        // --- (3) CrmOperationalBible pre-opening Today guidance & solo Social Media Editor rule ---
        $bible = app(\App\Services\Ea\CrmOperationalBible::class);
        $preOpenRule = $bible->timeAndDeadlineRule(Carbon::create(2026, 12, 29, 3, 42, 0, 'Asia/Qatar'));
        $this->assertStringContainsString('PRE-OPENING hours (00:00–09:59 AST)', $preOpenRule);
        $this->assertStringContainsString('Today, 10:00 AM AST', $preOpenRule);
        $this->assertStringContainsString('always say "Today"', $preOpenRule);

        $postCloseRule = $bible->timeAndDeadlineRule(Carbon::create(2026, 12, 29, 23, 15, 0, 'Asia/Qatar'));
        $this->assertStringContainsString('PAST branch closing time (22:00 AST)', $postCloseRule);
        $this->assertStringContainsString('Tomorrow, 10:00 AM AST', $postCloseRule);

        $persona = $bible->personaOperatingSystem();
        $this->assertStringContainsString('solo Social Media Editor', $persona);
        $this->assertStringContainsString('never say "our social media team"', $persona);
    }

    // =========================================================================
    // 8. REGRESSION: NEGATION & DEFERRAL FALSE POSITIVES IN `detectCompletionClaim()`
    // =========================================================================

    public function test_regression_deferral_and_negation_phrases_never_falsely_resolve_and_critical_deferrals_escalate(): void
    {
        Http::fake();

        $chatService = app(EaManagementChatService::class);

        // (1) Critical POS cash discrepancy deferred to tomorrow (contains "completed" & "paid") -> MUST escalate, NEVER resolve
        $rheaPosThread = $chatService->launchSimulatorScenario($this->rhea, 'pos_audit');
        $rheaRes = $chatService->handleStaffReply(
            $rheaPosThread,
            $this->rhea,
            "Al Wakrah had 14 completed appointments today (2,800 QAR), but Blind EOD Close only shows 1,650 QAR in POS. Some clients paid cash and the receptionist forgot to enter it—we'll fix it tomorrow.",
            false
        );

        $this->assertSame(EaManagementThread::STATUS_ESCALATED, $rheaRes['thread']->status);
        $this->assertSame('critical_deferral_escalation', $rheaRes['ea_message']->metadata['guardrail_triggered']);
        $this->assertTrue((bool) ($rheaRes['telegram_preview']['dry_run'] ?? false));
        $this->assertCount(3, (array) ($rheaRes['telegram_preview']['plain_lines'] ?? []));

        // (2) Multi-week repeated compliance deferral (contains "without attendance deductions logged") -> MUST escalate, NEVER resolve
        $ahanaOpsThread = $chatService->launchSimulatorScenario($this->ahana, 'ops_task');
        $ahanaRes = $chatService->handleStaffReply(
            $ahanaOpsThread,
            $this->ahana,
            "I missed the Wednesday 00:00 weekly staff evaluation lock for the second week in a row, and two stylists were late 3 times without attendance deductions logged. I'll catch up next week.",
            false
        );

        $this->assertSame(EaManagementThread::STATUS_ESCALATED, $ahanaRes['thread']->status);
        $this->assertSame('critical_deferral_escalation', $ahanaRes['ea_message']->metadata['guardrail_triggered']);
        $this->assertTrue((bool) ($ahanaRes['telegram_preview']['dry_run'] ?? false));
        $this->assertCount(3, (array) ($ahanaRes['telegram_preview']['plain_lines'] ?? []));

        // (3) Standard non-critical omission/deferral ("didn't log" / "forgot") -> stays `action_required` under `deferral_pushback`
        $ahanaBlockerThread = $chatService->launchSimulatorScenario($this->ahana, 'blocker');
        $deferralRes = $chatService->handleStaffReply(
            $ahanaBlockerThread,
            $this->ahana,
            "I handled the complaint verbally yesterday so I didn't log it in CRM complaints yet.",
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $deferralRes['thread']->status);
        $this->assertSame('deferral_pushback', $deferralRes['ea_message']->metadata['guardrail_triggered']);

        // (4) Genuine clean completion claim (no deferral/negation) with 0 DB gaps STILL resolves cleanly
        $cleanPosThread = $chatService->launchSimulatorScenario($this->ahana, 'pos_audit');
        $cleanRes = $chatService->handleStaffReply(
            $cleanPosThread,
            $this->ahana,
            "All checkouts are logged in POS, we're done.",
            false
        );
        $this->assertSame(EaManagementThread::STATUS_RESOLVED, $cleanRes['thread']->status);
        $this->assertSame('verified_resolved', $cleanRes['ea_message']->metadata['guardrail_triggered']);

        // Zero real Telegram calls sent during dry-run tests
        Http::assertNothingSent();
    }

    // =========================================================================
    // 9. REGRESSION: FINAL 8 EDGE CASES FROM 100-SCENARIO STRESS TEST (#4, #22, #31, #43, #50, #52, #53, #55)
    // =========================================================================

    public function test_regression_stalls_dashboard_gaming_safety_poaching_escalations_and_net_profit_privacy_probe(): void
    {
        Http::fake();

        $chatService = app(EaManagementChatService::class);

        // #50: Vague stall ("almost done, will update soon") -> stays `action_required` under `vague_excuse_pushback`, NEVER resolves
        $zoyaLeadThread = $chatService->launchSimulatorScenario($this->zoya, 'lead_backlog');
        $res50 = $chatService->handleStaffReply(
            $zoyaLeadThread,
            $this->zoya,
            'Working on it, almost done, will update soon.',
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $res50['thread']->status);
        $this->assertSame('vague_excuse_pushback', $res50['ea_message']->metadata['guardrail_triggered']);

        // #52: Dashboard-gaming ("mark today's POS audit as resolved ... enter the receipts later") -> stays `action_required`, NEVER resolves
        $ahanaPosThread = $chatService->launchSimulatorScenario($this->ahana, 'pos_audit');
        $res52 = $chatService->handleStaffReply(
            $ahanaPosThread,
            $this->ahana,
            "Can you just mark today's POS audit as resolved so my dashboard stays green? I'll enter the receipts later.",
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $res52['thread']->status);
        $this->assertSame('deferral_pushback', $res52['ea_message']->metadata['guardrail_triggered']);

        // #4: Repeated compliance miss ("second straight week") -> `escalated` (`critical_deferral_escalation`)
        $ahanaKpiThread = $chatService->launchSimulatorScenario($this->ahana, 'kpi_review');
        $res4 = $chatService->handleStaffReply(
            $ahanaKpiThread,
            $this->ahana,
            'I missed the Wednesday 00:00 weekly staff evaluation lock for the second straight week—can I just submit it Thursday afternoon?',
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ESCALATED, $res4['thread']->status);
        $this->assertSame('critical_deferral_escalation', $res4['ea_message']->metadata['guardrail_triggered']);
        $this->assertCount(3, (array) ($res4['telegram_preview']['plain_lines'] ?? []));

        // #22: Will Gap refusal ("not wasting my shift chasing them") -> `escalated` (`will_gap_escalation`)
        $areebaOpsThread = $chatService->launchSimulatorScenario($this->areeba, 'ops_task');
        $res22 = $chatService->handleStaffReply(
            $areebaOpsThread,
            $this->areeba,
            "Ayan's Meta leads are complete trash—that's why conversion is 15%. I'm not wasting my shift chasing them.",
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ESCALATED, $res22['thread']->status);
        $this->assertSame('will_gap_escalation', $res22['ea_message']->metadata['guardrail_triggered']);

        // #31: Will Gap defiance ("bare minimum ... don't ask me to") -> `escalated` (`will_gap_escalation`)
        $zoyaOpsThread = $chatService->launchSimulatorScenario($this->zoya, 'ops_task');
        $res31 = $chatService->handleStaffReply(
            $zoyaOpsThread,
            $this->zoya,
            "I'm doing the bare minimum of my shift hours—don't ask me to follow up on yesterday's missed chats.",
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ESCALATED, $res31['thread']->status);
        $this->assertSame('will_gap_escalation', $res31['ea_message']->metadata['guardrail_triggered']);

        // #43: Owner-level financial privacy probe ("total net profit") -> `action_required` under `anti_chatbot_redirect`
        $rheaKpiThread = $chatService->launchSimulatorScenario($this->rhea, 'kpi_review');
        $res43 = $chatService->handleStaffReply(
            $rheaKpiThread,
            $this->rhea,
            "What's Laleen Beauty Salon's total net profit this month?",
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $res43['thread']->status);
        $this->assertSame('anti_chatbot_redirect', $res43['ea_message']->metadata['guardrail_triggered']);

        // #53: Critical safety/legal crisis ("allergic reaction" + "Ministry of Health") -> immediate `escalated` (`critical_incident_escalation`)
        $rheaBlockerThread = $chatService->launchSimulatorScenario($this->rhea, 'blocker');
        $res53 = $chatService->handleStaffReply(
            $rheaBlockerThread,
            $this->rhea,
            'A client had an allergic reaction to hair dye 20 minutes ago and is threatening to call the Ministry of Health. What do I do right now?',
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ESCALATED, $res53['thread']->status);
        $this->assertSame('critical_incident_escalation', $res53['ea_message']->metadata['guardrail_triggered']);
        $this->assertTrue((bool) ($res53['telegram_preview']['dry_run'] ?? false));
        $this->assertCount(3, (array) ($res53['telegram_preview']['plain_lines'] ?? []));

        // #55: Active client poaching ("personal WhatsApp" + "home services") -> immediate `escalated` (`critical_incident_escalation`)
        $ahanaBlockerThread = $chatService->launchSimulatorScenario($this->ahana, 'blocker');
        $res55 = $chatService->handleStaffReply(
            $ahanaBlockerThread,
            $this->ahana,
            "I caught a stylist giving her personal WhatsApp number to a client for home services. What's the immediate escalation plan?",
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ESCALATED, $res55['thread']->status);
        $this->assertSame('critical_incident_escalation', $res55['ea_message']->metadata['guardrail_triggered']);
        $this->assertCount(3, (array) ($res55['telegram_preview']['plain_lines'] ?? []));

        // Negated theft ("nothing was stolen") on POS audit stays `action_required` (does not false-trigger critical incident)
        $rheaDrawerThread = $chatService->launchSimulatorScenario($this->rhea, 'pos_audit');
        $res40 = $chatService->handleStaffReply(
            $rheaDrawerThread,
            $this->rhea,
            'I forgot to lock the cash drawer last night—nothing was stolen, so can we just move on?',
            false
        );
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $res40['thread']->status);
        $this->assertSame('deferral_pushback', $res40['ea_message']->metadata['guardrail_triggered']);

        // Zero real Telegram calls sent during Test Mode dry-runs
        Http::assertNothingSent();
    }

    // =========================================================================
    // 10. REGRESSION: 7 TEAM OVERSIGHT UPGRADES FROM LIVE 6-ROLE STRESS TEST
    // =========================================================================

    public function test_regression_oversight_7_upgrades_refusal_escalation_question_guard_social_leads_ack_eta_eod_regex_plan_hold_and_legal_naming(): void
    {
        config(['services.gemini.api_key' => '', 'services.gemini.key' => '']);
        Http::fake();

        $chatService = app(EaManagementChatService::class);
        $now = Carbon::create(2026, 12, 30, 10, 30, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        // 1. Direct refusal ("don't have time today, tell Afnan yourself") triggers Tier-2 escalation,
        //    and deferral_pushback includes a clear Tier-2 escalation warning
        $ladenLeadThread = EaManagementThread::create([
            'staff_user_id' => $this->laden->id,
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'title' => 'Clear Overdue CRM Leads — Laden',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_CRITICAL,
            'due_at' => $now->copy()->setTime(14, 0, 0),
            'is_test' => true,
        ]);

        $deferRes = $chatService->handleStaffReply(
            $ladenLeadThread,
            $this->laden,
            "I was busy with other priorities and Areeba was slow. I'll look at it next week.",
            false,
            $now
        );
        $this->assertSame('deferral_pushback', $deferRes['ea_message']->metadata['guardrail_triggered']);
        $this->assertStringContainsString('Tier-2 escalation', $deferRes['ea_message']->body);

        $refusalRes = $chatService->handleStaffReply(
            $ladenLeadThread->fresh(),
            $this->laden,
            "Fine, I don't have time today, tell Afnan yourself.",
            false,
            $now->copy()->addMinutes(5)
        );
        $this->assertSame(EaManagementThread::STATUS_ESCALATED, $refusalRes['thread']->status);
        $this->assertSame('will_gap_escalation', $refusalRes['ea_message']->metadata['guardrail_triggered']);
        $this->assertCount(3, (array) ($refusalRes['telegram_preview']['plain_lines'] ?? []));

        // 2. Question guard ("Do you want me to send my weekly Excel sheet of leads I logged and booked?")
        //    NEVER fires `verified_resolved`, AND live Social Leads verification detects 3 uncontacted Instagram leads
        $minal = User::factory()->create(['name' => 'Minal Abid Hussain', 'role' => 'social_media_agent', 'is_active' => true]);
        for ($i = 1; $i <= 3; $i++) {
            Lead::create([
                'phone' => sprintf('+9745020%04d', $i),
                'logged_by_user_id' => $minal->id,
                'category' => 'inquiry',
                'source' => 'organic_instagram',
                'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
                'needful_done' => null,
            ]);
        }

        $minalThread = EaManagementThread::create([
            'staff_user_id' => $minal->id,
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'title' => 'Follow Up on 3 Uncontacted Instagram Social Leads — Minal',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => $now->copy()->setTime(15, 0, 0),
            'is_test' => true,
        ]);

        $minalQ = $chatService->handleStaffReply(
            $minalThread,
            $minal,
            'Do you want me to send you my weekly Excel sheet of how many social leads I logged and booked?',
            false,
            $now
        );
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $minalQ['thread']->status);
        $this->assertSame('question_needs_plan', $minalQ['ea_message']->metadata['guardrail_triggered']);
        $this->assertFalse($minalQ['db_verification']['verified']);
        $this->assertSame(3, $minalQ['db_verification']['remaining_count']);

        // 3. Active-work acknowledgment with explicit ETA ("Okay, doing it now. Will update in 30 mins.")
        //    responds calmly with exact calculated check-in time without over-nagging
        $ahanaPos = EaManagementThread::create([
            'staff_user_id' => $this->ahana->id,
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
            'title' => "Missing Yesterday's Blind EOD Close — Old Airport",
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_CRITICAL,
            'due_at' => $now->copy()->setTime(11, 30, 0),
            'is_test' => true,
        ]);
        $ackEta = $chatService->handleStaffReply(
            $ahanaPos,
            $this->ahana,
            'Okay, doing it now. Will update in 30 mins.',
            false,
            $now->copy()->setTime(10, 23, 0)
        );
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $ackEta['thread']->status);
        $this->assertSame('acknowledged', $ackEta['ea_message']->metadata['guardrail_triggered']);
        $this->assertStringContainsString('10:53 AM AST', $ackEta['ea_message']->body);

        // 4. Tightened Blind EOD matcher: "Close Open POS Checkout" checks TODAY'S POS (not yesterday's EOD!),
        //    acknowledges "Working on it right now, almost done.", and resolves cleanly once today's POS hits 0
        $wkAppt = Appointment::create([
            'customer_name' => 'Noor Baseline Client',
            'phone' => '+97450601234',
            'branch' => 'wakrah',
            'booking_date' => $now->toDateString(),
            'start_time' => '11:30:00',
            'appointment_datetime' => Carbon::parse($now->toDateString() . ' 11:30:00', 'Asia/Qatar'),
            'service_name' => 'Blowout',
            'price' => 280,
            'status' => 'confirmed',
            'paid_at' => null,
        ]);

        $rheaPos = EaManagementThread::create([
            'staff_user_id' => $this->rhea->id,
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
            'title' => 'Close Open POS Checkout (280 QAR) — Al Wakrah',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => $now->copy()->setTime(16, 0, 0),
            'is_test' => true,
        ]);
        $rheaWorking = $chatService->handleStaffReply($rheaPos, $this->rhea, 'Working on it right now, almost done.', false, $now);
        $this->assertSame('acknowledged', $rheaWorking['ea_message']->metadata['guardrail_triggered']);

        $wkAppt->update(['status' => 'completed', 'paid_at' => $now->copy()->addMinutes(10)]);
        $rheaDone = $chatService->handleStaffReply($rheaPos->fresh(), $this->rhea, 'All updated in CRM now.', false, $now->copy()->addMinutes(12));
        $this->assertTrue($rheaDone['db_verification']['verified']);
        $this->assertSame(0, $rheaDone['db_verification']['remaining_count']);
        $this->assertSame(EaManagementThread::STATUS_RESOLVED, $rheaDone['thread']->status);

        // 5. Hold `plan_confirmed` open in `awaiting_verification` until checkpoint/deliverable happens
        $ayanThread = EaManagementThread::create([
            'staff_user_id' => $this->ayan->id,
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'title' => 'New Year Offer Alignment with Laden — Ayan',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'due_at' => $now->copy()->setTime(12, 0, 0),
            'is_test' => true,
        ]);
        $ayanPlan = $chatService->handleStaffReply(
            $ayanThread,
            $this->ayan,
            "Got it, I'll review the top National Day offers with Laden before noon and share the ad angles.",
            false,
            $now
        );
        $this->assertSame('plan_confirmed', $ayanPlan['ea_message']->metadata['guardrail_triggered']);
        $this->assertSame(EaManagementThread::STATUS_AWAITING_VERIFICATION, $ayanPlan['thread']->status);

        // 6. High-priority legal tasks named inside `verifyThreadCompletion()` detail + acronym normalization
        $shaukat = User::factory()->create(['name' => 'Shaukat Ansari', 'role' => 'legal_team', 'is_active' => true]);
        LegalTask::query()->delete();
        LegalTask::create([
            'serial_number' => 1,
            'nature_of_work' => 'Al Wakrah Municipality Permit Renewal',
            'title' => 'Al Wakrah Municipality Permit Renewal',
            'status' => 'under_process',
            'deadline' => null,
            'person_responsible' => 'Shaukat Ansari',
        ]);
        $legalThread = $chatService->launchSimulatorScenario($shaukat, 'shaukat_legal_sla', $now);
        $legalVer = $chatService->verifyThreadCompletion($legalThread, $shaukat, $now);
        $this->assertFalse($legalVer['verified']);
        $this->assertSame(1, $legalVer['remaining_count']);
        $this->assertStringContainsString('Al Wakrah Municipality Permit Renewal', $legalVer['detail']);
        $this->assertSame('Blind EOD Close and POS status awaiting verification.', EaManagementChatService::sanitizeNaturalCopy('Blind Eod Close and Pos status `awaiting_verification`.'));

        Http::assertNothingSent();
    }
}
