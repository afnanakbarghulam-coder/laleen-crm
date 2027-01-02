<?php

namespace Tests\Feature;

use App\Models\AdLeadEntry;
use App\Models\AiEaLog;
use App\Models\AiEaNudge;
use App\Models\AiEaStaffMapping;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\EaManagementThread;
use App\Models\Lead;
use App\Models\MonthlyOffer;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStoryDay;
use App\Models\MonthlyStorySlot;
use App\Models\OpsActionItem;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\AiEaBriefingService;
use App\Services\Ea\CrmOperationalBible;
use App\Services\GeminiEaService;
use App\Services\LaleenCommandCenterService;
use App\Services\OpsAuditService;
use App\Services\TelegramBotService;
use App\Support\ContentCalendarBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiChiefOfStaffPhaseOneTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $chatAgent;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 28, 14, 0, 0, 'Asia/Qatar'));

        config([
            'services.gemini.key' => 'test-gemini-key',
            'services.gemini.api_key' => 'test-gemini-key',
            'services.gemini.ea_fast_model' => 'gemini-3.5-flash-lite',
            'services.gemini.ea_brief_model' => 'gemini-4-neon',
            'services.gemini.ea_fallback_model' => 'gemini-3.5-flash-lite',
            'services.telegram.bot_token' => '123456:TEST_TELEGRAM_BOT_TOKEN',
            'services.telegram.webhook_secret' => '',
            'services.telegram.api_base' => 'https://api.telegram.org',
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
            'permissions' => User::defaultPermissionsForRole('agent'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // =========================================================================
    // 1. LIVE CRM AUDIT ACROSS ALL 4 ACTUAL TABLES/PILLARS
    // =========================================================================

    public function test_ops_audit_service_reads_all_four_real_crm_pillars_accurately(): void
    {
        $now = Carbon::now('Asia/Qatar');
        $todayStr = $now->toDateString();

        $areeba = User::factory()->create(['name' => 'Areeba', 'role' => 'agent', 'is_active' => true]);

        // Pillar 1: EA Management Inbox Threads (1 overdue + stalled >24h, 1 resolved today)
        $ladenUser = User::factory()->create(['name' => 'Laden', 'role' => 'sales_coordinator', 'is_active' => true]);
        $overdueThread = EaManagementThread::create([
            'staff_user_id' => $ladenUser->id,
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'title' => 'Confirm Old Airport technician shift swap',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_CRITICAL,
            'due_at' => $now->copy()->subHours(6),
            'is_test' => false,
        ]);
        EaManagementThread::where('id', $overdueThread->id)->update(['updated_at' => $now->copy()->subHours(28)]);

        $resolvedThread = EaManagementThread::create([
            'staff_user_id' => $ladenUser->id,
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'title' => 'Update Al Wakrah price standee',
            'status' => EaManagementThread::STATUS_RESOLVED,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'due_at' => $now->copy()->subHours(2),
            'is_test' => false,
        ]);
        EaManagementThread::where('id', $resolvedThread->id)->update(['updated_at' => $now->copy()->subHours(1)]);

        // Pillar 2: Chat Leads & Unscheduled Booking
        $cust = Customer::create(['name' => 'Fatima Al-Mansoori', 'phone' => '+97455112233']);
        Lead::create([
            'customer_id' => $cust->id,
            'phone' => '+97455112233',
            'assigned_agent_id' => $this->chatAgent->id,
            'branch' => 'old_airport',
            'category' => 'follow_up',
            'next_followup_date' => $todayStr,
            'needful_done' => null,
        ]);
        Lead::create([
            'customer_id' => $cust->id,
            'phone' => '+97455112244',
            'assigned_agent_id' => $areeba->id,
            'branch' => 'wakrah',
            'category' => 'inquiry',
            'next_followup_date' => $now->copy()->subDays(2)->toDateString(),
            'needful_done' => null,
        ]);

        Appointment::create([
            'customer_id' => $cust->id,
            'customer_name' => 'Unscheduled VIP Client',
            'phone' => '+97455112233',
            'branch' => 'old_airport',
            'booking_date' => $todayStr,
            'start_time' => null,
            'appointment_datetime' => $now->copy()->startOfDay(),
            'service_name' => 'Keratin Reset',
            'price' => 299,
            'status' => 'pending',
        ]);

        // Pillar 4: Branch Bookings (Old Airport + Al Wakrah) + 14-day Ad Attribution
        Appointment::create([
            'customer_id' => $cust->id,
            'customer_name' => 'Sara Old Airport',
            'phone' => '+97455112233',
            'branch' => 'old_airport',
            'booking_date' => $todayStr,
            'start_time' => '15:00',
            'appointment_datetime' => $now->copy()->setTime(15, 0),
            'service_name' => 'Balayage',
            'price' => 450,
            'status' => 'paid',
            'paid_at' => $now,
        ]);
        Appointment::create([
            'customer_id' => $cust->id,
            'customer_name' => 'Noor Al Wakrah',
            'phone' => '+97455112255',
            'branch' => 'wakrah',
            'booking_date' => $todayStr,
            'start_time' => '16:00',
            'appointment_datetime' => $now->copy()->setTime(16, 0),
            'service_name' => 'Manicure',
            'price' => 200,
            'status' => 'confirmed',
        ]);

        AdLeadEntry::create([
            'date' => $now->copy()->subDays(3)->toDateString(),
            'customer_name' => 'Ad Client 1',
            'phone' => '+97455990011',
            'category' => 'Hair Treatment',
            'branch' => 'old_airport',
            'status' => 'booked',
            'ticket_amount' => 450,
            'old_airport_amount' => 450,
            'wakrah_amount' => 0,
        ]);
        AdLeadEntry::create([
            'date' => $now->copy()->subDays(1)->toDateString(),
            'customer_name' => 'Ad Client 2',
            'phone' => '+97455990022',
            'category' => 'Makeup',
            'branch' => 'wakrah',
            'status' => 'follow_up',
            'ticket_amount' => 0,
        ]);

        // Pillar 3: Content Delivery + Red/Amber Offers + Paid Ad Alignment
        $sDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => $todayStr,
            'theme' => 'Hair Gloss Hero',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $sDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => $todayStr,
            'slot_number' => 1,
            'status' => MonthlyStorySlot::STATUS_PUBLISHED,
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $sDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => $todayStr,
            'slot_number' => 2,
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);
        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => $todayStr,
            'service_or_topic' => 'Bridal Glam Reveal',
            'status' => MonthlyReelItem::STATUS_PENDING,
        ]);

        MonthlyOffer::create([
            'title' => 'Glass Hair Keratin Promo',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'promo_price_qar' => 299,
            'branch_scope' => 'all',
            'channels' => [MonthlyOffer::CHANNEL_PAID_ADS],
            'valid_from' => $now->copy()->subDays(2)->toDateString(),
            'valid_until' => $now->copy()->addDays(15)->toDateString(),
            'flyer_status' => MonthlyOffer::FLYER_TO_DESIGN,
            'workflow_status' => MonthlyOffer::WORKFLOW_TO_SETUP,
            'ad_creative_status' => MonthlyOffer::AD_CREATIVE_TO_BUILD,
            'terms_and_conditions' => '',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $audit = app(OpsAuditService::class)->runFullAudit($now);

        $this->assertSame(1, $audit['ops_tracker']['open_count']);
        $this->assertSame(1, $audit['ops_tracker']['overdue_count']);
        $this->assertSame(1, $audit['ops_tracker']['stalled_24h_count']);
        $this->assertSame(0, $audit['ops_tracker']['missing_remarks_count']);
        $this->assertSame(1, $audit['ops_tracker']['completed_today_count']);

        $this->assertSame(1, $audit['chat_leads']['due_today_count']);
        $this->assertSame(1, $audit['chat_leads']['overdue_count']);
        $this->assertSame(1, $audit['chat_leads']['unscheduled_bookings_count']);

        $this->assertSame(2, $audit['content_and_offers']['today_stories']['laleen_beauty_salon']['scheduled_count']);
        $this->assertSame(1, $audit['content_and_offers']['today_stories']['laleen_beauty_salon']['published_count']);
        $this->assertSame(1, $audit['content_and_offers']['today_reels']['laleen_beauty_salon']['scheduled_count']);
        $this->assertCount(1, $audit['content_and_offers']['red_offers']);
        $this->assertCount(1, $audit['content_and_offers']['paid_ads_alignment_flags']);

        $this->assertSame(2, $audit['branch_and_kpi_pipeline']['today_bookings']['old_airport']['total_bookings']);
        $this->assertSame(1, $audit['branch_and_kpi_pipeline']['today_bookings']['wakrah']['total_bookings']);
        $this->assertSame(2, $audit['branch_and_kpi_pipeline']['ad_attribution_14d']['total_ad_leads']);
        $this->assertSame(1, $audit['branch_and_kpi_pipeline']['ad_attribution_14d']['booked_ad_leads']);
        $this->assertSame(50.0, $audit['branch_and_kpi_pipeline']['ad_attribution_14d']['conversion_rate_pct']);
        $this->assertSame(450.0, $audit['branch_and_kpi_pipeline']['ad_attribution_14d']['total_attributed_revenue_qar']);
    }

    // =========================================================================
    // 2. HYBRID GEMINI ROUTING (GEMINI 4 NEON -> FLASH-LITE FALLBACK) & TOKENS
    // =========================================================================

    public function test_gemini_ea_service_routes_hybrid_models_falls_back_on_error_and_logs_tokens(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response(['error' => 'timeout'], 503),
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => '<b>Morning Brief Ready</b> — 2 open tasks.']]]],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 310,
                    'candidatesTokenCount' => 88,
                ],
            ], 200),
        ]);

        $gemini = app(GeminiEaService::class);
        $audit = app(OpsAuditService::class)->runFullAudit();

        // Executive tier tries gemini-4-neon (thinkingLevel=low) first, falls back cleanly to gemini-3.5-flash-lite (thinkingLevel=minimal)
        $res = $gemini->generateExecutiveBrief('morning', $audit, AiEaLog::CHANNEL_CRON);
        $this->assertTrue($res['ok']);
        $this->assertTrue($res['fallback_used']);
        $this->assertSame('gemini-3.5-flash-lite', $res['model_used']);
        $this->assertSame(310, $res['tokens_in']);
        $this->assertSame(88, $res['tokens_out']);

        Http::assertSent(function (HttpClientRequest $req) {
            return str_contains($req->url(), 'gemini-4-neon:generateContent')
                && data_get($req->data(), 'generationConfig.thinkingConfig.thinkingLevel') === 'low';
        });

        Http::assertSent(function (HttpClientRequest $req) {
            return str_contains($req->url(), 'gemini-3.5-flash-lite:generateContent')
                && data_get($req->data(), 'generationConfig.thinkingConfig.thinkingLevel') === 'minimal';
        });

        $this->assertDatabaseHas('ai_ea_logs', [
            'direction' => 'out',
            'channel' => 'cron',
            'model_used' => 'gemini-3.5-flash-lite',
            'tokens_in' => 310,
            'tokens_out' => 88,
        ]);

        // Routine remark validation rejects low-effort "done" immediately without wasting tokens
        $badRemark = $gemini->validateReviewRemark('Update standee', 'done');
        $this->assertFalse($badRemark['is_valid']);

        // Concrete remark routes to gemini-3.5-flash-lite with thinkingLevel = minimal
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => json_encode(['is_valid' => true, 'reason' => 'Clear proof.', 'clean_remark' => 'Updated Al Wakrah standee and uploaded photo to Drive.'])]]]],
                ],
                'usageMetadata' => ['promptTokenCount' => 75, 'candidatesTokenCount' => 28],
            ], 200),
        ]);

        $goodRemark = $gemini->validateReviewRemark('Update standee', 'Updated Al Wakrah standee and uploaded photo to Drive');
        $this->assertTrue($goodRemark['is_valid']);
        $this->assertSame('gemini-3.5-flash-lite', $goodRemark['model_used']);

        Http::assertSent(function (HttpClientRequest $req) {
            return str_contains($req->url(), 'gemini-3.5-flash-lite:generateContent')
                && data_get($req->data(), 'generationConfig.thinkingConfig.thinkingLevel') === 'minimal';
        });
    }

    // =========================================================================
    // 3. TELEGRAM BOT SERVICE SAFE CHUNKING UNDER 4096 CHARS
    // =========================================================================

    public function test_telegram_bot_service_chunks_long_html_messages_under_4096_chars(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9001]], 200),
        ]);

        $longHtml = str_repeat("<b>Section Update</b>\n• Verified item with concrete metrics and QAR figures.\n\n", 85);
        $this->assertGreaterThan(5000, mb_strlen($longHtml));

        $bot = app(TelegramBotService::class);
        $kb = ['inline_keyboard' => [[['text' => '✅ Mark Done', 'callback_data' => 'ea:done:1']]]];
        $res = $bot->sendMessage(-1001234567890, $longHtml, 42, $kb);

        $this->assertTrue($res['ok']);
        $this->assertGreaterThanOrEqual(2, $res['chunks_sent']);
        $this->assertSame(9001, $res['message_id']);

        $sentRequests = Http::recorded();
        $this->assertCount($res['chunks_sent'], $sentRequests);
        foreach ($sentRequests as $idx => [$req]) {
            $body = $req->data();
            $this->assertSame('HTML', $body['parse_mode']);
            $this->assertSame(42, $body['message_thread_id']);
            $this->assertLessThanOrEqual(4096, mb_strlen($body['text']));
            if ($idx < count($sentRequests) - 1) {
                $this->assertArrayNotHasKey('reply_markup', $body);
            } else {
                $this->assertArrayHasKey('reply_markup', $body);
            }
        }
    }

    // =========================================================================
    // 4. WEBHOOK COMMANDS, INLINE BUTTONS, REMARK ENFORCEMENT, OWNER Q&A
    // =========================================================================

    public function test_webhook_handles_start_bind_topic_whoami_inline_actions_and_owner_dm_qa(): void
    {
        config(['services.telegram.webhook_secret' => 'laleen-secret-2026']);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 505]], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => '<b>Owner Brief Answer:</b> Zoya has 0 overdue leads; 1 Ops item is open.']]]],
                ],
                'usageMetadata' => ['promptTokenCount' => 240, 'candidatesTokenCount' => 45],
            ], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => json_encode(['is_valid' => true, 'reason' => 'Concrete verification.', 'clean_remark' => 'Confirmed Rhea shift coverage and updated calendar.'])]]]],
                ],
                'usageMetadata' => ['promptTokenCount' => 90, 'candidatesTokenCount' => 24],
            ], 200),
        ]);

        // Wrong secret rejected with 403
        $this->postJson('/api/telegram/webhook', ['message' => ['text' => '/start']], [
            'X-Telegram-Bot-Api-Secret-Token' => 'wrong-secret',
        ])->assertForbidden();

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'laleen-secret-2026'];

        // 1. First /start binds owner_chat_id
        $this->postJson('/api/telegram/webhook', [
            'message' => [
                'message_id' => 10,
                'chat' => ['id' => 7770001, 'type' => 'private'],
                'from' => ['id' => 7770001, 'first_name' => 'Afnan', 'username' => 'afnan_owner'],
                'text' => '/start',
            ],
        ], $headers)->assertOk();

        $this->assertSame(7770001, TelegramConfig::current()->owner_chat_id);

        // 2. /bind_topic chat_leads & /bind_topic escalations bind HQ group + thread IDs
        $this->postJson('/api/telegram/webhook', [
            'message' => [
                'message_id' => 11,
                'message_thread_id' => 101,
                'chat' => ['id' => -100999888, 'type' => 'supergroup', 'title' => 'Laleen Ops HQ'],
                'from' => ['id' => 7770001, 'first_name' => 'Afnan'],
                'text' => '/bind_topic chat_leads',
            ],
        ], $headers)->assertOk();

        $this->postJson('/api/telegram/webhook', [
            'message' => [
                'message_id' => 12,
                'message_thread_id' => 105,
                'chat' => ['id' => -100999888, 'type' => 'supergroup', 'title' => 'Laleen Ops HQ'],
                'from' => ['id' => 7770001, 'first_name' => 'Afnan'],
                'text' => '/bind_topic escalations',
            ],
        ], $headers)->assertOk();

        $cfg = TelegramConfig::current()->fresh();
        $this->assertSame(-100999888, $cfg->hq_group_id);
        $this->assertSame(101, $cfg->topicThreadId('chat_leads'));
        $this->assertSame(105, $cfg->topicThreadId('escalations'));

        // 3. /whoami replies with user ID
        $ladenMap = AiEaStaffMapping::create([
            'name' => 'Laden',
            'role' => 'sales_coordinator',
            'telegram_user_id' => 8880002,
            'telegram_username' => 'laden_ops',
            'active' => true,
        ]);

        $this->postJson('/api/telegram/webhook', [
            'message' => [
                'message_id' => 13,
                'message_thread_id' => 101,
                'chat' => ['id' => -100999888, 'type' => 'supergroup'],
                'from' => ['id' => 8880002, 'first_name' => 'Laden', 'username' => 'laden_ops'],
                'text' => '/whoami',
            ],
        ], $headers)->assertOk();

        // 4. Inline Mark Done on Ops Tracker nudge BLOCKS closing without a review remark
        $opsTask = OpsActionItem::create([
            'title' => 'Confirm Rhea shift coverage',
            'scope' => 'Al Wakrah',
            'assigned_names' => ['Laden'],
            'is_completed' => false,
        ]);
        $nudge = AiEaNudge::create([
            'ops_task_id' => $opsTask->id,
            'category' => 'ops_tracker',
            'title' => $opsTask->title,
            'assigned_staff_id' => $ladenMap->id,
            'topic_key' => 'chat_leads',
            'telegram_chat_id' => -100999888,
            'telegram_message_id' => 505,
            'strike_count' => 1,
            'status' => AiEaNudge::STATUS_PENDING,
        ]);

        $this->postJson('/api/telegram/webhook', [
            'callback_query' => [
                'id' => 'cb-done-1',
                'data' => "ea:done:{$nudge->id}",
                'from' => ['id' => 8880002, 'first_name' => 'Laden', 'username' => 'laden_ops'],
                'message' => [
                    'message_id' => 505,
                    'message_thread_id' => 101,
                    'chat' => ['id' => -100999888, 'type' => 'supergroup'],
                ],
            ],
        ], $headers)->assertOk();

        $nudge->refresh();
        $this->assertSame(AiEaNudge::STATUS_PENDING, $nudge->status);
        $this->assertSame('remark', $nudge->awaiting_reply_type);

        // 5. Replying with a concrete remark validates via Flash-Lite, sets completed_pending_review & updates CRM Ops Task remark!
        $this->postJson('/api/telegram/webhook', [
            'message' => [
                'message_id' => 14,
                'message_thread_id' => 101,
                'reply_to_message' => ['message_id' => 505],
                'chat' => ['id' => -100999888, 'type' => 'supergroup'],
                'from' => ['id' => 8880002, 'first_name' => 'Laden', 'username' => 'laden_ops'],
                'text' => 'Confirmed Rhea shift coverage and updated calendar',
            ],
        ], $headers)->assertOk();

        $nudge->refresh();
        $opsTask->refresh();
        $this->assertSame(AiEaNudge::STATUS_COMPLETED_PENDING_REVIEW, $nudge->status);
        $this->assertNull($nudge->awaiting_reply_type);
        $this->assertStringContainsString('Confirmed Rhea shift coverage', (string) $opsTask->completion_remarks);

        // 6. Clicking ⚠️ Blocked on a second nudge immediately escalates to Escalations topic + Owner DM
        $blockedNudge = AiEaNudge::create([
            'category' => 'content_delivery',
            'title' => 'Upload Keratin Flyer',
            'assigned_staff_id' => $ladenMap->id,
            'topic_key' => 'chat_leads',
            'telegram_chat_id' => -100999888,
            'telegram_message_id' => 506,
            'strike_count' => 1,
            'status' => AiEaNudge::STATUS_PENDING,
        ]);

        $this->postJson('/api/telegram/webhook', [
            'callback_query' => [
                'id' => 'cb-blocked-1',
                'data' => "ea:blocked:{$blockedNudge->id}",
                'from' => ['id' => 8880002, 'first_name' => 'Laden', 'username' => 'laden_ops'],
                'message' => [
                    'message_id' => 506,
                    'message_thread_id' => 101,
                    'chat' => ['id' => -100999888, 'type' => 'supergroup'],
                ],
            ],
        ], $headers)->assertOk();

        $blockedNudge->refresh();
        $this->assertSame(AiEaNudge::STATUS_ESCALATED, $blockedNudge->status);
        $this->assertNotNull($blockedNudge->escalated_at);

        // 7. Owner DM natural-language query hits gemini-4-neon (thinkingLevel=low) and replies to Owner DM
        $this->postJson('/api/telegram/webhook', [
            'message' => [
                'message_id' => 15,
                'chat' => ['id' => 7770001, 'type' => 'private'],
                'from' => ['id' => 7770001, 'first_name' => 'Afnan'],
                'text' => 'Who is behind today? Any red offers?',
            ],
        ], $headers)->assertOk();

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), 'gemini-4-neon:generateContent')
            && data_get($req->data(), 'generationConfig.thinkingConfig.thinkingLevel') === 'low');
        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === 7770001
            && str_contains((string) ($req->data()['text'] ?? ''), 'Owner Brief Answer'));
    }

    // =========================================================================
    // 5. 2-STRIKE ESCALATION LADDER (STRIKE 1 -> COOLDOWN -> STRIKE 2 -> ESCALATION)
    // =========================================================================

    public function test_two_strike_escalation_ladder_enforces_4h_cooldown_and_escalates_to_owner_and_topic(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 808]], 200),
        ]);

        TelegramConfig::current()->update([
            'owner_chat_id' => 7770001,
            'hq_group_id' => -100999888,
            'topic_ids' => [
                'old_airport' => 201,
                'al_wakrah' => 202,
                'chat_leads' => 203,
                'content_offers' => 204,
                'escalations' => 205,
            ],
            'bot_enabled' => true,
        ]);

        AiEaStaffMapping::create([
            'name' => 'Laden',
            'role' => 'sales_coordinator',
            'telegram_user_id' => 8880002,
            'telegram_username' => 'laden_ops',
            'active' => true,
        ]);

        $ladenUser = User::factory()->create(['name' => 'Laden', 'role' => 'sales_coordinator', 'is_active' => true]);
        $overdue = EaManagementThread::create([
            'staff_user_id' => $ladenUser->id,
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'title' => 'Resolve Old Airport chair gap',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => Carbon::now('Asia/Qatar')->subHours(8),
            'is_test' => false,
        ]);

        $service = app(AiEaBriefingService::class);
        $t0 = Carbon::create(2026, 12, 28, 14, 0, 0, 'Asia/Qatar');

        // Run 1 (14:00): Strike 1
        $r1 = $service->runAccountabilityNudgeCycle(false, $t0);
        $this->assertCount(1, $r1['actions']['strike_1']);
        $nudge = AiEaNudge::where('ops_task_id', $overdue->id)->firstOrFail();
        $this->assertSame(1, $nudge->strike_count);
        $this->assertSame(AiEaNudge::STATUS_PENDING, $nudge->status);

        // Run 2 (15:00 — within 4h cooldown): Skipped
        $r2 = $service->runAccountabilityNudgeCycle(false, $t0->copy()->addHour());
        $this->assertSame(1, $r2['actions']['skipped_cooldown']);
        $this->assertSame(1, $nudge->fresh()->strike_count);

        // Run 3 (18:05 — past 4h cooldown): Strike 2 (Final Warning)
        $r3 = $service->runAccountabilityNudgeCycle(false, $t0->copy()->addHours(4)->addMinutes(5));
        $this->assertCount(1, $r3['actions']['strike_2']);
        $this->assertSame(2, $nudge->fresh()->strike_count);

        // Run 4 (22:10 — Strike 2 unanswered >4h): Escalated to Escalations topic (205) + Owner DM (7770001)
        $r4 = $service->runAccountabilityNudgeCycle(false, $t0->copy()->addHours(8)->addMinutes(10));
        $this->assertCount(1, $r4['actions']['escalated']);
        $this->assertSame(AiEaNudge::STATUS_ESCALATED, $nudge->fresh()->status);

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === -100999888
            && (int) ($req->data()['message_thread_id'] ?? 0) === 205
            && str_contains((string) ($req->data()['text'] ?? ''), '2-STRIKE ESCALATION'));

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === 7770001
            && str_contains((string) ($req->data()['text'] ?? ''), '2-STRIKE ESCALATION'));
    }

    public function test_owner_owned_social_editor_and_ops_items_skip_redundant_2_strike_owner_dm_escalations(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 812]], 200),
        ]);

        TelegramConfig::current()->update([
            'owner_chat_id' => 7770001,
            'hq_group_id' => -100999888,
            'topic_ids' => [
                'old_airport' => 201,
                'al_wakrah' => 202,
                'chat_leads' => 203,
                'content_offers' => 204,
                'escalations' => 205,
            ],
            'bot_enabled' => true,
        ]);

        // Map Afnan as social_editor (with matching owner Telegram ID & CRM admin user_id)
        AiEaStaffMapping::create([
            'user_id' => $this->admin->id,
            'name' => 'Afnan',
            'role' => 'social_editor',
            'telegram_user_id' => 7770001,
            'telegram_username' => 'afnan_owner',
            'active' => true,
        ]);

        $t0 = Carbon::create(2026, 12, 28, 14, 0, 0, 'Asia/Qatar');

        // 1. Unpublished Story Day belonging to Afnan (social_editor)
        $storyDay = MonthlyStoryDay::create([
            'brand' => 'laleen_beauty_salon',
            'day_number' => 1,
            'scheduled_date' => $t0->toDateString(),
            'theme' => 'Hair Gloss Launch',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $storyDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => $t0->toDateString(),
            'slot_number' => 1,
            'scheduled_time' => '11:30 AM',
            'template_code' => '1A',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        // 2. Overdue EA Management Inbox thread assigned to Afnan himself
        $ownerOps = EaManagementThread::create([
            'staff_user_id' => $this->admin->id,
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'title' => 'Approve January Meta Creative Deck',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => $t0->copy()->subHours(6),
            'is_test' => false,
        ]);

        $service = app(AiEaBriefingService::class);

        // Strike 1 (14:00) -> reminders sent to content_offers topic
        $r1 = $service->runAccountabilityNudgeCycle(false, $t0);
        $this->assertCount(2, $r1['actions']['strike_1']);

        // Strike 2 (18:05) -> soft reminders sent to content_offers topic (no threat to escalate to Owner DM)
        $r2 = $service->runAccountabilityNudgeCycle(false, $t0->copy()->addHours(4)->addMinutes(5));
        $this->assertCount(2, $r2['actions']['strike_2']);

        // Past Strike 2 (22:10) -> redundant Owner DM escalations & breach cards are SKIPPED
        $r3 = $service->runAccountabilityNudgeCycle(false, $t0->copy()->addHours(8)->addMinutes(10));
        $this->assertCount(0, $r3['actions']['escalated']);
        $this->assertCount(2, $r3['actions']['skipped_owner_escalation']);

        // Neither nudge flips to escalated
        $this->assertSame(AiEaNudge::STATUS_PENDING, AiEaNudge::where('ops_task_id', $ownerOps->id)->firstOrFail()->status);

        // ZERO Telegram messages sent to Owner DM (7770001) or escalations topic (205)
        Http::assertNotSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === 7770001);
        Http::assertNotSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['message_thread_id'] ?? 0) === 205);

        $this->assertDatabaseHas('ai_ea_logs', [
            'model_used' => 'escalation:owner-self-skipped',
        ]);
    }

    // =========================================================================
    // 6. ARTISAN COMMANDS (`ea:test-brief --dry-run`, `ea:set-webhook`) & ADMIN UI
    // =========================================================================

    public function test_artisan_commands_and_admin_ai_ea_page_rbac_and_crud(): void
    {
        Http::fake([
            'api.telegram.org/*/getMe*' => Http::response(['ok' => true, 'result' => ['id' => 999001, 'username' => 'Laleen_bot', 'first_name' => 'Laleen Chief of Staff']], 200),
            'api.telegram.org/*/getWebhookInfo*' => Http::response(['ok' => true, 'result' => ['url' => 'https://crm.laleen.qa/api/telegram/webhook', 'pending_update_count' => 0]], 200),
            'api.telegram.org/*/setWebhook*' => Http::response(['ok' => true, 'result' => true], 200),
            'api.telegram.org/*/sendMessage*' => Http::response(['ok' => true, 'result' => ['message_id' => 999]], 200),
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => '<b>Test Executive Brief</b> — All systems nominal.']]]]],
                'usageMetadata' => ['promptTokenCount' => 180, 'candidatesTokenCount' => 35],
            ], 200),
        ]);

        // Artisan dry-run makes ZERO Telegram sends
        $this->artisan('ea:test-brief --dry-run')
            ->expectsOutputToContain('BRIEF PREVIEW')
            ->assertExitCode(0);

        Http::assertNotSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage'));

        // Artisan set-webhook succeeds cleanly
        $this->artisan('ea:set-webhook https://crm.laleen.qa/api/telegram/webhook')
            ->expectsOutputToContain('Telegram webhook registered successfully')
            ->assertExitCode(0);

        // Strict Admin-only RBAC across ALL Command Center & admin/ai-ea routes + sidebar visibility
        $branchManager = User::factory()->create([
            'name' => 'Branch Manager',
            'email' => 'branch.mgr@laleen.qa',
            'role' => 'manager',
            'is_active' => true,
            'permissions' => ['dashboard' => 'view', 'command_center' => 'edit'],
        ]);

        $existingMap = AiEaStaffMapping::create([
            'name' => 'Temp Map',
            'role' => 'chat_agent',
            'active' => true,
        ]);

        foreach ([$this->chatAgent, $branchManager] as $nonAdmin) {
            // Non-admin dashboard sidebar NEVER shows Laleen EA or /command-center or /admin/ai-ea
            $this->actingAs($nonAdmin)
                ->get(route('dashboard'))
                ->assertDontSee(route('command-center.index'), false)
                ->assertDontSee(route('admin.ai-ea.index'), false)
                ->assertDontSee('<span>Laleen EA</span>', false)
                ->assertDontSee('AI Chief of Staff');

            // All Command Center routes return 403
            $this->actingAs($nonAdmin)->get(route('command-center.index'))->assertForbidden();
            $this->actingAs($nonAdmin)->get(route('command-center.index', ['tab' => 'bot']))->assertForbidden();
            $this->actingAs($nonAdmin)->getJson(route('command-center.telemetry'))->assertForbidden();
            $this->actingAs($nonAdmin)->postJson(route('command-center.ask'), ['prompt' => 'Status'])->assertForbidden();

            // All admin/ai-ea routes (GET, PUT, POST, DELETE) return 403
            $this->actingAs($nonAdmin)->get(route('admin.ai-ea.index'))->assertForbidden();
            $this->actingAs($nonAdmin)->put(route('admin.ai-ea.config.update'), ['owner_chat_id' => 1])->assertForbidden();
            $this->actingAs($nonAdmin)->post(route('admin.ai-ea.mappings.store'), ['name' => 'X', 'role' => 'chat_agent'])->assertForbidden();
            $this->actingAs($nonAdmin)->put(route('admin.ai-ea.mappings.update', $existingMap), ['name' => 'X', 'role' => 'chat_agent'])->assertForbidden();
            $this->actingAs($nonAdmin)->delete(route('admin.ai-ea.mappings.destroy', $existingMap))->assertForbidden();
            $this->actingAs($nonAdmin)->post(route('admin.ai-ea.mappings.seed-defaults'))->assertForbidden();
            $this->actingAs($nonAdmin)->post(route('admin.ai-ea.test-brief'))->assertForbidden();
            $this->actingAs($nonAdmin)->post(route('admin.ai-ea.set-webhook'), ['webhook_url' => 'https://example.com'])->assertForbidden();
        }
        $existingMap->delete();

        // Admin GET /admin/ai-ea cleanly redirects straight into unified AI Chief of Staff @Laleen_bot Console tab
        $this->actingAs($this->admin)
            ->get(route('admin.ai-ea.index'))
            ->assertRedirect(route('command-center.index', ['tab' => 'bot']));

        // Admin renders unified Laleen EA page (Bot Console tab) cleanly with single sidebar link (no duplicate BOT link)
        $botTabResp = $this->actingAs($this->admin)
            ->get(route('command-center.index', ['tab' => 'bot']))
            ->assertOk()
            ->assertSee('Laleen EA')
            ->assertDontSee('AI Chief of Staff')
            ->assertSee('@Laleen_bot Console')
            ->assertSee('@Laleen_bot')
            ->assertSee('Send Test Brief to Owner DM')
            ->assertSee('Staff Telegram Mappings')
            ->assertSee('Recent Laleen EA Logs')
            ->assertDontSee('href="' . route('admin.ai-ea.index') . '"', false);

        // Sidebar link exists pointing to unified /command-center
        $botTabResp->assertSee('href="' . route('command-center.index') . '"', false);

        // Admin updates bindings -> redirects back to unified @Laleen_bot Console tab
        $this->actingAs($this->admin)
            ->put(route('admin.ai-ea.config.update'), [
                'owner_chat_id' => 7770001,
                'hq_group_id' => -100999888,
                'bot_enabled' => 1,
                'topic_ids' => [
                    'old_airport' => 11,
                    'al_wakrah' => 12,
                    'chat_leads' => 13,
                    'content_offers' => 14,
                    'escalations' => 15,
                ],
            ])
            ->assertRedirect(route('command-center.index', ['tab' => 'bot']));

        $this->assertSame(7770001, TelegramConfig::current()->owner_chat_id);
        $this->assertSame(14, TelegramConfig::current()->topicThreadId('content_offers'));

        // Admin loads default roster (Afnan as social_editor, Laden, Zoya, Areeba, B2B Partner) + edits Afnan
        $this->actingAs($this->admin)
            ->post(route('admin.ai-ea.mappings.seed-defaults'))
            ->assertRedirect(route('command-center.index', ['tab' => 'bot']));

        $this->assertNull(AiEaStaffMapping::where('name', 'Sana')->first());
        $afnan = AiEaStaffMapping::where('name', 'Afnan')->where('role', 'social_editor')->firstOrFail();
        $this->actingAs($this->admin)
            ->put(route('admin.ai-ea.mappings.update', $afnan), [
                'name' => 'Afnan',
                'role' => 'social_editor',
                'telegram_user_id' => 7770001,
                'telegram_username' => '@afnan_owner',
                'active' => 1,
            ])
            ->assertRedirect(route('command-center.index', ['tab' => 'bot']));

        $this->assertSame(7770001, $afnan->fresh()->telegram_user_id);
        $this->assertSame('afnan_owner', $afnan->fresh()->telegram_username);

        // Admin clicks Send Test Brief to Owner DM
        $this->actingAs($this->admin)
            ->post(route('admin.ai-ea.test-brief'), ['brief_type' => 'morning'])
            ->assertRedirect(route('command-center.index', ['tab' => 'bot']))
            ->assertSessionHas('success');

        Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/sendMessage')
            && (int) ($req->data()['chat_id'] ?? 0) === 7770001);
    }

    // =========================================================================
    // 7. OPERATIONAL BIBLE INJECTION & DUAL-BRAND CONTENT EXECUTION TELEMETRY
    // =========================================================================

    public function test_operational_bible_prompt_injection_and_dual_brand_content_execution_overdue_telemetry(): void
    {
        $now = Carbon::create(2026, 12, 28, 14, 0, 0, 'Asia/Qatar');

        // 1. Seed Laleen Beauty Salon Reels & Stories: mix of past (overdue), today (due), and future (excluded)
        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-12-26', // past & unpublished -> OVERDUE + missing cover
            'service_or_topic' => 'Caramel Lob Reveal',
            'status' => MonthlyReelItem::STATUS_PENDING,
            'cover_ready' => false,
        ]);
        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 2,
            'scheduled_date' => '2026-12-28', // today & published -> due & on time
            'service_or_topic' => 'Bridal Glam Showcase',
            'status' => MonthlyReelItem::STATUS_PUBLISHED,
            'cover_ready' => true,
        ]);
        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 3,
            'scheduled_date' => '2026-12-30', // future -> MUST NOT penalize to-date execution %
            'service_or_topic' => 'NYE Blowout',
            'status' => MonthlyReelItem::STATUS_PENDING,
            'cover_ready' => false,
        ]);

        $salonPastDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-12-27',
            'theme' => 'Hair Treatment Push',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonPastDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-27',
            'slot_number' => 1,
            'status' => MonthlyStorySlot::STATUS_PUBLISHED,
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonPastDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-27',
            'slot_number' => 2,
            'status' => MonthlyStorySlot::STATUS_EDITED, // past & unpublished -> OVERDUE
        ]);

        $salonFutureDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 2,
            'scheduled_date' => '2026-12-31',
            'theme' => 'Future NYE',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonFutureDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-31',
            'slot_number' => 1,
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        // 2. Seed Laleen Rituals (4-Act Funnel): today fully published (100% On Track, 0 overdue) + future day excluded
        $ritualsToday = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'day_number' => 1,
            'scheduled_date' => '2026-12-28',
            'theme' => 'Harsh Shampoo Detox',
        ]);
        for ($s = 1; $s <= 4; $s++) {
            MonthlyStorySlot::create([
                'monthly_story_day_id' => $ritualsToday->id,
                'brand' => ContentCalendarBrand::RITUALS,
                'scheduled_date' => '2026-12-28',
                'slot_number' => $s,
                'status' => MonthlyStorySlot::STATUS_PUBLISHED,
            ]);
        }
        $ritualsFuture = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'day_number' => 2,
            'scheduled_date' => '2026-12-30',
            'theme' => 'Future Rituals',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $ritualsFuture->id,
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => '2026-12-30',
            'slot_number' => 1,
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        // 3. Seed unassigned open lead + unpaid today booking for root-cause diagnostic telemetry
        Lead::create([
            'phone' => '+97455889900',
            'assigned_agent_id' => null,
            'branch' => 'old_airport',
            'category' => 'inquiry',
            'next_followup_date' => '2026-12-28',
            'needful_done' => null,
        ]);
        Appointment::create([
            'customer_name' => 'Unpaid Client OA',
            'phone' => '+97455889911',
            'branch' => 'old_airport',
            'booking_date' => '2026-12-28',
            'start_time' => '15:00',
            'appointment_datetime' => $now->copy()->setTime(15, 0),
            'service_name' => 'Haircut',
            'price' => 350,
            'status' => 'confirmed',
            'paid_at' => null,
        ]);

        // 4. Verify live OpsAuditService telemetry captures dual-brand execution %, overdue counts, unassigned leads & unpaid bookings
        $audit = app(OpsAuditService::class)->runFullAudit($now);

        $salonExec = $audit['content_and_offers']['content_execution'][ContentCalendarBrand::SALON];
        $this->assertSame(2, $salonExec['due_reels']);
        $this->assertSame(1, $salonExec['published_due_reels']);
        $this->assertSame(1, $salonExec['overdue_reels_count']);
        $this->assertSame(1, $salonExec['reels_missing_cover_count']);
        $this->assertSame(2, $salonExec['due_stories']);
        $this->assertSame(1, $salonExec['published_due_stories']);
        $this->assertSame(1, $salonExec['overdue_stories_count']);
        $this->assertSame(1, $salonExec['overdue_story_days_count']);
        $this->assertSame(4, $salonExec['due_total']);
        $this->assertSame(2, $salonExec['published_due_total']);
        $this->assertSame(2, $salonExec['overdue_total']);
        $this->assertSame(50.0, $salonExec['execution_pct']);
        $this->assertSame('behind', $salonExec['status_key']);
        $this->assertSame('Behind', $salonExec['status_label']);
        $this->assertCount(1, $salonExec['overdue_reels_sample']);
        $this->assertCount(1, $salonExec['overdue_story_days_sample']);

        $ritualsExec = $audit['content_and_offers']['content_execution'][ContentCalendarBrand::RITUALS];
        $this->assertSame(4, $ritualsExec['due_total']);
        $this->assertSame(4, $ritualsExec['published_due_total']);
        $this->assertSame(0, $ritualsExec['overdue_total']);
        $this->assertSame(100.0, $ritualsExec['execution_pct']);
        $this->assertSame('on_track', $ritualsExec['status_key']);
        $this->assertSame('On Track', $ritualsExec['status_label']);

        $this->assertSame(2, $audit['content_and_offers']['total_overdue_content_items']);
        $this->assertSame(1, $audit['chat_leads']['unassigned_open_leads_count']);
        $this->assertSame(1, $audit['branch_and_kpi_pipeline']['today_bookings']['old_airport']['unpaid_count']);
        $this->assertSame(350.0, $audit['branch_and_kpi_pipeline']['today_bookings']['old_airport']['unpaid_revenue_qar']);

        // 5. Verify CrmOperationalBible injection into GeminiEaService (Brief, Owner Q&A & Flash-Lite routine)
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => '<b>Diagnostic Answer:</b> Old Airport has 1 unpaid booking (350 QAR); Salon content execution is 50.0% (2 overdue).']]]],
                ],
                'usageMetadata' => ['promptTokenCount' => 620, 'candidatesTokenCount' => 42],
            ], 200),
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => json_encode(['is_valid' => true, 'reason' => 'Concrete.', 'clean_remark' => 'Logged POS checkout and submitted Blind EOD Close.'])]]]],
                ],
                'usageMetadata' => ['promptTokenCount' => 110, 'candidatesTokenCount' => 22],
            ], 200),
        ]);

        $gemini = app(GeminiEaService::class);
        $briefRes = $gemini->generateExecutiveBrief('morning', $audit, AiEaLog::CHANNEL_CRON);
        $this->assertTrue($briefRes['ok']);
        $this->assertSame('gemini-4-neon', $briefRes['model_used']);

        $qaRes = $gemini->answerOwnerQuery('Why is Old Airport paid revenue 0 and how is our content execution?', $audit, AiEaLog::CHANNEL_DM);
        $this->assertTrue($qaRes['ok']);

        $remarkRes = $gemini->validateReviewRemark('Close Old Airport EOD', 'Logged POS checkout and submitted Blind EOD Close');
        $this->assertTrue($remarkRes['is_valid']);

        // Verify Executive system prompt embeds the full Operational Bible AND live content_execution JSON
        Http::assertSent(function (HttpClientRequest $req) {
            if (! str_contains($req->url(), 'gemini-4-neon:generateContent')) {
                return false;
            }
            $sys = (string) data_get($req->data(), 'system_instruction.parts.0.text', '');
            $usr = (string) data_get($req->data(), 'contents.0.parts.0.text', '');

            return str_contains($sys, 'Warm, Human, Leila Hormozi COO Standard')
                && str_contains($sys, 'STRICT DATA INTEGRITY RULE')
                && str_contains($sys, 'Old Airport (Manager: Ahana)')
                && str_contains($sys, 'Al Wakrah (Manager: Rhea)')
                && str_contains($sys, 'clean scannable bullets with bold numbers')
                && str_contains($sys, 'laleenrituals.com')
                && str_contains($sys, 'NOT in-salon treatments')
                && str_contains($sys, 'Team Booking Pulse 26/day, Agent Chat QA ≥85%, Lead Conversion ≥30%')
                && str_contains($sys, 'Google Reviews 48h SLA, backup chat coverage & accurate complaint logging')
                && ! str_contains($sys, 'Faye')
                && ! str_contains($sys, 'pull right after we hang up')
                && str_contains($sys, 'LALEEN CRM OPERATIONAL BIBLE (v' . CrmOperationalBible::VERSION . ')')
                && str_contains($sys, 'CRM EA MANAGEMENT INBOX CADENCE')
                && str_contains($sys, 'ea_management_threads')
                && ! str_contains($sys, 'HQ Topic Routing')
                && ! str_contains($sys, 'Strike 1:')
                && str_contains($sys, 'LEILA HORMOZI COO MENTAL MODELS:')
                && str_contains($sys, 'Fix Systems Before Blaming People:')
                && str_contains($sys, 'Remove the Founder Bottleneck Upstream:')
                && str_contains($sys, 'Diagnose via SOP → Skill → Will:')
                && str_contains($sys, '4-Multiplier Decision Filter:')
                && str_contains($sys, 'Behavior → Impact → Expected Change & Radical Ownership:')
                && str_contains($sys, '14-Day Rolling Ad Attribution')
                && str_contains($sys, 'Monthly Offers')
                && str_contains($sys, 'Laleen Beauty Salon')
                && str_contains($sys, 'Laleen Rituals')
                && str_contains($sys, 'Execution to Date %')
                && str_contains($sys, 'Overdue Rule')
                && str_contains($sys, 'CURRENT DOHA TIME & STRICT DEADLINE RULE:')
                && str_contains($sys, '14:00 AST')
                && str_contains($sys, 'NEVER set, recommend, or log a deadline in the past')
                && str_contains($sys, 'Laden')
                && str_contains($sys, 'Zoya & Areeba')
                && str_contains($sys, 'Ahana (Old Airport')
                && str_contains($sys, 'Rhea (Al Wakrah')
                && str_contains($sys, 'Afnan')
                && str_contains($sys, 'Owner & Social Media Editor')
                && str_contains($sys, 'Ayan')
                && ! str_contains($sys, 'Sana')
                && ! str_contains($sys, 'Arbab')
                && ! str_contains($sys, 'Per our data governance rules')
                && str_contains($sys, "I don't have live access to that yet")
                && str_contains($sys, 'Front desk missed POS checkout/payment logging')
                && str_contains($usr, '"content_execution"')
                && str_contains($usr, '"execution_pct":50')
                && str_contains($usr, '"overdue_reels_count":1')
                && str_contains($usr, '"overdue_stories_count":1')
                && str_contains($usr, '"execution_pct":100');
        });

        // Verify Routine Flash-Lite prompt includes compact ops context and stays token-efficient
        Http::assertSent(function (HttpClientRequest $req) {
            if (! str_contains($req->url(), 'gemini-3.5-flash-lite:generateContent')) {
                return false;
            }
            $sys = (string) data_get($req->data(), 'system_instruction.parts.0.text', '');

            return str_contains($sys, 'LALEEN CRM OPS CONTEXT (v' . CrmOperationalBible::VERSION . ')')
                && mb_strlen($sys) < 1200;
        });

        // Verify deterministic fallback brief includes Salon & Rituals Execution to Date % and Overdue counts
        $fallbackHtml = $gemini->buildDeterministicBriefHtml('morning', $audit);
        $this->assertStringContainsString('Salon Execution to Date', $fallbackHtml);
        $this->assertStringContainsString('50.0% Behind', $fallbackHtml);
        $this->assertStringContainsString('2 Overdue', $fallbackHtml);
        $this->assertStringContainsString('Rituals Execution to Date', $fallbackHtml);
        $this->assertStringContainsString('100.0% On Track', $fallbackHtml);

        // 6. Verify in-CRM Command Center also receives Operational Bible + dual-brand monthly_content_execution telemetry
        $cc = app(LaleenCommandCenterService::class);
        $marketingPulse = $cc->read_marketing_and_ads_pulse();
        $this->assertSame(50.0, $marketingPulse['monthly_content_execution'][ContentCalendarBrand::SALON]['execution_pct']);
        $this->assertSame(2, $marketingPulse['monthly_content_execution'][ContentCalendarBrand::SALON]['overdue_total']);
        $this->assertSame(100.0, $marketingPulse['monthly_content_execution'][ContentCalendarBrand::RITUALS]['execution_pct']);
        $this->assertSame(0, $marketingPulse['monthly_content_execution'][ContentCalendarBrand::RITUALS]['overdue_total']);

        $ccSys = $cc->buildSystemInstruction(['marketing' => $marketingPulse], [], 'fast');
        $this->assertStringContainsString('Leila Hormozi COO Standard', $ccSys);
        $this->assertStringContainsString('STRICT DATA INTEGRITY RULE', $ccSys);
        $this->assertStringContainsString('LALEEN CRM OPERATIONAL BIBLE (v' . CrmOperationalBible::VERSION . ')', $ccSys);
        $this->assertStringContainsString('Front desk missed POS checkout/payment logging', $ccSys);
    }
}
