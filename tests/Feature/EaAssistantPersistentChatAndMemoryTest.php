<?php

namespace Tests\Feature;

use App\Models\EaChatMessage;
use App\Models\EaChatThread;
use App\Models\EaExecutiveMemory;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\User;
use App\Services\Ea\EaChatThreadService;
use App\Services\Ea\EaLiveCrmReadService;
use App\Services\Ea\EaManagementChatService;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\LaleenCommandCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EaAssistantPersistentChatAndMemoryTest extends TestCase
{
    use RefreshDatabase;

    private User $afnan;

    private User $sundus;

    private User $nonAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->afnan = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->sundus = User::factory()->create([
            'name' => 'Sundus',
            'email' => 'sundus@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->nonAdmin = User::factory()->create([
            'name' => 'Ahana Sharma',
            'email' => 'ahana@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
        ]);
    }

    public function test_thread_crud_persistence_auto_titling_hydration_and_strict_user_isolation(): void
    {
        config([
            'services.gemini.api_key' => 'test-persistent-chat-key',
            'services.gemini.command_model' => 'gemini-2.5-flash',
        ]);

        Http::fake([
            '*generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => '**Bottom Line:** Old Airport and Al Wakrah bookings are logged cleanly.',
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        // 1. Non-admin is blocked on all thread endpoints
        $this->actingAs($this->nonAdmin)->getJson(route('command-center.threads.index'))->assertForbidden();
        $this->actingAs($this->nonAdmin)->postJson(route('command-center.threads.store'))->assertForbidden();

        // 2. Create a new thread via POST /command-center/threads
        $createResp = $this->actingAs($this->afnan)->postJson(route('command-center.threads.store'));
        $createResp->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('thread.title', 'New Chat')
            ->assertJsonPath('thread.messages_count', 0);

        $threadId = (int) $createResp->json('thread.id');
        $this->assertGreaterThan(0, $threadId);

        // 3. Send first message — persists user + assistant messages immediately and auto-generates crisp title
        $sendResp = $this->actingAs($this->afnan)->postJson(
            route('command-center.threads.messages.store', ['thread' => $threadId]),
            [
                'prompt' => 'Hey Laleen, please audit Old Airport vs Al Wakrah bookings for this afternoon?',
                'mode' => 'fast',
            ]
        );

        $sendResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('thread_id', $threadId)
            ->assertJsonPath('ai_live', true)
            ->assertJsonPath('user_message.role', 'user')
            ->assertJsonPath('assistant_message.role', 'assistant');

        $thread = EaChatThread::findOrFail($threadId);
        $this->assertNotSame('New Chat', $thread->title);
        $this->assertStringStartsWith('Audit Old Airport vs Al Wakrah', $thread->title);
        $this->assertLessThanOrEqual(60, mb_strlen($thread->title));
        $this->assertNotNull($thread->last_message_at);

        $this->assertDatabaseHas('ea_chat_messages', [
            'thread_id' => $threadId,
            'role' => 'user',
            'mode' => 'deep',
        ]);
        $this->assertDatabaseHas('ea_chat_messages', [
            'thread_id' => $threadId,
            'role' => 'assistant',
            'mode' => 'deep',
        ]);

        // 4. GET /command-center/threads lists the saved thread and GET /command-center/threads/{id} returns persisted messages
        $listResp = $this->actingAs($this->afnan)->getJson(route('command-center.threads.index'));
        $listResp->assertOk()
            ->assertJsonPath('latest_thread_id', $threadId)
            ->assertJsonCount(1, 'threads')
            ->assertJsonPath('threads.0.messages_count', 2);

        $showResp = $this->actingAs($this->afnan)->getJson(route('command-center.threads.show', ['thread' => $threadId]));
        $showResp->assertOk()
            ->assertJsonPath('thread.id', $threadId)
            ->assertJsonCount(2, 'messages');

        // 5. Navigating away and returning to GET /command-center hydrates the active thread from DB
        $pageResp = $this->actingAs($this->afnan)->get(route('command-center.index'));
        $pageResp->assertOk();
        $pageResp->assertSee('New Chat');
        $pageResp->assertSee('History');
        $pageResp->assertSee('Old Airport and Al Wakrah bookings are logged cleanly', false);
        $pageResp->assertSee($thread->title, false);

        // 6. Strict admin-to-admin thread isolation (Sundus cannot read, post to, or delete Afnan's thread)
        $this->actingAs($this->sundus)->getJson(route('command-center.threads.show', ['thread' => $threadId]))->assertNotFound();
        $this->actingAs($this->sundus)->postJson(route('command-center.threads.messages.store', ['thread' => $threadId]), ['prompt' => 'Test'])->assertNotFound();
        $this->actingAs($this->sundus)->deleteJson(route('command-center.threads.destroy', ['thread' => $threadId]))->assertNotFound();

        // 7. Archive vs Delete
        $second = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'Archivable Thread',
            'last_message_at' => now()->subHour(),
        ]);

        $this->actingAs($this->afnan)
            ->deleteJson(route('command-center.threads.destroy', ['thread' => $second->id]) . '?archive=1')
            ->assertOk()
            ->assertJsonPath('archived', true);

        $this->assertNotNull($second->fresh()->archived_at);
        $this->actingAs($this->afnan)
            ->getJson(route('command-center.threads.index'))
            ->assertJsonCount(1, 'threads');

        $this->actingAs($this->afnan)
            ->deleteJson(route('command-center.threads.destroy', ['thread' => $threadId]))
            ->assertOk()
            ->assertJsonPath('deleted_id', $threadId)
            ->assertJsonPath('archived', false);

        $this->assertDatabaseMissing('ea_chat_threads', ['id' => $threadId]);
        $this->assertDatabaseCount('ea_chat_messages', 0);
    }

    public function test_new_chat_summarizes_previous_thread_and_deduplicates_executive_memories(): void
    {
        config([
            'services.gemini.api_key' => 'test-summary-key',
            'services.gemini.key' => 'test-summary-key',
            'services.gemini.routine_model' => 'gemini-3.5-flash-lite',
        ]);

        // Pre-existing active memory that must NOT be duplicated when extracted again
        EaExecutiveMemory::create([
            'category' => EaExecutiveMemory::CATEGORY_OWNER_DIRECTIVE,
            'subject' => 'Offer Readiness Gate',
            'content' => 'Never launch paid Meta ads on any Red or Amber monthly offer until Laden completes graphic and CRM workflow.',
            'source' => EaExecutiveMemory::SOURCE_LIVE_VOICE,
            'is_active' => true,
        ]);

        $prevThread = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'Ramadan Bridal Pricing & Offer Gate',
            'last_message_at' => now()->subMinutes(10),
        ]);

        EaChatMessage::create([
            'thread_id' => $prevThread->id,
            'role' => EaChatMessage::ROLE_USER,
            'content' => 'From now on, hold every bridal promo at 2,400 QAR minimum and never run ads on Red offers.',
            'mode' => 'fast',
        ]);
        EaChatMessage::create([
            'thread_id' => $prevThread->id,
            'role' => EaChatMessage::ROLE_ASSISTANT,
            'content' => 'Got it, Afnan — locking the 2,400 QAR bridal promo floor and enforcing Green-only offer ad launches.',
            'mode' => 'fast',
        ]);

        Http::fake([
            '*generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'summary_bullets' => [
                                    'Afnan set a 2,400 QAR minimum floor on all bridal promo packages.',
                                    'Reconfirmed strict Green-only offer readiness gate before Ayan scales Meta ads.',
                                    'Open item: review Al Wakrah stock health before tomorrow morning shift.',
                                ],
                                'memories' => [
                                    [
                                        'category' => 'owner_directive',
                                        'subject' => 'Offer Readiness Gate',
                                        // Duplicate of existing active memory — must be deduplicated!
                                        'content' => 'Never launch paid Meta ads on any Red or Amber monthly offer until Laden completes graphic and CRM workflow.',
                                    ],
                                    [
                                        'category' => 'strategic_decision',
                                        'subject' => 'Bridal Promo Price Floor',
                                        'content' => 'Maintain a strict 2,400 QAR minimum price floor on all bridal promotional packages across both Doha branches.',
                                    ],
                                ],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        // Capture baseline active memory count (includes seeded standing owner directive + our pre-existing memory)
        $baselineActiveMemories = EaExecutiveMemory::query()->where('is_active', true)->count();

        // Clicking "New Chat" posts previous_thread_id -> summarizes previous thread + extracts new deduplicated memory
        $resp = $this->actingAs($this->afnan)->postJson(route('command-center.threads.store'), [
            'previous_thread_id' => $prevThread->id,
        ]);

        $resp->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('previous_thread_id', $prevThread->id)
            ->assertJsonPath('previous_summary_updated', true)
            ->assertJsonPath('memories_extracted_count', 1);

        $prevThread->refresh();
        $this->assertNotNull($prevThread->summary);
        $this->assertStringContainsString('2,400 QAR minimum floor', $prevThread->summary);
        $this->assertStringContainsString('Green-only offer readiness gate', $prevThread->summary);
        $this->assertSame(2, $prevThread->summarized_messages_count);

        // Existing memory was NOT duplicated; only the net-new bridal price floor directive was stored (+1)
        $this->assertSame($baselineActiveMemories + 1, EaExecutiveMemory::query()->where('is_active', true)->count());
        $this->assertDatabaseHas('ea_executive_memories', [
            'category' => EaExecutiveMemory::CATEGORY_STRATEGIC_DECISION,
            'subject' => 'Bridal Promo Price Floor',
            'source' => EaExecutiveMemory::SOURCE_OWNER_CHAT,
        ]);
    }

    public function test_periodic_summarization_triggers_after_every_6_messages_in_active_thread(): void
    {
        config([
            'services.gemini.api_key' => '',
            'services.gemini.key' => '',
        ]);

        $thread = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'New Chat',
            'last_message_at' => now(),
        ]);

        $service = app(EaChatThreadService::class);
        $cc = app(LaleenCommandCenterService::class);

        // Turn 1 (2 msgs) and Turn 2 (4 msgs) should NOT trigger periodic summarization yet
        $t1 = $service->sendMessage($this->afnan, $thread, 'Check Old Airport bookings today', 'fast', $cc);
        $this->assertFalse($t1['summary_updated']);
        $this->assertNull($thread->fresh()->summary);

        $t2 = $service->sendMessage($this->afnan, $thread->fresh(), 'Check overdue leads for Zoya and Areeba', 'fast', $cc);
        $this->assertFalse($t2['summary_updated']);
        $this->assertNull($thread->fresh()->summary);

        // Turn 3 reaches 6 total messages -> triggers deterministic/AI periodic summary automatically!
        $t3 = $service->sendMessage($this->afnan, $thread->fresh(), 'Review pending ops actions before 5 PM', 'fast', $cc);
        $this->assertTrue($t3['summary_updated']);

        $thread->refresh();
        $this->assertNotNull($thread->summary);
        $this->assertSame(6, $thread->summarized_messages_count);
        $this->assertStringContainsString('Topic raised:', $thread->summary);
        $this->assertStringContainsString('Latest follow-up:', $thread->summary);
    }

    public function test_new_chat_injects_active_executive_memory_and_last_5_recent_thread_summaries_excluding_current(): void
    {
        $now = Carbon::create(2027, 1, 1, 15, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        config([
            'services.gemini.api_key' => 'test-injection-key',
            'services.gemini.command_model' => 'gemini-2.5-flash',
        ]);

        // 1. Seed active Executive Memory
        EaExecutiveMemory::create([
            'category' => EaExecutiveMemory::CATEGORY_OWNER_DIRECTIVE,
            'subject' => 'Protein Promo Policy',
            'content' => 'Always pair Brazilian Protein Hair Treatment with a complimentary homecare consultation.',
            'source' => EaExecutiveMemory::SOURCE_OWNER_CHAT,
            'is_active' => true,
        ]);

        // 2. Seed 7 summarized threads for Afnan (only the 5 most recent should be injected!)
        for ($i = 1; $i <= 7; $i++) {
            EaChatThread::create([
                'user_id' => $this->afnan->id,
                'title' => "Historical Thread #{$i}",
                'summary' => "- Summary marker THREAD_MEM_{$i}: Key decision #{$i} logged.",
                'summarized_messages_count' => 4,
                'last_message_at' => $now->copy()->subHours(10 - $i),
            ]);
        }

        // 3. Seed an archived thread for Afnan and a private thread for Sundus — BOTH must be excluded!
        EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'Archived Thread',
            'summary' => '- Summary marker ARCHIVED_SECRET_MEM must never be injected.',
            'summarized_messages_count' => 2,
            'last_message_at' => $now->copy()->subMinutes(5),
            'archived_at' => $now->copy()->subMinutes(2),
        ]);

        EaChatThread::create([
            'user_id' => $this->sundus->id,
            'title' => 'Sundus Private Thread',
            'summary' => '- Summary marker SUNDUS_PRIVATE_MEM must never leak to Afnan.',
            'summarized_messages_count' => 2,
            'last_message_at' => $now->copy()->subMinutes(3),
        ]);

        // 4. Current active thread (with its own existing summary) — MUST be excluded from recent-threads injection!
        $currentThread = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'Current Active Thread',
            'summary' => '- Summary marker CURRENT_THREAD_SELF_MEM must not duplicate in recent chats block.',
            'summarized_messages_count' => 6,
            'last_message_at' => $now->copy()->subMinute(),
        ]);

        $capturedSystemPrompt = '';
        Http::fake([
            '*generativelanguage.googleapis.com/*' => function (HttpClientRequest $request) use (&$capturedSystemPrompt) {
                $body = $request->data();
                $capturedSystemPrompt = (string) data_get($body, 'systemInstruction.parts.0.text', '');

                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => 'Continuing cleanly with full executive context, Afnan.',
                            ]],
                        ],
                    ]],
                ], 200);
            },
        ]);

        $resp = $this->actingAs($this->afnan)->postJson(
            route('command-center.threads.messages.store', ['thread' => $currentThread->id]),
            [
                'prompt' => 'Give me a quick pulse check based on our recent chats.',
                'mode' => 'fast',
            ]
        );

        $resp->assertOk()->assertJsonPath('ai_live', true);

        // Verify Active Executive Memory is injected
        $this->assertStringContainsString('ACTIVE EXECUTIVE MEMORIES', $capturedSystemPrompt);
        $this->assertStringContainsString('Brazilian Protein Hair Treatment', $capturedSystemPrompt);

        // Verify exact 5 most recent summarized threads (#7, #6, #5, #4, #3) are injected
        $this->assertStringContainsString('RECENT ASSISTANT CHAT SUMMARIES', $capturedSystemPrompt);
        foreach ([7, 6, 5, 4, 3] as $recentNum) {
            $this->assertStringContainsString("THREAD_MEM_{$recentNum}", $capturedSystemPrompt);
        }

        // Verify older threads (#1, #2), current thread self-summary, archived thread, and Sundus's thread are EXCLUDED
        $this->assertStringNotContainsString('THREAD_MEM_1', $capturedSystemPrompt);
        $this->assertStringNotContainsString('THREAD_MEM_2', $capturedSystemPrompt);
        $this->assertStringNotContainsString('CURRENT_THREAD_SELF_MEM', $capturedSystemPrompt);
        $this->assertStringNotContainsString('ARCHIVED_SECRET_MEM', $capturedSystemPrompt);
        $this->assertStringNotContainsString('SUNDUS_PRIVATE_MEM', $capturedSystemPrompt);

        Carbon::setTestNow();
    }

    public function test_multipart_image_upload_validation_storage_authenticated_serving_and_cleanup(): void
    {
        Storage::fake('local');

        config([
            'services.gemini.api_key' => 'test-vision-upload-key',
            'services.gemini.command_model' => 'gemini-2.5-flash',
        ]);

        Http::fake([
            '*generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => 'Reviewed both screenshots: Meta Ads CPL is 24 QAR with 3.2% CTR.',
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $thread = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'New Chat',
        ]);

        $msgUrl = route('command-center.threads.messages.store', ['thread' => $thread->id]);

        // 1. Validation: reject empty text + zero images (422)
        $this->actingAs($this->afnan)->postJson($msgUrl, ['prompt' => '   '])->assertStatus(422);

        // 2. Validation: reject unsupported file type (.pdf) (422)
        $pdfFile = UploadedFile::fake()->create('report.pdf', 120, 'application/pdf');
        $this->actingAs($this->afnan)->post($msgUrl, [
            'prompt' => 'Analyze this',
            'images' => [$pdfFile],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 3. Validation: reject more than 4 images (422)
        $fiveImages = [
            UploadedFile::fake()->image('a.png', 40, 40),
            UploadedFile::fake()->image('b.png', 40, 40),
            UploadedFile::fake()->image('c.png', 40, 40),
            UploadedFile::fake()->image('d.png', 40, 40),
            UploadedFile::fake()->image('e.png', 40, 40),
        ];
        $this->actingAs($this->afnan)->post($msgUrl, [
            'prompt' => 'Too many images',
            'images' => $fiveImages,
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 4. Validation: reject image exceeding 10MB (10240 KB) (422)
        $oversizedImg = UploadedFile::fake()->create('huge.png', 11000, 'image/png');
        $this->actingAs($this->afnan)->post($msgUrl, [
            'prompt' => 'Huge image',
            'images' => [$oversizedImg],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 5. Valid multipart upload (PNG + JPG) stores under `ea-chat-attachments/{thread_id}/` & saves metadata JSON
        $pngFile = UploadedFile::fake()->image('meta-ads-screen.png', 120, 80);
        $jpgFile = UploadedFile::fake()->image('whatsapp-lead.jpg', 120, 80);

        $uploadResp = $this->actingAs($this->afnan)->post($msgUrl, [
            'prompt' => 'Audit these two screenshots for our evening meeting',
            'mode' => 'fast',
            'images' => [$pngFile, $jpgFile],
        ], ['Accept' => 'application/json']);

        $uploadResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', true)
            ->assertJsonCount(2, 'user_message.attachments');

        $savedUserMsg = EaChatMessage::query()
            ->where('thread_id', $thread->id)
            ->where('role', EaChatMessage::ROLE_USER)
            ->firstOrFail();

        $this->assertIsArray($savedUserMsg->attachments);
        $this->assertCount(2, $savedUserMsg->attachments);

        $firstAtt = $savedUserMsg->attachments[0];
        $secondAtt = $savedUserMsg->attachments[1];

        foreach (['path', 'url', 'mime_type', 'original_name', 'size'] as $requiredKey) {
            $this->assertArrayHasKey($requiredKey, $firstAtt);
            $this->assertArrayHasKey($requiredKey, $secondAtt);
        }

        $this->assertStringStartsWith('ea-chat-attachments/' . $thread->id . '/', $firstAtt['path']);
        $this->assertSame('image/png', $firstAtt['mime_type']);
        $this->assertSame('meta-ads-screen.png', $firstAtt['original_name']);
        $this->assertGreaterThan(0, (int) $firstAtt['size']);
        Storage::disk('local')->assertExists($firstAtt['path']);
        Storage::disk('local')->assertExists($secondAtt['path']);

        // 6. Authenticated attachment route enforces strict owner isolation & admin auth
        $attUrl = $firstAtt['url'];

        // Owner Afnan can load the image cleanly
        $ownerImgResp = $this->actingAs($this->afnan)->get($attUrl);
        $ownerImgResp->assertOk();
        $ownerImgResp->assertHeader('Content-Type', 'image/png');

        // Another admin (Sundus) gets 404 (strictly scoped to thread owner)
        $this->actingAs($this->sundus)->get($attUrl)->assertNotFound();

        // Non-admin staff gets 403
        $this->actingAs($this->nonAdmin)->get($attUrl)->assertForbidden();

        // Unauthenticated guest is redirected to login
        auth()->logout();
        $this->get($attUrl)->assertRedirect();

        // 7. Assistant page renders attach button, drop overlay, preview tray, and click-to-expand lightbox
        $pageResp = $this->actingAs($this->afnan)->get(route('command-center.index'));
        $pageResp->assertOk()
            ->assertSee('id="ccAttachImageBtn"', false)
            ->assertSee('id="ccDropOverlay"', false)
            ->assertSee('id="ccAttachmentTray"', false)
            ->assertSee('id="ccImageLightbox"', false);

        // 8. Deleting the thread cleans up stored attachments on disk
        $this->actingAs($this->afnan)
            ->deleteJson(route('command-center.threads.destroy', ['thread' => $thread->id]))
            ->assertOk();

        Storage::disk('local')->assertMissing($firstAtt['path']);
        Storage::disk('local')->assertMissing($secondAtt['path']);
    }

    public function test_multimodal_gemini_inline_data_payload_image_only_default_prompt_and_text_only_history_on_followup(): void
    {
        Storage::fake('local');

        config([
            'services.gemini.api_key' => 'test-multimodal-key',
            'services.gemini.command_model' => 'gemini-2.5-flash',
        ]);

        $recordedPayloads = [];
        Http::fake([
            '*generativelanguage.googleapis.com/*' => function (HttpClientRequest $request) use (&$recordedPayloads) {
                $recordedPayloads[] = $request->data();

                $turnNum = count($recordedPayloads);
                $reply = $turnNum === 1
                    ? 'Screenshot shows Al Wakrah Meta campaign CPL spiked to 38 QAR with frequency 4.2.'
                    : 'Based on the 38 QAR CPL and 4.2 frequency from that screenshot, have Ayan rotate 2 fresh creatives today.';

                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => $reply,
                            ]],
                        ],
                    ]],
                ], 200);
            },
        ]);

        $thread = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'New Chat',
        ]);

        $msgUrl = route('command-center.threads.messages.store', ['thread' => $thread->id]);

        // Turn 1: Image-ONLY message (empty text prompt + 1 PNG screenshot)
        $screenshot = UploadedFile::fake()->image('meta_ads_wakrah.png', 100, 100);
        $rawBytes = file_get_contents($screenshot->getRealPath());
        $expectedBase64 = base64_encode((string) $rawBytes);

        $turn1 = $this->actingAs($this->afnan)->post($msgUrl, [
            'prompt' => '',
            'mode' => 'fast',
            'images' => [$screenshot],
        ], ['Accept' => 'application/json']);

        $turn1->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', true)
            ->assertJsonCount(1, 'user_message.attachments');

        // Auto-generated title from descriptive image filename
        $thread->refresh();
        $this->assertSame('Image: Meta ads wakrah', $thread->title);

        // Verify Turn 1 Gemini payload contains default "Analyze this image" text + base64 inlineData
        $this->assertCount(1, $recordedPayloads);
        $turn1Contents = $recordedPayloads[0]['contents'] ?? [];
        $this->assertCount(1, $turn1Contents);
        $turn1Parts = $turn1Contents[0]['parts'] ?? [];
        $this->assertSame('Analyze this image', $turn1Parts[0]['text'] ?? null);
        $this->assertSame('image/png', $turn1Parts[1]['inlineData']['mimeType'] ?? null);
        $this->assertSame($expectedBase64, $turn1Parts[1]['inlineData']['data'] ?? null);

        // Also verify EaManagementChatService::buildMultimodalUserParts helper produces identical multimodal structure
        $savedAtts = $turn1->json('user_message.attachments');
        $mgmtParts = EaManagementChatService::buildMultimodalUserParts('', $savedAtts);
        $this->assertSame('Analyze this image', $mgmtParts[0]['text'] ?? null);
        $this->assertSame('image/png', $mgmtParts[1]['inlineData']['mimeType'] ?? null);
        $this->assertSame($expectedBase64, $mgmtParts[1]['inlineData']['data'] ?? null);

        // Turn 2: Follow-up text question in SAME thread -> MUST keep text history & NOT re-send heavy base64 blobs
        $turn2 = $this->actingAs($this->afnan)->postJson($msgUrl, [
            'prompt' => 'What exact directive should we give Ayan based on that screenshot?',
            'mode' => 'fast',
        ]);

        $turn2->assertOk()->assertJsonPath('ai_live', true);
        $this->assertCount(2, $recordedPayloads);

        $turn2Contents = $recordedPayloads[1]['contents'] ?? [];
        // Expect 3 turns in contents: Turn 1 user (text marker only), Turn 1 assistant (prior analysis), Turn 2 user
        $this->assertCount(3, $turn2Contents);
        $this->assertStringContainsString('[Attached 1 image: meta_ads_wakrah.png]', (string) ($turn2Contents[0]['parts'][0]['text'] ?? ''));
        $this->assertStringContainsString('CPL spiked to 38 QAR', (string) ($turn2Contents[1]['parts'][0]['text'] ?? ''));

        // Strictly zero base64 `inlineData` blobs re-sent on Turn 2
        $turn2Json = json_encode($turn2Contents) ?: '';
        $this->assertStringNotContainsString('inlineData', $turn2Json);
        $this->assertStringNotContainsString($expectedBase64, $turn2Json);
    }

    public function test_laleen_orb_renders_cleanly_on_unified_live_voice_and_legacy_chat_routes(): void
    {
        // 1. Default unified Command Center landing renders Live Voice lg orb, compact inline sm chat orb,
        //    section-level collapsed Recent Voice Sessions, and zero separate Assistant tab pill or Talk to Laleen EA header button
        $defaultResp = $this->actingAs($this->afnan)->get(route('command-center.index'));
        $defaultResp->assertOk()
            ->assertSee('id="eaVoiceHeroOrb"', false)
            ->assertSee('id="ccHeaderCompactOrb"', false)
            ->assertSee('data-laleen-orb="1"', false)
            ->assertSee('data-size="lg"', false)
            ->assertSee('data-size="sm"', false)
            ->assertSee('data-show-waves="true"', false)
            ->assertSee('Laleen EA &middot; Live Voice &middot; Doha Time', false)
            ->assertSee('id="eaVoiceWaveform"', false)
            ->assertSee('id="eaVoiceMuteBtn"', false)
            ->assertSee('id="eaVoiceEndBtn"', false)
            ->assertSee('id="eaVoiceKeyboardBtn"', false)
            ->assertSee('id="eaVoiceTranscriptDrawer"', false)
            ->assertSee('id="eaVoiceToggleSessionsSectionBtn"', false)
            ->assertSee('Show Sessions')
            ->assertSee('js/laleen-orb.js', false)
            ->assertDontSee('<span>Assistant</span>', false)
            ->assertDontSee('<span>Talk to Laleen EA</span>', false);

        // 2. Legacy `?tab=chat` and `?tab=assistant` load unified Live Voice with inline Assistant Chat auto-opened
        foreach (['chat', 'assistant'] as $legacyTab) {
            $legacyResp = $this->actingAs($this->afnan)->get(route('command-center.index', ['tab' => $legacyTab]));
            $legacyResp->assertOk()
                ->assertSee('data-auto-open-chat="1"', false)
                ->assertSee('lv-inline-chat-wrap is-open', false)
                ->assertSee('id="eaVoiceHeroOrb"', false)
                ->assertSee('id="ccHeaderCompactOrb"', false);
        }
    }

    public function test_multiturn_owner_confirmation_done_executes_ea_inbox_write_for_laden_without_deadline(): void
    {
        config([
            'services.gemini.api_key' => 'test-multiturn-confirm-key',
            'services.gemini.thinking_model' => 'gemini-4-neon',
        ]);

        $laden = User::create([
            'name' => 'Laden Khan',
            'email' => 'laden.multiturn@laleen.qa',
            'password' => bcrypt('password'),
            'role' => 'sales_coordinator',
            'is_active' => true,
        ]);

        /** @var \App\Services\LaleenCommandCenterService $cc */
        $cc = app(\App\Services\LaleenCommandCenterService::class);
        $pendingPromptHistory = [
            ['role' => 'user', 'content' => 'Draft a directive for Laden about January Keratin offer readiness.'],
            ['role' => 'assistant', 'content' => "Updated draft for Laden Khan (no deadline set).\n\nShall I log this in Laden Khan's EA Management Inbox now?"],
        ];

        // 1. Verify all natural short confirmations are recognized, while draft edits & rejections are NOT
        foreach (['Done', 'Yes', 'Yep', 'Go ahead', 'Do it', 'Send', 'Send it', 'Log it', 'Approved', 'Ok', 'Okay', 'Proceed'] as $confirmPhrase) {
            $this->assertTrue(
                $cc->isOwnerConfirmationTurn($confirmPhrase, $pendingPromptHistory),
                "Expected confirmation phrase '{$confirmPhrase}' to be recognized."
            );
            $this->assertTrue(
                $cc->promptExplicitlyRequestsWriteAction($confirmPhrase, $pendingPromptHistory),
                "Expected confirmation phrase '{$confirmPhrase}' to authorize EA Inbox write."
            );
        }

        foreach (['Dont set the deadline yet', "Don't set a deadline yet", 'Wait, change the tone', 'No, cancel that'] as $nonConfirm) {
            $this->assertFalse(
                $cc->isOwnerConfirmationTurn($nonConfirm, $pendingPromptHistory),
                "Expected edit/cancel phrase '{$nonConfirm}' NOT to trigger confirmation write."
            );
            $this->assertFalse(
                $cc->promptExplicitlyRequestsWriteAction($nonConfirm, $pendingPromptHistory),
                "Expected edit/cancel phrase '{$nonConfirm}' NOT to prematurely write."
            );
        }

        // 2. Simulate exact 3-turn flow via persistent Assistant Chat thread (Tool-Call Path):
        //    Turn 1: Owner drafts directive for Laden -> Assistant asks to confirm (0 DB writes)
        //    Turn 2: Owner edits ("Dont set the deadline yet") -> Assistant updates draft & asks to confirm (0 DB writes)
        //    Turn 3: Owner replies "Done" -> Backend executes `create_ea_management_thread` with NO deadline
        $thread = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'New Chat',
        ]);
        $msgUrl = route('command-center.threads.messages.store', ['thread' => $thread->id]);

        $capturedToolNamesPerCall = [];
        $httpCallIndex = 0;

        Http::fake(function (HttpClientRequest $req) use (&$capturedToolNamesPerCall, &$httpCallIndex) {
            $body = $req->data();
            // Periodic cross-chat memory summarization fires after message #6 (JSON schema call without tools)
            if (data_get($body, 'generationConfig.responseMimeType') === 'application/json') {
                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'summary_bullets' => [
                                        'Drafted and logged January Keratin Offer Readiness directive for Laden Khan without a deadline.',
                                    ],
                                    'memories' => [],
                                ]),
                            ]],
                        ],
                    ]],
                ], 200);
            }

            $httpCallIndex++;
            $decls = (array) data_get($body, 'tools.0.functionDeclarations', []);
            $capturedToolNamesPerCall[] = array_values(array_map(fn ($d) => (string) ($d['name'] ?? ''), $decls));

            // Turn 1: Draft directive for Laden
            if ($httpCallIndex === 1) {
                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => "Here is the draft directive for **Laden Khan**:\n\n- **Title:** January Keratin Offer Readiness\n- **Deadline:** Tomorrow, 10:00 AM AST\n> Hi Laden — please finalize the January Keratin offer graphic post and CRM booking workflow so Ayan can launch ads cleanly.\n\nShall I log this in **Laden Khan**'s EA Management Inbox now?",
                            ]],
                        ],
                    ]],
                ], 200);
            }

            // Turn 2: Owner says "Dont set the deadline yet" -> Assistant removes deadline and re-confirms
            if ($httpCallIndex === 2) {
                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => "Updated — deadline removed. Here is the revised message for **Laden Khan**:\n\n- **Title:** January Keratin Offer Readiness\n- **Deadline:** None\n> Hi Laden — please finalize the January Keratin offer graphic post and CRM booking workflow and reply here with your timeline.\n\nShall I log this in **Laden Khan**'s EA Management Inbox now?",
                            ]],
                        ],
                    ]],
                ], 200);
            }

            // Turn 3 Hop 0: Owner replies "Done" -> Gemini invokes `create_ea_management_thread`
            if ($httpCallIndex === 3) {
                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'functionCall' => [
                                    'name' => 'create_ea_management_thread',
                                    'args' => [
                                        'staff_name' => 'Laden Khan',
                                        'title' => 'January Keratin Offer Readiness',
                                        'directive' => 'Hi Laden — please finalize the January Keratin offer graphic post and CRM booking workflow and reply here with your timeline.',
                                        'no_deadline' => true,
                                    ],
                                ],
                            ]],
                        ],
                    ]],
                ], 200);
            }

            // Turn 3 Hop 1: Confirm with the real thread ID returned in functionResponse
            $contents = (array) ($body['contents'] ?? []);
            $lastTurn = end($contents);
            $toolResult = data_get($lastTurn, 'parts.0.functionResponse.response.result', []);
            $tid = (int) ($toolResult['thread_id'] ?? 0);
            $tUrl = (string) ($toolResult['thread_url'] ?? "/command-center?tab=oversight&thread={$tid}");

            return Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => "Logged in **Laden Khan**'s EA Management Inbox as **EA Inbox Thread #{$tid}** (no deadline set). [Open Thread #{$tid}]({$tUrl})",
                        ]],
                    ],
                ]],
            ], 200);
        });

        // Turn 1
        $t1 = $this->actingAs($this->afnan)->postJson($msgUrl, [
            'prompt' => 'Draft a directive for Laden to finalize the January Keratin offer graphic and CRM workflow.',
        ]);
        $t1->assertOk()->assertJsonPath('ai_live', true);
        $this->assertSame(0, \App\Models\EaManagementThread::count(), 'Turn 1 draft must not write to DB yet.');

        // Turn 2
        $t2 = $this->actingAs($this->afnan)->postJson($msgUrl, [
            'prompt' => 'Dont set the deadline yet',
        ]);
        $t2->assertOk()->assertJsonPath('ai_live', true);
        $this->assertSame(0, \App\Models\EaManagementThread::count(), 'Turn 2 edit must not write to DB yet.');

        // Turn 3 ("Done") -> MUST create Laden's EA Management Inbox thread with NULL due_at!
        $t3 = $this->actingAs($this->afnan)->postJson($msgUrl, [
            'prompt' => 'Done',
        ]);
        $t3->assertOk()
            ->assertJsonPath('ai_live', true)
            ->assertJsonPath('mode', 'deep');
        $this->assertContains('create_ea_management_thread', $t3->json('tools_used'));

        // Verify write tools were wired on EVERY Deep Analysis turn (Turns 1, 2, and 3)
        foreach ($capturedToolNamesPerCall as $idx => $toolNames) {
            $this->assertContains('create_ea_management_thread', $toolNames, "Write tool must remain wired on call #{$idx}.");
        }

        $createdThread = \App\Models\EaManagementThread::query()
            ->where('staff_user_id', $laden->id)
            ->where('is_test', false)
            ->first();

        $this->assertNotNull($createdThread, 'Confirmed "Done" turn must create Laden\'s EA Management Inbox thread in DB.');
        $this->assertSame('January Keratin Offer Readiness', $createdThread->title);
        $this->assertNull($createdThread->due_at, 'Owner edit "Dont set the deadline yet" must persist with due_at = null.');

        $openingMessage = $createdThread->messages()->first();
        $this->assertNotNull($openingMessage);
        $this->assertStringContainsString('reply here with your timeline', $openingMessage->body);
        $this->assertStringNotContainsString('Deadline:', $openingMessage->body);
        $this->assertStringContainsString('Thread #' . $createdThread->id, (string) $t3->json('reply'));
        $this->assertStringContainsString('/command-center?tab=oversight&thread=' . $createdThread->id, (string) $t3->json('reply'));

        // 3. Also verify Zero-Dead-End Deterministic Safety Net:
        //    If Owner replies "Done" and Gemini returns text-only WITHOUT calling the tool,
        //    backend STILL resolves Laden + latest revised no-deadline draft from history and writes to DB!
        $thread2 = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'Laden Reviews Directive',
        ]);
        EaChatMessage::create([
            'thread_id' => $thread2->id,
            'role' => EaChatMessage::ROLE_USER,
            'content' => 'Draft a message for Laden to audit Old Airport Google review replies.',
            'mode' => 'deep',
        ]);
        EaChatMessage::create([
            'thread_id' => $thread2->id,
            'role' => EaChatMessage::ROLE_ASSISTANT,
            'content' => "Draft for **Laden Khan**:\n- **Title:** Google Review Reply Audit\n- **Deadline:** Tomorrow, 12:00 PM AST\n> Hi Laden — please audit all Old Airport Google review replies.\n\nShall I log this in **Laden Khan**'s EA Management Inbox now?",
            'mode' => 'deep',
        ]);
        EaChatMessage::create([
            'thread_id' => $thread2->id,
            'role' => EaChatMessage::ROLE_USER,
            'content' => 'Dont set the deadline yet',
            'mode' => 'deep',
        ]);
        EaChatMessage::create([
            'thread_id' => $thread2->id,
            'role' => EaChatMessage::ROLE_ASSISTANT,
            'content' => "Updated without a deadline for **Laden Khan**:\n- **Title:** Google Review Reply Audit\n- **Deadline:** None\n> Hi Laden — please audit all Old Airport Google review replies and share your notes here.\n\nShall I log this in **Laden Khan**'s EA Management Inbox now?",
            'mode' => 'deep',
        ]);

        Http::fake([
            '*generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => 'Sure thing, sending that to Laden right away.',
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $fallbackConfirmResp = $this->actingAs($this->afnan)->postJson(
            route('command-center.threads.messages.store', ['thread' => $thread2->id]),
            ['prompt' => 'Done']
        );

        $fallbackConfirmResp->assertOk()->assertJsonPath('ai_live', true);
        $this->assertContains('create_ea_management_thread', $fallbackConfirmResp->json('tools_used'));

        $fallbackThread = \App\Models\EaManagementThread::query()
            ->where('staff_user_id', $laden->id)
            ->where('title', 'Google Review Reply Audit')
            ->first();

        $this->assertNotNull($fallbackThread, 'Deterministic confirmation safety net must create the EA Inbox thread if LLM skips functionCall.');
        $this->assertNull($fallbackThread->due_at);
        $this->assertStringContainsString('share your notes here', (string) $fallbackThread->messages()->first()?->body);
        $this->assertStringNotContainsString('Deadline:', (string) $fallbackThread->messages()->first()?->body);
        $this->assertStringContainsString('EA Inbox Thread #' . $fallbackThread->id, (string) $fallbackConfirmResp->json('reply'));
        $this->assertStringContainsString('/command-center?tab=oversight&thread=' . $fallbackThread->id, (string) $fallbackConfirmResp->json('reply'));

        // 7. Stray duplicate "Send" / "Done" immediately after an already-logged thread MUST NOT re-execute
        //    or fall back to logging into Owner's inbox — it must simply ask what to send next.
        $alreadyLoggedHistory = [
            ['role' => 'assistant', 'content' => "Done, Afnan — logged in **Laden Khan**'s EA Management Inbox as **EA Inbox Thread #{$fallbackThread->id}** ([Open Thread #{$fallbackThread->id}](/command-center?tab=oversight&thread={$fallbackThread->id})). Shall I help with anything else?"],
        ];
        $this->assertFalse($cc->historyHasPendingEaInboxProposal($alreadyLoggedHistory));
        $this->assertFalse($cc->isOwnerConfirmationTurn('Send', $alreadyLoggedHistory));
        $this->assertFalse($cc->isOwnerConfirmationTurn('Done', $alreadyLoggedHistory));
        $this->assertFalse($cc->promptExplicitlyRequestsWriteAction('Send', $alreadyLoggedHistory));
        $this->assertFalse($cc->promptExplicitlyRequestsWriteAction('Send it', $alreadyLoggedHistory));
        $this->assertNull($cc->extractPendingEaInboxDraftFromHistory($alreadyLoggedHistory));

        // Informational mention of EA Management Inbox without asking for confirmation is also NOT pending
        $this->assertFalse($cc->historyHasPendingEaInboxProposal([
            ['role' => 'assistant', 'content' => 'Laden currently has 3 open threads in the EA Management Inbox.'],
        ]));

        $threadCountBeforeDuplicateSend = \App\Models\EaManagementThread::count();
        $ownerThreadsBefore = \App\Models\EaManagementThread::where('staff_user_id', $this->afnan->id)->count();

        $dupSendResp = $this->actingAs($this->afnan)->postJson(
            route('command-center.threads.messages.store', ['thread' => $thread2->id]),
            ['prompt' => 'Send']
        );

        $dupSendResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', true)
            ->assertJsonPath('failed', false)
            ->assertJsonPath('tools_used', []);

        $this->assertStringContainsString('already logged', strtolower((string) $dupSendResp->json('reply')));
        $this->assertStringContainsString('send next', strtolower((string) $dupSendResp->json('reply')));
        $this->assertSame(
            $threadCountBeforeDuplicateSend,
            \App\Models\EaManagementThread::count(),
            'Duplicate "Send" after an already-logged thread must NOT create another thread.'
        );
        $this->assertSame(
            $ownerThreadsBefore,
            \App\Models\EaManagementThread::where('staff_user_id', $this->afnan->id)->count(),
            'Duplicate "Send" must NEVER fall back to logging into the Owner inbox.'
        );

        // A second stray "Done" right after the clarification also creates zero threads
        $dupDoneResp = $this->actingAs($this->afnan)->postJson(
            route('command-center.threads.messages.store', ['thread' => $thread2->id]),
            ['prompt' => 'Done']
        );
        $dupDoneResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('failed', false)
            ->assertJsonPath('tools_used', []);
        $this->assertSame($threadCountBeforeDuplicateSend, \App\Models\EaManagementThread::count());
    }

    public function test_transient_5xx_retry_recovery_orphan_isolation_and_inline_retry_without_duplicating_user_message(): void
    {
        config([
            'services.gemini.api_key' => 'test-retry-and-orphan-key',
            'services.gemini.thinking_model' => 'gemini-4-neon',
        ]);

        // 0. Verify frontend includes 120s AbortController timeout & inline Retry UI controls
        $page = $this->actingAs($this->afnan)->get(route('command-center.index'));
        $page->assertOk()
            ->assertSee('FETCH_TIMEOUT_MS = 120000', false)
            ->assertSee('new AbortController()', false)
            ->assertSee('retry_message_id', false)
            ->assertSee('cc-retry-btn', false);

        // Single unified Http::fake router across all 4 sub-scenarios (avoiding Laravel stubCallback stacking)
        $scenario = 'transient_503_then_200';
        $retryAttempts = 0;
        $capturedHiContents = [];

        Http::fake(function (HttpClientRequest $req) use (&$scenario, &$retryAttempts, &$capturedHiContents) {
            if ($scenario === 'transient_503_then_200') {
                $retryAttempts++;
                if ($retryAttempts === 1) {
                    return Http::response(['error' => ['message' => 'Upstream temporarily unavailable']], 503);
                }

                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => '**Recovered via Retry:** Old Airport and Al Wakrah operations verified live.',
                            ]],
                        ],
                    ]],
                ], 200);
            }

            if ($scenario === 'always_503') {
                return Http::response(['error' => ['message' => 'Service overloaded']], 503);
            }

            if ($scenario === 'hi_after_failure') {
                $capturedHiContents = (array) data_get($req->data(), 'contents', []);

                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => 'Hi Afnan! Doing great — what would you like to dive into today?',
                            ]],
                        ],
                    ]],
                ], 200);
            }

            return Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => '**Full Old Airport Audit:** 0 open complaints and 3 tracked SKUs verified.',
                        ]],
                    ],
                ]],
            ], 200);
        });

        // 1. Automatic 1-time retry recovers transparently from a transient 503 / connection timeout
        $transientThread = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'New Chat',
        ]);
        $transientUrl = route('command-center.threads.messages.store', ['thread' => $transientThread->id]);

        $recoveredResp = $this->actingAs($this->afnan)->postJson($transientUrl, [
            'prompt' => 'Audit Old Airport branch bookings right now.',
        ]);
        $recoveredResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', true)
            ->assertJsonPath('failed', false)
            ->assertJsonPath('retryable', false);
        $this->assertSame(2, $retryAttempts, 'Expected initial 503 attempt plus 1 automatic retry pass.');
        $this->assertStringContainsString('Recovered via Retry', (string) $recoveredResp->json('reply'));

        // 2. Persistent failure marks the user message failed & retryable so a subsequent "hi" is NEVER hijacked
        $thread = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'New Chat',
        ]);
        $msgUrl = route('command-center.threads.messages.store', ['thread' => $thread->id]);

        $scenario = 'always_503';
        $failedPrompt = 'Audit every Old Airport complaint and retail stock sheet in full detail.';
        $failResp = $this->actingAs($this->afnan)->postJson($msgUrl, [
            'prompt' => $failedPrompt,
        ]);

        $failResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', false)
            ->assertJsonPath('failed', true)
            ->assertJsonPath('retryable', true);

        $failedUserMsgId = (int) $failResp->json('failed_user_message_id');
        $this->assertGreaterThan(0, $failedUserMsgId);

        $failedUserMsg = EaChatMessage::findOrFail($failedUserMsgId);
        $this->assertTrue((bool) ($failedUserMsg->metadata['failed'] ?? false));

        // Also seed a raw orphaned unanswered user message (simulating a mid-flight PHP fatal/nginx 504)
        EaChatMessage::create([
            'thread_id' => $thread->id,
            'role' => EaChatMessage::ROLE_USER,
            'content' => 'ORPHANED_TIMED_OUT_PROMPT_MUST_NOT_HIJACK_HI',
            'mode' => 'deep',
            'metadata' => null,
        ]);

        // Next turn: Owner sends "hi" -> Gemini payload MUST NOT contain the failed or orphaned prompt!
        $scenario = 'hi_after_failure';
        $hiResp = $this->actingAs($this->afnan)->postJson($msgUrl, [
            'prompt' => 'hi',
        ]);

        $hiResp->assertOk()
            ->assertJsonPath('ai_live', true)
            ->assertJsonPath('failed', false);

        $hiJson = json_encode($capturedHiContents) ?: '';
        $this->assertCount(1, $capturedHiContents, 'Only the fresh "hi" turn should be sent to Gemini (failed & orphaned turns excluded).');
        $this->assertSame('hi', data_get($capturedHiContents, '0.parts.0.text'));
        $this->assertStringNotContainsString($failedPrompt, $hiJson);
        $this->assertStringNotContainsString('ORPHANED_TIMED_OUT_PROMPT_MUST_NOT_HIJACK_HI', $hiJson);

        // 3. Inline Retry re-submits the exact failed prompt using `retry_message_id` WITHOUT duplicating the user message
        $userCountBeforeRetry = EaChatMessage::where('thread_id', $thread->id)
            ->where('role', EaChatMessage::ROLE_USER)
            ->count();

        $scenario = 'retry_success';
        $retryResp = $this->actingAs($this->afnan)->postJson($msgUrl, [
            'prompt' => $failedPrompt,
            'retry_message_id' => $failedUserMsgId,
        ]);

        $retryResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', true)
            ->assertJsonPath('failed', false)
            ->assertJsonPath('user_message.id', $failedUserMsgId);

        $this->assertStringContainsString('Full Old Airport Audit', (string) $retryResp->json('reply'));

        // User message count MUST NOT increase (reused in place, no duplicate user bubble)
        $userCountAfterRetry = EaChatMessage::where('thread_id', $thread->id)
            ->where('role', EaChatMessage::ROLE_USER)
            ->count();
        $this->assertSame($userCountBeforeRetry, $userCountAfterRetry, 'Retrying a failed turn must NOT duplicate the user message.');

        // Failed flag cleared on the retried user message and old failed error assistant bubble cleaned up
        $failedUserMsg->refresh();
        $this->assertFalse((bool) ($failedUserMsg->metadata['failed'] ?? false));
        $remainingFailedErrorBubbles = EaChatMessage::where('thread_id', $thread->id)
            ->where('role', EaChatMessage::ROLE_ASSISTANT)
            ->get()
            ->filter(fn (EaChatMessage $m) => ! empty($m->metadata['failed']) && (int) ($m->metadata['failed_user_message_id'] ?? 0) === $failedUserMsgId)
            ->count();
        $this->assertSame(0, $remainingFailedErrorBubbles);
    }

    public function test_four_large_desktop_screenshots_compress_cleanly_surface_diagnostic_error_and_retry_with_saved_attachments(): void
    {
        Storage::fake('local');

        config([
            'services.gemini.api_key' => 'test-4-screenshot-key',
            'services.gemini.thinking_model' => 'gemini-4-neon',
        ]);

        // 0. Verify frontend ships canvas compression (1600px, 0.82 quality) & muted diagnostic error tag
        $page = $this->actingAs($this->afnan)->get(route('command-center.index'));
        $page->assertOk()
            ->assertSee('compressImageForUpload', false)
            ->assertSee('MAX_IMAGE_DIMENSION = 1600', false)
            ->assertSee('IMAGE_COMPRESSION_QUALITY = 0.82', false)
            ->assertSee('cc-error-diag', false);

        // 1. Build 4 oversized high-res desktop PNG screenshots (2200x1200 with rich gradients/lines so each PNG > 500 KB)
        $uploads = [];
        $origSizes = [];
        for ($i = 1; $i <= 4; $i++) {
            $w = 2200;
            $h = 1200;
            $im = imagecreatetruecolor($w, $h);
            for ($y = 0; $y < $h; $y += 4) {
                $col = imagecolorallocate($im, ($y * $i) % 256, ($y * 3 + $i * 40) % 256, (255 - ($y % 256)));
                imagefilledrectangle($im, 0, $y, $w, $y + 3, $col);
            }
            for ($n = 0; $n < 12000; $n++) {
                $px = ($n * 197 + $i * 31) % $w;
                $py = ($n * 113 + $i * 17) % $h;
                $c = imagecolorallocate($im, ($n * 7) % 256, ($n * 13) % 256, ($n * 29) % 256);
                imagesetpixel($im, $px, $py, $c);
            }
            $tmpPath = tempnam(sys_get_temp_dir(), 'laleen_ss_') . '.png';
            imagepng($im, $tmpPath, 0); // uncompressed high-res PNG (> 500 KB)
            imagedestroy($im);

            $origSize = filesize($tmpPath);
            $this->assertGreaterThan(EaChatThreadService::GEMINI_IMAGE_COMPRESS_THRESHOLD_BYTES, $origSize);
            $origSizes[] = $origSize;

            $uploads[] = new UploadedFile(
                $tmpPath,
                "desktop_crm_screenshot_{$i}.png",
                'image/png',
                null,
                true
            );
        }

        $thread = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'New Chat',
        ]);
        $msgUrl = route('command-center.threads.messages.store', ['thread' => $thread->id]);

        $phase = 'fail_400';
        $capturedRequests = [];

        Http::fake(function (HttpClientRequest $req) use (&$phase, &$capturedRequests) {
            $capturedRequests[] = $req->data();

            if ($phase === 'fail_400') {
                return Http::response([
                    'error' => [
                        'code' => 400,
                        'message' => 'Request payload size exceeds inline limit',
                    ],
                ], 400);
            }

            return Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => '**4-Screenshot Deep Analysis Complete:** All 4 CRM dashboards inspected cleanly across Old Airport and Al Wakrah.',
                        ]],
                    ],
                ]],
            ], 200);
        });

        try {
            // 2. First submit with 4 oversized PNGs hits simulated Gemini 400 -> must compress all 4, surface diagnostic_error, and retain saved attachments
            $firstResp = $this->actingAs($this->afnan)->post($msgUrl, [
                'prompt' => 'Compare all 4 CRM screenshots and flag the biggest leak.',
                'images' => $uploads,
            ], ['Accept' => 'application/json']);

            $firstResp->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('ai_live', false)
                ->assertJsonPath('failed', true)
                ->assertJsonPath('retryable', true)
                ->assertJsonCount(4, 'user_message.attachments');

            $diag = (string) $firstResp->json('diagnostic_error');
            $this->assertStringContainsString('Error: Gemini 400', $diag);
            $this->assertStringContainsString('Request payload size exceeds inline limit', $diag);

            $failedUserId = (int) $firstResp->json('failed_user_message_id');
            $this->assertGreaterThan(0, $failedUserId);

            // Inspect the outgoing Gemini multimodal payload from Attempt 1: all 4 images MUST be resized <= 1600px JPEG & well under total cap
            $this->assertNotEmpty($capturedRequests);
            $attempt1Parts = (array) data_get($capturedRequests[0], 'contents.0.parts', []);
            $this->assertCount(5, $attempt1Parts, 'Expected 1 text part + 4 compressed inlineData image parts.');
            $totalDecodedBytes = 0;

            for ($idx = 1; $idx <= 4; $idx++) {
                $inline = $attempt1Parts[$idx]['inlineData'] ?? null;
                $this->assertIsArray($inline);
                $this->assertSame('image/jpeg', $inline['mimeType'] ?? null);

                $decoded = base64_decode((string) ($inline['data'] ?? ''), true);
                $this->assertIsString($decoded);
                $this->assertLessThan($origSizes[$idx - 1], strlen($decoded), 'Compressed JPEG must be significantly smaller than raw PNG.');
                $totalDecodedBytes += strlen($decoded);

                $dims = @getimagesizefromstring($decoded);
                $this->assertIsArray($dims);
                $this->assertLessThanOrEqual(EaChatThreadService::GEMINI_IMAGE_MAX_DIMENSION, max((int) $dims[0], (int) $dims[1]));
            }
            $this->assertLessThanOrEqual(EaChatThreadService::GEMINI_TOTAL_INLINE_RAW_BYTES_CAP, $totalDecodedBytes);

            // 3. Click Retry (`retry_message_id` WITHOUT re-uploading files!) -> MUST reload all 4 saved attachments & succeed without duplicating the user message
            $phase = 'retry_ok';
            $capturedBeforeRetry = count($capturedRequests);

            $retryResp = $this->actingAs($this->afnan)->postJson($msgUrl, [
                'prompt' => 'Compare all 4 CRM screenshots and flag the biggest leak.',
                'retry_message_id' => $failedUserId,
            ]);

            $retryResp->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('ai_live', true)
                ->assertJsonPath('failed', false)
                ->assertJsonPath('user_message.id', $failedUserId)
                ->assertJsonCount(4, 'user_message.attachments');

            $this->assertStringContainsString('4-Screenshot Deep Analysis Complete', (string) $retryResp->json('reply'));

            // Verify Retry sent all 4 reloaded compressed inlineData images to Gemini
            $this->assertGreaterThan($capturedBeforeRetry, count($capturedRequests));
            $retryParts = (array) data_get($capturedRequests[$capturedBeforeRetry], 'contents.0.parts', []);
            $this->assertCount(5, $retryParts, 'Retry must reload and resend all 4 saved attachments to Gemini.');
            for ($idx = 1; $idx <= 4; $idx++) {
                $this->assertSame('image/jpeg', data_get($retryParts, "{$idx}.inlineData.mimeType"));
                $this->assertNotEmpty(data_get($retryParts, "{$idx}.inlineData.data"));
            }

            // Strictly 1 user message row in DB (reused in place, zero duplication)
            $this->assertSame(
                1,
                EaChatMessage::where('thread_id', $thread->id)->where('role', EaChatMessage::ROLE_USER)->count()
            );
        } finally {
            foreach ($uploads as $up) {
                $p = $up->getRealPath();
                if ($p && file_exists($p)) {
                    @unlink($p);
                }
            }
        }
    }

    public function test_complaints_assistant_chat_turn_uses_valid_staff_schema_and_tool_exceptions_return_structured_errors(): void
    {
        config([
            'services.gemini.api_key' => 'test-complaints-schema-key',
            'services.gemini.thinking_model' => 'gemini-4-neon',
        ]);

        // Seed active salon-evaluatable staff in Old Airport & Al Wakrah (staff table has NO `status` column!)
        Staff::create([
            'name' => 'Maya Stylist',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => true,
            'start_date' => now()->subMonths(3)->toDateString(),
        ]);

        Staff::create([
            'name' => 'Nadia Colorist',
            'branch' => 'wakrah',
            'is_remote' => false,
            'bookable' => true,
            'start_date' => now()->subMonths(2)->toDateString(),
        ]);

        // Seed 1 open branch complaint in Old Airport (resolved_at = null, is_staff_mistake = null)
        $complaint = StaffComplaint::create([
            'complaint_date' => now()->toDateString(),
            'complaint_time' => '14:30',
            'branch' => 'old_airport',
            'customer_name' => 'Hessa Al-Thani',
            'customer_phone' => '+97450001122',
            'category' => 'Service Quality',
            'description' => 'Keratin treatment felt overly dry after wash.',
            'what_happened' => 'Keratin treatment felt overly dry after wash.',
            'corrective_action' => null,
            'manager_feedback' => null,
            'is_staff_mistake' => null,
            'resolved_at' => null,
            'created_by' => $this->afnan->id,
        ]);

        // Record every executed SQL query during the turn to guarantee ZERO references to non-existent `staff.status`
        $executedSql = [];
        DB::listen(function ($query) use (&$executedSql): void {
            $executedSql[] = (string) $query->sql;
        });

        $thread = EaChatThread::create([
            'user_id' => $this->afnan->id,
            'title' => 'New Chat',
        ]);
        $msgUrl = route('command-center.threads.messages.store', ['thread' => $thread->id]);

        $phase = 'normal';
        $callCount = 0;
        $capturedToolResult = null;
        $errorTurnCalls = 0;
        $capturedErrorToolResult = null;

        Http::fake(function (HttpClientRequest $req) use (&$phase, &$callCount, &$capturedToolResult, &$errorTurnCalls, &$capturedErrorToolResult) {
            $body = $req->data();

            if ($phase === 'normal') {
                $callCount++;
                // Hop 0: Gemini explicitly invokes `read_branch_complaints_and_evals`
                if ($callCount === 1) {
                    return Http::response([
                        'candidates' => [[
                            'content' => [
                                'parts' => [[
                                    'functionCall' => [
                                        'name' => 'read_branch_complaints_and_evals',
                                        'args' => ['branch' => 'all'],
                                    ],
                                ]],
                            ],
                        ]],
                    ], 200);
                }

                // Hop 1: Capture the exact live tool payload returned to Gemini
                $contents = (array) ($body['contents'] ?? []);
                $lastTurn = end($contents);
                $capturedToolResult = data_get($lastTurn, 'parts.0.functionResponse.response.result');

                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => 'Old Airport currently has 1 open Service Quality complaint (Hessa Al-Thani, Keratin treatment) awaiting Ahana\'s corrective action, and 0/1 weekly staff evaluations submitted.',
                            ]],
                        ],
                    ]],
                ], 200);
            }

            $errorTurnCalls++;
            if ($errorTurnCalls === 1) {
                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'functionCall' => [
                                    'name' => 'read_branch_complaints_and_evals',
                                    'args' => ['branch' => 'all'],
                                ],
                            ]],
                        ],
                    ]],
                ], 200);
            }

            $contents = (array) ($body['contents'] ?? []);
            $lastTurn = end($contents);
            $capturedErrorToolResult = data_get($lastTurn, 'parts.0.functionResponse.response.result');

            return Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => 'I could not pull the live branch complaints table due to a temporary query error; please check Staff Management -> Complaints directly.',
                        ]],
                    ],
                ]],
            ], 200);
        });

        $resp = $this->actingAs($this->afnan)->postJson($msgUrl, [
            'prompt' => 'Give me a live breakdown of all open branch complaints and weekly staff evaluations.',
        ]);

        $resp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', true)
            ->assertJsonPath('failed', false);

        $this->assertContains('read_branch_complaints_and_evals', (array) $resp->json('tools_used'));
        $this->assertStringContainsString('Hessa Al-Thani', (string) $resp->json('reply'));

        // Verify live tool payload accurately read BOTH open complaint and real evaluatable branch staff count
        $this->assertIsArray($capturedToolResult);
        $this->assertTrue((bool) ($capturedToolResult['ok'] ?? false));
        $this->assertSame(1, (int) data_get($capturedToolResult, 'branches.old_airport.complaints.open_count'));
        $this->assertSame(
            $complaint->reference_number,
            (string) data_get($capturedToolResult, 'branches.old_airport.complaints.open_tickets.0.reference')
        );
        $this->assertSame(1, (int) data_get($capturedToolResult, 'branches.old_airport.weekly_staff_evaluations.expected_staff_count'));
        $this->assertSame(1, (int) data_get($capturedToolResult, 'branches.wakrah.weekly_staff_evaluations.expected_staff_count'));

        // Verify ZERO SQL queries referenced non-existent `staff.status`
        $staffStatusQueries = array_values(array_filter($executedSql, static function (string $sql): bool {
            return preg_match('/from\s+["`]?staff["`]?\b/i', $sql) === 1
                && preg_match('/["`]?status["`]?\s*(?:=|is\s+null|in\s*\()/i', $sql) === 1;
        }));
        $this->assertSame([], $staffStatusQueries, 'Found SQL query referencing non-existent staff.status column: ' . implode(' | ', $staffStatusQueries));

        // Verify try/catch tool hardening: unexpected DB/runtime exception inside a tool returns a structured error
        // payload to Gemini instead of crashing Assistant Chat or Live Voice.
        $failingReader = new class extends EaLiveCrmReadService
        {
            public function readBranchComplaintsAndEvals(string $branch = 'all', ?Carbon $nowQatar = null): array
            {
                throw new \RuntimeException('Simulated production SQL failure in complaints reader');
            }

            public function readSocialLeads(string $period = 'month', ?string $staffName = null, ?string $platform = null, ?Carbon $nowQatar = null): array
            {
                throw new \RuntimeException('Simulated production SQL failure in social leads reader');
            }
        };
        $this->app->instance(EaLiveCrmReadService::class, $failingReader);

        $ccError = app(LaleenCommandCenterService::class)->executeTool('read_branch_complaints_and_evals', ['branch' => 'all']);
        $this->assertFalse((bool) ($ccError['ok'] ?? true));
        $this->assertTrue((bool) ($ccError['error'] ?? false));
        $this->assertSame('read_branch_complaints_and_evals', $ccError['tool'] ?? null);
        $this->assertSame('RuntimeException', $ccError['exception'] ?? null);

        $voiceError = app(GeminiLiveVoiceService::class)->executeTool('read_social_leads', ['period' => 'month']);
        $this->assertFalse((bool) ($voiceError['ok'] ?? true));
        $this->assertTrue((bool) ($voiceError['error'] ?? false));
        $this->assertSame('read_social_leads', $voiceError['tool'] ?? null);
        $this->assertSame('RuntimeException', $voiceError['exception'] ?? null);

        // And a full Assistant Chat turn still completes cleanly when preloaded + called tools throw
        $phase = 'failing_tool';
        $gracefulResp = $this->actingAs($this->afnan)->postJson($msgUrl, [
            'prompt' => 'Check branch complaints again.',
        ]);

        $gracefulResp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('ai_live', true)
            ->assertJsonPath('failed', false);
        $this->assertFalse((bool) ($capturedErrorToolResult['ok'] ?? true));
        $this->assertTrue((bool) ($capturedErrorToolResult['error'] ?? false));
    }

    public function test_owner_admin_is_valid_ea_management_inbox_recipient_with_and_without_deadline_and_renders_in_oversight(): void
    {
        $this->actingAs($this->afnan);

        /** @var \App\Services\Ea\EaChainOfCommandResolver $chain */
        $chain = app(\App\Services\Ea\EaChainOfCommandResolver::class);
        /** @var LaleenCommandCenterService $cc */
        $cc = app(LaleenCommandCenterService::class);
        /** @var GeminiLiveVoiceService $voice */
        $voice = app(GeminiLiveVoiceService::class);

        // 1. Autonomous / staff-level Chain of Command guardrail remains intact (Owners are NOT subordinate direct reports)
        $this->assertFalse($chain->isDirectReport($this->afnan));
        $blockedByDefault = $chain->resolveRecipientForTarget('Afnan Akbar');
        $this->assertFalse((bool) ($blockedByDefault['ok'] ?? true));

        // 2. Tool schema explicitly informs Laleen EA that Owner/Admin (Afnan Akbar) is a valid recipient
        $decls = collect($cc->geminiFunctionDeclarations())->keyBy('name');
        $createDecl = $decls->get('create_ea_management_thread');
        $this->assertIsArray($createDecl);
        $this->assertStringContainsString('Afnan Akbar', (string) ($createDecl['description'] ?? ''));
        $this->assertStringContainsString('Afnan Akbar', (string) data_get($createDecl, 'parameters.properties.staff_name.description', ''));

        // 3. Owner-authorized `create_ea_management_thread` WITH a deadline succeeds for Afnan Akbar (even referencing cross-company topics)
        $withDeadline = $cc->executeTool('create_ea_management_thread', [
            'staff_name' => 'Afnan Akbar',
            'title' => 'Approve January Meta Ads Budget & Trade License Review',
            'directive' => 'Review Q1 Meta Ads budget allocation and sign off on Al Wakrah Trade License renewal fee.',
            'deadline' => 'Tomorrow, 11:00 AM AST',
            'category' => 'ops_task',
            'priority' => 'high',
        ]);

        $this->assertTrue((bool) ($withDeadline['ok'] ?? false), 'Expected Owner thread WITH deadline to succeed: ' . json_encode($withDeadline));
        $this->assertTrue((bool) data_get($withDeadline, 'thread.is_owner_recipient'));
        $this->assertSame($this->afnan->id, (int) data_get($withDeadline, 'thread.staff_user_id'));
        $this->assertNotNull(data_get($withDeadline, 'thread.due_at'));

        $ownerThreadWithDeadline = \App\Models\EaManagementThread::findOrFail((int) $withDeadline['thread_id']);
        $this->assertSame($this->afnan->id, (int) $ownerThreadWithDeadline->staff_user_id);
        $this->assertNotNull($ownerThreadWithDeadline->due_at);
        $this->assertFalse((bool) $ownerThreadWithDeadline->is_test);

        // 4. Owner-authorized `create_ea_management_thread` WITHOUT a deadline (`no_deadline: true` + "Owner" alias) succeeds with due_at = null
        $withoutDeadline = $cc->executeTool('create_ea_management_thread', [
            'staff_name' => 'Owner',
            'title' => 'Record Founder Keratin Reel Hook',
            'directive' => 'Shoot 15-second founder intro hook for January Keratin campaign.',
            'no_deadline' => true,
        ]);

        $this->assertTrue((bool) ($withoutDeadline['ok'] ?? false), 'Expected Owner thread WITHOUT deadline to succeed: ' . json_encode($withoutDeadline));
        $this->assertSame($this->afnan->id, (int) data_get($withoutDeadline, 'thread.staff_user_id'));
        $this->assertNull(data_get($withoutDeadline, 'thread.due_at'));
        $this->assertSame('No deadline set', data_get($withoutDeadline, 'thread.due_label'));

        $ownerThreadNoDeadline = \App\Models\EaManagementThread::findOrFail((int) $withoutDeadline['thread_id']);
        $this->assertNull($ownerThreadNoDeadline->due_at);

        // 5. Live Voice tool also supports Owner/Admin recipients with optional deadline
        $voiceOwnerThread = $voice->executeTool('create_ea_management_thread', [
            'staff_name' => 'me',
            'title' => 'Review Q1 Salon Pricing Deck',
            'directive' => 'Finalize updated Q1 combo pricing tiers before Sunday briefing.',
            'no_deadline' => true,
            'confirmed_by_owner' => true,
        ], null, $this->afnan);

        $this->assertTrue((bool) ($voiceOwnerThread['ok'] ?? false), 'Expected Live Voice Owner thread to succeed: ' . json_encode($voiceOwnerThread));
        $this->assertSame($this->afnan->id, (int) data_get($voiceOwnerThread, 'thread.staff_user_id'));
        $this->assertNull(data_get($voiceOwnerThread, 'thread.due_at'));

        // 6. Deterministic confirmation history resolver also recognizes Owner ("Afnan Akbar") drafts
        $pendingOwnerDraft = $cc->extractPendingEaInboxDraftFromHistory([
            ['role' => 'user', 'content' => 'Remind me to review the Al Wakrah lease addendum, no deadline yet.'],
            ['role' => 'assistant', 'content' => "Draft reminder for **Afnan Akbar**:\n- **Title:** Review Al Wakrah Lease Addendum\n- **Deadline:** None\n> Review the updated Al Wakrah lease addendum before signing.\n\nShall I log this in **Afnan Akbar**'s EA Management Inbox now?"],
        ]);
        $this->assertNotNull($pendingOwnerDraft);
        $this->assertSame('Afnan Akbar', $pendingOwnerDraft['staff_name']);
        $this->assertTrue($pendingOwnerDraft['no_deadline']);

        // 7. Team Oversight renders Owner threads cleanly under "Owner (Afnan Akbar)" across All & Action Required filters
        //    and preserves deep links (?tab=oversight&thread={id}) while shipping right-pane collapse sync hooks
        $this->actingAs($this->afnan)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'live', 'thread' => $ownerThreadNoDeadline->id]))
            ->assertOk()
            ->assertSee('Owner (Afnan Akbar)')
            ->assertSee('Executive')
            ->assertSee('Approve January Meta Ads Budget &amp; Trade License Review', false)
            ->assertSee('Record Founder Keratin Reel Hook')
            ->assertSee('Review Q1 Salon Pricing Deck')
            ->assertSee('data-active-thread-id="' . $ownerThreadNoDeadline->id . '"', false)
            ->assertSee('id="ovLiveDetailPane" aria-label="Active team thread" aria-hidden="false"', false)
            ->assertSee('collapseLiveDetailPane', false)
            ->assertSee('syncDetailWithGroupCollapseState', false)
            ->assertSee('.ov-split.is-detail-collapsed .ov-detail', false)
            ->assertSee('Mark Resolved')
            ->assertSee('Reply as Owner');

        // Empty filter bucket (Resolved before resolving anything) renders detail pane collapsed cleanly
        $this->actingAs($this->afnan)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'live', 'status' => 'resolved']))
            ->assertOk()
            ->assertSee('is-detail-collapsed', false)
            ->assertSee('id="ovLiveDetailPane" aria-label="Active team thread" aria-hidden="true"', false);

        $this->actingAs($this->afnan)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'live', 'status' => 'action_required']))
            ->assertOk()
            ->assertSee('Owner (Afnan Akbar)')
            ->assertSee('Record Founder Keratin Reel Hook');

        // 8. Owner's personal `/ea-management` inbox also renders his assigned threads
        $this->actingAs($this->afnan)
            ->get(route('ea-management.index'))
            ->assertOk()
            ->assertSee('Record Founder Keratin Reel Hook');

        // 9. Replying & marking resolved work seamlessly on Owner threads
        $this->actingAs($this->afnan)
            ->postJson(route('ai-ea.oversight.owner-reply', $ownerThreadNoDeadline), [
                'body' => 'Recorded the draft hook today — editing tonight.',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($this->afnan)
            ->postJson(route('ai-ea.oversight.resolve', $ownerThreadNoDeadline))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('thread.status', 'resolved');

        $ownerThreadNoDeadline->refresh();
        $this->assertSame(\App\Models\EaManagementThread::STATUS_RESOLVED, $ownerThreadNoDeadline->status);

        $this->actingAs($this->afnan)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'live', 'status' => 'resolved']))
            ->assertOk()
            ->assertSee('Owner (Afnan Akbar)')
            ->assertSee('Record Founder Keratin Reel Hook');
    }
}
