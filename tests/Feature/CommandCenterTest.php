<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Lead;
use App\Models\OpsActionItem;
use App\Models\Staff;
use App\Models\StaffContract;
use App\Models\User;
use App\Services\LaleenCommandCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CommandCenterTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Super Admin',
            'email' => 'afnanakbarghulam@gmail.com',
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    public function test_authorized_users_get_200_on_command_center_even_without_api_keys_and_see_zero_voice_controls(): void
    {
        config([
            'services.gemini.api_key' => '',
            'services.gemini.key' => '',
            'services.openai.key' => '',
        ]);

        Http::fake();

        $response = $this->actingAs($this->admin)->get(route('command-center.index'));

        $response->assertOk();
        $response->assertSee('<title>Laleen EA — Laleen Ops</title>', false);
        $response->assertSee('<h1 class="cc-page-title">Laleen EA</h1>', false);
        $response->assertSee('<span>Laleen EA</span>', false);
        $response->assertDontSee('AI Chief of Staff');
        $response->assertSee('Command Center');
        $response->assertSee('Live Voice');
        $response->assertSee('@Laleen_bot Console');
        $response->assertSee('id="ccCopyChatBtn" disabled', false);
        $response->assertSee('Copy Chat');
        $response->assertSee('New Chat');
        $response->assertSee('History');
        $response->assertSee("Today's Leads Summary", false);
        $response->assertSee('Pending Ops Actions');
        $response->assertSee('Branch Bookings Overview');
        $response->assertSee('Ad &amp; Follow-Up Check', false);
        $response->assertSee('Ask Laleen EA anything about leads, bookings, ops, or staff...');
        $response->assertSee("'You' : 'Laleen EA'", false);
        $response->assertSee('Laleen EA could not process that request right now.', false);
        $response->assertSee('Connection interrupted while reaching Laleen EA.', false);
        $response->assertSee('AI assistant key is not configured');

        // Zero legacy Friday orb, SpeechRecognition, or TTS elements/endpoints; separate Assistant tab removed
        $response->assertDontSee('<span>Assistant</span>', false);
        $response->assertDontSee('SpeechRecognition');
        $response->assertDontSee('webkitSpeechRecognition');
        $response->assertDontSee('MediaRecorder');
        $response->assertDontSee('fridayOrbBtn');
        $response->assertDontSee('fridayVisualizer');
        $response->assertDontSee('/command-center/tts');
        $this->assertFalse(Route::has('command-center.tts'));

        // Zero synchronous external API calls on GET page render
        Http::assertNothingSent();

        // Non-admin user is strictly blocked (403) even if legacy command_center view permission is stored
        $managerWithLegacyPerm = User::factory()->create([
            'name' => 'Operations Manager',
            'email' => 'ops.manager@laleen.qa',
            'role' => 'manager',
            'is_active' => true,
            'permissions' => [
                'command_center' => 'view',
            ],
        ]);

        $this->actingAs($managerWithLegacyPerm)
            ->get(route('command-center.index'))
            ->assertForbidden();

        // Unauthorized non-admin user gets 403
        $unauthorizedAgent = User::factory()->create([
            'name' => 'Chat Agent',
            'email' => 'chat.agent@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        $this->actingAs($unauthorizedAgent)
            ->get(route('command-center.index'))
            ->assertForbidden();
    }

    public function test_chat_post_endpoint_returns_clean_json_reply_and_handles_api_errors_without_500(): void
    {
        OpsActionItem::create([
            'title' => 'Restock Old Airport lash trays',
            'priority' => 'urgent',
            'pending_with_type' => 'staff_access',
            'pending_with_name' => 'Arbab',
            'assigned_user_ids' => [$this->admin->id],
            'assigned_names' => ['Arbab'],
            'ball_assigned_at' => now()->subHours(2),
            'sla_hours' => 24,
            'due_at' => now()->addHours(22),
            'week_start_date' => now()->startOfWeek()->toDateString(),
            'is_completed' => false,
        ]);

        Lead::create([
            'phone' => '+97455001122',
            'assigned_agent_id' => $this->admin->id,
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'service_interest' => ['HydraFacial'],
            'next_followup_date' => today()->toDateString(),
        ]);

        // 1. Validation: empty prompt returns clean 422 JSON
        $emptyResp = $this->actingAs($this->admin)->postJson(route('command-center.ask'), [
            'prompt' => '   ',
        ]);
        $emptyResp->assertStatus(422)
            ->assertJsonPath('ok', false);

        // 2. Live mocked Gemini response returns 200 OK with markdown reply
        config([
            'services.gemini.api_key' => 'mock-gemini-chat-key',
            'services.gemini.command_model' => 'gemini-2.5-flash',
        ]);

        Http::fake([
            '*generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    [
                                        'text' => "**Pending Ops Summary**\n- **Restock Old Airport lash trays** is urgent and assigned to Arbab.",
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200)
                ->push(['error' => ['message' => 'Upstream model overloaded']], 500)
                ->pushStatus(429),
        ]);

        $okResp = $this->actingAs($this->admin)->postJson(route('command-center.ask'), [
            'prompt' => 'Pending Ops Actions',
            'mode' => 'fast',
        ]);

        $okResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', true);
        $this->assertStringContainsString('Restock Old Airport lash trays', $okResp->json('reply'));
        $this->assertContains('read_ops_actions', $okResp->json('tools_used'));

        // 3. Upstream 500 error from AI provider is caught and returns graceful 200 JSON (never 500)
        $errResp = $this->actingAs($this->admin)->postJson(route('command-center.ask'), [
            'prompt' => 'Pending Ops Actions',
            'mode' => 'fast',
        ]);

        $errResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', false);
        $this->assertStringContainsString('Restock Old Airport lash trays', $errResp->json('reply'));

        // 4. Empty API key returns graceful 200 JSON live CRM summary without crashing
        config([
            'services.gemini.api_key' => '',
            'services.gemini.key' => '',
        ]);

        $offlineResp = $this->actingAs($this->admin)->postJson(route('command-center.ask'), [
            'message' => "Today's Leads Summary",
        ]);

        $offlineResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', false);
        $this->assertStringContainsString("Today's Leads & Follow-Up Pulse", $offlineResp->json('reply'));
    }

    public function test_staff_salaries_contract_compensation_and_pin_codes_are_never_leaked_in_command_center(): void
    {
        $staff = Staff::create([
            'name' => 'Mariam Confidential',
            'branch' => 'old_airport',
            'employment_type' => 'Senior Hair Stylist',
            'bookable' => true,
            'base_salary' => 9876.50,
            'hourly_wage' => 64.25,
            'commission_rate' => 12.5,
            'contract_pin' => '8473',
        ]);

        $staffUser = User::factory()->create([
            'name' => 'Nadia Access Confidential',
            'email' => 'nadia.conf@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
            'contract_pin' => '6194',
        ]);

        StaffContract::create([
            'staff_id' => $staff->id,
            'contract_number' => 'CNT-2026-999',
            'template_key' => 'salon_beautician',
            'role_title' => 'Senior Hair Stylist',
            'branch' => 'old_airport',
            'base_salary' => 14321.00,
            'housing_allowance' => 1234.00,
            'currency' => 'QAR',
            'start_date' => today()->toDateString(),
            'clauses_body' => 'Confidential executive retention bonus 14321 QAR.',
            'status' => 'active',
            'secure_token' => 'secret-contract-token-xyz',
            'created_by' => $this->admin->id,
        ]);

        StaffContract::create([
            'user_id' => $staffUser->id,
            'contract_number' => 'CNT-2026-998',
            'template_key' => 'remote_chat_creative',
            'role_title' => 'Chat Agent',
            'branch' => 'remote',
            'base_salary' => 7654.00,
            'currency' => 'PKR',
            'start_date' => today()->toDateString(),
            'clauses_body' => 'Confidential agent salary 7654 PKR.',
            'status' => 'active',
            'secure_token' => 'secret-user-contract-token-abc',
            'created_by' => $this->admin->id,
        ]);

        Expense::create([
            'branch' => 'old_airport',
            'category' => 'Salaries & Wages',
            'amount' => 9876.50,
            'expense_date' => today()->toDateString(),
            'description' => 'Mariam Confidential monthly salary 9876.50 QAR',
        ]);

        /** @var LaleenCommandCenterService $service */
        $service = app(LaleenCommandCenterService::class);

        // 1. Telemetry & directory lookup never expose salary, compensation, or PIN data
        $snapshotJson = json_encode($service->getLiveTelemetrySnapshot());
        $lookupJson = json_encode($service->lookup_client_or_staff('Mariam'));

        foreach ([$snapshotJson, $lookupJson] as $payloadStr) {
            $this->assertStringNotContainsString('8473', (string) $payloadStr);
            $this->assertStringNotContainsString('6194', (string) $payloadStr);
            $this->assertStringNotContainsString('14321', (string) $payloadStr);
            $this->assertStringNotContainsString('7654', (string) $payloadStr);
            $this->assertStringNotContainsString('64.25', (string) $payloadStr);
            $this->assertStringNotContainsString('base_salary', (string) $payloadStr);
            $this->assertStringNotContainsString('hourly_wage', (string) $payloadStr);
            $this->assertStringNotContainsString('compensation_amount', (string) $payloadStr);
            $this->assertStringNotContainsString('contract_pin', (string) $payloadStr);
            $this->assertStringNotContainsString('Salaries & Wages', (string) $payloadStr);
            $this->assertStringNotContainsString('secret-contract-token-xyz', (string) $payloadStr);
        }

        // 2. Outbound LLM request context never contains contract compensation, base salary, wages, or PINs
        config(['services.gemini.api_key' => 'privacy-check-gemini-key']);

        Http::fake([
            '*generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'Mariam Confidential is active at Old Airport with 0 QAR MTD upsells.'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $staffChatResp = $this->actingAs($this->admin)->postJson(route('command-center.ask'), [
            'prompt' => 'Lookup Mariam Confidential upsell performance',
        ]);
        $staffChatResp->assertOk();

        Http::assertSent(function ($request) {
            $rawBody = json_encode($request->data());
            return !str_contains($rawBody, '8473')
                && !str_contains($rawBody, '6194')
                && !str_contains($rawBody, '14321')
                && !str_contains($rawBody, '7654')
                && !str_contains($rawBody, '64.25')
                && !str_contains($rawBody, 'Salaries & Wages')
                && !str_contains($rawBody, 'secret-contract-token-xyz');
        });

        // 3. Direct questions asking for salary, compensation, or PIN are blocked by the privacy guardrail
        foreach ([
            "What is Mariam's base salary?",
            "Show staff contract compensation amounts",
            "What is Nadia's contract PIN code?",
        ] as $restrictedQuestion) {
            $blockedResp = $this->actingAs($this->admin)->postJson(route('command-center.ask'), [
                'prompt' => $restrictedQuestion,
            ]);

            $blockedResp->assertOk()
                ->assertJsonPath('privacy_blocked', true);
            $this->assertStringContainsString('strictly confidential', $blockedResp->json('reply'));
            $this->assertStringNotContainsString('9876', $blockedResp->json('reply'));
            $this->assertStringNotContainsString('14321', $blockedResp->json('reply'));
            $this->assertStringNotContainsString('8473', $blockedResp->json('reply'));
        }
    }

    public function test_crm_assistant_enforces_doha_time_awareness_clean_roster_human_tone_and_real_create_ops_task(): void
    {
        $ahanaUser = User::factory()->create([
            'name' => 'Ahana Manager',
            'email' => 'ahana@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
        ]);

        // Freeze time to late night in Doha (23:38 AST — past 22:00 AST branch close)
        $lateNightDoha = \Illuminate\Support\Carbon::parse('2026-12-28 23:38:00', \App\Services\OpsAuditService::TIMEZONE);
        \Illuminate\Support\Carbon::setTestNow($lateNightDoha);

        try {
            /** @var LaleenCommandCenterService $service */
            $service = app(LaleenCommandCenterService::class);
            $sysPrompt = $service->buildSystemInstruction([], [], 'fast');

            // 1. Exact Doha time & after-hours tomorrow-morning deadline rule prominently injected
            $this->assertStringContainsString('CURRENT DOHA TIME & STRICT DEADLINE RULE:', $sysPrompt);
            $this->assertStringContainsString('23:38 AST', $sysPrompt);
            $this->assertStringContainsString('NEVER set, recommend, or log a deadline in the past', $sysPrompt);
            $this->assertStringContainsString('PAST branch closing time (22:00 AST)', $sysPrompt);
            $this->assertStringContainsString('Tomorrow, 10:00 AM AST', $sysPrompt);

            // 2. Clean official roster — zero stale Sana or Arbab references
            $this->assertStringNotContainsString('Arbab', $sysPrompt);
            $this->assertStringNotContainsString('Sana', $sysPrompt);
            foreach (['Afnan', 'Ahana', 'Rhea', 'Laden', 'Zoya', 'Areeba', 'Ayan'] as $officialMember) {
                $this->assertStringContainsString($officialMember, $sysPrompt);
            }
            $this->assertStringContainsString('Owner & Social Media Editor', $sysPrompt);

            // 3. Warm human COO phrasing & Leila Hormozi COO Mental Models — zero robotic governance language
            $this->assertStringNotContainsString('Per our data governance rules', $sysPrompt);
            $this->assertStringContainsString("I don't have live access to that yet, and I won't promise a manual pull I can't automate", $sysPrompt);
            $this->assertStringContainsString('LALEEN CRM OPERATIONAL BIBLE (v2026.12-v8)', $sysPrompt);
            $this->assertStringContainsString('LEILA HORMOZI COO MENTAL MODELS:', $sysPrompt);
            $this->assertStringContainsString('4-Multiplier Decision Filter:', $sysPrompt);
            $this->assertStringContainsString('Diagnose via SOP → Skill → Will:', $sysPrompt);

            // 4. Live `create_ops_task` tool in CRM Assistant creates a real OpsActionItem,
            //    automatically guards against past deadlines (20:00 today -> Tomorrow 10:00 AM AST),
            //    and replaces any dangling "Ops Task ID #" placeholder with the real numeric ID.
            config([
                'services.gemini.api_key' => 'test-ops-task-key',
                'services.gemini.command_model' => 'gemini-2.5-flash',
            ]);

            Http::fake([
                '*gemini-2.5-flash:generateContent*' => Http::sequence()
                    ->push([
                        'candidates' => [
                            [
                                'content' => [
                                    'parts' => [
                                        [
                                            'functionCall' => [
                                                'name' => 'create_ops_task',
                                                'args' => [
                                                    'title' => 'Close Old Airport unpaid POS checkouts',
                                                    'owner' => 'Ahana',
                                                    'deadline' => 'Today, 8:00 PM AST', // past relative to 23:38 AST
                                                    'branch' => 'old_airport',
                                                    'priority' => 'urgent',
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ], 200)
                    ->push([
                        'candidates' => [
                            [
                                'content' => [
                                    'parts' => [
                                        [
                                            // Even if the model tries to output a broken placeholder, sanitizer replaces it cleanly
                                            'text' => 'Logged for Ahana under Ops Task ID # — due tomorrow morning at 10:00 AM AST.',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ], 200),
            ]);

            $resp = $this->actingAs($this->admin)->postJson(route('command-center.ask'), [
                'prompt' => 'Log an urgent ops task for Ahana to close Old Airport unpaid POS checkouts.',
                'mode' => 'fast',
            ]);

            $resp->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('ai_live', true);
            $this->assertContains('create_ops_task', $resp->json('tools_used'));

            $created = OpsActionItem::query()->where('title', 'Close Old Airport unpaid POS checkouts')->first();
            $this->assertNotNull($created);
            $this->assertSame('Old Airport', $created->scope);
            $this->assertSame('urgent', $created->priority);
            $this->assertSame(['Ahana'], $created->assigned_names);
            $this->assertSame([$ahanaUser->id], $created->assigned_user_ids);

            // Deadline must NEVER be in the past — past 22:00 AST snaps to Tomorrow 10:00 AM AST
            $dueQatar = $created->due_at->copy()->timezone(\App\Services\OpsAuditService::TIMEZONE);
            $this->assertTrue($dueQatar->gt($lateNightDoha));
            $this->assertSame('2026-12-29 10:00', $dueQatar->format('Y-m-d H:i'));

            // Reply contains the REAL numeric Ops Task ID and zero broken "Ops Task ID #" placeholder
            $this->assertStringContainsString('Ops Task #' . $created->id, (string) $resp->json('reply'));
            $this->assertStringNotContainsString('Ops Task ID #', (string) $resp->json('reply'));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_deep_mode_falls_back_on_timeout_and_preserves_empty_function_call_args_object_and_tools_on_hop_one(): void
    {
        config([
            'services.gemini.api_key' => 'mock-gemini-deep-key',
            'services.gemini.thinking_model' => 'gemini-3.5-flash',
            'services.gemini.command_fallback_models' => ['gemini-2.5-flash'],
        ]);

        $capturedHopPayloads = [];

        Http::fake(function (\Illuminate\Http\Client\Request $req) use (&$capturedHopPayloads) {
            $url = $req->url();
            $capturedHopPayloads[] = [
                'url' => $url,
                'raw_body' => $req->body(),
                'data' => $req->data(),
            ];

            // 1. Primary thinking model times out -> must NOT abort; must fall back cleanly to gemini-2.5-flash
            if (str_contains($url, 'models/gemini-3.5-flash:generateContent') && count($capturedHopPayloads) === 1) {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 35000 milliseconds');
            }

            // 2. Fallback model on Hop 0 returns a functionCall with empty args `{}`
            if (str_contains($url, 'models/gemini-2.5-flash:generateContent') && count($capturedHopPayloads) === 2) {
                return Http::response([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    [
                                        'functionCall' => [
                                            'name' => 'read_team_roster_and_kpis',
                                            'args' => new \stdClass(),
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            // 3. Hop 1 completes cleanly with final executive action plan
            return Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => '**Bottom Line:** Fix the 4 CRM Offer Readiness pillars before scaling Meta ad spend.',
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200);
        });

        $resp = $this->actingAs($this->admin)->postJson(route('command-center.ask'), [
            'prompt' => 'Give me an exact action plan for the 230 QAR promo offer readiness.',
            'mode' => 'deep',
        ]);

        $resp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', true);
        $this->assertStringContainsString('4 CRM Offer Readiness pillars', (string) $resp->json('reply'));
        $this->assertContains('read_team_roster_and_kpis', $resp->json('tools_used'));

        // Verify at least 3 HTTP calls: Hop 0 primary timeout -> Hop 0 fallback tool call -> Hop 1 final synthesis
        $this->assertGreaterThanOrEqual(3, count($capturedHopPayloads));
        $hopOne = $capturedHopPayloads[2];

        // Hop 1 MUST still declare `tools` AND serialize empty `functionCall.args` as `{}` (never `[]`)
        $this->assertArrayHasKey('tools', $hopOne['data']);
        $this->assertStringContainsString('"args":{}', $hopOne['raw_body']);
        $this->assertStringNotContainsString('"args":[]', $hopOne['raw_body']);
    }

    public function test_deep_analysis_locks_mode_recovers_from_max_tokens_empty_output_and_handles_greetings_naturally(): void
    {
        // 1. UI renders ZERO Concise / Deep Analysis toggle controls
        $page = $this->actingAs($this->admin)->get(route('command-center.index'));
        $page->assertOk()
            ->assertDontSee('cc-mode-switch', false)
            ->assertDontSee('data-cc-mode', false)
            ->assertDontSee('>Concise<', false);

        // 2. Primary model returns HTTP 200 MAX_TOKENS with thought-only empty text -> must fall back cleanly
        //    to secondary model (NEVER silently falling back to static Live Salon Snapshot) and send 8192 maxOutputTokens + thinkingConfig
        config([
            'services.gemini.api_key' => 'mock-deep-recovery-key',
            'services.gemini.thinking_model' => 'gemini-4-neon',
            'services.gemini.command_fallback_models' => ['gemini-helium'],
        ]);

        $captured = [];
        Http::fake(function (\Illuminate\Http\Client\Request $req) use (&$captured) {
            $captured[] = [
                'url' => $req->url(),
                'data' => $req->data(),
            ];

            if (str_contains($req->url(), 'models/gemini-4-neon:generateContent') && count($captured) === 1) {
                return Http::response([
                    'candidates' => [[
                        'finishReason' => 'MAX_TOKENS',
                        'content' => [
                            'parts' => [['text' => '']],
                        ],
                    ]],
                    'usageMetadata' => [
                        'promptTokenCount' => 18000,
                        'thoughtsTokenCount' => 3072,
                    ],
                ], 200);
            }

            if (str_contains($req->url(), 'models/gemini-helium:generateContent')) {
                return Http::response([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [[
                                'text' => '**Bottom Line:** Old Airport and Al Wakrah operational audit completed cleanly via Deep Analysis.',
                            ]],
                        ],
                    ]],
                ], 200);
            }

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => 'Doing great, Afnan — keeping a close eye on both branches for you. What would you like to look into?',
                        ]],
                    ],
                ]],
            ], 200);
        });

        // Even if a legacy client sends `mode: fast`, backend locks strictly to `deep`
        $opsResp = $this->actingAs($this->admin)->postJson(route('command-center.ask'), [
            'prompt' => 'Compare Old Airport and Al Wakrah operational bottlenecks this month.',
            'mode' => 'fast',
        ]);

        $opsResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('mode', 'deep')
            ->assertJsonPath('model', 'gemini-helium')
            ->assertJsonPath('ai_live', true);
        $this->assertStringContainsString('operational audit completed cleanly', (string) $opsResp->json('reply'));
        $this->assertStringNotContainsString('Live Salon Snapshot', (string) $opsResp->json('reply'));

        // Verify calibrated Deep Analysis thinkingConfig and 8192 output token headroom
        $this->assertCount(2, $captured);
        $this->assertSame(8192, data_get($captured[0]['data'], 'generationConfig.maxOutputTokens'));
        $this->assertSame('low', data_get($captured[0]['data'], 'generationConfig.thinkingConfig.thinkingLevel'));
        $this->assertSame('medium', data_get($captured[1]['data'], 'generationConfig.thinkingConfig.thinkingLevel'));

        // 3. Casual greeting ("how are you?") runs live Deep Analysis with conversational routing (mode=NONE tools, natural reply)
        $greetResp = $this->actingAs($this->admin)->postJson(route('command-center.ask'), [
            'prompt' => 'how are you?',
            'mode' => 'deep_analysis',
        ]);

        $greetResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('mode', 'deep')
            ->assertJsonPath('model', 'gemini-4-neon')
            ->assertJsonPath('ai_live', true);
        $this->assertStringContainsString('Doing great', (string) $greetResp->json('reply'));
        $this->assertStringNotContainsString('Live Salon Snapshot', (string) $greetResp->json('reply'));
        $this->assertSame('NONE', data_get($captured[2]['data'], 'toolConfig.functionCallingConfig.mode'));
    }
}
