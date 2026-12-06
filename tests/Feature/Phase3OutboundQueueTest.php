<?php

namespace Tests\Feature;

use App\Http\Controllers\CustomerController;
use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\ClientPackage;
use App\Models\Combo;
use App\Models\Customer;
use App\Models\CustomerOutreachLog;
use App\Models\Lead;
use App\Models\Sale;
use App\Models\Service;
use App\Models\User;
use App\Services\LaleenCommandCenterService;
use App\Services\OutboundSuppressionService;
use App\Support\ClientMaintenancePlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase3OutboundQueueTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $agent;
    private Service $refillService;
    private Service $excludedService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Director',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->agent = User::factory()->create([
            'name' => 'Laden Agent',
            'role' => 'agent',
            'is_active' => true,
            'permissions' => ['clients' => 'edit', 'leads' => 'edit'],
        ]);

        $this->refillService = Service::create([
            'name' => 'Gel Polish Manicure',
            'price' => 160,
            'duration' => 60,
            'rebooking_interval_days' => 21,
            'exclude_from_beauty_planner' => false,
        ]);

        $this->excludedService = Service::create([
            'name' => 'Party Blowout',
            'price' => 180,
            'duration' => 45,
            'rebooking_interval_days' => null,
            'exclude_from_beauty_planner' => true,
        ]);
    }

    private function seedCompletedVisit(Customer $customer, Service $service, int $daysAgo, string $branch = 'old_airport', ?float $price = null): Appointment
    {
        $visitAt = now()->subDays($daysAgo)->setTime(13, 0);
        $amount = $price ?? (float) $service->price;
        $appt = Appointment::create([
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'phone' => $customer->phone,
            'service_name' => $service->name,
            'appointment_datetime' => $visitAt,
            'booking_date' => $visitAt->toDateString(),
            'start_time' => '13:00:00',
            'status' => 'completed',
            'branch' => $branch,
            'price' => $amount,
        ]);

        AppointmentService::create([
            'appointment_id' => $appt->id,
            'service_id' => $service->id,
            'name' => $service->name,
            'price' => $amount,
            'original_price' => $amount,
            'duration' => $service->duration,
            'start_time' => $visitAt,
        ]);

        return $appt;
    }

    public function test_universal_suppression_shield_excludes_all_six_blocked_cohorts_across_every_queue_and_csv(): void
    {
        // Control eligible client (must appear in due_for_refill AND CSV)
        $cleanRefill = Customer::create(['name' => 'Clean Eligible', 'phone' => '+97455100001', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($cleanRefill, $this->refillService, 30);

        // Shield 1: Active future appointment
        $bookedFuture = Customer::create(['name' => 'Future Booked', 'phone' => '+97455100002', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($bookedFuture, $this->refillService, 30);
        Appointment::create([
            'customer_id' => $bookedFuture->id,
            'customer_name' => $bookedFuture->name,
            'phone' => $bookedFuture->phone,
            'service_name' => 'Haircut',
            'appointment_datetime' => now()->addDays(2)->setTime(14, 0),
            'booking_date' => now()->addDays(2)->toDateString(),
            'start_time' => '14:00:00',
            'status' => 'confirmed',
            'branch' => 'old_airport',
        ]);

        // Shield 2: Active open Paid Ad Lead (matched ONLY by unformatted phone cohort, branch IS NULL, status NOT IN booked/lost)
        $openAdClient = Customer::create(['name' => 'Open Ad Lead', 'phone' => '+97455100003', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($openAdClient, $this->refillService, 30);
        AdLeadEntry::create([
            'date' => today(),
            'customer_name' => 'Open Ad Lead',
            'phone' => '55100003', // local 8-digit cohort!
            'category' => 'Hair Color',
            'status' => 'pending',
            'branch' => null,
        ]);

        // Shield 3: Active open Lead (cancel, no_show, organic_instagram — matched by phone cohort)
        $openCancelClient = Customer::create(['name' => 'Open Cancel Lead', 'phone' => '+97455100004', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($openCancelClient, $this->refillService, 30);
        Lead::create([
            'phone' => '55100004',
            'category' => 'cancel',
            'categories' => ['cancel'],
            'needful_done' => null,
        ]);

        $openOrganicClient = Customer::create(['name' => 'Open Organic Lead', 'phone' => '+97455100005', 'branch' => 'old_airport']);
        Lead::create([
            'phone' => '+97455100005',
            'customer_id' => $openOrganicClient->id,
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'source' => 'organic_instagram',
            'needful_done' => null,
        ]);

        // Shield 4: Permanent DND
        $dndClient = Customer::create([
            'name' => 'Permanent DND',
            'phone' => '+97455100006',
            'branch' => 'old_airport',
            'dnd_at' => now(),
            'dnd_reason' => 'Opted out',
        ]);
        $this->seedCompletedVisit($dndClient, $this->refillService, 30);

        // Shield 5a: Active snooze
        $snoozedClient = Customer::create(['name' => 'Active Snoozed', 'phone' => '+97455100007', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($snoozedClient, $this->refillService, 30);
        CustomerOutreachLog::create([
            'customer_id' => $snoozedClient->id,
            'agent_id' => $this->agent->id,
            'pipeline' => 'beauty_planner',
            'channel' => 'whatsapp',
            'outcome' => 'snoozed',
            'snooze_until' => now()->addDays(10),
        ]);

        // Shield 5b: Recent < 14d sent log
        $recentSentClient = Customer::create(['name' => 'Recent Sent', 'phone' => '+97455100008', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($recentSentClient, $this->refillService, 30);
        CustomerOutreachLog::create([
            'customer_id' => $recentSentClient->id,
            'agent_id' => $this->agent->id,
            'pipeline' => 'beauty_planner',
            'channel' => 'whatsapp',
            'outcome' => 'sent',
        ]);

        // Shield 6: Invalid / missing phone (< 8 digits)
        $badPhoneLegacy = Customer::create(['name' => 'Invalid Phone', 'phone' => '12345', 'branch' => 'old_airport']);

        // Also test a closed Paid Ad (lost) & closed Lead (no) do NOT falsely suppress
        $closedHistoryLegacy = Customer::create(['name' => 'Closed History Eligible', 'phone' => '+97455100009', 'branch' => 'old_airport']);
        AdLeadEntry::create([
            'date' => today(),
            'customer_name' => 'Closed History Eligible',
            'phone' => '+97455100009',
            'category' => 'Facial',
            'status' => 'lost',
            'branch' => null,
        ]);
        Lead::create([
            'phone' => '+97455100009',
            'customer_id' => $closedHistoryLegacy->id,
            'category' => 'inquiry',
            'needful_done' => 'no',
        ]);

        $suppression = app(OutboundSuppressionService::class);
        $suppressed = $suppression->suppressedCustomerLookup();

        $this->assertFalse($suppressed->has($cleanRefill->id));
        $this->assertFalse($suppressed->has($closedHistoryLegacy->id));
        foreach ([$bookedFuture, $openAdClient, $openCancelClient, $openOrganicClient, $dndClient, $snoozedClient, $recentSentClient, $badPhoneLegacy] as $blocked) {
            $this->assertTrue($suppressed->has($blocked->id), "Expected {$blocked->name} to be suppressed by OutboundSuppressionService.");
        }

        // Verify computeRetentionSegments, ClientMaintenancePlanner, and LaleenCommandCenterService
        $segments = app(CustomerController::class)->computeRetentionSegments();
        $this->assertSame([$cleanRefill->id], $segments['due_for_refill']);
        $this->assertSame([$closedHistoryLegacy->id], $segments['legacy_database']);
        $this->assertSame([], $segments['silent_clients']);
        $this->assertSame([], $segments['package_renewal']);

        $plannerIds = (new ClientMaintenancePlanner())->dueQueue()->pluck('customer_id')->all();
        $this->assertSame([$cleanRefill->id], $plannerIds);

        $radar = app(LaleenCommandCenterService::class)->read_retention_radar();
        $this->assertSame(1, $radar['due_for_refill_count']);
        $this->assertSame($cleanRefill->id, $radar['due_for_refill_top'][0]['customer_id']);

        // Verify Admin CSV export for due_for_refill contains ONLY Clean Eligible
        $csvRes = $this->actingAs($this->admin)
            ->get(route('customers.export-outreach-csv', ['segment' => 'due_for_refill']))
            ->assertOk();
        $csvContent = $csvRes->streamedContent();
        $this->assertStringContainsString('Clean Eligible', $csvContent);
        foreach (['Future Booked', 'Open Ad Lead', 'Open Cancel Lead', 'Permanent DND', 'Active Snoozed', 'Recent Sent', 'Invalid Phone'] as $excludedName) {
            $this->assertStringNotContainsString($excludedName, $csvContent);
        }
    }

    public function test_silent_clients_captures_single_visit_tiers_sorts_vip_first_and_aliases_bleeding_vips(): void
    {
        // Single-visit < 500 QAR clients across all 3 inactivity tiers (previously blind spots!)
        $tier30 = Customer::create(['name' => 'Single 40d Away', 'phone' => '+97455200001', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($tier30, $this->excludedService, 40, 'old_airport', 180);

        $tier60 = Customer::create(['name' => 'Single 72d Away', 'phone' => '+97455200002', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($tier60, $this->excludedService, 72, 'old_airport', 180);

        $tier90 = Customer::create(['name' => 'Single 105d Away', 'phone' => '+97455200003', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($tier90, $this->excludedService, 105, 'old_airport', 180);

        // Repeat VIP 65d away (must sort first under vip_first and appear under legacy bleeding_vips)
        $vipSilent = Customer::create(['name' => 'Hessa Repeat VIP', 'phone' => '+97455200004', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($vipSilent, $this->excludedService, 110, 'old_airport', 450);
        $this->seedCompletedVisit($vipSilent, $this->excludedService, 65, 'old_airport', 450);

        // Client visited only 15 days ago must NOT appear in silent_clients
        $recentClient = Customer::create(['name' => 'Recent 15d Client', 'phone' => '+97455200005', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($recentClient, $this->excludedService, 15, 'old_airport', 180);

        // All (30d+) + default VIP First sort
        $allSilent = $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'silent_clients']))
            ->assertOk();
        $allSilent->assertSeeInOrder(['Hessa Repeat VIP', 'Single 105d Away', 'Single 72d Away', 'Single 40d Away']);
        $allSilent->assertDontSee('Recent 15d Client');

        // Filter 30_59
        $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'silent_clients', 'tier' => '30_59']))
            ->assertOk()
            ->assertSee('Single 40d Away')
            ->assertDontSee('Single 72d Away')
            ->assertDontSee('Single 105d Away');

        // Filter 60_89
        $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'silent_clients', 'tier' => '60_89']))
            ->assertOk()
            ->assertSee('Single 72d Away')
            ->assertSee('Hessa Repeat VIP')
            ->assertDontSee('Single 40d Away')
            ->assertDontSee('Single 105d Away');

        // Filter 90_plus
        $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'silent_clients', 'tier' => '90_plus']))
            ->assertOk()
            ->assertSee('Single 105d Away')
            ->assertDontSee('Single 40d Away')
            ->assertDontSee('Single 72d Away');

        // Sort: Most Recent puts 40d ahead of 105d
        $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'silent_clients', 'sort' => 'most_recent']))
            ->assertOk()
            ->assertSeeInOrder(['Single 40d Away', 'Hessa Repeat VIP', 'Single 72d Away', 'Single 105d Away']);

        // Backward-compatible ?segment=bleeding_vips defaults vip_only=1
        $legacyAlias = $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'bleeding_vips']))
            ->assertOk();
        $legacyAlias->assertSee('Hessa Repeat VIP')
            ->assertDontSee('Single 40d Away')
            ->assertDontSee('Single 72d Away')
            ->assertDontSee('Single 105d Away');
    }

    public function test_legacy_7k_daily_batches_clear_worked_contacts_and_csv_export_is_admin_only_and_formula_safe(): void
    {
        // Seed 35 eligible 0-appointment legacy contacts (including 1 with Excel formula payload in name/notes)
        $legacyCustomers = [];
        for ($i = 1; $i <= 35; $i++) {
            $legacyCustomers[] = Customer::create([
                'name' => $i === 1 ? '=CMD("calc") Legacy One' : sprintf('Legacy Contact %02d', $i),
                'phone' => sprintf('+974553000%02d', $i),
                'branch' => 'old_airport',
                'notes' => $i === 1 ? '@SUM(A1:A2)' : null,
            ]);
        }

        // Seed 1 customer WITH a completed appointment -> must NEVER appear in legacy_database
        $existingApptCustomer = Customer::create(['name' => 'Has History Client', 'phone' => '+97455300099', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($existingApptCustomer, $this->excludedService, 10);

        // Default batch_size=30 shows 30 of 35 eligible remaining
        $batch30 = $this->actingAs($this->agent)
            ->get(route('customers.index', ['segment' => 'legacy_database']))
            ->assertOk();
        $this->assertSame(30, $batch30->viewData('customers')->count());
        $this->assertSame(35, $batch30->viewData('legacyMeta')['eligible_remaining']);
        $batch30->assertSee('Showing batch of 30 · 35 eligible remaining');
        $batch30->assertDontSee('Has History Client');
        $batch30->assertDontSee('Export CSV'); // non-admin never sees Export CSV button

        // batch_size=50 shows all 35 eligible
        $batch50 = $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'legacy_database', 'batch_size' => 50]))
            ->assertOk();
        $this->assertSame(35, $batch50->viewData('customers')->count());
        $batch50->assertSee('Export CSV');

        // Logging `sent` on contact #1 removes it from eligible pool immediately (35 -> 34)
        $this->actingAs($this->agent)
            ->postJson(route('customers.outreach-logs.store', $legacyCustomers[0]), [
                'pipeline' => 'legacy_7k',
                'channel' => 'whatsapp',
                'outcome' => 'sent',
                'notes' => 'Re-intro sent',
            ])
            ->assertCreated();

        $afterWork = $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'legacy_database', 'batch_size' => 50]))
            ->assertOk();
        $this->assertSame(34, $afterWork->viewData('legacyMeta')['eligible_remaining']);
        $afterWork->assertDontSee('=CMD("calc") Legacy One');

        // Re-create a formula-injection customer to verify CSV formula escaping + Admin-only RBAC
        $formulaCust = Customer::create([
            'name' => '=HYPERLINK("http://evil") BadName',
            'phone' => '+97455300088',
            'branch' => 'wakrah',
            'notes' => '-1+1',
        ]);

        // Non-admin receives 403 Forbidden on CSV export
        $this->actingAs($this->agent)
            ->get(route('customers.export-outreach-csv', ['segment' => 'legacy_database']))
            ->assertForbidden();

        // Admin receives 200 CSV with formula cells safely prefixed by single quote and worked contact #1 excluded
        $csvResp = $this->actingAs($this->admin)
            ->get(route('customers.export-outreach-csv', ['segment' => 'legacy_database', 'branch' => 'wakrah']))
            ->assertOk();
        $csv = $csvResp->streamedContent();

        $this->assertStringContainsString('"Customer ID",Name,"Phone (E.164)",Branch,Segment,"Last Visit","LTV (QAR)",Notes', $csv);
        $this->assertStringContainsString("'=HYPERLINK(", $csv);
        $this->assertStringContainsString("'+97455300088", $csv);
        $this->assertStringContainsString("'-1+1", $csv);
        $this->assertStringNotContainsString('Legacy Contact 02', $csv); // old_airport excluded by branch=wakrah
    }

    public function test_promote_to_lead_logs_replied_creates_warm_lead_protects_organic_and_ad_links_and_retires_bulk_dump(): void
    {
        // Bulk dump endpoint returns 410 Gone and creates ZERO leads; button is removed from /customers
        $this->actingAs($this->admin)
            ->postJson(route('customers.sync-retention-leads'))
            ->assertStatus(410)
            ->assertJson(['success' => false, 'deprecated' => true]);

        $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'due_for_refill']))
            ->assertOk()
            ->assertDontSee('Send Overdue to Leads');

        // 1. Clean due-back client promoted via explicit Client Replied -> Move to Leads
        $client = Customer::create(['name' => 'Amina Replied', 'phone' => '55400001', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($client, $this->refillService, 30);

        $promoteResp = $this->actingAs($this->agent)
            ->postJson(route('customers.promote-to-lead', $client), [
                'pipeline' => 'beauty_planner',
                'notes' => 'Asked for Thursday 5pm gel manicure',
                'branch' => 'old_airport',
                'service_interest' => 'Gel Polish Manicure',
            ])
            ->assertCreated()
            ->assertJson([
                'success' => true,
                'existed' => false,
            ]);

        $lead = Lead::findOrFail($promoteResp->json('lead_id'));
        $this->assertSame($client->id, $lead->customer_id);
        $this->assertSame('+97455400001', $lead->phone);
        $this->assertSame('follow_up', $lead->category);
        $this->assertSame('WhatsApp', $lead->source);
        $this->assertSame('old_airport', $lead->branch);
        $this->assertSame($this->agent->id, $lead->assigned_agent_id);
        $this->assertSame($this->agent->id, $lead->logged_by_user_id);
        $this->assertSame(Lead::salonToday()->toDateString(), $lead->next_followup_date->toDateString());
        $this->assertStringContainsString('Asked for Thursday 5pm gel manicure', (string) $lead->customer_remarks);

        // Logged `replied` in customer_outreach_logs
        $this->assertDatabaseHas('customer_outreach_logs', [
            'customer_id' => $client->id,
            'agent_id' => $this->agent->id,
            'pipeline' => 'beauty_planner',
            'outcome' => 'replied',
        ]);

        // Immediately shielded from all outbound queues now that she has an open Lead
        $segments = app(CustomerController::class)->computeRetentionSegments();
        $this->assertNotContains($client->id, $segments['due_for_refill']);

        // 2. Existing open organic_instagram lead: promoteToLead NEVER overwrites organic source
        $organicCustomer = Customer::create(['name' => 'Sara Organic', 'phone' => '+97455400002', 'branch' => 'wakrah']);
        $organicLead = Lead::create([
            'customer_id' => $organicCustomer->id,
            'phone' => '+97455400002',
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'source' => 'organic_instagram',
            'customer_remarks' => 'DM about Keratin',
        ]);

        $this->actingAs($this->agent)
            ->postJson(route('customers.promote-to-lead', $organicCustomer), [
                'pipeline' => 'silent_client',
                'notes' => 'Replied on WhatsApp too',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'existed' => true, 'lead_id' => $organicLead->id]);

        $organicLead->refresh();
        $this->assertSame('organic_instagram', $organicLead->source);
        $this->assertStringContainsString('DM about Keratin', (string) $organicLead->customer_remarks);
        $this->assertStringContainsString('[Client Reply] Replied on WhatsApp too', (string) $organicLead->customer_remarks);

        // 3. Existing open Paid Ad-linked lead: promoteToLead NEVER clears or breaks ad_lead_id
        $adCustomer = Customer::create(['name' => 'Reem PaidAd', 'phone' => '+97455400003', 'branch' => 'old_airport']);
        $adEntry = AdLeadEntry::create([
            'date' => today(),
            'customer_id' => $adCustomer->id,
            'customer_name' => 'Reem PaidAd',
            'phone' => '+97455400003',
            'category' => 'Hair Color',
            'status' => 'will_let_you_know',
            'branch' => null,
        ]);
        $adLead = Lead::create([
            'customer_id' => $adCustomer->id,
            'ad_lead_id' => $adEntry->id,
            'phone' => '+97455400003',
            'category' => 'follow_up',
            'source' => 'Paid Ads · Hair Color',
            'customer_remarks' => 'Waiting for salary',
        ]);

        $this->actingAs($this->agent)
            ->postJson(route('customers.promote-to-lead', $adCustomer), [
                'pipeline' => 'legacy_7k',
                'notes' => 'Replied asking for Friday',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'existed' => true, 'lead_id' => $adLead->id]);

        $adLead->refresh();
        $this->assertSame($adEntry->id, $adLead->ad_lead_id);
        $this->assertSame('Paid Ads · Hair Color', $adLead->source);
    }

    public function test_ai_script_new_modes_are_read_only_and_daily_outreach_progress_tracks_sent_replied_and_booked(): void
    {
        config(['services.openai.key' => '', 'services.gemini.key' => '']);

        $oneVisitSilent = Customer::create(['name' => 'Noor OneVisit', 'phone' => '+97455500001', 'branch' => 'old_airport']);
        $this->seedCompletedVisit($oneVisitSilent, $this->excludedService, 45);

        $legacyZeroVisit = Customer::create(['name' => 'Mariam Legacy', 'phone' => '+97455500002', 'branch' => 'wakrah']);

        // silent_winback (EN + AR) — read-only, zero cooldown mutation
        $silentEn = $this->actingAs($this->agent)
            ->postJson(route('customers.ai-retention-script', $oneVisitSilent), [
                'mode' => 'silent_winback',
                'language' => 'en',
                'service_name' => 'Party Blowout',
                'days_overdue' => 45,
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'mode' => 'silent_winback', 'language' => 'en']);
        $this->assertStringContainsString('Party Blowout', (string) $silentEn->json('script'));

        $silentAr = $this->actingAs($this->agent)
            ->postJson(route('customers.ai-retention-script', $oneVisitSilent), [
                'mode' => 'silent_winback',
                'language' => 'ar',
                'service_name' => 'Party Blowout',
                'days_overdue' => 45,
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'mode' => 'silent_winback', 'language' => 'ar']);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $silentAr->json('script'));

        // legacy_reintro (EN + AR) — never fabricates a past stylist/overdue service, strictly read-only
        $legacyEn = $this->actingAs($this->agent)
            ->postJson(route('customers.ai-retention-script', $legacyZeroVisit), [
                'mode' => 'legacy_reintro',
                'language' => 'en',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'mode' => 'legacy_reintro', 'language' => 'en']);
        $this->assertStringContainsString('Laleen Beauty Salon', (string) $legacyEn->json('script'));

        $legacyAr = $this->actingAs($this->agent)
            ->postJson(route('customers.ai-retention-script', $legacyZeroVisit), [
                'mode' => 'legacy_reintro',
                'language' => 'ar',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'mode' => 'legacy_reintro', 'language' => 'ar']);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $legacyAr->json('script'));

        $this->assertNull($oneVisitSilent->fresh()->last_retention_contacted_at);
        $this->assertNull($legacyZeroVisit->fresh()->last_retention_contacted_at);
        $this->assertSame(0, CustomerOutreachLog::count());

        // Daily Outreach Progress Counter (Asia/Qatar today, branch-scoped + no double-counting booked)
        $leadsBefore = Lead::count();
        $adLeadsBefore = AdLeadEntry::count();

        // Log 2 sent (1 OA, 1 Wakrah) + 1 replied (OA) + 1 explicit booked log AND a new appointment today for the same OA client (must count as 1 booked, NOT 2!)
        CustomerOutreachLog::create([
            'customer_id' => $oneVisitSilent->id,
            'agent_id' => $this->agent->id,
            'pipeline' => 'silent_client',
            'channel' => 'whatsapp',
            'outcome' => 'sent',
        ]);
        CustomerOutreachLog::create([
            'customer_id' => $oneVisitSilent->id,
            'agent_id' => $this->agent->id,
            'pipeline' => 'silent_client',
            'channel' => 'whatsapp',
            'outcome' => 'replied',
        ]);
        CustomerOutreachLog::create([
            'customer_id' => $oneVisitSilent->id,
            'agent_id' => $this->agent->id,
            'pipeline' => 'silent_client',
            'channel' => 'whatsapp',
            'outcome' => 'booked',
        ]);
        Appointment::create([
            'customer_id' => $oneVisitSilent->id,
            'customer_name' => $oneVisitSilent->name,
            'phone' => $oneVisitSilent->phone,
            'service_name' => 'Party Blowout',
            'appointment_datetime' => now()->addDay()->setTime(16, 0),
            'booking_date' => now()->addDay()->toDateString(),
            'start_time' => '16:00:00',
            'status' => 'confirmed',
            'branch' => 'old_airport',
        ]);

        // Wakrah client contacted 3 days ago who booked a new appointment today -> counts as 1 booked today!
        $wakrahOldLog = CustomerOutreachLog::create([
            'customer_id' => $legacyZeroVisit->id,
            'agent_id' => $this->admin->id,
            'pipeline' => 'legacy_7k',
            'channel' => 'whatsapp',
            'outcome' => 'sent',
        ]);
        CustomerOutreachLog::whereKey($wakrahOldLog->id)->update([
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);
        Appointment::create([
            'customer_id' => $legacyZeroVisit->id,
            'customer_name' => $legacyZeroVisit->name,
            'phone' => $legacyZeroVisit->phone,
            'service_name' => 'Gel Polish Manicure',
            'appointment_datetime' => now()->addDays(2)->setTime(11, 0),
            'booking_date' => now()->addDays(2)->toDateString(),
            'start_time' => '11:00:00',
            'status' => 'pending',
            'branch' => 'wakrah',
        ]);

        // All branches: 1 sent today (OA), 1 replied today (OA), 2 distinct booked today (OA + Wakrah)
        $allResp = $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'silent_clients']))
            ->assertOk();
        $this->assertSame(['sent' => 1, 'replied' => 1, 'booked' => 2], $allResp->viewData('dailyOutreachStats'));
        $allResp->assertSee("Today's outreach:", false);

        // Old Airport branch only: 1 sent, 1 replied, 1 booked (zero double-counting!)
        $oaResp = $this->actingAs($this->admin)
            ->get(route('customers.index', ['segment' => 'silent_clients', 'branch' => 'old_airport']))
            ->assertOk();
        $this->assertSame(['sent' => 1, 'replied' => 1, 'booked' => 1], $oaResp->viewData('dailyOutreachStats'));

        // Strict KPI Guardrail: zero rows added to leads or ad_lead_entries
        $this->assertSame($leadsBefore, Lead::count());
        $this->assertSame($adLeadsBefore, AdLeadEntry::count());
    }
}
