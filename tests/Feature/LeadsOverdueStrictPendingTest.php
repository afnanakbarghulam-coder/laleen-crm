<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use App\Support\DashboardScorecardBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LeadsOverdueStrictPendingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $agentZoya;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-05 14:00:00', 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Admin',
            'email' => 'admin.overdue@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('admin'),
        ]);

        $this->agentZoya = User::factory()->create([
            'name' => 'Zoya Ali',
            'email' => 'zoya.overdue@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('agent'),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_overdue_strictly_includes_untouched_pending_leads_and_excludes_contacted_and_closed_across_all_surfaces(): void
    {
        $yesterday = Lead::salonToday()->subDay()->toDateString();
        $twoDaysAgo = Lead::salonToday()->subDays(2)->toDateString();
        $today = Lead::salonToday()->toDateString();

        $cPendingOverdue = Customer::create(['name' => 'Pending Overdue Guest', 'phone' => '55880001']);
        $cContactedOverdue = Customer::create(['name' => 'Contacted Past-Due Guest', 'phone' => '55880002']);
        $cBookedOverdue = Customer::create(['name' => 'Booked Past-Due Guest', 'phone' => '55880003']);
        $cLostOverdue = Customer::create(['name' => 'Lost Past-Due Guest', 'phone' => '55880004']);
        $cDisqOverdue = Customer::create(['name' => 'Disqualified Past-Due Guest', 'phone' => '55880005']);
        $cContactedToday = Customer::create(['name' => 'Contacted Due Today Guest', 'phone' => '55880006']);

        // 1. Untouched Pending lead past due -> MUST appear in Overdue + all overdue counters (+1)
        $pendingOverdueLead = Lead::create([
            'phone' => '55880001',
            'customer_id' => $cPendingOverdue->id,
            'assigned_agent_id' => $this->agentZoya->id,
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'service_interest' => ['HydraFacial'],
            'needful_done' => null,
            'next_followup_date' => $twoDaysAgo,
        ]);

        // 2. Contacted / In Progress ('yes') lead past due -> MUST NOT appear in Overdue, MUST remain in All Leads
        $contactedOverdueLead = Lead::create([
            'phone' => '55880002',
            'customer_id' => $cContactedOverdue->id,
            'assigned_agent_id' => $this->agentZoya->id,
            'category' => 'follow_up',
            'categories' => ['follow_up'],
            'service_interest' => ['Balayage'],
            'needful_done' => 'yes',
            'next_followup_date' => $yesterday,
        ]);

        // 3. Booked / Lost / Disqualified past-due leads -> MUST NOT appear in Overdue
        Lead::create([
            'phone' => '55880003',
            'customer_id' => $cBookedOverdue->id,
            'assigned_agent_id' => $this->agentZoya->id,
            'category' => 'inquiry',
            'needful_done' => 'booked',
            'next_followup_date' => $yesterday,
        ]);
        Lead::create([
            'phone' => '55880004',
            'customer_id' => $cLostOverdue->id,
            'assigned_agent_id' => $this->agentZoya->id,
            'category' => 'inquiry',
            'needful_done' => 'no',
            'next_followup_date' => $yesterday,
        ]);
        Lead::create([
            'phone' => '55880005',
            'customer_id' => $cDisqOverdue->id,
            'assigned_agent_id' => $this->agentZoya->id,
            'category' => 'inquiry',
            'needful_done' => 'disqualified',
            'next_followup_date' => $yesterday,
        ]);

        // 4. Contacted / In Progress lead due TODAY -> Guardrail check: Due Today is UNALTERED (counts as 1 Due Today)
        $contactedTodayLead = Lead::create([
            'phone' => '55880006',
            'customer_id' => $cContactedToday->id,
            'assigned_agent_id' => $this->agentZoya->id,
            'category' => 'follow_up',
            'needful_done' => 'yes',
            'next_followup_date' => $today,
        ]);

        // Central scope check
        $this->assertSame([$pendingOverdueLead->id], Lead::query()->overdue()->pluck('id')->all());
        $this->assertSame(2, Lead::pendingFollowUpsQuery($this->admin)->count());

        // A. Overdue tab (`?alert_filter=overdue`) shows ONLY the untouched Pending lead
        $overdueTab = $this->actingAs($this->admin)
            ->get(route('leads.index', ['alert_filter' => 'overdue']))
            ->assertOk()
            ->assertViewHas('overdueCount', 1)
            ->assertViewHas('pendingOverdueCount', 1)
            ->assertViewHas('pendingDueTodayCount', 1)
            ->assertViewHas('pendingFollowupsCount', 2) // 1 Due Today + 1 Overdue
            ->assertViewHas('leads', fn ($leads) => $leads->pluck('id')->all() === [$pendingOverdueLead->id]);
        $overdueTab->assertSee('Pending Overdue Guest');
        $this->assertMatchesRegularExpression('/id="sidebarLeadsFollowupBadge"[^>]*>\s*2\s*<\/span>/', $overdueTab->getContent());

        // B. All Leads (`?tab=all`) still includes the Contacted past-due lead untouched
        $this->actingAs($this->admin)
            ->get(route('leads.index', ['tab' => 'all']))
            ->assertOk()
            ->assertViewHas('leads', fn ($leads) => $leads->contains('id', $contactedOverdueLead->id))
            ->assertSee('Contacted Past-Due Guest');

        // C. Due Today (`?tab=due_today`) is unaltered and still shows the Contacted Due Today lead
        $this->actingAs($this->admin)
            ->get(route('leads.index', ['tab' => 'due_today']))
            ->assertOk()
            ->assertViewHas('dueTodayCount', 1)
            ->assertViewHas('leads', fn ($leads) => $leads->pluck('id')->all() === [$contactedTodayLead->id]);

        // D. Pending Follow-ups tab (`?alert_filter=pending_followups`) contains ONLY Due Today + untouched Pending Overdue
        $this->actingAs($this->admin)
            ->get(route('leads.index', ['alert_filter' => 'pending_followups']))
            ->assertOk()
            ->assertViewHas('leads', function ($leads) use ($pendingOverdueLead, $contactedTodayLead, $contactedOverdueLead) {
                $ids = $leads->pluck('id')->all();

                return in_array($pendingOverdueLead->id, $ids, true)
                    && in_array($contactedTodayLead->id, $ids, true)
                    && !in_array($contactedOverdueLead->id, $ids, true);
            });

        // E. Laden's Executive KPI (`/kpis`) and Home Dashboard (`/dashboard`) both show exactly 1 overdue lead
        $kpiSc = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => '2026-12']))
            ->assertOk()
            ->viewData('scorecard');
        $this->assertSame(1, $kpiSc['laden']['overdue_followups_count']);

        $dashCards = collect((new DashboardScorecardBuilder(
            Carbon::parse('2026-12-01', 'Asia/Qatar'),
            Carbon::parse('2026-12-05', 'Asia/Qatar'),
            $this->admin
        ))->build())->keyBy('key');
        $this->assertSame('1 Overdue', $dashCards['laden']['kpis'][1]['value_label']);

        // =====================================================================
        // TRANSITION: Agent updates overdue lead Pending (null) -> Contacted ('yes')
        // -> Must immediately leave Overdue, decrement all overdue counts by 1,
        //    keep next_followup_date UNCHANGED, and remain in All Leads!
        // =====================================================================
        $this->actingAs($this->agentZoya)
            ->patchJson(route('leads.needful-done', $pendingOverdueLead), [
                'needful_done' => 'yes',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $pendingOverdueLead->refresh();
        $this->assertSame('yes', $pendingOverdueLead->needful_done);
        $this->assertSame($twoDaysAgo, $pendingOverdueLead->next_followup_date->toDateString(), 'next_followup_date must NOT be auto-modified when changing status to Contacted');

        // Overdue scope & tab now 0; Follow-ups & sidebar badge drop from 2 -> 1 (Due Today only)
        $this->assertSame(0, Lead::query()->overdue()->count());
        $this->assertSame(1, Lead::pendingFollowUpsQuery($this->admin)->count());

        $afterTab = $this->actingAs($this->admin)
            ->get(route('leads.index', ['alert_filter' => 'overdue']))
            ->assertOk()
            ->assertViewHas('overdueCount', 0)
            ->assertViewHas('pendingOverdueCount', 0)
            ->assertViewHas('pendingDueTodayCount', 1)
            ->assertViewHas('pendingFollowupsCount', 1)
            ->assertViewHas('leads', fn ($leads) => $leads->isEmpty());
        $this->assertMatchesRegularExpression('/id="sidebarLeadsFollowupBadge"[^>]*>\s*1\s*<\/span>/', $afterTab->getContent());

        // Still present in All Leads
        $this->actingAs($this->admin)
            ->get(route('leads.index', ['tab' => 'all']))
            ->assertOk()
            ->assertViewHas('leads', fn ($leads) => $leads->contains('id', $pendingOverdueLead->id));

        // Laden's /kpis & Home Dashboard immediately drop to 0 Overdue
        $kpiAfter = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => '2026-12']))
            ->viewData('scorecard');
        $this->assertSame(0, $kpiAfter['laden']['overdue_followups_count']);

        $dashAfter = collect((new DashboardScorecardBuilder(
            Carbon::parse('2026-12-01', 'Asia/Qatar'),
            Carbon::parse('2026-12-05', 'Asia/Qatar'),
            $this->admin
        ))->build())->keyBy('key');
        $this->assertSame('0 Overdue', $dashAfter['laden']['kpis'][1]['value_label']);
    }

    public function test_overdue_scope_respects_asia_qatar_midnight_and_handles_empty_or_legacy_pending_strings(): void
    {
        // 00:30 AM Qatar on Dec 6 = 21:30 UTC on Dec 5
        Carbon::setTestNow(Carbon::parse('2026-12-06 00:30:00', 'Asia/Qatar'));

        $c1 = Customer::create(['name' => 'Legacy Empty String Guest', 'phone' => '55890001']);
        $c2 = Customer::create(['name' => 'Legacy Pending String Guest', 'phone' => '55890002']);
        $c3 = Customer::create(['name' => 'Qatar Today Guest', 'phone' => '55890003']);

        $emptyStatusOverdue = Lead::create([
            'phone' => '55890001',
            'customer_id' => $c1->id,
            'category' => 'inquiry',
            'needful_done' => '',
            'next_followup_date' => '2026-12-05', // Yesterday in Asia/Qatar
        ]);

        $pendingLiteralOverdue = Lead::create([
            'phone' => '55890002',
            'customer_id' => $c2->id,
            'category' => 'inquiry',
            'needful_done' => 'pending',
            'next_followup_date' => '2026-12-05', // Yesterday in Asia/Qatar
        ]);

        Lead::create([
            'phone' => '55890003',
            'customer_id' => $c3->id,
            'category' => 'inquiry',
            'needful_done' => null,
            'next_followup_date' => '2026-12-06', // Today in Asia/Qatar -> NOT overdue
        ]);

        $overdueIds = Lead::query()->overdue()->orderBy('id')->pluck('id')->all();
        $this->assertSame([$emptyStatusOverdue->id, $pendingLiteralOverdue->id], $overdueIds);
    }
}
