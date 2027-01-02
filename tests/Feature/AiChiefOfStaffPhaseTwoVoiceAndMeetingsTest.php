<?php

namespace Tests\Feature;

use App\Jobs\FinalizeMeetStreamTranscriptJob;
use App\Models\AiEaMeeting;
use App\Models\AiEaVoiceSession;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\MonthlyReelItem;
use App\Models\OpsActionItem;
use App\Models\Staff;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaPreCallBriefBuilder;
use App\Services\Ea\MeetStreamService;
use App\Support\ContentCalendarBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AiChiefOfStaffPhaseTwoVoiceAndMeetingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $chatAgent;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 28, 15, 0, 0, 'Asia/Qatar'));

        config([
            'app.url' => 'https://crm.laleen.qa',
            'services.gemini.key' => 'super-secret-server-gemini-key-999',
            'services.gemini.api_key' => 'super-secret-server-gemini-key-999',
            'services.gemini.ea_fast_model' => 'gemini-3.5-flash-lite',
            'services.gemini.ea_brief_model' => 'gemini-4-neon',
            'services.gemini.ea_fallback_model' => 'gemini-3.5-flash-lite',
            'services.gemini.live_model' => 'gemini-live-1',
            'services.gemini.live_voice' => 'Nika',
            'services.gemini.live_language' => 'en-US',
            'services.gemini.live_thinking_level' => 'low',
            'services.telegram.bot_token' => '123456:TEST_TELEGRAM_BOT_TOKEN',
            'services.telegram.webhook_secret' => '',
            'services.telegram.api_base' => 'https://api.telegram.org',
            'services.meetstream.api_key' => 'test-meetstream-api-key-777',
            'services.meetstream.base_url' => 'https://api.meetstream.ai/api/v1',
            'services.meetstream.bot_name' => 'Laleen EA (Chief of Staff)',
            'services.meetstream.webhook_secret' => '',
        ]);

        $this->admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnanakbarghulam@gmail.com',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->chatAgent = User::factory()->create([
            'name' => 'Zoya',
            'email' => 'zoya@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        TelegramConfig::current()->update([
            'owner_chat_id' => 9171548773,
            'hq_group_id' => -100999888,
            'topic_ids' => [
                'old_airport' => 101,
                'al_wakrah' => 102,
                'chat_leads' => 103,
                'content_offers' => 104,
                'escalations' => 105,
            ],
            'bot_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // =========================================================================
    // 1. VOICE SESSION EPHEMERAL TOKEN GENERATION, BIBLE INJECTION & AUTH GUARD
    // =========================================================================

    public function test_voice_session_endpoint_mints_ephemeral_token_injects_bible_and_blocks_non_admins(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'id' => 'int_live_laleen_001',
                'status' => 'in_progress',
            ], 200),
            'generativelanguage.googleapis.com/v1beta/interactions/int_live_laleen_001/auth_tokens' => Http::response([
                'auth_token' => 'auth_tokens/ephemeral_short_lived_abc123',
                'expires_at' => '2026-12-28T15:30:00Z',
            ], 200),
        ]);

        // Unauthenticated & non-admin strictly blocked
        $this->postJson(route('ai-ea.voice.session'))->assertUnauthorized();
        $this->actingAs($this->chatAgent)->postJson(route('ai-ea.voice.session'))->assertForbidden();
        $this->actingAs($this->chatAgent)->postJson(route('ai-ea.voice.tool'), ['tool' => 'get_live_ops_audit'])->assertForbidden();
        $this->actingAs($this->chatAgent)->postJson(route('ai-ea.meetings.store'), [
            'meet_url' => 'https://meet.google.com/abc-defg-hij',
            'title' => 'Unauthorized',
        ])->assertForbidden();

        // Admin views Live Voice & Meetings tabs cleanly (UI displays Laleen EA while underlying Gemini Live voice remains Nika)
        $this->actingAs($this->admin)
            ->get(route('command-center.index', ['tab' => 'voice']))
            ->assertOk()
            ->assertSee('Talk to Laleen EA (Live Voice)')
            ->assertSee('gemini-live-1')
            ->assertSee('Voice: Laleen EA')
            ->assertSee('Ready to talk with Laleen EA')
            ->assertDontSee('Voice: Nika')
            ->assertDontSee('Ready to talk with Nika')
            ->assertSee('Start Call');

        $this->actingAs($this->admin)
            ->get(route('command-center.index', ['tab' => 'meetings']))
            ->assertOk()
            ->assertSee('Join Google Meet')
            ->assertSee('Send Laleen EA to Meeting')
            ->assertSee('Laleen EA (Chief of Staff)');

        // Admin mints ephemeral session
        $resp = $this->actingAs($this->admin)
            ->postJson(route('ai-ea.voice.session'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('interaction_id', 'int_live_laleen_001')
            ->assertJsonPath('auth_token', 'auth_tokens/ephemeral_short_lived_abc123')
            ->assertJsonPath('model', 'gemini-live-1')
            ->assertJsonPath('voice_name', 'Nika')
            ->assertJsonPath('thinking_level', 'low')
            ->assertJsonPath('webrtc_url', 'https://generativelanguage.googleapis.com/v1beta/interactions/int_live_laleen_001:webrtc');

        // Security check: server GEMINI_API_KEY is NEVER leaked to the browser
        $this->assertStringNotContainsString('super-secret-server-gemini-key-999', $resp->getContent());

        // Verify exact Live Interactions API v1beta wire payload (`store: false`, array `speech_config`, lowercase `thinking_level`, Operational Bible + 4 tools)
        Http::assertSent(function (HttpClientRequest $req) {
            if ($req->url() !== 'https://generativelanguage.googleapis.com/v1beta/interactions') {
                return false;
            }
            $body = $req->data();
            $sys = (string) ($body['system_instruction'] ?? '');
            $toolNames = array_map(fn (array $t) => $t['name'] ?? '', $body['tools'] ?? []);

            return $req->hasHeader('x-goog-api-key', 'super-secret-server-gemini-key-999')
                && ($body['model'] ?? null) === 'gemini-live-1'
                && ($body['store'] ?? null) === false
                && data_get($body, 'generation_config.thinking_level') === 'low'
                && array_key_exists('transcription_config', $body['generation_config'] ?? [])
                && data_get($body, 'generation_config.speech_config.0.voice') === 'Nika'
                && str_contains($sys, 'Warm, Human, Leila Hormozi COO Standard')
                && str_contains($sys, 'STRICT DATA INTEGRITY RULE')
                && str_contains($sys, 'Never promise to pull unavailable data or send custom follow-ups to Telegram after the call.')
                && str_contains($sys, 'Old Airport (Manager: Ahana)')
                && str_contains($sys, 'Al Wakrah (Manager: Rhea)')
                && str_contains($sys, 'laleenrituals.com')
                && ! str_contains($sys, 'Faye')
                && ! str_contains($sys, 'pull right after we hang up')
                && str_contains($sys, 'LALEEN CRM OPERATIONAL BIBLE (v' . CrmOperationalBible::VERSION . ')')
                && str_contains($sys, 'zero markdown, asterisks')
                && in_array('get_live_ops_audit', $toolNames, true)
                && in_array('get_branch_pulse', $toolNames, true)
                && in_array('get_staff_kpi_status', $toolNames, true)
                && in_array('read_ea_management_threads', $toolNames, true)
                && in_array('create_ea_management_thread', $toolNames, true)
                && ! in_array('create_ops_action_item', $toolNames, true);
        });

        $this->assertDatabaseHas('ai_ea_voice_sessions', [
            'interaction_id' => 'int_live_laleen_001',
            'model' => 'gemini-live-1',
            'voice_name' => 'Nika',
            'status' => 'active',
        ]);
    }

    // =========================================================================
    // 2. LIVE VOICE TOOL ENDPOINT + HANG-UP SUMMARY + SEND TO OWNER DM
    // =========================================================================

    public function test_live_voice_tool_calls_complete_summary_and_owner_dm_delivery(): void
    {
        $now = Carbon::now('Asia/Qatar');

        // Seed branch unpaid booking + overdue reel + staff with confidential salary (must never leak)
        Appointment::create([
            'customer_name' => 'Mariam Doha',
            'phone' => '+97455110022',
            'branch' => 'old_airport',
            'booking_date' => $now->toDateString(),
            'start_time' => '16:00',
            'appointment_datetime' => $now->copy()->setTime(16, 0),
            'service_name' => 'Balayage',
            'price' => 420,
            'status' => 'confirmed',
            'paid_at' => null,
        ]);

        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-12-26',
            'service_or_topic' => 'Caramel Lob Reveal',
            'status' => MonthlyReelItem::STATUS_PENDING,
            'cover_ready' => false,
        ]);

        $ahanaUser = User::factory()->create([
            'name' => 'Ahana Sharma',
            'email' => 'ahana.voice.tool@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
        ]);

        Staff::create([
            'name' => 'Ahana Sharma',
            'branch' => 'old_airport',
            'employment_type' => 'Salon Manager',
            'bookable' => false,
            'base_salary' => 8888.00,
            'contract_pin' => '9421',
            'user_id' => $ahanaUser->id,
        ]);

        $voiceSession = AiEaVoiceSession::create([
            'user_id' => $this->admin->id,
            'interaction_id' => 'int_live_tool_test',
            'model' => 'gemini-live-1',
            'voice_name' => 'Nika',
            'status' => AiEaVoiceSession::STATUS_ACTIVE,
            'started_at' => $now,
        ]);

        // Tool 1: get_live_ops_audit
        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.voice.tool'), [
                'tool' => 'get_live_ops_audit',
                'voice_session_id' => $voiceSession->id,
                'call_id' => 'call_1',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('result.audit.content_and_offers.content_execution.laleen_beauty_salon.overdue_reels_count', 1);

        // Tool 2: get_branch_pulse (Old Airport unpaid booking diagnostic)
        $branchResp = $this->actingAs($this->admin)
            ->postJson(route('ai-ea.voice.tool'), [
                'tool' => 'get_branch_pulse',
                'arguments' => ['branch' => 'old_airport'],
                'voice_session_id' => $voiceSession->id,
                'call_id' => 'call_2',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('result.branches.old_airport.total_bookings', 1)
            ->assertJsonPath('result.branches.old_airport.paid_count', 0)
            ->assertJsonPath('result.branches.old_airport.unpaid_count', 1);

        $branchDiag = json_encode($branchResp->json('result.diagnostics'));
        $this->assertStringContainsString('Salon floor POS checkouts are NOT yet rolled out', (string) $branchDiag);
        $this->assertStringNotContainsString('missed POS checkout logging', (string) $branchDiag);

        // Tool 3: get_staff_kpi_status (strictly zero salary/PIN leakage)
        $kpiResp = $this->actingAs($this->admin)
            ->postJson(route('ai-ea.voice.tool'), [
                'tool' => 'get_staff_kpi_status',
                'arguments' => ['staff_name' => 'Zoya'],
                'voice_session_id' => $voiceSession->id,
                'call_id' => 'call_3',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertStringNotContainsString('8888', $kpiResp->getContent());
        $this->assertStringNotContainsString('9421', $kpiResp->getContent());

        // Tool 4a: create_ea_management_thread WITHOUT owner confirmation is cleanly held for confirmation
        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.voice.tool'), [
                'tool' => 'create_ea_management_thread',
                'arguments' => [
                    'title' => 'Verify Old Airport POS checkouts before closing',
                    'staff_name' => 'Ahana',
                    'deadline' => 'Tomorrow, 10:00 AM AST',
                    'confirmed_by_owner' => false,
                ],
                'voice_session_id' => $voiceSession->id,
                'call_id' => 'call_4a',
            ])
            ->assertOk()
            ->assertJsonPath('result.requires_confirmation', true);

        $this->assertSame(0, \App\Models\EaManagementThread::count());
        $this->assertSame(0, OpsActionItem::count());

        // Tool 4b: create_ea_management_thread WITH confirmed_by_owner = true opens EA Management Inbox thread (zero OpsActionItem)
        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.voice.tool'), [
                'tool' => 'create_ea_management_thread',
                'arguments' => [
                    'title' => 'Verify Old Airport POS checkouts before closing',
                    'staff_name' => 'Ahana',
                    'deadline' => 'Tomorrow, 10:00 AM AST',
                    'priority' => 'critical',
                    'confirmed_by_owner' => true,
                ],
                'voice_session_id' => $voiceSession->id,
                'call_id' => 'call_4b',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('result.thread.staff_name', 'Ahana Sharma')
            ->assertJsonPath('result.thread.priority', 'critical');

        $this->assertDatabaseHas('ea_management_threads', [
            'staff_user_id' => $ahanaUser->id,
            'title' => 'Verify Old Airport POS checkouts before closing',
            'priority' => 'critical',
            'is_test' => false,
        ]);
        $this->assertSame(0, OpsActionItem::count());

        // Tool calls recorded on voice session
        $this->assertCount(5, $voiceSession->fresh()->tool_calls_json);

        // Hang-up completion summarizes transcript via gemini-4-neon + Send Summary to Owner DM
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => 'Reviewed Old Airport unpaid checkout gap (420 QAR) and 1 overdue Salon Reel. Created urgent Ops task for Ahana.',
                            'decisions' => ['Audit Old Airport POS checkouts before Blind EOD Close'],
                            'action_items' => [
                                ['title' => 'Publish overdue Caramel Lob Reel', 'owner' => 'Afnan', 'scope' => 'Marketing & Ads', 'priority' => 'normal'],
                            ],
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 320, 'candidatesTokenCount' => 85],
            ], 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 701]], 200),
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.voice.complete', $voiceSession), [
                'duration_seconds' => 145,
                'transcript' => [
                    ['source' => 'user', 'text' => 'Nika, why is Old Airport paid revenue zero today?'],
                    ['source' => 'model', 'text' => 'Old Airport has 1 confirmed booking worth 420 QAR awaiting front-desk POS logging.'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('session.duration', '2:25')
            ->assertJsonPath('session.transcript_turns', 2)
            ->assertJsonPath('session.action_items.0.title', 'Publish overdue Caramel Lob Reel');

        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.voice.send-dm', $voiceSession))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertNotNull($voiceSession->fresh()->sent_to_owner_at);

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === 9171548773
            && str_contains((string) ($req->data()['text'] ?? ''), 'Live Voice Call Brief')
            && str_contains((string) ($req->data()['text'] ?? ''), '<b>Executive Summary</b>')
            && str_contains((string) ($req->data()['text'] ?? ''), '<b>Full Transcript (2 turns)</b>')
            && str_contains((string) ($req->data()['text'] ?? ''), 'Nika, why is Old Airport paid revenue zero today?')
            && str_contains((string) ($req->data()['text'] ?? ''), 'awaiting front-desk POS logging'));
    }

    // =========================================================================
    // 3. GOOGLE MEET DISPATCH (CRM UI + /join_meet) & MEETSTREAM.AI WEBHOOK
    // =========================================================================

    public function test_google_meet_dispatch_from_ui_and_telegram_and_meetstream_webhook_automation(): void
    {
        $webhookSecret = 'meetstream-secret-2026';
        config(['services.meetstream.webhook_secret' => $webhookSecret]);

        Http::fake([
            'api.meetstream.ai/api/v1/bots/create_bot' => Http::sequence()
                ->push([
                    'bot_id' => 'ms_bot_001',
                    'transcript_id' => 'ms_tx_001',
                    'status' => 'joining',
                ], 201)
                ->push([
                    'bot_id' => 'ms_bot_tg_002',
                    'transcript_id' => 'ms_tx_tg_002',
                    'status' => 'joining',
                ], 201),
            'api.meetstream.ai/api/v1/bots/ms_bot_001/status' => Http::response([
                'bot_id' => 'ms_bot_001',
                'status' => 'inmeeting',
            ], 200),
            'api.meetstream.ai/api/v1/bots/ms_bot_tg_002/remove_bot' => Http::response([
                'ok' => true,
            ], 200),
            'api.meetstream.ai/api/v1/transcript/ms_tx_001/get_transcript' => Http::response([
                [
                    'participant' => ['name' => 'Afnan'],
                    'words' => [
                        ['text' => 'Rhea'],
                        ['text' => 'please'],
                        ['text' => 'finish'],
                        ['text' => 'evaluations'],
                        ['text' => 'before'],
                        ['text' => 'Wednesday.'],
                    ],
                ],
                [
                    'speaker' => 'Laden',
                    'transcript' => 'I will clear the 12 overdue chat leads with Zoya and Areeba before 2 PM.',
                    'start_time' => 14.2,
                ],
            ], 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 912]], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => 'Weekly Branch Sync aligned Old Airport and Al Wakrah on Monday evaluation deadlines and clearing 12 overdue leads.',
                            'decisions' => ['Laden to redistribute overdue leads by 2 PM AST'],
                            'action_items' => [
                                ['title' => 'Submit Al Wakrah staff evaluations before Wed 00:00', 'owner' => 'Rhea', 'scope' => 'Al Wakrah', 'priority' => 'urgent'],
                                ['title' => 'Clear 12 overdue chat leads with Zoya & Areeba', 'owner' => 'Laden', 'scope' => 'CRM & General', 'priority' => 'normal'],
                            ],
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 410, 'candidatesTokenCount' => 110],
            ], 200),
        ]);

        User::factory()->create([
            'name' => 'Rhea Jacob',
            'email' => 'rhea.meet@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
        ]);
        User::factory()->create([
            'name' => 'Laden Coordinator',
            'email' => 'laden.meet@laleen.qa',
            'role' => 'sales_coordinator',
            'is_active' => true,
        ]);

        // 1. Invalid non-Google-Meet URL is rejected cleanly
        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.meetings.store'), [
                'meet_url' => 'https://example.com/not-a-meet',
                'title' => 'Invalid Meeting',
            ])
            ->assertStatus(422);

        // 2. Admin dispatches "Laleen EA (Chief of Staff)" from CRM UI via MeetStream.ai
        $createResp = $this->actingAs($this->admin)
            ->postJson(route('ai-ea.meetings.store'), [
                'meet_url' => 'https://meet.google.com/abc-defg-hij',
                'title' => 'Weekly Branch Sync',
                'target_topic_key' => 'al_wakrah',
                'auto_create_ops_tasks' => true,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('bot_id', 'ms_bot_001')
            ->assertJsonPath('transcript_id', 'ms_tx_001');

        $meeting = AiEaMeeting::findOrFail($createResp->json('meeting.id'));
        $this->assertSame('meetstream', $meeting->provider);
        $this->assertSame(AiEaMeeting::STATUS_JOINING, $meeting->status);
        $this->assertSame('ms_bot_001', $meeting->recall_bot_id);
        $this->assertSame('ms_tx_001', $meeting->transcript_id);

        // Verify exact MeetStream API v1 contract: `Token` auth header, `Idempotency-Key`, `meeting_link` (NOT `meeting_url`), recording_config.transcript.provider object
        Http::assertSent(function (HttpClientRequest $req) {
            if ($req->url() !== 'https://api.meetstream.ai/api/v1/bots/create_bot') {
                return false;
            }
            $data = $req->data();

            return $req->hasHeader('Authorization', 'Token test-meetstream-api-key-777')
                && ! empty($req->header('Idempotency-Key'))
                && ($data['meeting_link'] ?? null) === 'https://meet.google.com/abc-defg-hij'
                && ! array_key_exists('meeting_url', $data)
                && ($data['bot_name'] ?? null) === 'Laleen EA (Chief of Staff)'
                && ($data['video_required'] ?? null) === false
                && ($data['audio_separate_streams'] ?? null) === true
                && data_get($data, 'recording_config.transcript.provider.meetstream.language') === 'auto'
                && data_get($data, 'recording_config.transcript.provider.meetstream.translate') === false
                && ! empty(data_get($data, 'custom_attributes.crm_meeting_id'));
        });

        // Verify getBotStatus() helper hits GET /bots/{bot_id}/status with Token header
        $statusRes = app(MeetStreamService::class)->getBotStatus('ms_bot_001');
        $this->assertTrue($statusRes['ok']);
        $this->assertSame('inmeeting', $statusRes['status']);

        // 3. Telegram /join_meet from non-owner is blocked; from Owner DM (9171548773) dispatches MeetStream bot
        $this->postJson('/api/telegram/webhook', [
            'message' => [
                'message_id' => 40,
                'chat' => ['id' => 5550009, 'type' => 'private'],
                'from' => ['id' => 5550009, 'first_name' => 'Staff'],
                'text' => '/join_meet https://meet.google.com/unauth-link',
            ],
        ])->assertOk();
        $this->assertSame(1, AiEaMeeting::count());

        $this->postJson('/api/telegram/webhook', [
            'message' => [
                'message_id' => 41,
                'chat' => ['id' => 9171548773, 'type' => 'private'],
                'from' => ['id' => 9171548773, 'first_name' => 'Afnan'],
                'text' => '/join_meet https://meet.google.com/xyz-uvwx-rst Paid Ads Sync',
            ],
        ])->assertOk();

        $tgMeeting = AiEaMeeting::where('recall_bot_id', 'ms_bot_tg_002')->firstOrFail();
        $this->assertSame('ms_tx_tg_002', $tgMeeting->transcript_id);
        $this->assertSame('Paid Ads Sync', $tgMeeting->title);

        // Verify removeBot() via POST /ai-ea/meetings/{meeting}/leave -> GET /bots/{bot_id}/remove_bot
        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.meetings.leave', $tgMeeting))
            ->assertOk()
            ->assertJsonPath('ok', true);

        Http::assertSent(fn (HttpClientRequest $req) => $req->url() === 'https://api.meetstream.ai/api/v1/bots/ms_bot_tg_002/remove_bot'
            && $req->method() === 'GET'
            && $req->hasHeader('Authorization', 'Token test-meetstream-api-key-777'));

        // Helper to sign raw JSON payload with HMAC-SHA256 `X-MeetStream-Signature`
        $postSignedWebhook = function (array $payload) use ($webhookSecret) {
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES);
            $sig = 'sha256=' . hash_hmac('sha256', $raw, $webhookSecret);

            return $this->call(
                'POST',
                '/api/webhooks/meetstream',
                [],
                [],
                [],
                [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json',
                    'HTTP_X_MEETSTREAM_SIGNATURE' => $sig,
                ],
                $raw
            );
        };

        // 4. MeetStream Webhook HMAC verification rejects missing or invalid signature with 403
        $this->postJson('/api/webhooks/meetstream', ['event' => 'bot.inmeeting', 'bot_id' => 'ms_bot_001'], [
            'X-MeetStream-Signature' => 'sha256=deadbeef',
        ])->assertForbidden();

        // 5. Unknown event returns 200 OK gracefully without erroring
        $postSignedWebhook([
            'event' => 'workspace.ping',
            'bot_id' => 'ms_bot_001',
        ])
            ->assertOk()
            ->assertJsonPath('ignored', true);

        // 6. Real-time status updates (`bot_event ?? event`): bot.in_waiting_room -> bot.inmeeting -> bot.stopped
        $postSignedWebhook([
            'event' => 'bot.status',
            'bot_event' => 'bot.in_waiting_room',
            'bot_id' => 'ms_bot_001',
        ])
            ->assertOk()
            ->assertJsonPath('status', AiEaMeeting::STATUS_JOINING);

        $postSignedWebhook([
            'event' => 'bot.inmeeting',
            'bot_id' => 'ms_bot_001',
        ])
            ->assertOk()
            ->assertJsonPath('status', AiEaMeeting::STATUS_IN_CALL);

        $postSignedWebhook([
            'event' => 'bot.stopped',
            'bot_event' => 'bot.stopped',
            'bot_id' => 'ms_bot_001',
        ])
            ->assertOk()
            ->assertJsonPath('status', AiEaMeeting::STATUS_PROCESSING);

        // 7. `transcription.processed` fetches diarized transcript via GET /transcript/ms_tx_001/get_transcript,
        //    saves transcript_json, runs GeminiEaService, creates 2 OpsActionItems, and sends Owner DM + Al Wakrah topic
        $postSignedWebhook([
            'event' => 'transcription.processed',
            'bot_id' => 'ms_bot_001',
            'transcript_id' => 'ms_tx_001',
        ])
            ->assertOk()
            ->assertJsonPath('status', AiEaMeeting::STATUS_DONE)
            ->assertJsonPath('transcript_turns', 2)
            ->assertJsonPath('summarized', true)
            ->assertJsonPath('owner_notified', true)
            ->assertJsonPath('created_ops_tasks', 2);

        // 8. Subsequent `bot.done` is strictly idempotent (does NOT re-summarize or duplicate Ops tasks / Owner DM)
        $postSignedWebhook([
            'event' => 'bot.done',
            'bot_id' => 'ms_bot_001',
        ])
            ->assertOk()
            ->assertJsonPath('status', AiEaMeeting::STATUS_DONE)
            ->assertJsonPath('summarized', false)
            ->assertJsonPath('created_ops_tasks', 0);

        $meeting->refresh();
        $this->assertCount(2, $meeting->transcript_json ?? []);
        $this->assertSame('Afnan', $meeting->transcript_json[0]['speaker']);
        $this->assertStringContainsString('finish evaluations before Wednesday', $meeting->transcript_json[0]['text']);
        $this->assertSame('Laden', $meeting->transcript_json[1]['speaker']);
        $this->assertStringContainsString('Weekly Branch Sync', (string) $meeting->summary);
        $this->assertCount(2, $meeting->action_items_json ?? []);
        $this->assertNotNull($meeting->summary_sent_to_owner_at);

        $this->assertDatabaseHas('ea_management_threads', [
            'title' => 'Submit Al Wakrah staff evaluations before Wed 00:00',
            'priority' => 'high',
            'is_test' => false,
        ]);
        $this->assertSame(0, OpsActionItem::count());

        Http::assertSent(fn (HttpClientRequest $req) => $req->url() === 'https://api.meetstream.ai/api/v1/transcript/ms_tx_001/get_transcript'
            && $req->hasHeader('Authorization', 'Token test-meetstream-api-key-777'));

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === 9171548773
            && str_contains((string) ($req->data()['text'] ?? ''), 'Google Meet Brief: Weekly Branch Sync'));

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === -100999888
            && (int) ($req->data()['message_thread_id'] ?? 0) === 102
            && str_contains((string) ($req->data()['text'] ?? ''), 'Google Meet Brief: Weekly Branch Sync'));
    }

    /**
     * Test 4: MeetStream hosted MIA Realtime Voice Agent (`agent_config_id`) is included ONLY
     * when the voice bridge toggle is enabled AND `MEETSTREAM_AGENT_CONFIG_ID` is configured,
     * and never sends conflicting `live_audio_required` or `socket_connection_url` keys.
     */
    public function test_meetstream_mia_voice_agent_config_id_toggles_cleanly(): void
    {
        config()->set('services.meetstream.api_key', 'test-meetstream-api-key-777');
        config()->set('services.meetstream.base_url', 'https://api.meetstream.ai/api/v1');
        config()->set('services.meetstream.bot_name', 'Laleen EA (Chief of Staff)');
        config()->set('services.meetstream.agent_config_id', 'agent_mia_sulafat_001');
        config()->set('services.telegram.bot_token', '999999:FAKE_TOKEN');

        TelegramConfig::create([
            'owner_chat_id' => 9171548773,
            'bot_enabled' => true,
        ]);

        Http::fake([
            'api.meetstream.ai/api/v1/bots/create_bot' => Http::sequence()
                ->push(['bot_id' => 'ms_voice_on_1', 'transcript_id' => 'ms_tx_on_1', 'status' => 'joining'], 201)
                ->push(['bot_id' => 'ms_voice_off_2', 'transcript_id' => 'ms_tx_off_2', 'status' => 'joining'], 201)
                ->push(['bot_id' => 'ms_voice_tg_3', 'transcript_id' => 'ms_tx_tg_3', 'status' => 'joining'], 201)
                ->push(['bot_id' => 'ms_voice_empty_4', 'transcript_id' => 'ms_tx_empty_4', 'status' => 'joining'], 201),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 955]], 200),
        ]);

        // 1. Voice toggle ON + agent_config_id configured -> sends agent_config_id, omits live_audio_required & socket_connection_url
        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.meetings.store'), [
                'meet_url' => 'https://meet.google.com/mia-on-call',
                'title' => 'MIA Voice Enabled Call',
                'voice_enabled' => true,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('voice_agent_attached', true)
            ->assertJsonPath('bot_id', 'ms_voice_on_1');

        // 2. Voice toggle OFF -> omits agent_config_id even when MEETSTREAM_AGENT_CONFIG_ID is configured
        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.meetings.store'), [
                'meet_url' => 'https://meet.google.com/mia-off-call',
                'title' => 'Silent Transcript Only Call',
                'voice_enabled' => false,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('voice_agent_attached', false)
            ->assertJsonPath('bot_id', 'ms_voice_off_2');

        // 3. Telegram /join_meet (voice_enabled defaults true) -> sends agent_config_id & confirms MIA voice in reply
        $this->postJson('/api/telegram/webhook', [
            'message' => [
                'message_id' => 77,
                'chat' => ['id' => 9171548773, 'type' => 'private'],
                'from' => ['id' => 9171548773, 'first_name' => 'Afnan'],
                'text' => '/join_meet https://meet.google.com/mia-tg-call Executive Review',
            ],
        ])->assertOk();

        // 4. Voice toggle ON but agent_config_id NOT configured -> cleanly omits agent_config_id
        config()->set('services.meetstream.agent_config_id', '');
        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.meetings.store'), [
                'meet_url' => 'https://meet.google.com/mia-unconfigured',
                'title' => 'No Agent Config Set',
                'voice_enabled' => true,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('voice_agent_attached', false)
            ->assertJsonPath('bot_id', 'ms_voice_empty_4');

        // Verify exact payloads for all 4 dispatches
        Http::assertSent(function (HttpClientRequest $req) {
            if ($req->url() !== 'https://api.meetstream.ai/api/v1/bots/create_bot') {
                return false;
            }
            $d = $req->data();

            return ($d['meeting_link'] ?? null) === 'https://meet.google.com/mia-on-call'
                && ($d['agent_config_id'] ?? null) === 'agent_mia_sulafat_001'
                && data_get($d, 'recording_config.transcript.provider.meetstream.language') === 'auto'
                && data_get($d, 'recording_config.transcript.provider.meetstream.translate') === false
                && ! array_key_exists('live_audio_required', $d)
                && ! array_key_exists('socket_connection_url', $d);
        });

        Http::assertSent(function (HttpClientRequest $req) {
            if ($req->url() !== 'https://api.meetstream.ai/api/v1/bots/create_bot') {
                return false;
            }
            $d = $req->data();

            return ($d['meeting_link'] ?? null) === 'https://meet.google.com/mia-off-call'
                && ! array_key_exists('agent_config_id', $d)
                && ! array_key_exists('live_audio_required', $d)
                && ! array_key_exists('socket_connection_url', $d);
        });

        Http::assertSent(function (HttpClientRequest $req) {
            if ($req->url() !== 'https://api.meetstream.ai/api/v1/bots/create_bot') {
                return false;
            }
            $d = $req->data();

            return ($d['meeting_link'] ?? null) === 'https://meet.google.com/mia-tg-call'
                && ($d['agent_config_id'] ?? null) === 'agent_mia_sulafat_001'
                && ! array_key_exists('live_audio_required', $d)
                && ! array_key_exists('socket_connection_url', $d);
        });

        Http::assertSent(function (HttpClientRequest $req) {
            if ($req->url() !== 'https://api.meetstream.ai/api/v1/bots/create_bot') {
                return false;
            }
            $d = $req->data();

            return ($d['meeting_link'] ?? null) === 'https://meet.google.com/mia-unconfigured'
                && ! array_key_exists('agent_config_id', $d);
        });

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === 9171548773
            && str_contains((string) ($req->data()['text'] ?? ''), 'MeetStream MIA (Sulafat) active'));
    }

    /**
     * Test 5: Post-meeting transcript timing race — `bot.done` arriving while `getTranscript()`
     * returns HTTP 202 (and missing `transcript_id` discovered via `/bots/{id}/detail`) updates
     * status to completed (`done`), schedules delayed fallback check, and does NOT send a premature
     * empty brief. Subsequent `transcription.processed` fetches diarized lines, runs Gemini, and
     * delivers the real brief to Owner DM.
     */
    public function test_meetstream_bot_done_waits_for_202_transcript_and_summarizes_on_transcription_processed(): void
    {
        Queue::fake();

        $webhookSecret = 'whsec_race_test_999';
        config()->set('services.meetstream.api_key', 'test-meetstream-api-key-777');
        config()->set('services.meetstream.webhook_secret', $webhookSecret);
        config()->set('services.meetstream.base_url', 'https://api.meetstream.ai/api/v1');
        config()->set('services.telegram.bot_token', '999999:FAKE_TOKEN');
        config()->set('services.gemini.key', 'test-gemini-key-123');
        config()->set('services.gemini.api_key', 'test-gemini-key-123');

        TelegramConfig::create([
            'owner_chat_id' => 9171548773,
            'bot_enabled' => true,
        ]);

        // Meeting starts with NO transcript_id stored yet (simulating create_bot returning bot_id only)
        $meeting = AiEaMeeting::create([
            'created_by' => $this->admin->id,
            'meet_url' => 'https://meet.google.com/race-cond-xyz',
            'title' => 'Old Airport Weekly Ops',
            'status' => AiEaMeeting::STATUS_IN_CALL,
            'provider' => 'meetstream',
            'recall_bot_id' => 'ms_bot_race_001',
            'transcript_id' => null,
            'auto_create_ops_tasks' => false,
            'voice_enabled' => true,
        ]);

        Http::fake([
            'api.meetstream.ai/api/v1/bots/ms_bot_race_001/detail' => Http::response([
                'bot_id' => 'ms_bot_race_001',
                'data' => [
                    'transcript_id' => 'ms_tx_race_001',
                ],
            ], 200),
            'api.meetstream.ai/api/v1/transcript/ms_tx_race_001/get_transcript' => Http::sequence()
                ->push(['detail' => 'Transcript is still being processed'], 202)
                ->push([
                    'data' => [
                        'transcript' => [
                            [
                                'participant' => ['name' => 'Afnan'],
                                'words' => [['text' => 'Ahana'], ['text' => 'check'], ['text' => 'POS'], ['text' => 'settlements'], ['text' => 'tonight.']],
                            ],
                            [
                                'speaker' => 'Ahana',
                                'transcript' => 'Confirmed, I will log all 6 pending Old Airport checkouts before 9 PM.',
                                'start_time' => 11.5,
                            ],
                        ],
                    ],
                ], 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 980]], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => 'Old Airport Weekly Ops confirmed Ahana will reconcile all 6 unpaid POS checkouts before 9 PM AST.',
                            'decisions' => ['Zero unpaid completed bookings allowed after 9 PM close'],
                            'action_items' => [
                                ['title' => 'Reconcile 6 pending Old Airport POS checkouts', 'owner' => 'Ahana', 'scope' => 'Old Airport', 'priority' => 'urgent'],
                            ],
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 320, 'candidatesTokenCount' => 95],
            ], 200),
        ]);

        $postSigned = function (array $payload) use ($webhookSecret) {
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES);
            $sig = 'sha256=' . hash_hmac('sha256', $raw, $webhookSecret);

            return $this->call(
                'POST',
                '/api/webhooks/meetstream',
                [],
                [],
                [],
                [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json',
                    'HTTP_X_MEETSTREAM_SIGNATURE' => $sig,
                ],
                $raw
            );
        };

        // 1. `bot.done` arrives FIRST while MeetStream transcript is HTTP 202
        $postSigned([
            'event' => 'bot.done',
            'bot_id' => 'ms_bot_race_001',
        ])
            ->assertOk()
            ->assertJsonPath('status', AiEaMeeting::STATUS_DONE)
            ->assertJsonPath('transcript_ready', false)
            ->assertJsonPath('summarized', false)
            ->assertJsonPath('owner_notified', false);

        $meeting->refresh();
        // Status updated to Completed (`done`), `transcript_id` backfilled via `/detail`, NO premature summary/DM
        $this->assertSame(AiEaMeeting::STATUS_DONE, $meeting->status);
        $this->assertSame('ms_tx_race_001', $meeting->transcript_id);
        $this->assertNull($meeting->summary);
        $this->assertNull($meeting->summary_sent_to_owner_at);

        // Delayed fallback job scheduled (~45s) and ZERO Gemini / Telegram calls fired prematurely
        Queue::assertPushed(FinalizeMeetStreamTranscriptJob::class, fn ($job) => $job->meetingId === $meeting->id && $job->delay !== null);
        Http::assertNotSent(fn (HttpClientRequest $req) => str_contains($req->url(), 'generativelanguage.googleapis.com'));
        Http::assertNotSent(fn (HttpClientRequest $req) => str_contains($req->url(), 'api.telegram.org'));

        // 2. Subsequent `transcription.processed` arrives (with nested `data.transcript.id`) -> fetches real lines, summarizes & sends Owner DM
        $postSigned([
            'event' => 'transcription.processed',
            'data' => [
                'bot_id' => 'ms_bot_race_001',
                'transcript' => [
                    'id' => 'ms_tx_race_001',
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('status', AiEaMeeting::STATUS_DONE)
            ->assertJsonPath('transcript_turns', 2)
            ->assertJsonPath('summarized', true)
            ->assertJsonPath('owner_notified', true);

        $meeting->refresh();
        $this->assertCount(2, $meeting->transcript_json ?? []);
        $this->assertStringContainsString('reconcile all 6 unpaid POS checkouts', (string) $meeting->summary);
        $this->assertNotNull($meeting->summary_sent_to_owner_at);

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === 9171548773
            && str_contains((string) ($req->data()['text'] ?? ''), 'Old Airport Weekly Ops'));
    }

    /**
     * Test 6: HTTP 200 transcript with 0 parsed lines logs keys-only structure (zero PII),
     * does NOT send a premature empty brief on `bot.done`, and `bot.transcriptionready` cleanly
     * supersedes any prior empty-transcript fallback summary once real lines arrive.
     */
    public function test_meetstream_logs_pii_free_shape_on_empty_200_and_supersedes_empty_summary(): void
    {
        Queue::fake();
        Log::spy();

        config()->set('services.meetstream.api_key', 'test-meetstream-api-key-777');
        config()->set('services.meetstream.webhook_secret', '');
        config()->set('services.meetstream.base_url', 'https://api.meetstream.ai/api/v1');
        config()->set('services.telegram.bot_token', '999999:FAKE_TOKEN');
        config()->set('services.gemini.key', 'test-gemini-key-123');
        config()->set('services.gemini.api_key', 'test-gemini-key-123');

        TelegramConfig::create([
            'owner_chat_id' => 9171548773,
            'bot_enabled' => true,
        ]);

        $meeting = AiEaMeeting::create([
            'created_by' => $this->admin->id,
            'meet_url' => 'https://meet.google.com/shape-check-abc',
            'title' => 'Content Alignment Sync',
            'status' => AiEaMeeting::STATUS_IN_CALL,
            'provider' => 'meetstream',
            'recall_bot_id' => 'ms_bot_shape_001',
            'transcript_id' => null,
        ]);

        Http::fake([
            'api.meetstream.ai/api/v1/bots/ms_bot_shape_001/detail' => Http::response([
                'bot_id' => 'ms_bot_shape_001',
                'transcript_id' => 'ms_tx_shape_001',
            ], 200),
            'api.meetstream.ai/api/v1/transcript/ms_tx_shape_001/get_transcript?raw=true' => Http::response([], 200),
            'api.meetstream.ai/api/v1/transcript/ms_tx_shape_001/get_transcript' => Http::sequence()
                ->push([
                    'unexpected_envelope' => [
                        ['private_note' => 'TOP_SECRET_PII_DO_NOT_LOG'],
                    ],
                ], 200)
                ->push([
                    [
                        'speaker' => 'Afnan',
                        'transcript' => 'Publish all 4 Laleen Rituals stories by 6 PM PKT.',
                        'start_time' => 3.0,
                    ],
                ], 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 981]], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => 'Content Alignment Sync locked the 6 PM PKT publishing deadline for Laleen Rituals.',
                            'decisions' => ['All 4 Rituals stories go live by 6 PM PKT'],
                            'action_items' => [],
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 210, 'candidatesTokenCount' => 60],
            ], 200),
        ]);

        // 1. `bot.done` provides `data.transcript.id`, gets HTTP 200 with 0 parsed lines -> logs keys-only shape, skips empty brief
        $this->postJson('/api/webhooks/meetstream', [
            'event' => 'bot.done',
            'bot_id' => 'ms_bot_shape_001',
            'data' => [
                'transcript' => ['id' => 'ms_tx_shape_001'],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('status', AiEaMeeting::STATUS_DONE)
            ->assertJsonPath('summarized', false)
            ->assertJsonPath('owner_notified', false);

        $meeting->refresh();
        $this->assertSame('ms_tx_shape_001', $meeting->transcript_id);
        $this->assertNull($meeting->summary);

        // Verify raw shape was logged with keys only and ZERO PII text leaked
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context) {
                $encoded = json_encode($context);

                return str_contains($message, 'HTTP 200 with 0 parsed lines')
                    && ($context['transcript_id'] ?? null) === 'ms_tx_shape_001'
                    && str_contains($encoded, 'unexpected_envelope')
                    && str_contains($encoded, 'private_note')
                    && ! str_contains($encoded, 'TOP_SECRET_PII_DO_NOT_LOG');
            });

        // 2. Even if an empty fallback summary existed, `bot.transcriptionready` supersedes it with the real transcript & resends Owner DM
        $meeting->update([
            'summary' => 'Meeting ended with no recorded transcript lines.',
            'transcript_json' => [],
            'summary_sent_to_owner_at' => now()->subMinute(),
        ]);

        $this->postJson('/api/webhooks/meetstream', [
            'event' => 'bot.transcriptionready',
            'bot_id' => 'ms_bot_shape_001',
        ])
            ->assertOk()
            ->assertJsonPath('transcript_turns', 1)
            ->assertJsonPath('summarized', true)
            ->assertJsonPath('owner_notified', true);

        $meeting->refresh();
        $this->assertStringContainsString('6 PM PKT publishing deadline', (string) $meeting->summary);
        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && str_contains((string) ($req->data()['text'] ?? ''), '6 PM PKT publishing deadline'));
    }

    /**
     * Test 7: On `QUEUE_CONNECTION=sync`, `bot.done` with HTTP 200 and 0 transcript lines
     * does NOT send a premature empty brief, AND `php artisan ea:sync-meetstream-transcript`
     * pulls `getBotDetail` + `getTranscript`, prints HTTP status & JSON keys, and delivers the real brief.
     */
    public function test_bot_done_with_zero_lines_never_sends_empty_brief_on_sync_queue_and_artisan_sync_command_works(): void
    {
        config()->set('queue.default', 'sync');
        config()->set('services.meetstream.api_key', 'test-meetstream-api-key-777');
        config()->set('services.meetstream.webhook_secret', '');
        config()->set('services.meetstream.base_url', 'https://api.meetstream.ai/api/v1');
        config()->set('services.telegram.bot_token', '999999:FAKE_TOKEN');
        config()->set('services.gemini.key', 'test-gemini-key-123');
        config()->set('services.gemini.api_key', 'test-gemini-key-123');

        TelegramConfig::create([
            'owner_chat_id' => 9171548773,
            'bot_enabled' => true,
        ]);

        $meeting = AiEaMeeting::create([
            'created_by' => $this->admin->id,
            'meet_url' => 'https://meet.google.com/sync-queue-test',
            'title' => 'Sync Queue Timing Audit',
            'status' => AiEaMeeting::STATUS_IN_CALL,
            'provider' => 'meetstream',
            'recall_bot_id' => 'ms_bot_sync_001',
            'transcript_id' => null,
        ]);

        Http::fake([
            'api.meetstream.ai/api/v1/bots/ms_bot_sync_001/detail' => Http::response([
                'bot_id' => 'ms_bot_sync_001',
                'transcript_id' => 'ms_tx_sync_001',
                'status' => 'done',
            ], 200),
            'api.meetstream.ai/api/v1/transcript/ms_tx_sync_001/get_transcript?raw=true' => Http::response([], 200),
            'api.meetstream.ai/api/v1/transcript/ms_tx_sync_001/get_transcript' => Http::sequence()
                ->push(['segments' => []], 200) // empty on `bot.done`
                ->push([
                    'transcript' => [
                        ['speaker' => 'Afnan', 'transcript' => 'Ahana must close Old Airport POS checkouts tonight.'],
                        ['speaker' => 'Ahana', 'transcript' => 'Done, closing all 4 tickets by 9 PM AST.'],
                    ],
                ], 200), // ready when artisan command runs
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 992]], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => 'Sync Queue Timing Audit confirmed Ahana will close all 4 Old Airport POS tickets by 9 PM AST.',
                            'decisions' => ['All 4 POS tickets closed before 9 PM'],
                            'action_items' => [
                                ['title' => 'Close 4 Old Airport POS tickets by 9 PM AST', 'owner' => 'Ahana', 'scope' => 'Old Airport', 'priority' => 'urgent'],
                            ],
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 230, 'candidatesTokenCount' => 70],
            ], 200),
        ]);

        // 1. `bot.done` on `sync` queue with 0 lines MUST NOT generate/send an empty brief
        $this->postJson('/api/webhooks/meetstream', [
            'event' => 'bot.done',
            'bot_id' => 'ms_bot_sync_001',
        ])
            ->assertOk()
            ->assertJsonPath('status', AiEaMeeting::STATUS_DONE)
            ->assertJsonPath('summarized', false)
            ->assertJsonPath('owner_notified', false);

        $meeting->refresh();
        $this->assertSame('ms_tx_sync_001', $meeting->transcript_id);
        $this->assertNull($meeting->summary);
        $this->assertNull($meeting->summary_sent_to_owner_at);
        Http::assertNotSent(fn (HttpClientRequest $req) => str_contains($req->url(), 'api.telegram.org'));

        // 2. `php artisan ea:sync-meetstream-transcript` fetches detail + transcript, prints HTTP status & keys, and sends real brief
        $this->artisan('ea:sync-meetstream-transcript', ['meeting_id' => $meeting->id])
            ->expectsOutputToContain('GET /bots/{id}/detail -> HTTP 200')
            ->expectsOutputToContain('GET /transcript/{id}/get_transcript -> HTTP 200 | Ready: yes | Top-level keys: [transcript] | Parsed lines: 2')
            ->expectsOutputToContain('Owner DM sent: yes')
            ->assertExitCode(0);

        $meeting->refresh();
        $this->assertCount(2, $meeting->transcript_json ?? []);
        $this->assertStringContainsString('Ahana will close all 4 Old Airport POS tickets', (string) $meeting->summary);
        $this->assertNotNull($meeting->summary_sent_to_owner_at);
    }

    /**
     * Test 8: All 4 MeetStream MIA Live CRM Tool endpoints (`/api/ea/tools/*`) enforce static
     * Bearer token auth (`401` on missing/invalid) and return real CRM data with zero fabrication
     * and zero salary/PIN leakage, plus confirm Ahana (and zero Faye) across EA context.
     */
    public function test_meetstream_mia_live_crm_tool_endpoints_auth_and_real_data(): void
    {
        $token = 'laleen_mia_tools_secret_2026';
        config()->set('services.meetstream.tools_token', $token);

        $now = Carbon::now('Asia/Qatar');
        $todayStr = $now->toDateString();

        // 1. Auth guard: missing or invalid Bearer token returns 401 across all 4 endpoints
        foreach ([
            '/api/ea/tools/branch-snapshot',
            '/api/ea/tools/overdue-leads',
            '/api/ea/tools/staff-kpi',
            '/api/ea/tools/create-ops-task',
        ] as $endpoint) {
            $this->postJson($endpoint, [])->assertUnauthorized();
            $this->withToken('wrong-token')->postJson($endpoint, [])->assertUnauthorized();
        }

        // Seed real CRM data: Zoya user, Customer, Appointments across both branches, and Overdue Leads
        $zoyaUser = User::factory()->create(['name' => 'Zoya', 'role' => 'agent']);
        $areebaUser = User::factory()->create(['name' => 'Areeba', 'role' => 'agent']);
        $ahanaUser = User::factory()->create(['name' => 'Ahana', 'role' => 'salon_manager']);

        Staff::create([
            'name' => 'Ahana Sharma',
            'branch' => 'old_airport',
            'employment_type' => 'Salon Manager',
            'bookable' => false,
            'base_salary' => 9750.00,
            'contract_pin' => '7331',
        ]);

        Appointment::create([
            'customer_name' => 'Noor Al-Ali',
            'phone' => '+97455110011',
            'booking_date' => $todayStr,
            'appointment_datetime' => $now->copy()->setTime(11, 0),
            'start_time' => '11:00',
            'service_name' => 'Balayage',
            'branch' => 'old_airport',
            'price' => 650,
            'status' => 'booked',
            'booking_agent_id' => $zoyaUser->id,
            'booking_agent_type' => 'agent',
            'paid_at' => null,
        ]);

        Appointment::create([
            'customer_name' => 'Huda Khalid',
            'phone' => '+97455110022',
            'booking_date' => $todayStr,
            'appointment_datetime' => $now->copy()->setTime(13, 0),
            'start_time' => '13:00',
            'service_name' => 'Gel Manicure',
            'branch' => 'wakrah',
            'price' => 220,
            'status' => 'paid',
            'booking_agent_id' => $areebaUser->id,
            'booking_agent_type' => 'agent',
            'paid_at' => $now,
        ]);

        Appointment::create([
            'customer_name' => 'Mona Cancelled',
            'phone' => '+97455110033',
            'booking_date' => $todayStr,
            'appointment_datetime' => $now->copy()->setTime(14, 0),
            'start_time' => '14:00',
            'service_name' => 'Blowdry',
            'branch' => 'wakrah',
            'price' => 150,
            'status' => 'cancelled',
        ]);

        $cust1 = Customer::create(['name' => 'Fatima Overdue', 'phone' => '+97455220001']);
        $cust2 = Customer::create(['name' => 'Sara Overdue', 'phone' => '+97455220002']);

        Lead::create([
            'customer_id' => $cust1->id,
            'phone' => '+97455220001',
            'branch' => 'old_airport',
            'assigned_agent_id' => $zoyaUser->id,
            'category' => 'follow_up',
            'needful_done' => null,
            'next_followup_date' => $now->copy()->subDays(3)->toDateString(),
        ]);

        Lead::create([
            'customer_id' => $cust2->id,
            'phone' => '+97455220002',
            'branch' => 'wakrah',
            'assigned_agent_id' => $areebaUser->id,
            'category' => 'inquiry',
            'needful_done' => null,
            'next_followup_date' => $now->copy()->subDay()->toDateString(),
        ]);

        // 2. POST /api/ea/tools/branch-snapshot
        $snapResp = $this->withToken($token)
            ->postJson('/api/ea/tools/branch-snapshot', ['branch' => 'all', 'date' => $todayStr])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('branches.old_airport.manager', 'Ahana')
            ->assertJsonPath('branches.old_airport.bookings_count', 1)
            ->assertJsonPath('branches.old_airport.revenue_qar', 650)
            ->assertJsonPath('branches.old_airport.paid_count', 0)
            ->assertJsonPath('branches.al_wakrah.manager', 'Rhea')
            ->assertJsonPath('branches.al_wakrah.bookings_count', 1)
            ->assertJsonPath('branches.al_wakrah.paid_count', 1)
            ->assertJsonPath('branches.al_wakrah.cancellations_or_no_shows', 1)
            ->assertJsonPath('totals.bookings_count', 2)
            ->assertJsonPath('totals.revenue_qar', 870);

        $this->assertStringNotContainsString('Faye', $snapResp->getContent());

        // 3. POST /api/ea/tools/overdue-leads (hides phone numbers by default)
        $leadsResp = $this->withToken($token)
            ->postJson('/api/ea/tools/overdue-leads', [])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('overdue_count', 2)
            ->assertJsonPath('by_branch.old_airport', 1)
            ->assertJsonPath('by_branch.al_wakrah', 1)
            ->assertJsonPath('by_agent.Zoya', 1)
            ->assertJsonPath('by_agent.Areeba', 1)
            ->assertJsonPath('top_oldest.0.client_name', 'Fatima Overdue')
            ->assertJsonPath('top_oldest.0.days_overdue', 3);

        $this->assertStringNotContainsString('55220001', $leadsResp->getContent());

        // Filtered by agent
        $this->withToken($token)
            ->postJson('/api/ea/tools/overdue-leads', ['agent' => 'Zoya'])
            ->assertOk()
            ->assertJsonPath('overdue_count', 1)
            ->assertJsonPath('top_oldest.0.agent', 'Zoya');

        // 4. POST /api/ea/tools/staff-kpi (real data for Ahana & Zoya; explicit "no records logged" for empty period; zero salary/PIN leak)
        $ahanaKpiResp = $this->withToken($token)
            ->postJson('/api/ea/tools/staff-kpi', ['staff_name' => 'Ahana', 'period' => '7d'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('period', '7d')
            ->assertJsonPath('period_metrics.branch', 'old_airport')
            ->assertJsonPath('period_metrics.branch_bookings', 1)
            ->assertJsonPath('period_metrics.branch_booked_revenue_qar', 650);

        $this->assertStringNotContainsString('9750', $ahanaKpiResp->getContent());
        $this->assertStringNotContainsString('7331', $ahanaKpiResp->getContent());

        $this->withToken($token)
            ->postJson('/api/ea/tools/staff-kpi', ['staff_name' => 'Zoya', 'period' => 'today'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('period_metrics.bookings_created', 1)
            ->assertJsonPath('period_metrics.overdue_leads_assigned', 1);

        // Staff with zero activity records in period explicitly reports "no records logged"
        $this->withToken($token)
            ->postJson('/api/ea/tools/staff-kpi', ['staff_name' => 'Ayan', 'period' => '7d'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('period_metrics.ad_leads_total', 0)
            ->assertJsonPath('status_note', 'no records logged for this period');

        // 5. POST /api/ea/tools/create-ops-task creates a real EA Management Inbox thread linked to Ahana (zero legacy OpsActionItem)
        $taskResp = $this->withToken($token)
            ->postJson('/api/ea/tools/create-ops-task', [
                'title' => 'Log all unpaid Old Airport POS checkouts before close',
                'owner' => 'Ahana',
                'deadline' => '2026-12-28 21:00',
                'branch' => 'old_airport',
                'notes' => '650 QAR Balayage checkout pending.',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('thread.staff_name', 'Ahana');

        $threadId = (int) $taskResp->json('thread_id');
        $this->assertGreaterThan(0, $threadId);
        $this->assertSame($threadId, (int) $taskResp->json('task_id'));
        $this->assertStringContainsString("#{$threadId}", (string) $taskResp->json('summary'));

        $createdThread = \App\Models\EaManagementThread::findOrFail($threadId);
        $this->assertSame($ahanaUser->id, (int) $createdThread->staff_user_id);
        $this->assertSame(0, OpsActionItem::count());

        // Confirm zero references to Faye in CrmOperationalBible
        $bibleText = app(CrmOperationalBible::class)->forExecutivePrompt();
        $this->assertStringContainsString('Ahana', $bibleText);
        $this->assertStringNotContainsString('Faye', $bibleText);
    }

    /**
     * Test 9: Retry/backoff (+30s Attempt 1 -> +60s/+90s total Attempt 2) on empty `transcription.processed`,
     * automatic `?raw=true` Deepgram/MIA transcript fallback, raw response key logging, AND full clean
     * transcript delivery chunked safely under Telegram's 4096-character limit.
     */
    public function test_meetstream_retry_backoff_30s_90s_raw_fallback_and_full_chunked_telegram_transcript(): void
    {
        Queue::fake();
        Log::spy();

        config()->set('services.meetstream.api_key', 'test-meetstream-api-key-777');
        config()->set('services.meetstream.webhook_secret', '');
        config()->set('services.meetstream.base_url', 'https://api.meetstream.ai/api/v1');
        config()->set('services.telegram.bot_token', '999999:FAKE_TOKEN');
        config()->set('services.gemini.key', 'test-gemini-key-123');
        config()->set('services.gemini.api_key', 'test-gemini-key-123');

        TelegramConfig::create([
            'owner_chat_id' => 9171548773,
            'bot_enabled' => true,
        ]);

        $meeting = AiEaMeeting::create([
            'created_by' => $this->admin->id,
            'meet_url' => 'https://meet.google.com/whx-ccgb-dtu',
            'title' => 'MIA Executive Sync whx-ccgb-dtu',
            'status' => AiEaMeeting::STATUS_IN_CALL,
            'provider' => 'meetstream',
            'recall_bot_id' => 'ms_bot_mia_whx',
            'transcript_id' => 'ms_tx_mia_whx',
            'voice_enabled' => true,
        ]);

        // Build a long >4500 char diarized transcript returned via `?raw=true` on Attempt 2 (+90s)
        $longParagraphs = [];
        for ($i = 1; $i <= 18; $i++) {
            $longParagraphs[] = [
                'speaker' => $i % 2 === 1 ? 0 : 1,
                'start' => $i * 12.0,
                'sentences' => [[
                    'text' => "Turn #{$i}: Reviewing Old Airport and Al Wakrah daily bookings, overdue chat leads, unpaid POS checkout reconciliation, and Laleen Rituals daily story execution metrics in full detail so we leave zero bottlenecks unowned.",
                ]],
            ];
        }

        Http::fake([
            'api.meetstream.ai/api/v1/bots/ms_bot_mia_whx/detail' => Http::response([
                'bot_id' => 'ms_bot_mia_whx',
                'transcript_id' => 'ms_tx_mia_whx',
                'TranscriptStatus' => 'processing',
            ], 200),
            'api.meetstream.ai/api/v1/transcript/ms_tx_mia_whx/get_transcript?raw=true' => Http::sequence()
                ->push([], 200) // webhook
                ->push([], 200) // Attempt 1 (+30s)
                ->push([
                    'results' => [
                        'channels' => [[
                            'alternatives' => [[
                                'paragraphs' => [
                                    'paragraphs' => $longParagraphs,
                                ],
                            ]],
                        ]],
                    ],
                ], 200), // Attempt 2 (+90s total) succeeds via ?raw=true Deepgram schema!
            'api.meetstream.ai/api/v1/transcript/ms_tx_mia_whx/get_transcript' => Http::response([], 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 999]], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => 'Bottom line: Old Airport and Al Wakrah bookings were audited across all 18 turns with clear POS and lead ownership assigned.',
                            'decisions' => ['Zero unpaid POS tickets after 9 PM close'],
                            'action_items' => [
                                ['title' => 'Close unpaid POS tickets by 9 PM AST', 'owner' => 'Ahana', 'scope' => 'Old Airport', 'priority' => 'urgent'],
                            ],
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 600, 'candidatesTokenCount' => 110],
            ], 200),
        ]);

        // 1. Even on `transcription.processed`, if MeetStream returns 0 lines, DO NOT send empty brief — schedule Attempt 1 (+30s)
        $this->postJson('/api/webhooks/meetstream', [
            'event' => 'transcription.processed',
            'bot_id' => 'ms_bot_mia_whx',
        ])
            ->assertOk()
            ->assertJsonPath('summarized', false)
            ->assertJsonPath('owner_notified', false)
            ->assertJsonPath('retry_scheduled', true)
            ->assertJsonPath('retry_in_seconds', 30);

        $meeting->refresh();
        $this->assertNull($meeting->summary);
        $this->assertNull($meeting->summary_sent_to_owner_at);
        Queue::assertPushed(FinalizeMeetStreamTranscriptJob::class, fn ($job) => $job->meetingId === $meeting->id && $job->attempt === 1);
        Http::assertNotSent(fn (HttpClientRequest $req) => str_contains($req->url(), 'api.telegram.org'));

        // 2. Attempt 1 (+30s) runs, still empty -> schedules Attempt 2 (+60s -> +90s total) and STILL sends NO empty brief
        $service = app(MeetStreamService::class);
        $attempt1 = $service->finalizePendingMeetingTranscript($meeting->id, attempt: 1);
        $this->assertTrue($attempt1['retry_scheduled']);
        $this->assertFalse($attempt1['summarized']);
        $this->assertFalse($attempt1['owner_notified']);
        Queue::assertPushed(FinalizeMeetStreamTranscriptJob::class, fn ($job) => $job->meetingId === $meeting->id && $job->attempt === 2);
        Http::assertNotSent(fn (HttpClientRequest $req) => str_contains($req->url(), 'api.telegram.org'));

        // 3. Attempt 2 (+90s total) runs -> rescues full 18-turn transcript via `?raw=true`, generates Gemini brief,
        //    and sends Executive Summary + Full Clean Transcript split cleanly across >= 2 Telegram chunks (each <= 4096 chars)!
        $attempt2 = $service->finalizePendingMeetingTranscript($meeting->id, attempt: 2);
        $this->assertTrue($attempt2['summarized']);
        $this->assertTrue($attempt2['owner_notified']);

        $meeting->refresh();
        $this->assertCount(18, $meeting->transcript_json ?? []);
        $this->assertNotNull($meeting->summary_sent_to_owner_at);

        // Verify Telegram received multiple chunks, each strictly under 4096 chars, containing Summary + Full Transcript (Turn #1 through Turn #18)
        $telegramChunks = [];
        Http::recorded(function (HttpClientRequest $req) use (&$telegramChunks) {
            if (str_contains($req->url(), '/sendMessage')) {
                $telegramChunks[] = (string) ($req->data()['text'] ?? '');
            }
        });

        $this->assertGreaterThanOrEqual(2, count($telegramChunks));
        foreach ($telegramChunks as $chunk) {
            $this->assertLessThanOrEqual(4096, mb_strlen($chunk));
        }

        $combinedTelegram = implode("\n", $telegramChunks);
        $this->assertStringContainsString('<b>Executive Summary</b>', $combinedTelegram);
        $this->assertStringContainsString('<b>Full Transcript (18 turns)</b>', $combinedTelegram);
        $this->assertStringContainsString('<b>Speaker 1:</b> Turn #1:', $combinedTelegram);
        $this->assertStringContainsString('<b>Speaker 2:</b> Turn #18:', $combinedTelegram);
    }

    /**
     * Test 10: Live `transcript.data` webhook utterances accumulate on `$meeting->transcript_json`
     * and feed the Executive Summary + Full Transcript cleanly if post-call `get_transcript` lags.
     */
    public function test_meetstream_live_transcript_data_webhook_captures_conversation_for_brief(): void
    {
        config()->set('services.meetstream.api_key', 'test-meetstream-api-key-777');
        config()->set('services.meetstream.webhook_secret', '');
        config()->set('services.meetstream.base_url', 'https://api.meetstream.ai/api/v1');
        config()->set('services.telegram.bot_token', '999999:FAKE_TOKEN');
        config()->set('services.gemini.key', 'test-gemini-key-123');
        config()->set('services.gemini.api_key', 'test-gemini-key-123');

        TelegramConfig::create([
            'owner_chat_id' => 9171548773,
            'bot_enabled' => true,
        ]);

        $meeting = AiEaMeeting::create([
            'created_by' => $this->admin->id,
            'meet_url' => 'https://meet.google.com/live-turns-123',
            'title' => 'Live Utterance Capture Sync',
            'status' => AiEaMeeting::STATUS_IN_CALL,
            'provider' => 'meetstream',
            'recall_bot_id' => 'ms_bot_live_cap',
            'transcript_id' => 'ms_tx_live_cap',
        ]);

        Http::fake([
            'api.meetstream.ai/api/v1/bots/ms_bot_live_cap/detail' => Http::response(['bot_id' => 'ms_bot_live_cap'], 200),
            'api.meetstream.ai/api/v1/transcript/ms_tx_live_cap/get_transcript*' => Http::response([], 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1001]], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => 'Live utterance capture preserved the Old Airport booking update from Afnan and Laleen EA.',
                            'decisions' => [],
                            'action_items' => [],
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 190, 'candidatesTokenCount' => 55],
            ], 200),
        ]);

        $this->postJson('/api/webhooks/meetstream', [
            'event' => 'transcript.data',
            'bot_id' => 'ms_bot_live_cap',
            'data' => [
                'speaker' => 'Afnan',
                'transcript' => 'Give me Old Airport booking count for today.',
            ],
        ])->assertOk()->assertJsonPath('appended_turns', 1);

        $this->postJson('/api/webhooks/meetstream', [
            'event' => 'transcript.data',
            'bot_id' => 'ms_bot_live_cap',
            'data' => [
                'role' => 'assistant',
                'content' => 'Old Airport has 12 bookings totaling 4,800 QAR with 3 unpaid checkouts pending.',
            ],
        ])->assertOk()->assertJsonPath('appended_turns', 1);

        // Now `bot.done` arrives while `get_transcript` returns [] -> uses captured live transcript instead of failing empty!
        $this->postJson('/api/webhooks/meetstream', [
            'event' => 'bot.done',
            'bot_id' => 'ms_bot_live_cap',
        ])
            ->assertOk()
            ->assertJsonPath('summarized', true)
            ->assertJsonPath('owner_notified', true)
            ->assertJsonPath('transcript_turns', 2);

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && str_contains((string) ($req->data()['text'] ?? ''), '<b>Full Transcript (2 turns)</b>')
            && str_contains((string) ($req->data()['text'] ?? ''), '<b>Afnan:</b> Give me Old Airport booking count for today.')
            && str_contains((string) ($req->data()['text'] ?? ''), '<b>Laleen EA:</b> Old Airport has 12 bookings'));
    }

    /**
     * Test 11: Pre-signed transcript URL wrapper + `--pending` cron safety-net sweep
     * (`ea:sync-meetstream-transcript --pending`) recovers transcripts even without a queue worker.
     */
    public function test_meetstream_presigned_url_and_pending_cron_sweep_recover_transcript(): void
    {
        config()->set('services.meetstream.api_key', 'test-meetstream-api-key-777');
        config()->set('services.meetstream.base_url', 'https://api.meetstream.ai/api/v1');
        config()->set('services.telegram.bot_token', '999999:FAKE_TOKEN');
        config()->set('services.gemini.key', 'test-gemini-key-123');
        config()->set('services.gemini.api_key', 'test-gemini-key-123');

        TelegramConfig::create([
            'owner_chat_id' => 9171548773,
            'bot_enabled' => true,
        ]);

        // Ended 45 seconds ago with no summary yet (inside the +30s..+90s retry window)
        $meeting = AiEaMeeting::create([
            'created_by' => $this->admin->id,
            'meet_url' => 'https://meet.google.com/whx-cron-sweep',
            'title' => 'Cron Safety Net Sync',
            'status' => AiEaMeeting::STATUS_DONE,
            'provider' => 'meetstream',
            'recall_bot_id' => 'ms_bot_cron_001',
            'transcript_id' => null,
            'ended_at' => now()->subSeconds(45),
        ]);

        Http::fake([
            'api.meetstream.ai/api/v1/bots/ms_bot_cron_001/detail' => Http::response([
                'bot_id' => 'ms_bot_cron_001',
                'recording' => ['transcription_id' => 'ms_tx_cron_001'],
            ], 200),
            'api.meetstream.ai/api/v1/transcript/ms_tx_cron_001/get_transcript' => Http::response([
                'download_url' => 'https://cdn.meetstream.ai/signed/ms_tx_cron_001.json',
            ], 200),
            'cdn.meetstream.ai/signed/ms_tx_cron_001.json' => Http::response([
                [
                    'speaker' => 'Afnan',
                    'words' => [
                        ['punctuated_word' => 'Confirm'],
                        ['punctuated_word' => 'Al'],
                        ['punctuated_word' => 'Wakrah'],
                        ['punctuated_word' => 'close.'],
                    ],
                    'start_time' => 1.2,
                ],
                [
                    'speaker' => 'Rhea',
                    'transcript' => 'All Al Wakrah POS checkouts are reconciled.',
                    'start_time' => 4.8,
                ],
            ], 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1012]], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => 'Rhea confirmed all Al Wakrah POS checkouts are reconciled.',
                            'decisions' => [],
                            'action_items' => [],
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 180, 'candidatesTokenCount' => 45],
            ], 200),
        ]);

        $this->artisan('ea:sync-meetstream-transcript', ['--pending' => true])
            ->expectsOutputToContain('summarized=yes, owner_notified=yes')
            ->assertExitCode(0);

        $meeting->refresh();
        $this->assertSame('ms_tx_cron_001', $meeting->transcript_id);
        $this->assertCount(2, $meeting->transcript_json ?? []);
        $this->assertSame('Confirm Al Wakrah close.', $meeting->transcript_json[0]['text']);
        $this->assertNotNull($meeting->summary_sent_to_owner_at);
    }

    /**
     * Test 12: Regression test for production `Array to string conversion` error in `getTranscript()`:
     * safely handles nested objects/arrays in `start_timestamp` (`{relative, absolute}`), `speaker` (`{name, id}`),
     * `text`/`transcript`/`content` (arrays/objects), and `words[].text` without ever throwing.
     */
    public function test_meetstream_get_transcript_handles_nested_array_fields_without_array_to_string_conversion(): void
    {
        config()->set('services.meetstream.api_key', 'test-meetstream-api-key-777');
        config()->set('services.meetstream.base_url', 'https://api.meetstream.ai/api/v1');

        Http::fake([
            'api.meetstream.ai/api/v1/transcript/b2778bd0-2a56-43ff-965d-1a0911bebc96/get_transcript' => Http::response([
                // Turn 1: Recall/MeetStream V2 participant-keyed with object `start_timestamp: {relative, absolute}`
                [
                    'participant' => ['id' => 10, 'name' => 'Afnan'],
                    'words' => [
                        [
                            'text' => 'Give',
                            'start_timestamp' => ['relative' => 1.25, 'absolute' => '2026-12-28T19:00:01Z'],
                            'end_timestamp' => ['relative' => 1.50, 'absolute' => '2026-12-28T19:00:01Z'],
                        ],
                        [
                            'text' => ['value' => 'me'],
                            'start_timestamp' => ['relative' => 1.55],
                        ],
                        [
                            'punctuated_word' => 'Old Airport numbers.',
                        ],
                    ],
                ],
                // Turn 2: `speaker` is a nested object, `content` is a list of text parts, `start_time` is an object
                [
                    'speaker' => ['name' => 'Laleen EA', 'id' => 2],
                    'content' => [
                        ['type' => 'text', 'text' => 'Old Airport has 14 bookings today.'],
                        ['type' => 'text', 'text' => 'Ahana has 2 unpaid POS checkouts pending.'],
                    ],
                    'start_time' => ['seconds' => 6.4],
                ],
                // Turn 3: `transcript` is an array of strings and `participant.name` is nested
                [
                    'participant' => ['name' => ['display_name' => 'Ahana']],
                    'transcript' => ['Closing both POS tickets now.', 'Blind EOD by 9 PM.'],
                    'timestamp' => ['absolute' => '2026-12-28T19:00:12Z'],
                ],
            ], 200),
        ]);

        $res = app(MeetStreamService::class)->getTranscript('b2778bd0-2a56-43ff-965d-1a0911bebc96');

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['ready']);
        $this->assertNull($res['error']);
        $this->assertCount(3, $res['segments']);

        $this->assertSame('Afnan', $res['segments'][0]['speaker']);
        $this->assertSame('Give me Old Airport numbers.', $res['segments'][0]['text']);
        $this->assertSame('1.25', $res['segments'][0]['timestamp']);

        $this->assertSame('Laleen EA', $res['segments'][1]['speaker']);
        $this->assertSame('Old Airport has 14 bookings today. Ahana has 2 unpaid POS checkouts pending.', $res['segments'][1]['text']);
        $this->assertSame('6.4', $res['segments'][1]['timestamp']);

        $this->assertSame('Ahana', $res['segments'][2]['speaker']);
        $this->assertSame('Closing both POS tickets now. Blind EOD by 9 PM.', $res['segments'][2]['text']);
        $this->assertSame('2026-12-28T19:00:12Z', $res['segments'][2]['timestamp']);
    }

    /**
     * Test 13: Live Pre-Call Executive Brief (`EaPreCallBriefBuilder`) is compiled and injected
     * via `agent_config_params.pre_call_brief` on MIA voice dispatch (omitted when voice is off),
     * stays compact (~100–260 words), includes all 5 live CRM sections + exact lead-in instruction,
     * degrades gracefully on empty tables, and never leaks salaries/PINs/phones.
     */
    public function test_pre_call_executive_brief_built_and_injected_on_meetstream_mia_dispatch(): void
    {
        config()->set('services.meetstream.api_key', 'test-meetstream-api-key-777');
        config()->set('services.meetstream.base_url', 'https://api.meetstream.ai/api/v1');
        config()->set('services.meetstream.agent_config_id', 'agent_mia_sulafat_001');

        $now = Carbon::now('Asia/Qatar');
        $todayStr = $now->toDateString();

        // 1. Graceful degradation when CRM tables are completely empty
        $emptyBrief = app(EaPreCallBriefBuilder::class)->build('Empty DB Standup', $now);
        $this->assertStringContainsString(EaPreCallBriefBuilder::LEAD_IN_INSTRUCTION, $emptyBrief['brief']);
        $this->assertStringContainsString('Old Airport (Ahana): 0 bookings', $emptyBrief['brief']);
        $this->assertStringContainsString('Al Wakrah (Rhea): 0 bookings', $emptyBrief['brief']);
        $this->assertStringContainsString('OVERDUE LEADS: 0', $emptyBrief['brief']);
        $this->assertStringContainsString('OPEN EA INBOX ACTION ITEMS (OVERDUE / DUE TODAY): 0.', $emptyBrief['brief']);
        $this->assertLessThanOrEqual(260, $emptyBrief['word_count']);

        // 2. Populate live CRM data across all 4 sections + sensitive staff salary/PIN that MUST NOT leak
        $zoya = User::factory()->create(['name' => 'Zoya', 'role' => 'agent']);
        $areeba = User::factory()->create(['name' => 'Areeba', 'role' => 'agent']);

        Staff::create([
            'name' => 'Ahana Sharma',
            'branch' => 'old_airport',
            'employment_type' => 'Salon Manager',
            'bookable' => false,
            'base_salary' => 9444.00,
            'contract_pin' => '6198',
        ]);

        // Today Old Airport: 1 unpaid booking (triggers POS GAP red flag) + 1 cancelled
        Appointment::create([
            'customer_name' => 'Mariam VIP',
            'phone' => '+97455889900',
            'booking_date' => $todayStr,
            'appointment_datetime' => $now->copy()->setTime(11, 0),
            'start_time' => '11:00',
            'service_name' => 'Keratin Treatment',
            'branch' => 'old_airport',
            'price' => 850,
            'status' => 'booked',
            'paid_at' => null,
        ]);
        Appointment::create([
            'customer_name' => 'Nora Cancel',
            'phone' => '+97455889901',
            'booking_date' => $todayStr,
            'appointment_datetime' => $now->copy()->setTime(12, 0),
            'start_time' => '12:00',
            'service_name' => 'Blowdry',
            'branch' => 'old_airport',
            'price' => 120,
            'status' => 'cancelled',
        ]);

        // Today Al Wakrah: 1 paid booking
        Appointment::create([
            'customer_name' => 'Reem Paid',
            'phone' => '+97455889902',
            'booking_date' => $todayStr,
            'appointment_datetime' => $now->copy()->setTime(13, 0),
            'start_time' => '13:00',
            'service_name' => 'Gel Nails',
            'branch' => 'wakrah',
            'price' => 300,
            'status' => 'paid',
            'paid_at' => $now,
        ]);

        // Overdue leads: 1 Zoya, 1 Areeba, 1 Unassigned
        $c1 = Customer::create(['name' => 'Lead One', 'phone' => '+97455770001']);
        $c2 = Customer::create(['name' => 'Lead Two', 'phone' => '+97455770002']);
        $c3 = Customer::create(['name' => 'Lead Three', 'phone' => '+97455770003']);
        Lead::create(['customer_id' => $c1->id, 'phone' => '+97455770001', 'branch' => 'old_airport', 'assigned_agent_id' => $zoya->id, 'next_followup_date' => $now->copy()->subDays(2)->toDateString()]);
        Lead::create(['customer_id' => $c2->id, 'phone' => '+97455770002', 'branch' => 'wakrah', 'assigned_agent_id' => $areeba->id, 'next_followup_date' => $now->copy()->subDay()->toDateString()]);
        Lead::create(['customer_id' => $c3->id, 'phone' => '+97455770003', 'branch' => 'old_airport', 'assigned_agent_id' => null, 'next_followup_date' => $now->copy()->subDays(4)->toDateString()]);

        // Open EA Inbox action threads: 1 overdue (Ahana) + 1 due today (Zoya)
        $ahanaPreCall = User::factory()->create(['name' => 'Ahana', 'role' => 'salon_manager', 'is_active' => true]);
        \App\Models\EaManagementThread::create([
            'staff_user_id' => $ahanaPreCall->id,
            'category' => \App\Models\EaManagementThread::CATEGORY_POS_AUDIT,
            'title' => 'Close Old Airport unpaid POS checkouts',
            'status' => \App\Models\EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => \App\Models\EaManagementThread::PRIORITY_CRITICAL,
            'due_at' => $now->copy()->subHours(5),
            'is_test' => false,
        ]);
        \App\Models\EaManagementThread::create([
            'staff_user_id' => $zoya->id,
            'category' => \App\Models\EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'title' => 'Clear all overdue WhatsApp leads',
            'status' => \App\Models\EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => \App\Models\EaManagementThread::PRIORITY_NORMAL,
            'due_at' => $now->copy()->setTime(21, 0),
            'is_test' => false,
        ]);

        Http::fake([
            'api.meetstream.ai/api/v1/bots/create_bot' => Http::sequence()
                ->push(['bot_id' => 'ms_brief_on_1', 'transcript_id' => 'ms_tx_brief_1'], 201)
                ->push(['bot_id' => 'ms_brief_off_2', 'transcript_id' => 'ms_tx_brief_2'], 201),
        ]);

        // 3. Dispatch WITH MIA voice agent ON -> injects `agent_config_params.pre_call_brief`
        $service = app(MeetStreamService::class);
        $onRes = $service->dispatchBot('https://meet.google.com/brief-on-111', 'Daily Ops Huddle', [], enableVoiceAgent: true);
        $this->assertTrue($onRes['ok']);
        $this->assertTrue($onRes['voice_agent_attached']);
        $this->assertTrue($onRes['pre_call_brief_injected']);
        $this->assertGreaterThan(60, $onRes['pre_call_brief_words']);
        $this->assertLessThanOrEqual(260, $onRes['pre_call_brief_words']);

        // 4. Dispatch WITH MIA voice agent OFF -> omits `agent_config_params`
        $offRes = $service->dispatchBot('https://meet.google.com/brief-off-222', 'Silent Sync', [], enableVoiceAgent: false);
        $this->assertTrue($offRes['ok']);
        $this->assertFalse($offRes['pre_call_brief_injected']);

        Http::assertSent(function (HttpClientRequest $req) {
            if ($req->url() !== 'https://api.meetstream.ai/api/v1/bots/create_bot') {
                return false;
            }
            $d = $req->data();
            if (($d['meeting_link'] ?? null) !== 'https://meet.google.com/brief-on-111') {
                return false;
            }
            $brief = (string) data_get($d, 'agent_config_params.pre_call_brief', '');

            return ($d['agent_config_id'] ?? null) === 'agent_mia_sulafat_001'
                && data_get($d, 'agent_config_params.meeting_title') === 'Daily Ops Huddle'
                && ! empty(data_get($d, 'agent_config_params.snapshot_time'))
                && str_contains($brief, EaPreCallBriefBuilder::LEAD_IN_INSTRUCTION)
                && str_contains($brief, 'Old Airport (Ahana): 1 bookings, 850 QAR booked, 1 cancel/no-show.')
                && ! str_contains($brief, '[POS GAP')
                && str_contains($brief, 'Al Wakrah (Rhea): 1 bookings, 300 QAR booked, 0 cancel/no-show.')
                && str_contains($brief, 'OVERDUE LEADS: 3 total (Zoya: 1, Areeba: 1, Unassigned: 1).')
                && str_contains($brief, 'OPEN EA INBOX ACTION ITEMS: 2 (1 overdue, 1 due today)')
                && str_contains($brief, 'Ahana (Old Airport): 1 bookings')
                && str_contains($brief, 'Rhea (Al Wakrah): 1 bookings')
                && ! str_contains($brief, '9444')
                && ! str_contains($brief, '6198')
                && ! str_contains($brief, '55889900')
                && ! array_key_exists('live_audio_required', $d)
                && ! array_key_exists('socket_connection_url', $d);
        });

        Http::assertSent(function (HttpClientRequest $req) {
            if ($req->url() !== 'https://api.meetstream.ai/api/v1/bots/create_bot') {
                return false;
            }
            $d = $req->data();

            return ($d['meeting_link'] ?? null) === 'https://meet.google.com/brief-off-222'
                && ! array_key_exists('agent_config_id', $d)
                && ! array_key_exists('agent_config_params', $d);
        });

        // 5. Verify MEETSTREAM_BASE_SYSTEM_PROMPT fallback matches the exact unified MeetStream System Prompt verbatim
        $fullPrompt = $service->composeFullSystemPrompt($emptyBrief['brief']);
        $this->assertStringContainsString('COMMUNICATION STYLE (Warm, Human, Leila Hormozi COO Standard):', $fullPrompt);
        $this->assertStringContainsString('MULTI-PARTICIPANT & TEAM CALL RULES:', $fullPrompt);
        $this->assertStringContainsString('Quick check—who\'s speaking?', $fullPrompt);
        $this->assertStringContainsString('Never promise to pull unavailable data or send custom follow-ups to Telegram after the call.', $fullPrompt);
        $this->assertStringContainsString('Branches: Old Airport (Manager: Ahana) and Al Wakrah (Manager: Rhea).', $fullPrompt);
        $this->assertStringContainsString(EaPreCallBriefBuilder::LEAD_IN_INSTRUCTION, $fullPrompt);
        $this->assertStringStartsWith(app(CrmOperationalBible::class)->meetStreamSystemPrompt(), $fullPrompt);
        $this->assertStringContainsString('COO MENTAL MODELS:', $fullPrompt);
        $this->assertStringContainsString('Broken SOP → Skill gap (train) → Will gap (enforce accountability).', $fullPrompt);
        $this->assertStringContainsString('Remove the founder bottleneck: flag recurring tasks stuck on Afnan and push for an SOP or delegation.', $fullPrompt);

        // Verify In-CRM Live Voice persona carries the same ultra-compact 5-line COO MENTAL MODELS block
        $voicePersona = app(CrmOperationalBible::class)->inCrmVoicePersonaPrompt();
        $this->assertStringContainsString('COO MENTAL MODELS:', $voicePersona);
        $this->assertStringContainsString('Fix systems before blaming people: never scale ads or new offers into a leaky funnel—fix the constraint first.', $voicePersona);
        $this->assertStringContainsString('For big decisions, move fast on reversible calls and challenge sunk-cost thinking on irreversible ones.', $voicePersona);
        $this->assertStringNotContainsString('Sana', $voicePersona);
        $this->assertStringNotContainsString('Arbab', $voicePersona);
        $this->assertLessThan(3600, mb_strlen($voicePersona));
    }

    /**
     * Test 14: Live Voice session completion with `auto_send_dm=true` merges consecutive speaker fragments,
     * generates a real Executive Summary + Action Items, and auto-pushes BOTH summary and full clean
     * transcript to Telegram Owner DM — while skipping auto-DM when 0 transcript lines were recorded.
     */
    public function test_live_voice_completion_auto_sends_summary_and_transcript_and_skips_empty_dm(): void
    {
        config()->set('services.telegram.bot_token', '999999:FAKE_TOKEN');
        config()->set('services.gemini.key', 'test-gemini-key-123');
        config()->set('services.gemini.api_key', 'test-gemini-key-123');

        TelegramConfig::create([
            'owner_chat_id' => 9171548773,
            'bot_enabled' => true,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => 'Bottom line: Afnan and Nika audited Al Wakrah daily bookings and flagged 3 overdue chat leads for Zoya to close by 5 PM AST.',
                            'decisions' => ['Zoya clears 3 overdue leads before 5 PM AST'],
                            'action_items' => [
                                ['title' => 'Clear 3 overdue chat leads before 5 PM AST', 'owner' => 'Zoya', 'scope' => 'CRM & General', 'priority' => 'urgent'],
                            ],
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 280, 'candidatesTokenCount' => 80],
            ], 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1122]], 200),
        ]);

        // 1. Session with 0 recorded lines + `auto_send_dm=true` MUST NOT spam Owner DM with an empty brief
        $emptySession = AiEaVoiceSession::create([
            'user_id' => $this->admin->id,
            'interaction_id' => 'int_live_empty_check',
            'model' => 'gemini-live-1',
            'voice_name' => 'Nika',
            'status' => AiEaVoiceSession::STATUS_ACTIVE,
            'started_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.voice.complete', $emptySession), [
                'duration_seconds' => 12,
                'transcript' => [],
                'auto_send_dm' => true,
            ])
            ->assertOk()
            ->assertJsonPath('session.transcript_turns', 0)
            ->assertJsonPath('session.dm_sent', false);

        $this->assertNull($emptySession->fresh()->sent_to_owner_at);
        Http::assertNotSent(fn (HttpClientRequest $req) => str_contains($req->url(), 'api.telegram.org'));

        // 2. Session with real user + Nika speech lines merges consecutive fragments, summarizes, and auto-delivers summary + full transcript to Owner DM
        $liveSession = AiEaVoiceSession::create([
            'user_id' => $this->admin->id,
            'interaction_id' => 'int_live_full_tx',
            'model' => 'gemini-live-1',
            'voice_name' => 'Nika',
            'status' => AiEaVoiceSession::STATUS_ACTIVE,
            'started_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('ai-ea.voice.complete', $liveSession), [
                'duration_seconds' => 52,
                'auto_send_dm' => true,
                'transcript' => [
                    ['source' => 'user', 'text' => 'Hey Nika, give me a quick pulse'],
                    ['source' => 'user', 'text' => 'on Al Wakrah bookings and overdue leads.'],
                    ['source' => 'model', 'text' => 'Hi Afnan — Al Wakrah has 9 paid bookings today, and Zoya has 3 overdue leads to close by 5 PM AST.'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('session.duration', '0:52')
            ->assertJsonPath('session.transcript_turns', 2)
            ->assertJsonPath('session.dm_sent', true)
            ->assertJsonPath('session.action_items.0.owner', 'Zoya');

        $liveSession->refresh();
        $this->assertCount(2, $liveSession->transcript_json ?? []);
        $this->assertNotNull($liveSession->sent_to_owner_at);
        $this->assertStringContainsString('flagged 3 overdue chat leads', (string) $liveSession->summary);

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === 9171548773
            && str_contains((string) ($req->data()['text'] ?? ''), '<b>Executive Summary</b>')
            && str_contains((string) ($req->data()['text'] ?? ''), 'flagged 3 overdue chat leads')
            && str_contains((string) ($req->data()['text'] ?? ''), 'Clear 3 overdue chat leads before 5 PM AST')
            && str_contains((string) ($req->data()['text'] ?? ''), '<b>Full Transcript (2 turns)</b>')
            && str_contains((string) ($req->data()['text'] ?? ''), 'Hey Nika, give me a quick pulse on Al Wakrah bookings and overdue leads.')
            && str_contains((string) ($req->data()['text'] ?? ''), 'Al Wakrah has 9 paid bookings today'));
    }

    /**
     * Test 15: Dynamic DB Roster & Structured Role KPIs across CrmOperationalBible,
     * In-CRM Voice (`get_staff_kpi_status`), MeetStream (`POST /api/ea/tools/staff-kpi`),
     * `EaPreCallBriefBuilder`, and `LaleenCommandCenterService` — with zero hardcoded stale names,
     * inactive users excluded, compact payloads, and zero salary/PIN/email/phone leakage.
     */
    public function test_dynamic_db_roster_and_structured_role_kpi_definitions_across_all_ea_surfaces(): void
    {
        $token = 'laleen-dynamic-roster-token';
        config()->set('services.meetstream.tools_token', $token);

        $now = Carbon::parse('2026-12-28 14:00:00', \App\Services\OpsAuditService::TIMEZONE);
        $todayStr = $now->toDateString();

        // Give Afnan multi-role (admin + social_media_editor) in DB
        $this->admin->update(['additional_roles' => ['social_media_editor']]);

        // Seed brand-new active team members dynamically in DB (NOT hardcoded anywhere)
        $nadiaUser = User::factory()->create([
            'name' => 'Nadia BranchLead',
            'email' => 'nadia.secret@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
        ]);
        Staff::create([
            'name' => 'Nadia BranchLead',
            'user_id' => $nadiaUser->id,
            'branch' => 'old_airport',
            'employment_type' => 'Salon Manager',
            'bookable' => false,
            'base_salary' => 8844.00,
            'contract_pin' => '5921',
        ]);

        $hinaAgent = User::factory()->create([
            'name' => 'Hina Closer',
            'email' => 'hina.secret@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        $shaukatLegal = User::factory()->create([
            'name' => 'Shaukat Legal',
            'email' => 'shaukat.secret@laleen.qa',
            'role' => 'legal_team',
            'is_active' => true,
        ]);

        // Inactive user & ended stylist MUST be excluded from active roster
        User::factory()->create([
            'name' => 'Former InactiveUser',
            'email' => 'former@laleen.qa',
            'role' => 'agent',
            'is_active' => false,
        ]);
        Staff::create([
            'name' => 'Ended Stylist',
            'branch' => 'wakrah',
            'employment_type' => 'Hair Stylist',
            'bookable' => true,
            'end_date' => '2026-12-01',
        ]);

        // Active floor stylist at Al Wakrah
        $mayaStylist = Staff::create([
            'name' => 'Maya Stylist',
            'branch' => 'wakrah',
            'employment_type' => 'Senior Colorist',
            'bookable' => true,
            'base_salary' => 5432.00,
            'contract_pin' => '4819',
        ]);

        // Seed live CRM records for Nadia (Old Airport), Hina (Chat Agent), and Maya (Salon Staff)
        Appointment::create([
            'customer_name' => 'Layla Client',
            'phone' => '+97455770011',
            'booking_date' => $todayStr,
            'appointment_datetime' => $now->copy()->setTime(15, 0),
            'start_time' => '15:00',
            'service_name' => 'Keratin Glow',
            'branch' => 'old_airport',
            'price' => 780,
            'status' => 'confirmed',
            'booking_agent_id' => $hinaAgent->id,
            'booking_agent_type' => 'agent',
            'created_at' => $now,
        ]);

        Appointment::create([
            'customer_name' => 'Reem Color',
            'phone' => '+97455770022',
            'booking_date' => $todayStr,
            'appointment_datetime' => $now->copy()->setTime(16, 0),
            'start_time' => '16:00',
            'service_name' => 'Balayage',
            'branch' => 'wakrah',
            'staff_id' => $mayaStylist->id,
            'price' => 520,
            'status' => 'completed',
            'paid_at' => $now,
        ]);

        Lead::create([
            'phone' => '+97455770033',
            'branch' => 'old_airport',
            'assigned_agent_id' => $hinaAgent->id,
            'category' => 'follow_up',
            'needful_done' => null,
            'next_followup_date' => $now->copy()->subDays(2)->toDateString(),
        ]);

        // 1. CrmOperationalBible dynamically pulls active DB roster + structured role KPI rules (compact, no stale/inactive users)
        $biblePrompt = app(CrmOperationalBible::class)->forExecutivePrompt();
        $this->assertStringContainsString('Afnan Akbar — Admin + Social Media Editor [Remote]', $biblePrompt);
        $this->assertStringContainsString('Nadia BranchLead — Salon Manager [Old Airport]', $biblePrompt);
        $this->assertStringContainsString('Hina Closer — Chat Agent [Remote]', $biblePrompt);
        $this->assertStringContainsString('Shaukat Legal — Legal Team [Remote]', $biblePrompt);
        $this->assertStringContainsString('Maya Stylist', $biblePrompt);
        $this->assertStringNotContainsString('Former InactiveUser', $biblePrompt);
        $this->assertStringNotContainsString('Ended Stylist', $biblePrompt);
        $this->assertStringNotContainsString('8844', $biblePrompt);
        $this->assertStringNotContainsString('5921', $biblePrompt);
        $this->assertStringNotContainsString('nadia.secret@laleen.qa', $biblePrompt);
        $this->assertStringContainsString('Monday Staff Evaluations', $biblePrompt);
        $this->assertStringContainsString('Confirmed Bookings Quota', $biblePrompt);
        $this->assertStringContainsString('Scoring:', $biblePrompt);
        $this->assertStringContainsString('Pass:', $biblePrompt);

        // 2. In-CRM Live Voice tool (`get_staff_kpi_status`) dynamically discovers all active DB staff + deduplicated role KPI schemas
        $voiceAll = app(\App\Services\Ea\GeminiLiveVoiceService::class)->executeTool('get_staff_kpi_status', []);
        $this->assertTrue($voiceAll['ok']);
        $this->assertSame('live_database', $voiceAll['roster_source']);
        $this->assertArrayHasKey('role_kpi_structures', $voiceAll);
        $this->assertArrayHasKey('salon_manager', $voiceAll['role_kpi_structures']);
        $this->assertArrayHasKey('agent', $voiceAll['role_kpi_structures']);
        $this->assertArrayHasKey('salon_staff', $voiceAll['role_kpi_structures']);
        $this->assertArrayHasKey('legal_team', $voiceAll['role_kpi_structures']);
        $namesInVoice = array_column($voiceAll['staff_kpis'], 'name');
        $this->assertContains('Nadia BranchLead', $namesInVoice);
        $this->assertContains('Hina Closer', $namesInVoice);
        $this->assertContains('Shaukat Legal', $namesInVoice);
        $this->assertContains('Maya Stylist', $namesInVoice);
        $this->assertNotContains('Former InactiveUser', $namesInVoice);
        $this->assertNotContains('Ended Stylist', $namesInVoice);

        // 3. MeetStream `POST /api/ea/tools/staff-kpi` dynamically works for newly added DB Manager, Chat Agent, and Floor Stylist
        $nadiaResp = $this->withToken($token)
            ->postJson('/api/ea/tools/staff-kpi', ['staff_name' => 'Nadia', 'period' => '7d'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('member_profile.branch', 'Old Airport')
            ->assertJsonPath('period_metrics.branch', 'old_airport')
            ->assertJsonPath('period_metrics.branch_bookings', 1)
            ->assertJsonPath('period_metrics.branch_booked_revenue_qar', 780)
            ->assertJsonPath('kpi_structure.0.role', 'salon_manager');
        $this->assertNotEmpty($nadiaResp->json('kpi_structure.0.metrics'));
        $this->assertStringNotContainsString('8844', $nadiaResp->getContent());
        $this->assertStringNotContainsString('5921', $nadiaResp->getContent());

        $hinaResp = $this->withToken($token)
            ->postJson('/api/ea/tools/staff-kpi', ['staff_name' => 'Hina', 'period' => 'today'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('period_metrics.bookings_created', 1)
            ->assertJsonPath('period_metrics.overdue_leads_assigned', 1)
            ->assertJsonPath('kpi_structure.0.role', 'agent');
        $this->assertStringContainsString('13/day', json_encode($hinaResp->json('kpi_structure.0.metrics'), JSON_UNESCAPED_SLASHES));

        $mayaResp = $this->withToken($token)
            ->postJson('/api/ea/tools/staff-kpi', ['staff_name' => 'Maya', 'period' => '7d'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('member_profile.branch', 'Al Wakrah')
            ->assertJsonPath('period_metrics.stylist_appointments', 1)
            ->assertJsonPath('period_metrics.stylist_service_revenue_qar', 520)
            ->assertJsonPath('kpi_structure.0.role', 'salon_staff');
        $this->assertStringNotContainsString('5432', $mayaResp->getContent());
        $this->assertStringNotContainsString('4819', $mayaResp->getContent());

        // 4. MeetStream `branch-snapshot` & `EaPreCallBriefBuilder` dynamically pick up Nadia as Old Airport manager & Hina in overdue leads
        $this->withToken($token)
            ->postJson('/api/ea/tools/branch-snapshot', ['branch' => 'old_airport', 'date' => $todayStr])
            ->assertOk()
            ->assertJsonPath('branches.old_airport.manager', 'Nadia BranchLead');

        $brief = app(EaPreCallBriefBuilder::class)->build('Dynamic Roster Sync', $now);
        $this->assertStringContainsString('Old Airport (Nadia BranchLead): 1 bookings', $brief['brief']);
        $this->assertStringContainsString('Hina: 1', $brief['brief']);
        $this->assertLessThanOrEqual(260, $brief['word_count']);

        // 5. Command Center `read_team_roster_and_kpis` returns live DB roster + exact role KPI structures
        //    and Social Media Editor reports Laleen Beauty Salon (50%) + Laleen Rituals (50%) separately with zero Graphic Posts / Drive Audits
        $ccKpis = app(\App\Services\LaleenCommandCenterService::class)->read_team_roster_and_kpis('Afnan');
        $this->assertTrue($ccKpis['ok']);
        $this->assertCount(1, $ccKpis['staff_kpis']);
        $this->assertSame(['admin', 'social_media_editor'], $ccKpis['staff_kpis'][0]['roles']);
        $this->assertNotEmpty($ccKpis['staff_kpis'][0]['kpi_structure']);
        $this->assertArrayHasKey('laleen_beauty_salon', $ccKpis['staff_kpis'][0]['content_execution_by_brand']);
        $this->assertArrayHasKey('laleen_rituals', $ccKpis['staff_kpis'][0]['content_execution_by_brand']);
        $this->assertSame(50, $ccKpis['staff_kpis'][0]['content_execution_by_brand']['laleen_beauty_salon']['weight_pct']);
        $this->assertSame(50, $ccKpis['staff_kpis'][0]['content_execution_by_brand']['laleen_rituals']['weight_pct']);
        $editorStructureJson = json_encode($ccKpis['staff_kpis'][0]['kpi_structure'], JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Laleen Beauty Salon Content Plan', $editorStructureJson);
        $this->assertStringContainsString('Laleen Rituals Content Plan', $editorStructureJson);
        $this->assertStringNotContainsString('Friday Drive Audits', $editorStructureJson);
        $this->assertStringNotContainsString('Graphic Posts', $editorStructureJson);
        $this->assertStringNotContainsString('Friday Drive Audits', $biblePrompt);
    }

    /**
     * Test 16: Unified KPI Cleanup, CRM EA Management Inbox Bible/Cron Sync, and Live Voice Full Parity.
     */
    public function test_unified_kpi_cleanup_crm_inbox_bible_sync_and_live_voice_full_parity(): void
    {
        $now = Carbon::create(2026, 12, 28, 15, 0, 0, 'Asia/Qatar'); // Monday 3:00 PM AST
        Carbon::setTestNow($now);

        // 1. Seed Afnan as `admin` WITHOUT `additional_roles` (tests production fallback fix!) + Laden + legacy DB users
        $afnanNoAddRole = User::factory()->create([
            'name' => 'Afnan Owner',
            'email' => 'afnan.parity@laleen.qa',
            'role' => 'admin',
            'additional_roles' => null,
            'is_active' => true,
        ]);

        $ladenUser = User::factory()->create([
            'name' => 'Laden Coordinator',
            'email' => 'laden.parity@laleen.qa',
            'role' => 'sales_coordinator',
            'is_active' => true,
        ]);

        // Legacy retired users still active in DB MUST be filtered out of Live Voice snapshot roster
        foreach (['Arbab Legacy', 'Sana Former', 'Sundus Auditor', 'Faye OldMgr'] as $idx => $legacyName) {
            User::factory()->create([
                'name' => $legacyName,
                'email' => "legacy{$idx}@laleen.qa",
                'role' => 'ops_lead',
                'is_active' => true,
            ]);
        }

        // Seed Dual-Brand content so Afnan's 50/50 Editor Scorecard is live & non-zero (Salon 100% + Rituals 50% = 75.0)
        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-27',
            'service_or_topic' => 'Salon Keratin Reel',
            'status' => MonthlyReelItem::STATUS_PUBLISHED,
            'published_at' => Carbon::create(2026, 12, 27, 14, 0, 0, 'Asia/Qatar'),
        ]);
        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => '2026-12-26',
            'service_or_topic' => 'Rituals Oil Reel 1',
            'status' => MonthlyReelItem::STATUS_PUBLISHED,
            'published_at' => Carbon::create(2026, 12, 26, 14, 0, 0, 'Asia/Karachi'),
        ]);
        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => '2026-12-27',
            'service_or_topic' => 'Rituals Oil Reel 2 (Overdue)',
            'status' => MonthlyReelItem::STATUS_PENDING,
        ]);

        // Seed Laden's Ops Tracker tasks: 1 completed MTD + 1 open overdue -> 50% completion, 75% overdue compliance -> 62.5% overall
        OpsActionItem::create([
            'title' => 'Reply to 5-star Old Airport Google Reviews',
            'scope' => 'CRM & General',
            'priority' => 'normal',
            'assigned_names' => ['Laden'],
            'assigned_user_ids' => [$ladenUser->id],
            'pending_with_name' => 'Laden',
            'due_at' => $now->copy()->subDays(2),
            'is_completed' => true,
            'completed_at' => $now->copy()->subDays(2)->subHour(),
            'completion_remarks' => 'Replied to all 6 reviews on Google Business Profile.',
        ]);
        OpsActionItem::create([
            'title' => 'Follow up on 3-star Google Review recovery with Ahana',
            'scope' => 'Old Airport',
            'priority' => 'urgent',
            'assigned_names' => ['Laden'],
            'assigned_user_ids' => [$ladenUser->id],
            'pending_with_name' => 'Laden',
            'due_at' => $now->copy()->subHours(5),
            'is_completed' => false,
        ]);

        // Seed 1 Agent Chat QA evaluation so Laden's 4 active 25% pillars + MeetStream tool QA metrics are verified live
        $chatAgent = User::factory()->create([
            'name' => 'Zoya Parity',
            'email' => 'zoya.parity@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);
        \App\Models\KpiChatEvaluation::create([
            'agent_id' => $chatAgent->id,
            'evaluator_id' => $ladenUser->id,
            'evaluation_date' => '2026-12-27',
            'answers' => [],
            'total_score' => 92,
            'percentage' => 92.0,
            'grade' => 'Excellent',
        ]);

        // Seed Branch staff, 1 open Old Airport complaint, and 1 production + 1 test EA Management thread
        $oaStylist = Staff::create([
            'name' => 'Mariam Hair',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => true,
        ]);
        $complaint = \App\Models\StaffComplaint::create([
            'complaint_date' => '2026-12-27',
            'complaint_time' => '11:00:00',
            'branch' => 'old_airport',
            'customer_name' => 'Noor Client',
            'customer_phone' => '+97455991122',
            'category' => 'Service Quality',
            'description' => 'Blowdry did not hold.',
            'is_staff_mistake' => null,
            'resolved_at' => null,
        ]);
        $complaint->staffMembers()->attach($oaStylist->id);

        $prodThread = \App\Models\EaManagementThread::create([
            'staff_user_id' => $ladenUser->id,
            'category' => \App\Models\EaManagementThread::CATEGORY_OPS_TASK,
            'title' => 'Overdue Google Review follow-up',
            'status' => \App\Models\EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => \App\Models\EaManagementThread::PRIORITY_HIGH,
            'due_at' => $now->copy()->addHours(2),
            'is_test' => false,
        ]);
        \App\Models\EaManagementMessage::create([
            'thread_id' => $prodThread->id,
            'sender_type' => \App\Models\EaManagementMessage::SENDER_EA,
            'body' => 'Laden, your Google Review task is 5h overdue — confirm exact ETA.',
        ]);

        \App\Models\EaManagementThread::create([
            'staff_user_id' => $ladenUser->id,
            'category' => \App\Models\EaManagementThread::CATEGORY_BLOCKER,
            'title' => 'SIMULATOR TEST THREAD — MUST NEVER LEAK',
            'status' => \App\Models\EaManagementThread::STATUS_ESCALATED,
            'priority' => \App\Models\EaManagementThread::PRIORITY_CRITICAL,
            'is_test' => true,
        ]);

        // --- ASSERT PART 1: KPI Retirements, Laden 3 Active 33.3% Pillars & Chat Agent QA Cleanup ---
        $hubResp = $this->actingAs($afnanNoAddRole)
            ->get(route('kpi.hub', ['month' => '2026-12']))
            ->assertOk()
            ->assertDontSee('data-select-owner="arbab"', false)
            ->assertDontSee('data-select-owner="sundus"', false)
            ->assertDontSee('data-select-owner="sana"', false)
            ->assertDontSee('Branch Mystery Shopper Score')
            ->assertSee('Daily Booking Quota')
            ->assertSee('Agent Chat Quality')
            ->assertSee('Lead Conversion Rate');

        $sc = $hubResp->viewData('scorecard');
        $this->assertArrayNotHasKey('arbab', $sc);
        $this->assertArrayNotHasKey('sundus', $sc);
        $this->assertArrayNotHasKey('sana', $sc);

        // Laden's 3 active equal-weighted (33.3% each) KPI pillars are live & intact (Complaints moved to Branch Managers + Ownership Map)
        $this->assertSame(3, $sc['laden']['total_kpis_count']);
        $this->assertSame(26, $sc['laden']['daily_booking_target']);
        $this->assertSame(1, $sc['laden']['chat_evals_count']);
        $this->assertSame(92.0, (float) $sc['laden']['chat_eval_avg_pct']);
        $this->assertTrue($sc['laden']['chat_passing']);
        $this->assertArrayNotHasKey('total_complaints_count', $sc['laden']);
        $this->assertArrayNotHasKey('open_complaints_count', $sc['laden']);

        $ladenVm = $hubResp->viewData('scorecardViewModels')['laden'];
        $this->assertCount(3, $ladenVm['cards']);
        $this->assertNull(collect($ladenVm['cards'])->firstWhere('label', 'Complaint Resolution SLA'));

        $rosterSvc = app(\App\Services\Ea\EaRosterAndKpiTelemetryService::class);
        $agentCatalogJson = json_encode($rosterSvc->roleKpiStructure('agent'), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('85% QA', $agentCatalogJson);
        $this->assertStringNotContainsString('Chat QA', $agentCatalogJson);

        $ladenCatalog = $rosterSvc->roleKpiStructure('sales_coordinator');
        $ladenMetricNames = array_column($ladenCatalog['metrics'] ?? [], 'name');
        $this->assertSame([
            'Team Booking Pulse',
            'Agent Chat QA',
            'Lead Conversion Rate',
        ], $ladenMetricNames);
        $this->assertSame(['33.3%', '33.3%', '33.3%'], array_column($ladenCatalog['metrics'] ?? [], 'weight'));

        // MeetStream `POST /api/ea/tools/staff-kpi` returns Laden's Chat QA metrics (complaints excluded from Laden's KPI payload)
        config()->set('services.meetstream.tools_token', 'laden-parity-token');
        $this->withToken('laden-parity-token')
            ->postJson('/api/ea/tools/staff-kpi', ['staff_name' => 'Laden', 'period' => '7d'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonMissingPath('period_metrics.complaints_logged_in_period')
            ->assertJsonPath('period_metrics.chat_evaluations_count', 1)
            ->assertJsonPath('period_metrics.chat_evaluations_avg_pct', 92);

        // --- ASSERT PART 2: CrmOperationalBible & Console Schedule Switched to CRM EA Management Inbox + Laden 3-Pillar Sync ---
        $bible = app(CrmOperationalBible::class);
        $execBible = $bible->forExecutivePrompt();
        $voiceBible = $bible->forVoicePrompt();
        $routineBible = $bible->forRoutineClassificationPrompt();

        $this->assertStringContainsString('Team Booking Pulse 26/day, Agent Chat QA ≥85%, Lead Conversion ≥30%', $execBible);
        $this->assertStringContainsString('Google Reviews 48h SLA, backup chat coverage & accurate complaint logging', $execBible);
        $this->assertStringContainsString('Team Booking Pulse 26/day, Agent Chat QA ≥85%, Lead Conversion ≥30%', $voiceBible);
        $this->assertStringContainsString('Team Bookings 26/day, Chat QA >=85%, Lead Conv >=30%', $routineBible);
        $this->assertStringContainsString('Google Reviews (48h SLA), backup chat & complaint logging (What Happened)', $routineBible);
        $this->assertLessThan(1200, mb_strlen($routineBible));

        $this->assertStringContainsString('CRM EA MANAGEMENT INBOX CADENCE', $voiceBible);
        $this->assertStringContainsString('09:30 AST', $voiceBible);
        $this->assertStringContainsString('15:00 AST', $voiceBible);
        $this->assertStringContainsString('Hourly (09:00–22:00 AST)', $voiceBible);
        $this->assertStringNotContainsString('HQ Topic Routing', $voiceBible);
        $this->assertStringNotContainsString('Strike 1:', $voiceBible);
        $this->assertStringNotContainsString('Strike 2', $voiceBible);
        $this->assertStringNotContainsString('14:00 & 18:00', $voiceBible);
        $this->assertStringNotContainsString('HQ Topics:', $routineBible);
        $this->assertStringContainsString('ea_management_threads', $routineBible);

        $consoleSrc = file_get_contents(base_path('routes/console.php')) ?: '';
        $this->assertStringContainsString('ea:run-brief morning --owner-only', $consoleSrc);
        $this->assertStringContainsString('ea:run-brief evening', $consoleSrc);
        $this->assertStringNotContainsString("ea:run-brief nudge", $consoleSrc);

        // --- ASSERT PART 3: Live Voice Full Parity (EA Management Inbox sole hub — legacy Ops Tracker tools retired) ---
        $voiceSvc = app(\App\Services\Ea\GeminiLiveVoiceService::class);
        $declaredNames = array_column($voiceSvc->toolDeclarations(), 'name');
        $this->assertSame([
            'get_live_ops_audit',
            'get_branch_pulse',
            'get_staff_kpi_status',
            'read_ea_management_threads',
            'read_branch_complaints_and_evals',
            'read_social_leads',
            'read_ad_leads',
            'read_bookings_and_calendar',
            'read_branch_stock',
            'read_shift_schedules',
            'read_legal_tasks',
            'read_finance_and_eod',
            'read_ad_campaign_metrics',
            'read_daily_attendance_and_upsells',
            'read_offers_and_services',
            'lookup_client',
            'read_retention_and_cancellations',
            'read_rituals_ecommerce',
            'read_content_schedule',
            'read_lead_queue_details',
            'read_expiring_documents',
            'read_historical_kpis_and_qa',
            'create_ea_management_thread',
            'update_ea_thread',
        ], $declaredNames);

        // Build call-start system instruction and inspect snapshot + Tool-First Rule + Afnan 50/50 + legacy filtering
        $audit = app(\App\Services\OpsAuditService::class)->runFullAudit($now);
        $sysInstruction = $voiceSvc->buildVoiceSystemInstruction($audit);

        $this->assertStringContainsString('MANDATORY TOOL-FIRST RULE:', $sysInstruction);
        $this->assertStringContainsString('"owner_editor_scorecard":', $sysInstruction);
        $this->assertStringContainsString('"overall_score":75', $sysInstruction);
        $this->assertStringContainsString('"grade_band":"Needs Improvement"', $sysInstruction);
        $this->assertStringContainsString('"laleen_beauty_salon":', $sysInstruction);
        $this->assertStringContainsString('"laleen_rituals":', $sysInstruction);

        // Extract JSON snapshot portion to assert legacy retired names are stripped from `team_roster`
        $snapPos = strpos($sysInstruction, '{"meta":');
        $this->assertNotFalse($snapPos);
        $snap = json_decode(substr($sysInstruction, $snapPos), true);
        $this->assertIsArray($snap);
        $rosterNames = array_column($snap['team_roster']['active_team'] ?? [], 'name');
        foreach (['Arbab Legacy', 'Sana Former', 'Sundus Auditor', 'Faye OldMgr'] as $retired) {
            $this->assertNotContains($retired, $rosterNames);
        }
        $this->assertSame(75.0, (float) $snap['owner_editor_scorecard']['overall_score']);
        $this->assertSame(100.0, (float) $snap['owner_editor_scorecard']['laleen_beauty_salon']['execution_pct']);
        $this->assertSame(50.0, (float) $snap['owner_editor_scorecard']['laleen_rituals']['execution_pct']);

        // `extractKpiForCrmUser()` resolves Afnan's 50/50 Editor Scorecard even when `additional_roles` is NULL
        $afnanKpiTool = $voiceSvc->executeTool('get_staff_kpi_status', ['staff_name' => 'Afnan Owner']);
        $this->assertTrue($afnanKpiTool['ok']);
        $this->assertCount(1, $afnanKpiTool['staff_kpis']);
        $this->assertSame(75.0, (float) ($afnanKpiTool['staff_kpis'][0]['kpi']['overall_score'] ?? 0));
        $this->assertSame(50.0, (float) ($afnanKpiTool['staff_kpis'][0]['content_execution_by_brand']['laleen_beauty_salon']['points'] ?? 0));
        $this->assertSame(25.0, (float) ($afnanKpiTool['staff_kpis'][0]['content_execution_by_brand']['laleen_rituals']['points'] ?? 0));

        // Enhanced `get_staff_kpi_status` for Laden returns EA Inbox open/overdue thread metrics (zero legacy Ops Tracker reads)
        $ladenKpiTool = $voiceSvc->executeTool('get_staff_kpi_status', ['staff_name' => 'Laden']);
        $this->assertTrue($ladenKpiTool['ok']);
        $this->assertSame(1, $ladenKpiTool['staff_kpis'][0]['ea_inbox_open']);
        $this->assertNotEmpty($ladenKpiTool['staff_kpis'][0]['active_ea_inbox_titles']);

        // `read_ea_management_threads` returns real production threads and excludes simulator test threads
        $threadsRes = $voiceSvc->executeTool('read_ea_management_threads', ['status' => 'active']);
        $this->assertTrue($threadsRes['ok']);
        $this->assertSame(1, $threadsRes['counts_by_status']['action_required']);
        $this->assertSame(0, $threadsRes['counts_by_status']['escalated']);
        $this->assertCount(1, $threadsRes['threads']);
        $this->assertSame('Overdue Google Review follow-up', $threadsRes['threads'][0]['title']);

        // New tool: `read_branch_complaints_and_evals` returns open complaint age + missing weekly eval staff, zero phone leakage
        $cmpEvalRes = $voiceSvc->executeTool('read_branch_complaints_and_evals', ['branch' => 'old_airport']);
        $this->assertTrue($cmpEvalRes['ok']);
        $oa = $cmpEvalRes['branches']['old_airport'];
        $this->assertSame(1, $oa['complaints']['open_count']);
        $this->assertGreaterThanOrEqual(24, $oa['complaints']['open_tickets'][0]['age_hours']);
        $this->assertContains('Mariam Hair', $oa['weekly_staff_evaluations']['missing_staff_names']);
        $this->assertStringNotContainsString('55991122', json_encode($cmpEvalRes));
    }

    /**
     * Test 17: Live Voice Session #5 Fixes & Single Accountability Hub:
     *  1. Strict JSON responseSchema post-call extraction (rejects questions/interrogatives, generic "Ops Team",
     *     missing verbs/vague deadlines; fallback NEVER scrapes raw transcript questions).
     *  2. Explicit pronouns across roster telemetry & Operational Bible prompts (all 8 active members).
     *  3. Shaukat Legal KPI blind spot fixed (`status: unscheduled_backlog` & `pending_without_deadline_count`
     *     whenever 0 tasks due this month but >0 open tasks lack deadlines — never neutral 100%).
     *  4. Unified `EA Management` Inbox hub: `create_ea_management_thread` in Live Voice & Owner Chat
     *     (zero duplicate Ops Tracker rows) + dedicated `Escalations` tab showing escalated & overdue threads.
     */
    public function test_session_five_fixes_strict_action_extraction_pronouns_legal_blind_spot_and_unified_ea_inbox_hub(): void
    {
        $now = Carbon::create(2026, 12, 29, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        try {
            config()->set('services.gemini.key', 'test-session5-gemini-key');
            config()->set('services.gemini.api_key', 'test-session5-gemini-key');

            // Seed active team members (Laden, Shaukat, Ahana) + clear any migration legal tasks
            \App\Models\LegalTask::query()->delete();

            $laden = User::factory()->create([
                'name' => 'Laden Coordinator',
                'email' => 'laden.s5@laleen.qa',
                'role' => 'sales_coordinator',
                'is_active' => true,
            ]);
            $shaukat = User::factory()->create([
                'name' => 'Shaukat Ansari',
                'email' => 'shaukat.s5@laleen.qa',
                'role' => 'legal_team',
                'is_active' => true,
            ]);
            $ahana = User::factory()->create([
                'name' => 'Ahana Manager',
                'email' => 'ahana.s5@laleen.qa',
                'role' => 'salon_manager',
                'is_active' => true,
            ]);

            // =================================================================
            // 1. STRICT POST-CALL ACTION ITEM EXTRACTION + CLEAN FALLBACK
            // =================================================================
            Http::fake([
                'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::sequence()
                    // Call 1: Mixed response with questions, Ops Team, vague deadline, non-verb, and 1 valid commitment
                    ->push([
                        'candidates' => [[
                            'content' => ['parts' => [[
                                'text' => json_encode([
                                    'summary' => 'Bottom line: Afnan reviewed Laden\'s Google Reviews SLA and Shaukat\'s undated legal tasks.',
                                    'decisions' => ['Laden to clear all pending Google review replies by tomorrow 10 AM AST'],
                                    'action_items' => [
                                        [
                                            'title' => 'So, what would you send him about the pending Google reviews?',
                                            'owner' => 'Ops Team',
                                            'deadline' => 'Today, 5:00 PM AST',
                                            'scope' => 'CRM & General',
                                            'priority' => 'normal',
                                        ],
                                        [
                                            'title' => 'Should we check with Shaukat on his pending permits',
                                            'owner' => 'Afnan',
                                            'deadline' => 'Tomorrow, 10:00 AM AST',
                                            'scope' => 'CRM & General',
                                            'priority' => 'normal',
                                        ],
                                        [
                                            'title' => 'Send reminder on overdue follow-ups',
                                            'owner' => 'Ops Team',
                                            'deadline' => 'Tomorrow, 10:00 AM AST',
                                            'scope' => 'CRM & General',
                                            'priority' => 'normal',
                                        ],
                                        [
                                            'title' => 'Audit all open legal tasks for missing deadlines',
                                            'owner' => 'Shaukat',
                                            'deadline' => 'TBD',
                                            'scope' => 'CRM & General',
                                            'priority' => 'normal',
                                        ],
                                        [
                                            'title' => 'Reply to all pending Old Airport and Al Wakrah Google reviews',
                                            'owner' => 'Laden',
                                            'deadline' => 'Tomorrow, 10:00 AM AST',
                                            'scope' => 'CRM & General',
                                            'priority' => 'urgent',
                                        ],
                                    ],
                                ]),
                            ]]],
                        ]],
                        'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 110],
                    ], 200)
                    // Call 2: Simulated API outage (503 on both neon + fallback) -> fallback MUST NEVER scrape questions!
                    ->push(['error' => 'upstream unavailable'], 503),
                'generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent*' => Http::response(['error' => 'unavailable'], 503),
            ]);

            $voiceSvc = app(\App\Services\Ea\GeminiLiveVoiceService::class);
            $session1 = AiEaVoiceSession::create([
                'user_id' => $this->admin->id,
                'interaction_id' => 'int_s5_strict_schema',
                'model' => 'gemini-live-1',
                'voice_name' => 'Nika',
                'status' => AiEaVoiceSession::STATUS_ACTIVE,
                'started_at' => $now,
            ]);

            $final1 = $voiceSvc->finalizeSession($session1, [
                ['source' => 'user', 'text' => 'So, what would you send him right now about Google reviews?'],
                ['source' => 'model', 'text' => 'I would open an EA Management Inbox thread for Laden to reply to all pending Google reviews by tomorrow 10 AM AST.'],
            ], 64);

            // Strict schema was sent in the Gemini REST request
            Http::assertSent(function (HttpClientRequest $req) {
                if (! str_contains($req->url(), 'gemini-4-neon:generateContent')) {
                    return false;
                }
                $schema = data_get($req->data(), 'generationConfig.responseSchema');

                return is_array($schema)
                    && ($schema['type'] ?? null) === 'OBJECT'
                    && in_array('deadline', (array) data_get($schema, 'properties.action_items.items.required', []), true);
            });

            // Only the 1 valid concrete commitment (verb + named owner + real deadline) survives
            $this->assertCount(1, $final1->action_items_json ?? []);
            $this->assertSame('Reply to all pending Old Airport and Al Wakrah Google reviews', $final1->action_items_json[0]['title']);
            $this->assertSame('Laden', $final1->action_items_json[0]['owner']);
            $this->assertSame('Tomorrow, 10:00 AM AST', $final1->action_items_json[0]['deadline']);

            // Call 2: When Gemini fails, fallback returns empty action_items (NEVER scrapes "So, what would you send him..." or "Ops Team")
            $session2 = AiEaVoiceSession::create([
                'user_id' => $this->admin->id,
                'interaction_id' => 'int_s5_fallback_clean',
                'model' => 'gemini-live-1',
                'voice_name' => 'Nika',
                'status' => AiEaVoiceSession::STATUS_ACTIVE,
                'started_at' => $now,
            ]);

            $final2 = $voiceSvc->finalizeSession($session2, [
                ['source' => 'user', 'text' => 'So, what would you send him to follow up and check his status?'],
                ['source' => 'model', 'text' => 'Let me check his live scorecard and confirm before we send anything.'],
            ], 45);

            $this->assertSame([], $final2->action_items_json);
            $this->assertStringNotContainsString('Ops Team', json_encode($final2->action_items_json));

            // =================================================================
            // 2. EXPLICIT PRONOUNS ACROSS ROSTER & OPERATIONAL BIBLE
            // =================================================================
            $expectedPronouns = [
                'Laden' => 'he/him',
                'Ayan' => 'he/him',
                'Shaukat' => 'he/him',
                'Afnan' => 'he/him',
                'Ahana' => 'she/her',
                'Rhea' => 'she/her',
                'Zoya' => 'she/her',
                'Areeba' => 'she/her',
            ];
            foreach ($expectedPronouns as $name => $pronoun) {
                $this->assertSame($pronoun, \App\Services\Ea\EaRosterAndKpiTelemetryService::resolvePronouns($name));
            }

            $rosterSvc = app(\App\Services\Ea\EaRosterAndKpiTelemetryService::class);
            $rosterBlock = $rosterSvc->compactRosterPromptBlock($now);
            $this->assertStringContainsString('Laden Coordinator — Sales Coordinator [Remote] (he/him)', $rosterBlock);
            $this->assertStringContainsString('Shaukat Ansari — Legal Team [Remote] (he/him)', $rosterBlock);
            $this->assertStringContainsString('Ahana Manager — Salon Manager [Old Airport] (she/her)', $rosterBlock);

            $bible = app(CrmOperationalBible::class);
            foreach ([$bible->forExecutivePrompt(), $bible->forVoicePrompt(), $bible->meetStreamSystemPrompt()] as $prompt) {
                $this->assertStringContainsString('Afnan (he/him), Laden (he/him), Ayan (he/him), Shaukat (he/him), Ahana (she/her), Rhea (she/her), Zoya (she/her), Areeba (she/her)', $prompt);
            }

            // =================================================================
            // 3. SHAUKAT LEGAL KPI BLIND SPOT (`unscheduled_backlog`)
            // =================================================================
            \App\Models\LegalTask::create([
                'nature_of_work' => 'Al Wakrah Municipality Signage Renewal',
                'deadline' => null,
                'status' => \App\Models\LegalTask::STATUS_PENDING,
                'created_by' => $shaukat->id,
            ]);
            \App\Models\LegalTask::create([
                'nature_of_work' => 'Civil Defense Annual Inspection Filing',
                'deadline' => null,
                'status' => \App\Models\LegalTask::STATUS_UNDER_PROCESS,
                'created_by' => $shaukat->id,
            ]);

            $hubResp = $this->actingAs($this->admin)
                ->get(route('kpi.hub', ['month' => '2026-12']))
                ->assertOk()
                ->assertSee('Unscheduled Backlog');

            $legalRow = collect($hubResp->viewData('scorecard')['legal_team_list'])->firstWhere('user_id', $shaukat->id);
            $this->assertNotNull($legalRow);
            $this->assertSame('unscheduled_backlog', $legalRow['status']);
            $this->assertSame(2, $legalRow['pending_without_deadline_count']);
            $this->assertFalse($legalRow['completion_is_neutral']);
            $this->assertFalse($legalRow['completion_passing']);
            $this->assertFalse($legalRow['is_passing_all']);
            $this->assertLessThan(100.0, (float) $legalRow['overall_score_pct']);

            $shaukatTelemetry = $rosterSvc->buildStaffKpiResponse('Shaukat', $now);
            $this->assertCount(1, $shaukatTelemetry['staff_kpis']);
            $this->assertSame('he/him', $shaukatTelemetry['staff_kpis'][0]['pronouns']);
            $this->assertSame('unscheduled_backlog', $shaukatTelemetry['staff_kpis'][0]['kpi']['status']);
            $this->assertSame(2, $shaukatTelemetry['staff_kpis'][0]['kpi']['pending_without_deadline_count']);
            $this->assertStringContainsString('UNSCHEDULED BACKLOG', (string) ($shaukatTelemetry['staff_kpis'][0]['kpi']['ea_alert'] ?? ''));

            // =================================================================
            // 4. SINGLE HUB: `create_ea_management_thread` + `Escalations` TAB
            // =================================================================
            $opsCountBefore = OpsActionItem::count();

            // 4a. Live Voice requires confirmation first
            $needsConfirm = $voiceSvc->executeTool('create_ea_management_thread', [
                'staff_name' => 'Laden',
                'title' => 'Clear 4 pending Google review replies',
                'deadline' => 'Tomorrow, 10:00 AM AST',
                'confirmed_by_owner' => false,
            ], $session1, $this->admin);
            $this->assertFalse($needsConfirm['ok']);
            $this->assertTrue($needsConfirm['requires_confirmation']);

            // 4b. Confirmed Live Voice call opens tracked EA Management Inbox thread (ZERO Ops Tracker duplicate)
            $voiceCreated = $voiceSvc->executeTool('create_ea_management_thread', [
                'staff_name' => 'Laden',
                'title' => 'Clear 4 pending Google review replies',
                'directive' => 'Laden, reply to all 4 pending Google reviews and paste confirmation here by tomorrow 10:00 AM AST.',
                'deadline' => 'Tomorrow, 10:00 AM AST',
                'category' => 'ops_task',
                'priority' => 'high',
                'confirmed_by_owner' => true,
            ], $session1, $this->admin);

            $this->assertTrue($voiceCreated['ok']);
            $this->assertNotEmpty($voiceCreated['thread_id']);
            $this->assertSame('Laden Coordinator', $voiceCreated['thread']['staff_name']);
            $this->assertSame('he/him', $voiceCreated['thread']['pronouns']);
            $this->assertDatabaseHas('ea_management_threads', [
                'id' => $voiceCreated['thread_id'],
                'staff_user_id' => $laden->id,
                'title' => 'Clear 4 pending Google review replies',
                'status' => \App\Models\EaManagementThread::STATUS_ACTION_REQUIRED,
                'is_test' => false,
            ]);
            $this->assertSame($opsCountBefore, OpsActionItem::count(), 'Must NOT duplicate into legacy Ops Tracker');

            // 4c. Owner Chat (`LaleenCommandCenterService`) creates a tracked thread for Shaukat cleanly
            $ccSvc = app(\App\Services\LaleenCommandCenterService::class);
            $ccToolNames = array_column($ccSvc->geminiFunctionDeclarations(), 'name');
            $this->assertContains('create_ea_management_thread', $ccToolNames);

            $ccCreated = $ccSvc->executeTool('create_ea_management_thread', [
                'staff_name' => 'Shaukat',
                'title' => 'Set realistic deadlines on all 2 undated legal tasks',
                'deadline' => 'Today, 6:00 PM AST',
                'category' => 'kpi_review',
                'priority' => 'high',
            ]);
            $this->assertTrue($ccCreated['ok']);
            $this->assertSame($shaukat->id, $ccCreated['thread']['staff_user_id']);
            $this->assertSame($opsCountBefore, OpsActionItem::count(), 'Owner Chat must NOT duplicate into legacy Ops Tracker');

            // 4d. Dedicated `Escalations` tab in Owner Team Oversight shows BOTH escalated AND overdue threads in one view
            $escalatedThread = \App\Models\EaManagementThread::create([
                'staff_user_id' => $ahana->id,
                'category' => \App\Models\EaManagementThread::CATEGORY_POS_AUDIT,
                'title' => 'Old Airport POS 0 QAR Formal Escalation',
                'status' => \App\Models\EaManagementThread::STATUS_ESCALATED,
                'priority' => \App\Models\EaManagementThread::PRIORITY_CRITICAL,
                'due_at' => $now->copy()->addHours(2),
                'escalated_at' => $now->copy()->subMinutes(15),
                'escalation_reason' => 'Repeated deferral on Blind EOD Close.',
                'is_test' => false,
            ]);
            $overdueUnescalatedThread = \App\Models\EaManagementThread::create([
                'staff_user_id' => $laden->id,
                'category' => \App\Models\EaManagementThread::CATEGORY_SLA_BREACH,
                'title' => 'Overdue Google Review Audit Past Deadline',
                'status' => \App\Models\EaManagementThread::STATUS_ACTION_REQUIRED,
                'priority' => \App\Models\EaManagementThread::PRIORITY_HIGH,
                'due_at' => $now->copy()->subHours(2),
                'is_test' => false,
            ]);
            $resolvedOverdueThread = \App\Models\EaManagementThread::create([
                'staff_user_id' => $laden->id,
                'category' => \App\Models\EaManagementThread::CATEGORY_OPS_TASK,
                'title' => 'Already Resolved Past Thread Should Not Appear',
                'status' => \App\Models\EaManagementThread::STATUS_RESOLVED,
                'priority' => \App\Models\EaManagementThread::PRIORITY_NORMAL,
                'due_at' => $now->copy()->subDays(2),
                'is_test' => false,
            ]);

            $escViewResp = $this->actingAs($this->admin)
                ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'escalations']))
                ->assertOk()
                ->assertSee('Escalations &amp; Overdue Hub', false)
                ->assertSee('Old Airport POS 0 QAR Formal Escalation')
                ->assertSee('Overdue Google Review Audit Past Deadline')
                ->assertDontSee('Clear 4 pending Google review replies')
                ->assertDontSee('Already Resolved Past Thread Should Not Appear');

            $escThreadIds = $escViewResp->viewData('liveThreads')->pluck('id')->all();
            $this->assertContains($escalatedThread->id, $escThreadIds);
            $this->assertContains($overdueUnescalatedThread->id, $escThreadIds);
            $this->assertNotContains($resolvedOverdueThread->id, $escThreadIds);
            $this->assertSame(2, $escViewResp->viewData('liveStatusCounts')['escalations']);

            // 4e. Staff `/ea-management?status=escalations` filters strictly to that staff member's own escalated/overdue threads
            $this->actingAs($laden)
                ->get(route('ea-management.index', ['status' => 'escalations']))
                ->assertOk()
                ->assertSee('Overdue Google Review Audit Past Deadline')
                ->assertDontSee('Old Airport POS 0 QAR Formal Escalation')
                ->assertDontSee('Clear 4 pending Google review replies');
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Test 18: Live Voice polish — `read_branch_complaints_and_evals` returns the top 5 oldest open complaint
     * summaries (`branch`, `category`, `days_open`, `what_happened`, `corrective_action`), and
     * `buildVoiceSystemInstruction()` instructs Nika that the full brief & transcript auto-send to Afnan's
     * Telegram Owner DM on session end.
     */
    public function test_live_voice_returns_top_5_oldest_open_complaints_and_auto_telegram_brief_note(): void
    {
        $now = Carbon::create(2026, 12, 29, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        try {
            $voiceSvc = app(\App\Services\Ea\GeminiLiveVoiceService::class);

            // 1. Seed 6 open complaints across both branches (with distinct ages) + 1 resolved complaint
            $fixtures = [
                ['date' => '2026-12-20', 'time' => '10:00:00', 'branch' => 'old_airport', 'cat' => 'Service Quality', 'what' => 'Keratin finish looked frizzy after first wash.', 'ca' => 'Scheduled complimentary redo with senior stylist.'],
                ['date' => '2026-12-22', 'time' => '11:00:00', 'branch' => 'wakrah', 'cat' => 'Wait Time', 'what' => 'Client waited 40 minutes past booking slot.', 'ca' => 'Manager apologized and logged reception buffer fix.'],
                ['date' => '2026-12-24', 'time' => '12:00:00', 'branch' => 'old_airport', 'cat' => 'Pricing / Billing', 'what' => 'Promo bundle discount missed at POS checkout.', 'ca' => 'Pending manager refund confirmation.'],
                ['date' => '2026-12-25', 'time' => '14:00:00', 'branch' => 'wakrah', 'cat' => 'Staff Behavior', 'what' => 'Abrupt tone reported during nail consultation.', 'ca' => null],
                ['date' => '2026-12-27', 'time' => '14:00:00', 'branch' => 'old_airport', 'cat' => 'Product Issue', 'what' => 'Gel polish chipped within 24 hours.', 'ca' => 'Offering free repair visit.'],
                ['date' => '2026-12-28', 'time' => '14:00:00', 'branch' => 'wakrah', 'cat' => 'Cleanliness / Facility', 'what' => 'Towel warmer was off at pedicure station.', 'ca' => 'Checked electrical switch.'],
            ];

            foreach ($fixtures as $i => $fx) {
                \App\Models\StaffComplaint::create([
                    'complaint_date' => $fx['date'],
                    'complaint_time' => $fx['time'],
                    'branch' => $fx['branch'],
                    'customer_name' => 'Guest #' . ($i + 1),
                    'customer_phone' => '+9745500000' . $i,
                    'category' => $fx['cat'],
                    'description' => $fx['what'],
                    'what_happened' => $fx['what'],
                    'corrective_action' => $fx['ca'],
                    'is_staff_mistake' => null,
                    'resolved_at' => null,
                ]);
            }

            // Resolved complaint must NOT appear in oldest_open_complaints
            \App\Models\StaffComplaint::create([
                'complaint_date' => '2026-12-10',
                'complaint_time' => '09:00:00',
                'branch' => 'old_airport',
                'customer_name' => 'Resolved Guest',
                'category' => 'Other',
                'description' => 'Already closed complaint.',
                'what_happened' => 'Already closed complaint.',
                'is_staff_mistake' => false,
                'resolved_at' => $now->copy()->subDays(10),
            ]);

            $res = $voiceSvc->executeTool('read_branch_complaints_and_evals', ['branch' => 'all']);
            $this->assertTrue($res['ok']);
            $this->assertArrayHasKey('oldest_open_complaints', $res);
            $this->assertCount(5, $res['oldest_open_complaints'], 'Must cap at top 5 oldest open complaints');

            // Oldest (Dec 20, ~9.2 days open) is first; newest (Dec 28) is excluded from top 5
            $oldest = $res['oldest_open_complaints'][0];
            $this->assertSame('Old Airport', $oldest['branch']);
            $this->assertSame('Service Quality', $oldest['category']);
            $this->assertGreaterThanOrEqual(9.0, (float) $oldest['days_open']);
            $this->assertStringContainsString('Keratin finish looked frizzy', (string) $oldest['what_happened']);
            $this->assertStringContainsString('Scheduled complimentary redo', (string) $oldest['corrective_action']);

            $second = $res['oldest_open_complaints'][1];
            $this->assertSame('Al Wakrah', $second['branch']);
            $this->assertSame('Wait Time', $second['category']);
            $this->assertGreaterThanOrEqual(7.0, (float) $second['days_open']);
            $this->assertStringContainsString('waited 40 minutes', (string) $second['what_happened']);
            $this->assertStringContainsString('reception buffer fix', (string) $second['corrective_action']);

            // Confirm 6th newest complaint & resolved complaint are not in top 5, and zero phone leakage
            $top5Json = json_encode($res['oldest_open_complaints']);
            $this->assertStringNotContainsString('Towel warmer', (string) $top5Json);
            $this->assertStringNotContainsString('Already closed complaint', (string) $top5Json);
            $this->assertStringNotContainsString('5500000', json_encode($res));

            // 2. System instruction includes the automatic Telegram Owner DM post-call brief note
            $audit = app(\App\Services\OpsAuditService::class)->runFullAudit($now);
            $sysInstruction = $voiceSvc->buildVoiceSystemInstruction($audit);
            $this->assertStringContainsString('AUTOMATIC POST-CALL TELEGRAM BRIEF:', $sysInstruction);
            $this->assertStringContainsString('automatically sends the full call brief and transcript to Afnan\'s Telegram Owner DM', $sysInstruction);
            $this->assertStringContainsString("I'll send it over as soon as we wrap up", $sysInstruction);
        } finally {
            Carbon::setTestNow();
        }
    }
}
