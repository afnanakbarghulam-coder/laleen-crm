<?php

namespace Tests\Feature;

use App\Models\EaChatMessage;
use App\Models\EaChatThread;
use App\Models\EaExecutiveMemory;
use App\Models\User;
use App\Services\Ea\EaChatThreadService;
use App\Services\LaleenCommandCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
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
            'mode' => 'fast',
        ]);
        $this->assertDatabaseHas('ea_chat_messages', [
            'thread_id' => $threadId,
            'role' => 'assistant',
            'mode' => 'fast',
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
}
