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

    public function test_minimal_lead_analytics_strips_clutter_ranks_categories_and_links_strict_overdue_counts(): void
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

        $zoyaOverdueLead = Lead::create([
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
        $unassignedOverdueLead = Lead::create([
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
            ->assertViewMissing('aiDiagnosis')
            ->assertViewMissing('openPipelineQar');

        // Removed widgets and chart chrome must not appear
        $response->assertDontSee('Win-Back Rate')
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

        // Ranked category breakdown omits 0-count categories (No Show, Combos / Packages, Uncategorized)
        $breakdown = $response->viewData('categoryBreakdown');
        $this->assertSame(['inquiry', 'follow_up', 'cancel'], array_column($breakdown, 'key'));
        $this->assertSame([3, 1, 1], array_column($breakdown, 'count'));
        $this->assertSame([1, 1, 0], array_column($breakdown, 'booked'));
        $response->assertSee('Inquiry')
            ->assertSee('Follow up')
            ->assertSee('Cancelled')
            ->assertDontSee('No Show')
            ->assertDontSee('Combos / Packages');

        // Overdue KPI and agent overdue counts link directly to filtered /leads?alert_filter=overdue
        $response->assertSee(route('leads.index', ['alert_filter' => 'overdue']))
            ->assertSee(route('leads.index', ['alert_filter' => 'overdue', 'agent_id' => $zoya->id]))
            ->assertSee(route('leads.index', ['alert_filter' => 'overdue', 'agent_id' => 'unassigned']))
            ->assertSee('01 Dec 2026 to 05 Dec 2026');

        // Verify clicking Zoya's overdue link filters strictly to Zoya's untouched pending overdue lead
        $this->actingAs($admin)
            ->get(route('leads.index', ['alert_filter' => 'overdue', 'agent_id' => $zoya->id]))
            ->assertOk()
            ->assertViewHas('leads', fn ($leads) => $leads->pluck('id')->all() === [$zoyaOverdueLead->id]);

        // Verify clicking Unassigned overdue link filters strictly to unassigned untouched pending overdue lead
        $this->actingAs($admin)
            ->get(route('leads.index', ['alert_filter' => 'overdue', 'agent_id' => 'unassigned']))
            ->assertOk()
            ->assertViewHas('leads', fn ($leads) => $leads->pluck('id')->all() === [$unassignedOverdueLead->id]);
    }

    public function test_last_7_days_last_30_days_presets_and_empty_state(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 14:00:00', 'Asia/Qatar'));

        $admin = User::factory()->create([
            'name' => 'Arbab Admin',
            'role' => 'admin',
            'is_active' => true,
        ]);

        // Empty state check
        $emptyResp = $this->actingAs($admin)->get(route('leads.analytics', ['period' => 'last_7_days']));
        $emptyResp->assertOk()
            ->assertViewHas('period', 'last_7_days')
            ->assertViewHas('totalLeads', 0)
            ->assertViewHas('categoryBreakdown', [])
            ->assertSee('No leads recorded in this period.')
            ->assertSee('29 Nov 2026 to 05 Dec 2026');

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
            ->assertViewHas('period', 'last_30_days')
            ->assertViewHas('totalLeads', 1)
            ->assertSee('06 Nov 2026 to 05 Dec 2026');
    }
}
