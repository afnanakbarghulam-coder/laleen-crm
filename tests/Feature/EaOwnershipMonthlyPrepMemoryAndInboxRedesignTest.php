<?php

namespace Tests\Feature;

use App\Models\AiEaVoiceSession;
use App\Models\EaExecutiveMemory;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\Staff;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaExecutiveMemoryService;
use App\Services\Ea\EaManagementChatService;
use App\Services\Ea\EaManagementTriggerService;
use App\Services\Ea\EaMonthlyPrepBriefService;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\Ea\MeetStreamService;
use App\Services\LaleenCommandCenterService;
use App\Services\OpsAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EaOwnershipMonthlyPrepMemoryAndInboxRedesignTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $ahana;
    private User $rhea;
    private User $laden;
    private User $ayan;
    private User $zoya;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 24, 10, 0, 0, 'Asia/Qatar'));

        config([
            'app.url' => 'https://crm.laleen.qa',
            'services.gemini.key' => 'test-ea-upgrade-gemini-key',
            'services.gemini.api_key' => 'test-ea-upgrade-gemini-key',
            'services.gemini.ea_brief_model' => 'gemini-4-neon',
            'services.gemini.ea_fast_model' => 'gemini-3.5-flash-lite',
            'services.gemini.ea_fallback_model' => 'gemini-3.5-flash-lite',
            'services.telegram.bot_token' => '123456:TEST_TELEGRAM_BOT_TOKEN',
            'services.telegram.api_base' => 'https://api.telegram.org',
            'services.meetstream.api_key' => 'test-meetstream-key-2026',
            'services.meetstream.base_url' => 'https://api.meetstream.ai/api/v1',
            'services.meetstream.agent_config_id' => 'agent_mia_sulafat_001',
            'services.meetstream.bot_name' => 'Laleen EA (Chief of Staff)',
        ]);

        $this->admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan@laleen.qa',
            'role' => 'admin',
            'additional_roles' => ['social_media_editor'],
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
            'employment_type' => 'Salon Manager',
            'bookable' => false,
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
            'employment_type' => 'Salon Manager',
            'bookable' => false,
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

        $this->zoya = User::factory()->create([
            'name' => 'Zoya',
            'email' => 'zoya@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        TelegramConfig::current()->update([
            'owner_chat_id' => 9171548773,
            'bot_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // =========================================================================
    // 1. NON-KPI OPERATIONAL OWNERSHIP MAP (BIBLE PROMPTS + TELEMETRY)
    // =========================================================================

    public function test_non_kpi_operational_ownership_map_present_across_all_bible_prompts_and_telemetry(): void
    {
        $bible = app(CrmOperationalBible::class);
        $rosterSvc = app(EaRosterAndKpiTelemetryService::class);

        $map = $rosterSvc->nonKpiOperationalOwnershipMap();
        $this->assertArrayHasKey('sales_coordinator', $map);
        $this->assertArrayHasKey('marketing_specialist', $map);
        $this->assertArrayHasKey('salon_manager', $map);

        $this->assertContains('Missing Offer Graphic Posts & Offer CRM Workflows', $map['sales_coordinator']['responsibilities']);
        $this->assertContains('Google Business Profile Reviews (48-hour response SLA)', $map['sales_coordinator']['responsibilities']);
        $this->assertContains('Mandatory backup chat coverage during agent absences or peak overflow', $map['sales_coordinator']['responsibilities']);
        $this->assertContains('Weekend CRM, recruitment, and marketing coordination', $map['sales_coordinator']['responsibilities']);

        $this->assertContains('Offer ad readiness, pre-launch creative/tracking verification, and monthly ad research', $map['marketing_specialist']['responsibilities']);

        $this->assertContains('Front-desk POS checkout discipline (0 unpaid gaps before same-night Blind EOD Close)', $map['salon_manager']['responsibilities']);
        $this->assertContains('Branch floor chain-of-command and facility/equipment readiness', $map['salon_manager']['responsibilities']);

        // Exposed in Staff KPI telemetry + role structures
        $kpiResp = $rosterSvc->buildStaffKpiResponse();
        $this->assertArrayHasKey('non_kpi_operational_ownership', $kpiResp);
        $this->assertNotEmpty($rosterSvc->roleKpiStructure('sales_coordinator')['non_kpi_ownership'] ?? []);
        $this->assertNotEmpty($rosterSvc->roleKpiStructure('marketing_specialist')['non_kpi_ownership'] ?? []);
        $this->assertNotEmpty($rosterSvc->roleKpiStructure('salon_manager')['non_kpi_ownership'] ?? []);

        // Injected across ALL 4 prompt channels (Executive, Voice, MeetStream, Routine)
        foreach ([$bible->forExecutivePrompt(), $bible->forVoicePrompt(), $bible->meetStreamSystemPrompt()] as $prompt) {
            $this->assertStringContainsString('Missing Offer Graphic Posts & Offer CRM Workflows', $prompt);
            $this->assertStringContainsString('backup chat coverage', $prompt);
            $this->assertStringContainsString('pre-launch creative/tracking verification, and monthly ad research', $prompt);
            $this->assertStringContainsString('Front-desk POS checkout discipline', $prompt);
            $this->assertStringContainsString('facility/equipment readiness', $prompt);
            $this->assertStringContainsString('EXECUTIVE MEMORY', $prompt);
        }

        $routine = $bible->forRoutineClassificationPrompt();
        $this->assertStringContainsString('Non-KPI Ownership:', $routine);
        $this->assertStringContainsString('Offer Graphics/Workflows', $routine);
        $this->assertLessThan(1200, mb_strlen($routine));
    }

    // =========================================================================
    // 2. MONTHLY SALES & MARKETING PREP WORKFLOW (IDEMPOTENT, 48H, MEETSTREAM)
    // =========================================================================

    public function test_monthly_sales_prep_command_is_idempotent_sets_48h_deadlines_escalates_and_injects_into_meetstream(): void
    {
        // Confirm console schedule registration for 24th at 10:00 AST
        $consoleSrc = file_get_contents(base_path('routes/console.php')) ?: '';
        $this->assertStringContainsString("Schedule::command('ea:monthly-sales-prep')", $consoleSrc);
        $this->assertStringContainsString("->monthlyOn(24, '10:00')", $consoleSrc);

        // 1. Run command on 24 Dec 2026 at 10:00 AM AST -> creates 2 threads (Laden & Ayan) with 48h deadline (26 Dec 10:00 AM AST)
        Artisan::call('ea:monthly-sales-prep');

        $threads = EaManagementThread::query()
            ->production()
            ->where('category', EaManagementThread::CATEGORY_MONTHLY_PREP)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $threads);

        $ladenThread = $threads->firstWhere('staff_user_id', $this->laden->id);
        $ayanThread = $threads->firstWhere('staff_user_id', $this->ayan->id);

        $this->assertNotNull($ladenThread);
        $this->assertNotNull($ayanThread);
        $this->assertSame('monthly_prep:2026-12', $ladenThread->idempotency_key);
        $this->assertSame('monthly_prep:2026-12', $ayanThread->idempotency_key);

        $expectedDue = Carbon::create(2026, 12, 26, 10, 0, 0, 'Asia/Qatar');
        $this->assertTrue($ladenThread->due_at->copy()->timezone('Asia/Qatar')->equalTo($expectedDue));
        $this->assertTrue($ayanThread->due_at->copy()->timezone('Asia/Qatar')->equalTo($expectedDue));

        $ladenOpening = (string) $ladenThread->messages()->first()?->body;
        $ayanOpening = (string) $ayanThread->messages()->first()?->body;
        $this->assertStringContainsString('What worked last month in Sales & CS', $ladenOpening);
        $this->assertStringContainsString('Customer feedback & service strategy', $ladenOpening);
        $this->assertStringContainsString("Next month's sales plan", $ladenOpening);
        $this->assertStringContainsString('Ad research & market insights', $ayanOpening);
        $this->assertStringContainsString('What worked last month in Paid Ads', $ayanOpening);
        $this->assertStringContainsString("Next month's ad strategy", $ayanOpening);

        // 2. Re-running in the same month is strictly idempotent (zero duplicate threads!)
        Artisan::call('ea:monthly-sales-prep');
        $this->assertSame(
            2,
            EaManagementThread::query()->production()->where('category', EaManagementThread::CATEGORY_MONTHLY_PREP)->count()
        );

        // 3. Standard hourly escalation sweep escalates unanswered >2h `monthly_prep` threads
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 501]], 200),
            'api.meetstream.ai/api/v1/bots/create_bot' => Http::response([
                'bot_id' => 'ms_bot_prep_001',
                'transcript_id' => 'ms_tx_prep_001',
                'status' => 'joining',
            ], 201),
        ]);

        // Advance 3 hours: Laden hasn't replied yet, Ayan submits his 3-point prep brief first
        $chatSvc = app(EaManagementChatService::class);
        config(['services.gemini.key' => '', 'services.gemini.api_key' => '']); // deterministic reply
        $chatSvc->handleStaffReply(
            thread: $ayanThread,
            staffUser: $this->ayan,
            replyBody: '1. Competitor Doha keratin reels drove strong CPM drops. 2. Old Airport balayage ads generated 42,000 QAR. 3. Next month launching New Year Glow Bundle with pre-verified tracking pixels.',
            nowQatar: Carbon::create(2026, 12, 24, 11, 15, 0, 'Asia/Qatar')
        );
        $ayanThread->refresh();
        $this->assertSame(EaManagementThread::STATUS_RESOLVED, $ayanThread->status);

        // At 12:30 AST (2.5h past 10:00 opening), Laden's unanswered monthly_prep thread gets escalated cleanly
        $sweep = app(EaManagementTriggerService::class)->runEscalationSweep(Carbon::create(2026, 12, 24, 12, 30, 0, 'Asia/Qatar'));
        $this->assertSame(1, $sweep['escalated']);
        $this->assertContains($ladenThread->id, $sweep['escalated_thread_ids']);
        $this->assertSame(EaManagementThread::STATUS_ESCALATED, $ladenThread->fresh()->status);

        // Now Laden submits his 3-point brief as well
        $chatSvc->handleStaffReply(
            thread: $ladenThread->fresh(),
            staffUser: $this->laden,
            replyBody: '1. Keratin and Balayage follow-ups hit 34% conversion. 2. Clients asked for faster weekend nail slots and clear package T&Cs. 3. Next month targeting 28 bookings/day with 10-minute WhatsApp follow-up blocks.',
            nowQatar: Carbon::create(2026, 12, 24, 13, 0, 0, 'Asia/Qatar')
        );

        // 4. EaMonthlyPrepBriefService compiles BOTH responses & MeetStream injects them into pre-call context
        $compiled = app(EaMonthlyPrepBriefService::class)->compile(Carbon::create(2026, 12, 24, 14, 0, 0, 'Asia/Qatar'));
        $this->assertTrue($compiled['has_prep']);
        $this->assertCount(2, $compiled['entries']);
        $this->assertStringContainsString('MONTHLY SALES & MARKETING PREP BRIEF (December 2026):', $compiled['brief']);
        $this->assertStringContainsString('Keratin and Balayage follow-ups hit 34% conversion', $compiled['brief']);
        $this->assertStringContainsString('Old Airport balayage ads generated 42,000 QAR', $compiled['brief']);

        $dispatch = app(MeetStreamService::class)->dispatchBot(
            meetUrl: 'https://meet.google.com/sales-mkt-prep',
            title: 'Monthly Sales & Marketing Review',
            customAttributes: ['crm_meeting_id' => 99],
            enableVoiceAgent: true
        );
        $this->assertTrue($dispatch['ok']);
        $this->assertTrue($dispatch['pre_call_brief_injected']);

        Http::assertSent(function (HttpClientRequest $req) {
            if ($req->url() !== 'https://api.meetstream.ai/api/v1/bots/create_bot') {
                return false;
            }
            $params = $req->data()['agent_config_params'] ?? [];
            $brief = (string) ($params['pre_call_brief'] ?? '');
            $prep = (string) ($params['monthly_prep_brief'] ?? '');

            return str_contains($brief, 'MONTHLY SALES & MARKETING PREP BRIEF (December 2026)')
                && str_contains($brief, '34% conversion')
                && str_contains($brief, '42,000 QAR')
                && str_contains($prep, 'Laden (Sales & CS')
                && str_contains($prep, 'Ayan (Paid Ads & Marketing');
        });
    }

    // =========================================================================
    // 3. STRUCTURED EXECUTIVE MEMORY: AUTO-EXTRACTION, EXPIRY, INJECTION, CRUD
    // =========================================================================

    public function test_executive_memory_auto_extraction_expiry_filtering_injection_and_owner_crud(): void
    {
        $now = Carbon::create(2026, 12, 24, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        // 1. Live Voice finalizeSession auto-extracts max 2 durable high-signal facts (rejecting chatter/questions/salary)
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => 'Afnan confirmed Old Airport receptionist onboarding guidance and weekend promo approval rule.',
                            'decisions' => ['Route Old Airport POS corrections through Ahana during onboarding week'],
                            'action_items' => [],
                            'executive_memories' => [
                                [
                                    'category' => 'temporary_exception',
                                    'subject' => 'Old Airport',
                                    'content' => 'New receptionist at Old Airport is onboarding until 31 Dec; route POS corrections through Ahana.',
                                    'expires_in_days' => 7,
                                ],
                                [
                                    'category' => 'owner_directive',
                                    'subject' => 'Offers',
                                    'content' => 'Never launch Paid Ads on any offer until Laden marks Graphic Post and CRM Workflow Live.',
                                ],
                                // Should be rejected: question + exceeds max 2 cap
                                [
                                    'category' => 'team_context',
                                    'subject' => 'General',
                                    'content' => 'Should we change salon hours next week?',
                                ],
                                // Should be rejected: confidential salary data
                                [
                                    'category' => 'team_context',
                                    'subject' => 'Payroll',
                                    'content' => 'Adjust stylist base_salary to 4000 QAR next month.',
                                ],
                            ],
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 280, 'candidatesTokenCount' => 110],
            ], 200),
            'api.meetstream.ai/api/v1/bots/create_bot' => Http::response([
                'bot_id' => 'ms_bot_mem_001',
                'transcript_id' => 'ms_tx_mem_001',
                'status' => 'joining',
            ], 201),
        ]);

        $voiceSession = AiEaVoiceSession::create([
            'user_id' => $this->admin->id,
            'interaction_id' => 'int_exec_mem_001',
            'model' => 'gemini-live-1',
            'voice_name' => 'Nika',
            'status' => AiEaVoiceSession::STATUS_ACTIVE,
            'started_at' => $now,
        ]);

        app(GeminiLiveVoiceService::class)->finalizeSession($voiceSession, [
            ['source' => 'user', 'text' => 'Remember our new receptionist at Old Airport is onboarding this week, so route POS fixes to Ahana, and never run paid ads before graphic and workflow are ready.'],
            ['source' => 'model', 'text' => 'Got it Afnan — logged both directives for future calls.'],
        ], 58);

        $this->assertSame(2, EaExecutiveMemory::count(), 'Must persist at most 2 sanitized high-signal memories.');
        $this->assertDatabaseHas('ea_executive_memories', [
            'category' => EaExecutiveMemory::CATEGORY_TEMPORARY_EXCEPTION,
            'subject' => 'Old Airport',
            'source' => EaExecutiveMemory::SOURCE_LIVE_VOICE,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('ea_executive_memories', [
            'category' => EaExecutiveMemory::CATEGORY_OWNER_DIRECTIVE,
            'subject' => 'Offers',
            'source' => EaExecutiveMemory::SOURCE_LIVE_VOICE,
            'is_active' => true,
        ]);

        // Add an EXPIRED memory and an INACTIVE memory — neither may EVER be injected
        EaExecutiveMemory::create([
            'category' => EaExecutiveMemory::CATEGORY_TEMPORARY_EXCEPTION,
            'subject' => 'Expired Rule',
            'content' => 'EXPIRED_MEMORY_MUST_NOT_INJECT temporary Ramadan schedule override.',
            'source' => EaExecutiveMemory::SOURCE_MANUAL,
            'expires_at' => $now->copy()->subHour(),
            'is_active' => true,
        ]);
        EaExecutiveMemory::create([
            'category' => EaExecutiveMemory::CATEGORY_STRATEGIC_DECISION,
            'subject' => 'Inactive Rule',
            'content' => 'INACTIVE_MEMORY_MUST_NOT_INJECT old cancelled offer strategy.',
            'source' => EaExecutiveMemory::SOURCE_MANUAL,
            'expires_at' => null,
            'is_active' => false,
        ]);

        // 2. Verify Live Injection into Live Voice Snapshot, Owner Chat Prompt, and MeetStream Pre-Call Brief
        $audit = app(OpsAuditService::class)->runFullAudit($now);
        $voiceSys = app(GeminiLiveVoiceService::class)->buildVoiceSystemInstruction($audit);
        $this->assertStringContainsString('"executive_memories":', $voiceSys);
        $this->assertStringContainsString('New receptionist at Old Airport is onboarding', $voiceSys);
        $this->assertStringContainsString('Never launch Paid Ads on any offer', $voiceSys);
        $this->assertStringNotContainsString('EXPIRED_MEMORY_MUST_NOT_INJECT', $voiceSys);
        $this->assertStringNotContainsString('INACTIVE_MEMORY_MUST_NOT_INJECT', $voiceSys);

        $ccSvc = app(LaleenCommandCenterService::class);
        $chatPrompt = $ccSvc->buildSystemInstruction([], [], 'fast', $now);
        $this->assertStringContainsString('ACTIVE EXECUTIVE MEMORIES', $chatPrompt);
        $this->assertStringContainsString('New receptionist at Old Airport is onboarding', $chatPrompt);
        $this->assertStringNotContainsString('EXPIRED_MEMORY_MUST_NOT_INJECT', $chatPrompt);
        $this->assertStringNotContainsString('INACTIVE_MEMORY_MUST_NOT_INJECT', $chatPrompt);

        // Owner Chat `save_executive_memory` tool saves cleanly and deduplicates
        $savedViaChat = $ccSvc->executeTool('save_executive_memory', [
            'category' => 'strategic_decision',
            'subject' => 'Laleen Rituals',
            'content' => 'Prioritize Pakistan hair oil bundles through Q1 before expanding SKU count.',
        ]);
        $this->assertTrue($savedViaChat['ok']);
        $dupViaChat = $ccSvc->executeTool('save_executive_memory', [
            'category' => 'strategic_decision',
            'subject' => 'Laleen Rituals',
            'content' => 'Prioritize Pakistan hair oil bundles through Q1 before expanding SKU count.',
        ]);
        $this->assertFalse($dupViaChat['ok'], 'Duplicate executive memory must be rejected.');

        // MeetStream pre-call brief injects active memories and excludes expired/inactive
        app(MeetStreamService::class)->dispatchBot(
            meetUrl: 'https://meet.google.com/mem-check-call',
            title: 'Ops Sync',
            enableVoiceAgent: true
        );
        Http::assertSent(function (HttpClientRequest $req) {
            if ($req->url() !== 'https://api.meetstream.ai/api/v1/bots/create_bot') {
                return false;
            }
            $brief = (string) data_get($req->data(), 'agent_config_params.pre_call_brief', '');

            return str_contains($brief, 'ACTIVE EXECUTIVE MEMORIES')
                && str_contains($brief, 'New receptionist at Old Airport is onboarding')
                && ! str_contains($brief, 'EXPIRED_MEMORY_MUST_NOT_INJECT')
                && ! str_contains($brief, 'INACTIVE_MEMORY_MUST_NOT_INJECT');
        });

        // 3. Owner CRUD Endpoints + Strict Admin-Only Guard + Command Center UI Modal
        $activeMem = EaExecutiveMemory::query()->active($now)->firstOrFail();

        // Non-admin strictly blocked (403)
        $this->actingAs($this->zoya)->getJson(route('ai-ea.memories.index'))->assertForbidden();
        $this->actingAs($this->zoya)->postJson(route('ai-ea.memories.store'), [
            'category' => 'owner_directive',
            'content' => 'Unauthorized memory attempt.',
        ])->assertForbidden();
        $this->actingAs($this->zoya)->patchJson(route('ai-ea.memories.expire', $activeMem))->assertForbidden();
        $this->actingAs($this->zoya)->deleteJson(route('ai-ea.memories.destroy', $activeMem))->assertForbidden();

        // Admin views Executive Memory modal inside Command Center
        $this->actingAs($this->admin)
            ->get(route('command-center.index'))
            ->assertOk()
            ->assertSee('Executive Memory')
            ->assertSee('executiveMemoryModal', false)
            ->assertSee('New receptionist at Old Airport is onboarding');

        // Admin creates manual memory via POST
        $createResp = $this->actingAs($this->admin)
            ->postJson(route('ai-ea.memories.store'), [
                'category' => 'owner_directive',
                'subject' => 'Al Wakrah',
                'content' => 'Rhea signs off on all Al Wakrah equipment maintenance quotes under 500 QAR.',
                'expires_at' => '2027-01-31',
            ])
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('memory.subject', 'Al Wakrah');

        $manualId = (int) $createResp->json('memory.id');
        $this->assertDatabaseHas('ea_executive_memories', [
            'id' => $manualId,
            'source' => EaExecutiveMemory::SOURCE_MANUAL,
            'is_active' => true,
        ]);

        // Admin expires memory in 1 click -> immediately excluded from active memories
        $this->actingAs($this->admin)
            ->patchJson(route('ai-ea.memories.expire', $manualId))
            ->assertOk()
            ->assertJsonPath('expired', true);

        $this->assertFalse(
            app(EaExecutiveMemoryService::class)->activeMemories(20)->contains('id', $manualId)
        );

        // Admin deletes memory permanently in 1 click
        $this->actingAs($this->admin)
            ->deleteJson(route('ai-ea.memories.destroy', $manualId))
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertDatabaseMissing('ea_executive_memories', ['id' => $manualId]);
    }

    // =========================================================================
    // 4. MINIMALISTIC EA MANAGEMENT INBOX & ESCALATIONS UI REDESIGN
    // =========================================================================

    public function test_minimal_ea_management_inbox_and_owner_escalations_ui_render_cleanly(): void
    {
        $now = Carbon::create(2026, 12, 24, 15, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        $breachedThread = EaManagementThread::create([
            'staff_user_id' => $this->ahana->id,
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
            'title' => 'Old Airport POS 0 QAR Checkout Breach',
            'status' => EaManagementThread::STATUS_ESCALATED,
            'priority' => EaManagementThread::PRIORITY_CRITICAL,
            'due_at' => $now->copy()->subHours(3),
            'last_ea_message_at' => $now->copy()->subHours(4),
            'escalated_at' => $now->copy()->subMinutes(45),
            'escalation_reason' => 'No POS logging update past 12:00 PM AST deadline.',
            'is_test' => false,
        ]);
        EaManagementMessage::create([
            'thread_id' => $breachedThread->id,
            'sender_type' => EaManagementMessage::SENDER_EA,
            'body' => 'Ahana, Old Airport shows 6 bookings with 0 QAR paid in POS — log checkouts now.',
        ]);

        $activeThread = EaManagementThread::create([
            'staff_user_id' => $this->laden->id,
            'category' => EaManagementThread::CATEGORY_MONTHLY_PREP,
            'title' => 'Monthly Sales & Marketing Prep (December 2026) — Sales & CS',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => $now->copy()->addHours(48),
            'last_ea_message_at' => $now,
            'is_test' => false,
        ]);
        EaManagementMessage::create([
            'thread_id' => $activeThread->id,
            'sender_type' => EaManagementMessage::SENDER_EA,
            'body' => 'Laden, submit your 3-point monthly Sales & CS brief before the 48h deadline.',
        ]);

        // 1. Staff Inbox (`/ea-management`) for Ahana shows 4 clean filter pills, role, hard deadline, crimson breach duration & zero leakage of Laden's thread
        $staffResp = $this->actingAs($this->ahana)
            ->get(route('ea-management.index'))
            ->assertOk();

        $staffResp->assertSee('All')
            ->assertSee('Action Required')
            ->assertSee('Escalations')
            ->assertSee('Resolved')
            ->assertSee('Old Airport POS 0 QAR Checkout Breach')
            ->assertSee('Salon Manager')
            ->assertSee('Hard Deadline:')
            ->assertSee('3h past SLA')
            ->assertSee('is-breached', false)
            ->assertSee('Report a Blocker')
            ->assertDontSee('Monthly Sales & Marketing Prep (December 2026) — Sales & CS');

        // 2. Owner Escalations Hub (`/command-center?tab=oversight&view=escalations`) renders crimson breach duration & clean split-pane
        $ownerEscResp = $this->actingAs($this->admin)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'escalations']))
            ->assertOk();

        $ownerEscResp->assertSee('Escalations &amp; Overdue Hub', false)
            ->assertSee('Old Airport POS 0 QAR Checkout Breach')
            ->assertSee('Salon Manager')
            ->assertSee('Hard Deadline:')
            ->assertSee('3h past SLA')
            ->assertSee('Reply as Owner')
            ->assertSee('Mark Resolved')
            ->assertDontSee('Monthly Sales & Marketing Prep (December 2026) — Sales & CS');

        // 3. Owner Live Team Inbox shows both threads cleanly
        $ownerLiveResp = $this->actingAs($this->admin)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'live']))
            ->assertOk();

        $ownerLiveResp->assertSee('Old Airport POS 0 QAR Checkout Breach')
            ->assertSee('Monthly Sales & Marketing Prep (December 2026) — Sales & CS')
            ->assertSee('Due in 2d');
    }
}
