<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LeadsAnalyticsMinimalRedesignTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_minimal_lead_analytics_removes_by_agent_shows_zero_social_leads_and_strict_overdue(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 14:00:00', 'Asia/Qatar'));

        $admin = User::factory()->create([
            'name' => 'Arbab Admin',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $zoya = User::factory()->create([
            'name' => 'Zoya Chat',
            'role' => 'agent',
            'is_active' => true,
        ]);

        $areeba = User::factory()->create([
            'name' => 'Areeba Chat',
            'role' => 'agent',
            'is_active' => true,
        ]);

        $c1 = Customer::create(['name' => 'Guest One', 'phone' => '55910001']);
        $c2 = Customer::create(['name' => 'Guest Two', 'phone' => '55910002']);
        $c3 = Customer::create(['name' => 'Guest Three', 'phone' => '55910003']);
        $c4 = Customer::create(['name' => 'Guest Four', 'phone' => '55910004']);
        $c5 = Customer::create(['name' => 'Guest Five', 'phone' => '55910005']);

        // 3 Inquiry leads (1 booked, 1 untouched overdue for Zoya, 1 contacted past-due excluded from Overdue)
        Lead::create([
            'phone' => '55910001',
            'customer_id' => $c1->id,
            'assigned_agent_id' => $zoya->id,
            'category' => 'inquiry',
            'needful_done' => 'booked',
            'next_followup_date' => null,
        ]);

        Lead::create([
            'phone' => '55910002',
            'customer_id' => $c2->id,
            'assigned_agent_id' => $zoya->id,
            'category' => 'inquiry',
            'needful_done' => null,
            'next_followup_date' => '2026-12-03',
        ]);

        Lead::create([
            'phone' => '55910003',
            'customer_id' => $c3->id,
            'assigned_agent_id' => $areeba->id,
            'category' => 'inquiry',
            'needful_done' => 'yes', // Contacted / In Progress -> MUST NOT count as Overdue
            'next_followup_date' => '2026-12-02',
        ]);

        // 1 Follow up lead (booked by Areeba)
        Lead::create([
            'phone' => '55910004',
            'customer_id' => $c4->id,
            'assigned_agent_id' => $areeba->id,
            'category' => 'follow_up',
            'needful_done' => 'booked',
            'next_followup_date' => null,
        ]);

        // 1 Unassigned untouched overdue Cancelled lead
        Lead::create([
            'phone' => '55910005',
            'customer_id' => $c5->id,
            'assigned_agent_id' => null,
            'category' => 'cancel',
            'needful_done' => null,
            'next_followup_date' => '2026-12-04',
        ]);

        $response = $this->actingAs($admin)->get(route('leads.analytics', ['period' => 'this_month']));

        $response->assertOk()
            ->assertViewHas('totalLeads', 5)
            ->assertViewHas('bookedLeadsCount', 2)
            ->assertViewHas('conversionRate', 40.0)
            ->assertViewHas('overdueCount', 2) // strictly Zoya pending + Unassigned pending (Contacted excluded)
            ->assertViewMissing('agentLeaderboard')
            ->assertViewMissing('aiDiagnosis')
            ->assertViewMissing('openPipelineQar');

        // Removed widgets, By agent section, and chart chrome must not appear
        $response->assertDontSee('By agent')
            ->assertDontSee('Zoya Chat')
            ->assertDontSee('Areeba Chat')
            ->assertDontSee('Win-Back Rate')
            ->assertDontSee('AI Funnel Diagnosis')
            ->assertDontSee('Why Are We Losing Leads?')
            ->assertDontSee('Lead Conversion Outcomes')
            ->assertDontSee('Follow-up Performance')
            ->assertDontSee('ApexCharts')
            ->assertDontSee('rounded-pill');

        // Confirm zero em-dashes or spaced en-dashes inside the analytics page markup itself
        $html = $response->getContent();
        $laPageStart = strpos($html, '<div class="la-page">');
        $footerStart = strpos($html, '<footer');
        $this->assertNotFalse($laPageStart);
        $this->assertNotFalse($footerStart);
        $laPageHtml = substr($html, $laPageStart, $footerStart - $laPageStart);
        $this->assertStringNotContainsString('—', $laPageHtml);
        $this->assertStringNotContainsString('&mdash;', $laPageHtml);
        $this->assertStringNotContainsString('&ndash;', $laPageHtml);

        // Ranked category breakdown omits 0-count non-social categories, ALWAYS keeps Social leads visible (at 0)
        $breakdown = $response->viewData('categoryBreakdown');
        $this->assertSame(['inquiry', 'follow_up', 'cancel', 'social_leads'], array_column($breakdown, 'key'));
        $this->assertSame([3, 1, 1, 0], array_column($breakdown, 'count'));
        $this->assertSame([1, 1, 0, 0], array_column($breakdown, 'booked'));
        $this->assertSame(5, array_sum(array_column($breakdown, 'count')));
        $this->assertSame(2, array_sum(array_column($breakdown, 'booked')));

        $socialRow = collect($breakdown)->firstWhere('key', 'social_leads');
        $this->assertSame(0, $socialRow['count']);
        $this->assertSame(0.0, $socialRow['share']);
        $this->assertSame(0.0, $socialRow['bar_width']);

        $response->assertSee('Inquiry')
            ->assertSee('Follow up')
            ->assertSee('Cancelled')
            ->assertSee('Social leads')
            ->assertDontSee('No Show')
            ->assertDontSee('Combos / Packages');

        // Overdue KPI links cleanly to /leads?alert_filter=overdue
        $response->assertSee(route('leads.index', ['alert_filter' => 'overdue']))
            ->assertSee('01 Dec 2026 to 05 Dec 2026');
    }

    public function test_social_leads_bucket_counts_organic_social_leads_without_double_counting_under_inquiry_or_uncategorized(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 14:00:00', 'Asia/Qatar'));

        $admin = User::factory()->create([
            'name' => 'Arbab Admin',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $c1 = Customer::create(['name' => 'IG Booked Guest', 'phone' => '55930001']);
        $c2 = Customer::create(['name' => 'TT Pending Guest', 'phone' => '55930002']);
        $c3 = Customer::create(['name' => 'FB Overdue Guest', 'phone' => '55930003']);
        $c4 = Customer::create(['name' => 'WhatsApp Inquiry Guest', 'phone' => '55930004']);

        // Organic Instagram lead carrying default 'inquiry' category -> MUST go strictly to Social leads, NOT Inquiry
        Lead::create([
            'phone' => '55930001',
            'customer_id' => $c1->id,
            'source' => 'organic_instagram',
            'category' => 'inquiry',
            'needful_done' => 'booked',
            'next_followup_date' => null,
        ]);

        // Organic TikTok lead with null category -> MUST go strictly to Social leads, NOT Uncategorized
        Lead::create([
            'phone' => '55930002',
            'customer_id' => $c2->id,
            'source' => 'organic_tiktok',
            'category' => null,
            'needful_done' => null,
            'next_followup_date' => '2026-12-05',
        ]);

        // Organic Facebook lead that is also past-due Pending -> counts in Social leads AND live Overdue
        Lead::create([
            'phone' => '55930003',
            'customer_id' => $c3->id,
            'source' => 'organic_facebook',
            'category' => null,
            'needful_done' => null,
            'next_followup_date' => '2026-12-03',
        ]);

        // Standard non-social Inquiry lead (WhatsApp) -> goes to Inquiry
        Lead::create([
            'phone' => '55930004',
            'customer_id' => $c4->id,
            'source' => 'WhatsApp',
            'category' => 'inquiry',
            'needful_done' => null,
            'next_followup_date' => '2026-12-06',
        ]);

        $response = $this->actingAs($admin)->get(route('leads.analytics', ['period' => 'this_month']));

        $response->assertOk()
            ->assertViewHas('totalLeads', 4)
            ->assertViewHas('bookedLeadsCount', 1)
            ->assertViewHas('conversionRate', 25.0)
            ->assertViewHas('overdueCount', 1);

        $breakdown = $response->viewData('categoryBreakdown');
        // Ranked descending: Social leads (3, 75.0%, 1 booked) first, then Inquiry (1, 25.0%, 0 booked); zero Uncategorized
        $this->assertSame(['social_leads', 'inquiry'], array_column($breakdown, 'key'));
        $this->assertSame([3, 1], array_column($breakdown, 'count'));
        $this->assertSame([1, 0], array_column($breakdown, 'booked'));
        $this->assertSame([75.0, 25.0], array_column($breakdown, 'share'));
        $this->assertSame(4, array_sum(array_column($breakdown, 'count')));
        $this->assertSame(1, array_sum(array_column($breakdown, 'booked')));

        $response->assertSee('Social leads')
            ->assertSee('75.0%')
            ->assertSee('1 booked')
            ->assertSee('Inquiry')
            ->assertSee('25.0%')
            ->assertDontSee('Uncategorized')
            ->assertDontSee('By agent');
    }

    public function test_last_7_days_last_30_days_presets_and_empty_state_keeps_social_leads_visible(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 14:00:00', 'Asia/Qatar'));

        $admin = User::factory()->create([
            'name' => 'Arbab Admin',
            'role' => 'admin',
            'is_active' => true,
        ]);

        // Empty period still keeps Social leads visible at 0 · 0.0% · 0 booked
        $emptyResp = $this->actingAs($admin)->get(route('leads.analytics', ['period' => 'last_7_days']));
        $emptyResp->assertOk()
            ->assertViewHas('period', 'last_7_days')
            ->assertViewHas('totalLeads', 0)
            ->assertSee('Social leads')
            ->assertSee('0.0%')
            ->assertSee('0 booked')
            ->assertSee('No leads recorded in this period.')
            ->assertSee('29 Nov 2026 to 05 Dec 2026')
            ->assertDontSee('By agent');

        $emptyBreakdown = $emptyResp->viewData('categoryBreakdown');
        $this->assertCount(1, $emptyBreakdown);
        $this->assertSame('social_leads', $emptyBreakdown[0]['key']);
        $this->assertSame(0, $emptyBreakdown[0]['count']);
        $this->assertSame(0.0, $emptyBreakdown[0]['bar_width']);

        // Create one lead 10 days ago (inside last_30_days, outside last_7_days)
        $c = Customer::create(['name' => 'Older Guest', 'phone' => '55920001']);
        $lead = new Lead([
            'phone' => '55920001',
            'customer_id' => $c->id,
            'category' => 'inquiry',
            'needful_done' => null,
        ]);
        $lead->created_at = Carbon::parse('2026-11-25 12:00:00', 'Asia/Qatar');
        $lead->save();

        $this->actingAs($admin)
            ->get(route('leads.analytics', ['period' => 'last_7_days']))
            ->assertOk()
            ->assertViewHas('totalLeads', 0);

        $this->actingAs($admin)
            ->get(route('leads.analytics', ['period' => 'last_30_days']))
            ->assertOk()
            ->assertViewHas('totalLeads', 1)
            ->assertSee('06 Nov 2026 to 05 Dec 2026');
    }
}
