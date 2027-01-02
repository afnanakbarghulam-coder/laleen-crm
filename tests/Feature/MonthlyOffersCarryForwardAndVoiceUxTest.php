<?php

namespace Tests\Feature;

use App\Models\AiEaVoiceSession;
use App\Models\Combo;
use App\Models\EaChatMessage;
use App\Models\EaChatThread;
use App\Models\MonthlyOffer;
use App\Models\Service;
use App\Models\ServiceFreebiePackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MonthlyOffersCarryForwardAndVoiceUxTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan.cf@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->agent = User::factory()->create([
            'name' => 'Zoya Agent',
            'email' => 'zoya.cf@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);
    }

    public function test_carry_forward_clones_offers_with_exact_month_dates_relations_title_replacement_and_duplicate_guard(): void
    {
        Storage::fake('public');
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 14, 0, 0, 'Asia/Qatar'));

        $svc1 = Service::create(['name' => 'Brazilian Protein Treatment', 'price' => 450, 'duration' => 90]);
        $svc2 = Service::create(['name' => 'Luxury Blowout', 'price' => 120, 'duration' => 45]);

        $combo = Combo::create([
            'name' => 'Glass Hair Duo',
            'price' => 399,
            'is_active' => true,
        ]);
        $combo->services()->sync([$svc1->id, $svc2->id]);

        $freebiePkg = ServiceFreebiePackage::create([
            'name' => 'HydraFacial + Free Eyebrow',
            'anchor_service_id' => $svc1->id,
            'price' => 230,
            'free_choices_count' => 1,
            'is_active' => true,
        ]);
        $freebiePkg->eligibleServices()->sync([$svc2->id]);

        Storage::disk('public')->put('monthly-offers/graphics/dec-hero.png', 'fake-image-bytes');

        $decOffer1 = MonthlyOffer::create([
            'title' => 'December Glass Hair Combo',
            'offer_type' => MonthlyOffer::TYPE_COMBO,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'combo_id' => $combo->id,
            'promo_price_qar' => 399,
            'price_label' => '399 QAR',
            'branch_scope' => 'old_airport',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'channels' => [MonthlyOffer::CHANNEL_PAID_ADS, MonthlyOffer::CHANNEL_ORGANIC],
            'channel_strategy' => MonthlyOffer::CHANNEL_OPTIONAL_BOOST,
            'terms_and_conditions' => "Valid Sun-Thu.\nAdvance booking required.",
            'staff_notes' => 'Confirm hair length before starting.',
            'service_items' => [
                ['name' => 'Scalp Detox', 'detail' => '15 min', 'is_free' => true],
            ],
            'dream_outcome' => 'Mirror shine for 12 weeks.',
            'whatsapp_script' => 'Book your glass hair session today!',
            'graphic_post_path' => 'monthly-offers/graphics/dec-hero.png',
            'flyer_status' => MonthlyOffer::FLYER_READY,
            'workflow_status' => MonthlyOffer::WORKFLOW_LIVE,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $decOffer1->services()->sync([$svc1->id, $svc2->id]);
        $decOffer1->combos()->sync([$combo->id => ['sort_order' => 0]]);

        $decOffer2 = MonthlyOffer::create([
            'title' => 'Dec 2026 HydraFacial + Freebie',
            'offer_type' => MonthlyOffer::TYPE_SERVICE_FREEBIE,
            'category' => MonthlyOffer::CATEGORY_SKIN,
            'service_freebie_id' => $freebiePkg->id,
            'promo_price_qar' => 230,
            'branch_scope' => 'al_wakrah',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'channels' => [MonthlyOffer::CHANNEL_ORGANIC],
            'channel_strategy' => MonthlyOffer::CHANNEL_ORGANIC_UPSELL,
            'terms_and_conditions' => 'Al Wakrah branch only.',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $decOffer2->serviceFreebiePackages()->sync([$freebiePkg->id => ['sort_order' => 0]]);

        // 1. Non-editor is blocked (403)
        $this->actingAs($this->agent)
            ->postJson(route('api.offers.carry-forward'), [
                'source_month' => '2026-12',
                'target_month' => '2027-01',
            ])
            ->assertForbidden();

        // 2. Same source & target month rejected (422)
        $this->actingAs($this->admin)
            ->postJson(route('api.offers.carry-forward'), [
                'source_month' => '2026-12',
                'target_month' => '2026-12',
            ])
            ->assertStatus(422);

        // 3. Bulk carry-forward (omitting offer_ids clones all offers from source_month)
        $resp = $this->actingAs($this->admin)
            ->postJson(route('api.offers.carry-forward'), [
                'source_month' => '2026-12',
                'target_month' => '2027-01',
                'replace_month_in_title' => true,
                'status' => 'active',
            ]);

        $resp->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('created_count', 2)
            ->assertJsonPath('skipped_count', 0)
            ->assertJsonPath('target_tab', 'active')
            ->assertJsonCount(2, 'created_offers');

        // Verify cloned Offer 1 (exact Jan dates, title month replaced, all fields + relations + isolated asset)
        $janOffer1 = MonthlyOffer::with(['services', 'combos'])
            ->where('title', 'January Glass Hair Combo')
            ->firstOrFail();

        $this->assertNotSame($decOffer1->id, $janOffer1->id);
        $this->assertSame('2027-01-01', $janOffer1->valid_from->toDateString());
        $this->assertSame('2027-01-31', $janOffer1->valid_until->toDateString());
        $this->assertTrue($janOffer1->is_active);
        $this->assertSame('old_airport', $janOffer1->branch_scope);
        $this->assertSame('hair', $janOffer1->category);
        $this->assertSame(399.0, (float) $janOffer1->promo_price_qar);
        $this->assertSame('Mirror shine for 12 weeks.', $janOffer1->dream_outcome);
        $this->assertSame('Book your glass hair session today!', $janOffer1->whatsapp_script);
        $this->assertCount(2, $janOffer1->services);
        $this->assertCount(1, $janOffer1->combos);
        $this->assertSame($combo->id, $janOffer1->combos->first()->id);
        $this->assertNotSame($decOffer1->graphic_post_path, $janOffer1->graphic_post_path);
        Storage::disk('public')->assertExists($janOffer1->graphic_post_path);

        // Verify cloned Offer 2 (abbreviated month + year rollover replaced + linked freebie packages cloned)
        $janOffer2 = MonthlyOffer::with('serviceFreebiePackages')
            ->where('title', 'Jan 2027 HydraFacial + Freebie')
            ->firstOrFail();
        $this->assertSame('2027-01-01', $janOffer2->valid_from->toDateString());
        $this->assertSame('2027-01-31', $janOffer2->valid_until->toDateString());
        $this->assertSame('al_wakrah', $janOffer2->branch_scope);
        $this->assertCount(1, $janOffer2->serviceFreebiePackages);

        // Verify historical December offers were NEVER mutated
        $decOffer1->refresh();
        $decOffer2->refresh();
        $this->assertSame('December Glass Hair Combo', $decOffer1->title);
        $this->assertSame('2026-12-01', $decOffer1->valid_from->toDateString());
        $this->assertSame('2026-12-31', $decOffer1->valid_until->toDateString());
        $this->assertSame('Dec 2026 HydraFacial + Freebie', $decOffer2->title);

        // 4. Duplicate Guard: re-running same carry-forward skips both existing offers
        $dupResp = $this->actingAs($this->admin)
            ->postJson(route('offers.carry-forward'), [
                'source_month' => '2026-12',
                'target_month' => '2027-01',
                'replace_month_in_title' => true,
                'status' => 'active',
            ]);

        $dupResp->assertOk()
            ->assertJsonPath('created_count', 0)
            ->assertJsonPath('skipped_count', 2)
            ->assertJsonCount(0, 'created_offers');
        $this->assertSame(4, MonthlyOffer::count());

        // 5. Selective offer_ids + replace_month_in_title=false + draft status into Feb 2027 (28 days)
        $febResp = $this->actingAs($this->admin)
            ->postJson(route('offers.carry-forward'), [
                'source_month' => '2026-12',
                'target_month' => '2027-02',
                'offer_ids' => [$decOffer1->id],
                'replace_month_in_title' => false,
                'status' => 'draft',
            ]);

        $febResp->assertOk()
            ->assertJsonPath('created_count', 1)
            ->assertJsonPath('skipped_count', 0)
            ->assertJsonPath('target_tab', 'all');

        $febOffer = MonthlyOffer::whereDate('valid_from', '2027-02-01')->firstOrFail();
        $this->assertSame('December Glass Hair Combo', $febOffer->title);
        $this->assertSame('2027-02-28', $febOffer->valid_until->toDateString());
        $this->assertFalse($febOffer->is_active);

        // Deleting cloned offer leaves historical December graphic untouched
        $febOffer->delete();
        Storage::disk('public')->assertExists('monthly-offers/graphics/dec-hero.png');

        Carbon::setTestNow();
    }

    public function test_offers_tab_renders_carry_forward_buttons_modal_and_empty_state_action(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 14, 0, 0, 'Asia/Qatar'));

        MonthlyOffer::create([
            'title' => 'December Glow Package',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_SKIN,
            'promo_price_qar' => 299,
            'branch_scope' => 'all',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'terms_and_conditions' => 'Valid at Old Airport and Al Wakrah.',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $resp = $this->actingAs($this->admin)->get(route('services.index', ['tab' => 'offers']));
        $resp->assertOk()
            ->assertSee('Carry Forward Offers')
            ->assertSee('id="carryForwardOffersBtn"', false)
            ->assertSee('id="moEmptyCarryForwardBtn"', false)
            ->assertSee('id="carryForwardOffersModal"', false)
            ->assertSee('value="2026-12"', false)
            ->assertSee('value="2027-01"', false);

        Carbon::setTestNow();
    }

    public function test_live_voice_renders_inline_assistant_chat_larger_desktop_orb_and_collapsible_voice_sessions(): void
    {
        $session = AiEaVoiceSession::create([
            'user_id' => $this->admin->id,
            'interaction_id' => 'int_ux_test_01',
            'model' => 'gemini-live-1',
            'voice_name' => 'Nika',
            'status' => AiEaVoiceSession::STATUS_COMPLETED,
            'duration_seconds' => 95,
            'summary' => 'Audited Old Airport bookings and confirmed Laden follow-up.',
            'action_items_json' => [
                ['title' => 'Follow up overdue leads', 'owner' => 'Laden', 'scope' => 'CRM & General', 'deadline' => 'Today 5 PM AST'],
            ],
            'transcript_json' => [
                ['source' => 'user', 'speaker' => 'Owner (Afnan Akbar)', 'text' => 'Check today bookings'],
                ['source' => 'model', 'speaker' => 'Nika (Laleen EA)', 'text' => 'Old Airport has 8 bookings today.'],
            ],
            'started_at' => now()->subMinutes(10),
            'ended_at' => now()->subMinutes(8),
        ]);

        $thread = EaChatThread::create([
            'user_id' => $this->admin->id,
            'title' => 'Morning Cash Check',
            'last_message_at' => now()->subMinutes(2),
        ]);
        EaChatMessage::create([
            'thread_id' => $thread->id,
            'role' => EaChatMessage::ROLE_USER,
            'content' => 'Summarize Old Airport today',
            'mode' => 'fast',
        ]);
        EaChatMessage::create([
            'thread_id' => $thread->id,
            'role' => EaChatMessage::ROLE_ASSISTANT,
            'content' => 'Old Airport collected 2,400 QAR across 8 bookings.',
            'mode' => 'fast',
        ]);

        // Default `/command-center` lands on unified Live Voice (no separate Assistant tab pill)
        $resp = $this->actingAs($this->admin)->get(route('command-center.index'));
        $resp->assertOk()
            ->assertDontSee('tab=chat', false)
            ->assertDontSee('<span>Assistant</span>', false)
            ->assertDontSee('cc-mode-switch', false)
            ->assertDontSee('data-cc-mode', false)
            ->assertDontSee('>Concise<', false)
            // Live Voice UI displays "Laleen EA" everywhere (including legacy saved sessions whose DB voice_name is "Nika")
            ->assertSee('Voice: Laleen EA')
            ->assertSee('Ready to talk with Laleen EA')
            ->assertSee('Tap <strong>Start Call</strong> for a live briefing with Laleen EA — interrupt naturally anytime.', false)
            ->assertSee("Call #{$session->id} &middot; Laleen EA", false)
            ->assertSee('<strong>Laleen EA:</strong>', false)
            ->assertDontSee('Nika')
            // Inline Assistant Chat panel (closed by default on Live Voice landing) + shared persistent thread hydration + vision upload controls
            ->assertSee('data-auto-open-chat="0"', false)
            ->assertSee('id="eaVoiceInlineChatWrap"', false)
            ->assertSee('id="ccChatShell"', false)
            ->assertSee('id="ccHistoryToggleBtn"', false)
            ->assertSee('id="ccNewChatBtn"', false)
            ->assertSee('id="ccAttachImageBtn"', false)
            ->assertSee('Old Airport collected 2,400 QAR across 8 bookings.', false)
            // Section-level collapsible Recent Voice Sessions (default collapsed) + Show Sessions button + individual collapsible cards
            ->assertSee('class="ea-p2-surface lv-sessions-section"', false)
            ->assertSee('id="eaVoiceSessionsSectionHead"', false)
            ->assertSee('id="eaVoiceToggleSessionsSectionBtn"', false)
            ->assertSee('Show Sessions')
            ->assertSee('id="eaVoiceSessionsListWrap"', false)
            ->assertSee('id="eaVoiceToggleAllSessionsBtn"', false)
            ->assertSee('Expand All')
            ->assertSee('data-voice-session-card="' . $session->id . '"', false)
            ->assertSee('aria-expanded="false"', false)
            ->assertSee('id="lvSessionBody-' . $session->id . '"', false)
            ->assertSee('lv-session-actions', false)
            // Larger desktop orb scaling & compact mode when inline chat is open
            ->assertSee('height: 350px;', false)
            ->assertSee('height: 390px;', false)
            ->assertSee('.ea-voice-wrap.is-chat-open', false);

        // Legacy `?tab=chat` and `?tab=assistant` gracefully load unified Live Voice with inline chat auto-opened
        foreach (['chat', 'assistant'] as $legacyTab) {
            $legacyResp = $this->actingAs($this->admin)->get(route('command-center.index', ['tab' => $legacyTab]));
            $legacyResp->assertOk()
                ->assertSee('data-auto-open-chat="1"', false)
                ->assertSee('ea-voice-wrap is-chat-open', false)
                ->assertSee('lv-inline-chat-wrap is-open', false)
                ->assertSee('Hide Chat')
                ->assertSee('id="eaVoiceHeroOrb"', false)
                ->assertSee('id="ccChatShell"', false);
        }
    }
}
