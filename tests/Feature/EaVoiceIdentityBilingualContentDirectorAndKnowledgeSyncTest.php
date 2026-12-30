<?php

namespace Tests\Feature;

use App\Models\AiEaVoiceSession;
use App\Models\User;
use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\GeminiEaService;
use App\Services\LaleenCommandCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EaVoiceIdentityBilingualContentDirectorAndKnowledgeSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $afnan;
    private User $sundus;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.gemini.key', 'test-gemini-key');
        config()->set('services.gemini.api_key', 'test-gemini-key');
        config()->set('services.gemini.live_model', 'gemini-live-1');
        config()->set('services.gemini.live_voice', 'Nika');
        config()->set('services.gemini.live_language', 'en-US');
        config()->set('services.gemini.live_thinking_level', 'low');
        config()->set('services.gemini.live_silence_duration_ms', 900);

        $this->afnan = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan.sync@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->sundus = User::factory()->create([
            'name' => 'Sundus',
            'email' => 'sundus.coowner@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    public function test_live_voice_session_and_chat_dynamically_use_logged_in_admin_identity_and_relaxed_bilingual_vad(): void
    {
        $capturedCreatePayload = null;

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/interactions' => function ($request) use (&$capturedCreatePayload) {
                $capturedCreatePayload = $request->data();

                return Http::response(['id' => 'int_sundus_live_001'], 200);
            },
            'https://generativelanguage.googleapis.com/v1beta/interactions/int_sundus_live_001/auth_tokens' => Http::response([
                'auth_token' => 'auth_tokens/ephemeral_sundus_token',
                'expire_time' => now()->addMinutes(30)->toIso8601String(),
            ], 200),
        ]);

        $resp = $this->actingAs($this->sundus)
            ->postJson(route('ai-ea.voice.session'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('caller_name', 'Sundus')
            ->assertJsonPath('caller_role', 'Co-Owner')
            ->assertJsonPath('caller_speaker_label', 'Co-Owner (Sundus)');

        $this->assertIsArray($capturedCreatePayload);

        // 1. Dynamic caller identity injected into Live Voice system instruction (NO hardcoded "greet Afnan")
        $sysInstruction = (string) ($capturedCreatePayload['system_instruction'] ?? '');
        $this->assertStringContainsString('You are speaking live with Sundus, Co-Owner.', $sysInstruction);
        $this->assertStringContainsString('greet Sundus warmly by name', $sysInstruction);
        $this->assertStringContainsString('If Sundus interrupts you mid-sentence', $sysInstruction);
        $this->assertStringNotContainsString('greet Afnan warmly by name', $sysInstruction);
        $this->assertStringNotContainsString('If Afnan interrupts you mid-sentence', $sysInstruction);

        // 2. Bilingual English + Urdu code-switching directive & transcription hints + relaxed auto VAD
        $this->assertStringContainsString('BILINGUAL ENGLISH <-> URDU CODE-SWITCHING', $sysInstruction);
        $this->assertStringContainsString('LUXURY CONTENT DIRECTOR MODE', $sysInstruction);
        $this->assertSame(
            ['en-US', 'ur-PK'],
            data_get($capturedCreatePayload, 'generation_config.transcription_config.language_codes')
        );
        $this->assertSame('auto', data_get($capturedCreatePayload, 'generation_config.audio_config.vad_mode'));
        $this->assertSame('low', data_get($capturedCreatePayload, 'generation_config.audio_config.start_of_speech_sensitivity'));
        $this->assertSame('low', data_get($capturedCreatePayload, 'generation_config.audio_config.end_of_speech_sensitivity'));
        $this->assertSame(900, data_get($capturedCreatePayload, 'generation_config.audio_config.silence_duration_ms'));

        // 3. Command Center Chat system instruction also adapts dynamically to Sundus vs. Afnan
        $ccService = app(LaleenCommandCenterService::class);
        $sundusChatPrompt = $ccService->buildSystemInstruction([], [], 'fast', null, $this->sundus);
        $afnanChatPrompt = $ccService->buildSystemInstruction([], [], 'fast', null, $this->afnan);

        $this->assertStringContainsString('You are speaking with Sundus, Co-Owner.', $sundusChatPrompt);
        $this->assertStringContainsString('You are speaking with Afnan Akbar, Owner.', $afnanChatPrompt);
    }

    public function test_full_120_turn_bilingual_english_urdu_transcript_saves_without_truncation_attributes_sundus_and_extracts_hr_actions(): void
    {
        $session = AiEaVoiceSession::create([
            'user_id' => $this->sundus->id,
            'interaction_id' => 'int_bilingual_120',
            'model' => 'gemini-live-1',
            'voice_name' => 'Nika',
            'status' => AiEaVoiceSession::STATUS_ACTIVE,
            'transcript_json' => [],
            'tool_calls_json' => [],
            'started_at' => now()->subMinutes(18),
        ]);

        // Build 120 alternating English + Urdu script + Roman Urdu turns
        $turns = [];
        for ($i = 1; $i <= 120; $i++) {
            $isUser = ($i % 2) === 1;
            if ($i === 1) {
                $text = 'Assalam o Alaikum Nika, aaj Old Airport ki stylist resign kar rahi hai. ہمیں فوری نئی اسٹائلسٹ کی بھرتی کرنی ہے۔';
            } elseif ($i === 61) {
                $text = 'Laden ko bolo aaj hi job post kare, CVs shortlist kare aur kal subah tak trial runs schedule kare Old Airport ke liye.';
            } elseif ($i === 120) {
                $text = 'Got it Sundus — confirming Turn 120 final checkpoint: Laden will post the Old Airport stylist job ad and schedule trial runs by Tomorrow, 10:00 AM AST.';
            } elseif ($isUser) {
                $text = "Turn {$i} Sundus bilingual note: bridal glam اور protein hair treatment reel hook ko refine karo.";
            } else {
                $text = "Turn {$i} Nika reply: Tightened the 3-second visual shine hook and WhatsApp booking CTA for Doha bridal clients.";
            }

            $turns[] = [
                'source' => $isUser ? 'user' : 'model',
                'speaker' => $isUser ? 'Co-Owner (Sundus)' : 'Nika (Laleen EA)',
                'text' => $text,
                'ts' => sprintf('12:%02d:00', $i % 60),
            ];
        }

        $capturedSummaryRequest = null;

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/*' => function ($request) use (&$capturedSummaryRequest) {
                $capturedSummaryRequest = $request->data();

                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'summary' => 'Sundus flagged an Old Airport stylist resignation and approved an immediate recruitment workflow plus refined Bridal Glam & Protein reel hooks.',
                                    'decisions' => [
                                        'Sundus approved immediate hiring for an Old Airport stylist replacement.',
                                    ],
                                    'action_items' => [
                                        [
                                            'title' => 'Post stylist job ad, filter CVs, and schedule branch trial runs for Old Airport replacement',
                                            'owner' => 'Laden',
                                            'deadline' => 'Tomorrow, 10:00 AM AST',
                                            'scope' => 'Old Airport',
                                            'priority' => 'urgent',
                                        ],
                                        [
                                            'title' => 'Should we also check Instagram later?',
                                            'owner' => 'Ops Team',
                                            'deadline' => 'TBD',
                                            'scope' => 'CRM & General',
                                            'priority' => 'normal',
                                        ],
                                    ],
                                    'executive_memories' => [],
                                ], JSON_UNESCAPED_UNICODE),
                            ]],
                        ],
                    ]],
                ], 200);
            },
        ]);

        $completeResp = $this->actingAs($this->sundus)
            ->postJson(route('ai-ea.voice.complete', $session), [
                'transcript' => $turns,
                'duration_seconds' => 1080,
                'status' => 'completed',
                'auto_send_dm' => false,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('session.transcript_turns', 120)
            ->assertJsonPath('session.caller_name', 'Sundus')
            ->assertJsonPath('session.caller_speaker_label', 'Co-Owner (Sundus)');

        // 1. Verify ALL 120 turns saved intact in DB with dynamic Co-Owner (Sundus) speaker label (NEVER Owner (Afnan))
        $session->refresh();
        $savedTranscript = $session->transcript_json;
        $this->assertCount(120, $savedTranscript);
        $this->assertSame('Co-Owner (Sundus)', $savedTranscript[0]['speaker']);
        $this->assertStringContainsString('ہمیں فوری نئی اسٹائلسٹ کی بھرتی کرنی ہے۔', $savedTranscript[0]['text']);
        $this->assertStringContainsString('Turn 120 final checkpoint', $savedTranscript[119]['text']);
        $this->assertStringNotContainsString('Owner (Afnan)', json_encode($savedTranscript, JSON_UNESCAPED_UNICODE));

        // 2. Verify summary extraction prompt attributed Sundus AND received Turn #1 through Turn #120 without truncation
        $summarySys = (string) data_get($capturedSummaryRequest, 'system_instruction.parts.0.text', '');
        $summaryUser = (string) data_get($capturedSummaryRequest, 'contents.0.parts.0.text', '');
        $this->assertStringContainsString('Sundus (Co-Owner)', $summarySys);
        $this->assertStringContainsString('Attribute all executive decisions, approvals, and directives made by this caller to Sundus', $summarySys);
        $this->assertStringContainsString('Turn 120 final checkpoint', $summaryUser);
        $this->assertStringContainsString('ہمیں فوری نئی اسٹائلسٹ کی بھرتی کرنی ہے۔', $summaryUser);

        // 3. Stricter Action Item extraction kept Laden's recruitment/trial commitment and rejected the interrogative Ops Team fluff
        $actions = $session->action_items_json;
        $this->assertCount(1, $actions);
        $this->assertSame('Laden', $actions[0]['owner']);
        $this->assertSame('Old Airport', $actions[0]['scope']);
        $this->assertSame('Tomorrow, 10:00 AM AST', $actions[0]['deadline']);
        $this->assertStringContainsString('trial runs', $actions[0]['title']);

        // 4. Voice UI renders Executive Summary + Action Item + expandable "View Full Transcript (120 turns)" with zero truncation
        $voicePage = $this->actingAs($this->sundus)
            ->get(route('command-center.index', ['tab' => 'voice']))
            ->assertOk();

        $voicePage->assertSee('data-caller-speaker="Co-Owner (Sundus)"', false)
            ->assertSee('View Full Transcript (120 turns)')
            ->assertSee('Co-Owner (Sundus):')
            ->assertSee('ہمیں فوری نئی اسٹائلسٹ کی بھرتی کرنی ہے۔')
            ->assertSee('Turn 120 final checkpoint')
            ->assertSee('Due Tomorrow, 10:00 AM AST')
            ->assertDontSee('Owner (Afnan)');
    }

    public function test_crm_operational_bible_and_ea_prompts_have_full_knowledge_sync_and_zero_stale_references(): void
    {
        $bible = app(CrmOperationalBible::class);
        $telemetry = app(EaRosterAndKpiTelemetryService::class);
        $voiceSvc = app(GeminiLiveVoiceService::class);

        $this->assertSame('2026.12-v11', CrmOperationalBible::VERSION);

        $execPrompt = $bible->forExecutivePrompt();
        $voicePrompt = $bible->forVoicePrompt();
        $meetPrompt = $bible->meetStreamSystemPrompt();
        $routinePrompt = $bible->forRoutineClassificationPrompt();
        $kpiPrompt = $telemetry->compactKpiStructurePromptBlock();
        $fullVoiceInstruction = $voiceSvc->buildVoiceSystemInstruction([
            'meta' => ['date_label' => '30 Dec 2026', 'time_label' => '12:00 AST'],
        ], $this->sundus);

        foreach ([$execPrompt, $voicePrompt, $meetPrompt, $routinePrompt, $kpiPrompt, $fullVoiceInstruction] as $prompt) {
            $lower = strtolower($prompt);
            // Zero stale references to retired Influencer Outreach / Collaborations or Laden's retired Complaints KPI
            $this->assertStringNotContainsString('influencer', $lower);
            $this->assertStringNotContainsString('company-wide complaints', $lower);
            $this->assertStringNotContainsString("laden's complaints kpi", $lower);
        }

        // Luxury Content Director Mode (Hormozi mechanics + Luxury Salon guardrail + Mode Discipline)
        foreach ([$execPrompt, $voicePrompt, $fullVoiceInstruction] as $prompt) {
            $this->assertStringContainsString('LUXURY CONTENT DIRECTOR MODE', $prompt);
            $this->assertStringContainsString('Hook -> Retain -> Reward', $prompt);
            $this->assertStringContainsString('Proof Over Promise', $prompt);
            $this->assertStringContainsString('Value Equation', $prompt);
            $this->assertStringContainsString('Bridal Glam', $prompt);
            $this->assertStringContainsString('Protein Hair Treatment', $prompt);
            $this->assertStringContainsString('Highlights', $prompt);
            $this->assertStringContainsString('bro-marketing', $prompt);
            $this->assertStringContainsString('apart from the CRM', $prompt);
            $this->assertStringContainsString('WhatsApp booking CTA', $prompt);
        }

        // Hierarchy (Co-Owners Afnan Akbar & Sundus -> Laleen EA -> 6 Departments)
        foreach ([$execPrompt, $voicePrompt, $meetPrompt, $routinePrompt] as $prompt) {
            $this->assertStringContainsString('Afnan Akbar & Sundus', $prompt);
            $this->assertStringContainsString('Laleen EA', $prompt);
            $this->assertStringContainsString('Old Airport', $prompt);
            $this->assertStringContainsString('Al Wakrah', $prompt);
            $this->assertStringContainsString('Sales & CS', $prompt);
            $this->assertStringContainsString('Paid Ads', $prompt);
            $this->assertStringContainsString('Social Media', $prompt);
            $this->assertStringContainsString('Legal', $prompt);
        }

        // Minal 2-Pillar Scorecard, Laden 7 Non-KPI duties, Ahana/Rhea Non-KPI duties, Areeba/Zoya Non-KPI duties, & 4 Module Upgrades
        $this->assertStringContainsString('Minal Abid Hussain', $execPrompt);
        $this->assertStringContainsString('2-Pillar 100-Point Scorecard', $execPrompt);
        $this->assertStringContainsString('Qualified Inbound Queries', $execPrompt);
        $this->assertStringContainsString('DM & Comment Management SLA', $execPrompt);

        $this->assertStringContainsString('Offer Readiness', $execPrompt);
        $this->assertStringContainsString('Google Reviews', $execPrompt);
        $this->assertStringContainsString('Backup Chat Coverage', $execPrompt);
        $this->assertStringContainsString('Weekend CRM Coverage (Fri–Sat)', $execPrompt);
        $this->assertStringContainsString('Hiring & Recruitment', $execPrompt);
        $this->assertStringContainsString('Marketing Coordination', $execPrompt);
        $this->assertStringContainsString('Customer Complaints Logging', $execPrompt);
        $this->assertStringContainsString('What Happened', $execPrompt);

        $this->assertStringContainsString('Customer Complaints Resolution', $execPrompt);
        $this->assertStringContainsString('Corrective Action to Be Taken', $execPrompt);
        $this->assertStringContainsString("Manager's Feedback", $execPrompt);
        $this->assertStringContainsString('Salon Staff Scheduling & Leave Management', $execPrompt);
        $this->assertStringContainsString('branch salon staff only', $execPrompt);

        $this->assertStringContainsString('Areeba', $execPrompt);
        $this->assertStringContainsString('Zoya', $execPrompt);

        // Updated CRM Modules Awareness
        $this->assertStringContainsString('Scheduled Shifts', $execPrompt);
        $this->assertStringContainsString('`All`, `Instagram`, `TikTok`, `Facebook`, and `Booked`', $execPrompt);
        $this->assertStringContainsString('Booking Analytics', $execPrompt);
        $this->assertStringContainsString('Individual Services, Combo Offers, and Services + Freebies', $execPrompt);
        $this->assertStringContainsString('Freebies Included', $execPrompt);
        $this->assertStringContainsString('Edit Incident Details', $execPrompt);
    }
}
