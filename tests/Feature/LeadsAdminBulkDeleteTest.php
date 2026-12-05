<?php

namespace Tests\Feature;

use App\Models\AdLeadEntry;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LeadsAdminBulkDeleteTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createUserWithRole(string $role, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'is_active' => true,
        ], $overrides));
    }

    private function createLead(string $phone, array $overrides = []): Lead
    {
        $customer = Customer::create([
            'name' => $overrides['customer_name'] ?? ('Guest ' . $phone),
            'phone' => $phone,
        ]);
        unset($overrides['customer_name']);

        return Lead::create(array_merge([
            'phone' => $phone,
            'customer_id' => $customer->id,
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'needful_done' => null,
            'next_followup_date' => now('Asia/Qatar')->subDays(2)->toDateString(),
        ], $overrides));
    }

    public function test_admin_bulk_delete_selected_ids_removes_only_chosen_leads_and_preserves_unchecked_and_ad_entries(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 14:00:00', 'Asia/Qatar'));

        $admin = $this->createUserWithRole('admin', ['name' => 'Admin Boss']);

        $lead1 = $this->createLead('55710001');
        $lead2 = $this->createLead('55710002');
        $lead3 = $this->createLead('55710003');
        $lead4 = $this->createLead('55710004');
        $lead5 = $this->createLead('55710005');

        // Link lead1 to an AdLeadEntry so we confirm Eloquent deleting hook safely nulls lead_id
        $adEntry = AdLeadEntry::create([
            'date' => '2026-12-03',
            'phone' => '97455710001',
            'branch' => 'old_airport',
            'category' => 'Hair',
            'lead_id' => $lead1->id,
        ]);

        // Admin sees bulk-select UI on /leads
        $this->actingAs($admin)
            ->get(route('leads.index', ['alert_filter' => 'overdue']))
            ->assertOk()
            ->assertSee('id="selectAllLeadsCheckbox"', false)
            ->assertSee('class="lm-bulk-checkbox lm-lead-row-checkbox"', false)
            ->assertSee('id="leadsBulkActionBar"', false)
            ->assertSee('id="bulkDeleteLeadsModal"', false);

        // Admin selects 5, unchecks 2 (lead2 & lead4), deletes the remaining 3
        $resp = $this->actingAs($admin)
            ->deleteJson(route('leads.bulk-destroy'), [
                'ids' => [$lead1->id, $lead3->id, $lead5->id],
            ]);

        $resp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('deleted_count', 3)
            ->assertJsonPath('message', 'Deleted 3 leads');

        $this->assertDatabaseMissing('leads', ['id' => $lead1->id]);
        $this->assertDatabaseMissing('leads', ['id' => $lead3->id]);
        $this->assertDatabaseMissing('leads', ['id' => $lead5->id]);

        $this->assertDatabaseHas('leads', ['id' => $lead2->id]);
        $this->assertDatabaseHas('leads', ['id' => $lead4->id]);

        // Linked AdLeadEntry stays intact with lead_id safely nulled out
        $adEntry->refresh();
        $this->assertNull($adEntry->lead_id);
    }

    public function test_admin_select_all_filtered_with_exclusions_deletes_only_matching_non_excluded_leads(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 14:00:00', 'Asia/Qatar'));

        $admin = $this->createUserWithRole('admin');
        $today = '2026-12-05';
        $twoDaysAgo = '2026-12-03';

        // 4 Overdue untouched Pending leads
        $overdue1 = $this->createLead('55720001', ['next_followup_date' => $twoDaysAgo, 'needful_done' => null]);
        $overdue2 = $this->createLead('55720002', ['next_followup_date' => $twoDaysAgo, 'needful_done' => null]);
        $overdueSpared = $this->createLead('55720003', ['next_followup_date' => $twoDaysAgo, 'needful_done' => null]);
        $overdue4 = $this->createLead('55720004', ['next_followup_date' => $twoDaysAgo, 'needful_done' => null]);

        // 2 Non-overdue leads (must remain completely untouched when filtering alert_filter=overdue)
        $dueTodayLead = $this->createLead('55720005', ['next_followup_date' => $today, 'needful_done' => null]);
        $contactedPastDue = $this->createLead('55720006', ['next_followup_date' => $twoDaysAgo, 'needful_done' => 'yes']);

        $resp = $this->actingAs($admin)
            ->deleteJson(route('leads.bulk-destroy'), [
                'select_all_filtered' => true,
                'alert_filter' => 'overdue',
                'excluded_ids' => [$overdueSpared->id],
            ]);

        $resp->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('deleted_count', 3)
            ->assertJsonPath('message', 'Deleted 3 leads');

        // 3 non-excluded Overdue leads removed
        $this->assertDatabaseMissing('leads', ['id' => $overdue1->id]);
        $this->assertDatabaseMissing('leads', ['id' => $overdue2->id]);
        $this->assertDatabaseMissing('leads', ['id' => $overdue4->id]);

        // Spared Overdue lead + Due Today + Contacted past-due remain intact
        $this->assertDatabaseHas('leads', ['id' => $overdueSpared->id]);
        $this->assertDatabaseHas('leads', ['id' => $dueTodayLead->id]);
        $this->assertDatabaseHas('leads', ['id' => $contactedPastDue->id]);
    }

    public function test_non_admin_users_do_not_see_bulk_controls_and_receive_403_on_bulk_destroy(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 14:00:00', 'Asia/Qatar'));

        $lead = $this->createLead('55730001');

        $nonAdminCases = [
            'agent' => ['leads' => 'edit'],
            'manager' => ['leads' => 'edit'],
            'salon_manager' => ['leads' => 'edit'],
            'sales_coordinator' => ['leads' => 'edit'],
            'salon_staff' => ['leads' => 'none'],
            'social_media_agent' => ['leads' => 'edit'],
        ];

        foreach ($nonAdminCases as $role => $perms) {
            $user = $this->createUserWithRole($role, [
                'name' => ucfirst($role) . ' User',
                'permissions' => $perms,
            ]);

            // Roles with leads access must NOT see bulk-select checkboxes or controls in HTML
            if (($perms['leads'] ?? 'none') !== 'none') {
                $this->actingAs($user)
                    ->get(route('leads.index', ['tab' => $role === 'social_media_agent' ? 'social_leads' : 'all']))
                    ->assertOk()
                    ->assertDontSee('id="selectAllLeadsCheckbox"', false)
                    ->assertDontSee('lm-lead-row-checkbox', false)
                    ->assertDontSee('id="leadsBulkActionBar"', false)
                    ->assertDontSee('id="bulkDeleteLeadsModal"', false)
                    ->assertDontSee(route('leads.bulk-destroy'), false);
            }

            // Direct call to bulk-destroy MUST return 403 Forbidden
            $this->actingAs($user)
                ->deleteJson(route('leads.bulk-destroy'), [
                    'ids' => [$lead->id],
                ])
                ->assertForbidden();
        }

        // Lead remains completely untouched
        $this->assertDatabaseHas('leads', ['id' => $lead->id]);
    }

    public function test_empty_selection_returns_422_and_bulk_delete_updates_overdue_and_laden_kpi_counts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 14:00:00', 'Asia/Qatar'));

        $admin = $this->createUserWithRole('admin');
        $overdue1 = $this->createLead('55740001', ['next_followup_date' => '2026-12-02', 'needful_done' => null]);
        $overdue2 = $this->createLead('55740002', ['next_followup_date' => '2026-12-03', 'needful_done' => null]);
        $overdue3 = $this->createLead('55740003', ['next_followup_date' => '2026-12-04', 'needful_done' => null]);

        // 1. Empty ids array returns 422 without deleting anything
        $this->actingAs($admin)
            ->deleteJson(route('leads.bulk-destroy'), ['ids' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ids']);

        // 2. select_all_filtered with every matching row excluded returns 422 without deleting anything
        $this->actingAs($admin)
            ->deleteJson(route('leads.bulk-destroy'), [
                'select_all_filtered' => true,
                'alert_filter' => 'overdue',
                'excluded_ids' => [$overdue1->id, $overdue2->id, $overdue3->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ids']);

        $this->assertSame(3, Lead::query()->overdue()->count());

        // 3. Bulk delete 2 of the 3 overdue leads -> Overdue count, sidebar badge & Laden KPI drop from 3 -> 1
        $this->actingAs($admin)
            ->deleteJson(route('leads.bulk-destroy'), [
                'ids' => [$overdue1->id, $overdue2->id],
            ])
            ->assertOk()
            ->assertJsonPath('deleted_count', 2);

        $this->assertSame(1, Lead::query()->overdue()->count());
        $this->assertSame(1, Lead::pendingFollowUpsQuery($admin)->count());

        $leadsResp = $this->actingAs($admin)
            ->get(route('leads.index', ['alert_filter' => 'overdue']))
            ->assertOk()
            ->assertViewHas('overdueCount', 1);
        $this->assertMatchesRegularExpression('/id="sidebarLeadsFollowupBadge"[^>]*>\s*1\s*<\/span>/', $leadsResp->getContent());

        $kpiSc = $this->actingAs($admin)
            ->get(route('kpi.hub', ['month' => '2026-12']))
            ->assertOk()
            ->viewData('scorecard');
        $this->assertSame(1, $kpiSc['laden']['overdue_followups_count']);
    }
}
