<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ComplaintsBranchFilterAndTotalsTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::factory()->create([
            'name' => 'Admin Boss',
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    private function makeComplaint(array $attributes): StaffComplaint
    {
        $detail = $attributes['what_happened'] ?? ($attributes['description'] ?? 'Service feedback detail.');

        return StaffComplaint::create(array_merge([
            'complaint_date' => '2026-12-03',
            'branch' => 'old_airport',
            'customer_name' => 'Guest Client',
            'category' => 'Service Quality',
            'description' => $detail,
            'what_happened' => $detail,
        ], $attributes));
    }

    public function test_unfiltered_complaints_display_exact_singular_and_plural_totals_and_minimal_header(): void
    {
        $admin = $this->createAdmin();

        // 0 complaints
        $zeroResp = $this->actingAs($admin)
            ->get(route('staffs.index', ['tab' => 'complaints']))
            ->assertOk()
            ->assertViewHas('totalComplaintsCount', 0)
            ->assertViewHas('filteredComplaintsCount', 0);

        $zeroResp->assertSee('Complaints & Feedback')
            ->assertSee('Total: 0 complaints')
            ->assertSee('Log Complaint')
            ->assertDontSee('Click any incident row to expand its Full Incident Detail')
            ->assertDontSee('id="complaintsResetFilterLink"', false);

        // 1 complaint -> singular "1 complaint"
        $c1 = $this->makeComplaint([
            'complaint_date' => '2026-12-03',
            'branch' => 'old_airport',
            'customer_name' => 'Aisha Guest',
            'category' => 'Service Quality',
            'what_happened' => 'Wait took longer than expected.',
        ]);

        $oneResp = $this->actingAs($admin)
            ->get(route('staffs.index', ['tab' => 'complaints']))
            ->assertOk()
            ->assertViewHas('totalComplaintsCount', 1)
            ->assertViewHas('filteredComplaintsCount', 1);

        $oneResp->assertSee('Total: 1 complaint')
            ->assertSee('Aisha Guest')
            ->assertSee('Full Incident Detail')
            ->assertSee('id="complaint-details-' . $c1->id . '"', false);
    }

    public function test_branch_filter_matches_canonical_and_legacy_variants_and_displays_branch_and_overall_totals(): void
    {
        $admin = $this->createAdmin();

        $this->makeComplaint([
            'complaint_date' => '2026-12-01',
            'branch' => 'old_airport',
            'customer_name' => 'Old Airport One',
            'category' => 'Service Quality',
            'what_happened' => 'Blowdry timing issue.',
        ]);

        // Legacy whitespace / display label variant for Old Airport
        $this->makeComplaint([
            'complaint_date' => '2026-12-02',
            'branch' => ' Old Airport ',
            'customer_name' => 'Old Airport Legacy',
            'category' => 'Wait Time',
            'what_happened' => 'Delayed check-in.',
        ]);

        $this->makeComplaint([
            'complaint_date' => '2026-12-03',
            'branch' => 'wakrah',
            'customer_name' => 'Wakrah Canonical',
            'category' => 'Pricing / Billing',
            'what_happened' => 'Invoice question.',
        ]);

        // Legacy slug variant for Al Wakrah
        $this->makeComplaint([
            'complaint_date' => '2026-12-04',
            'branch' => 'al_wakrah',
            'customer_name' => 'Wakrah Legacy',
            'category' => 'Other',
            'what_happened' => 'Parking guidance feedback.',
        ]);

        // Unfiltered shows all 4
        $this->actingAs($admin)
            ->get(route('staffs.index', ['tab' => 'complaints']))
            ->assertOk()
            ->assertViewHas('totalComplaintsCount', 4)
            ->assertViewHas('filteredComplaintsCount', 4)
            ->assertSee('Total: 4 complaints');

        // Filtered by Old Airport
        $oaResp = $this->actingAs($admin)
            ->get(route('staffs.index', ['tab' => 'complaints', 'complaints_branch' => 'old_airport']))
            ->assertOk()
            ->assertViewHas('complaintsBranchFilter', 'old_airport')
            ->assertViewHas('totalComplaintsCount', 4)
            ->assertViewHas('filteredComplaintsCount', 2);

        $oaResp->assertSee('Old Airport: 2 complaints (4 total)')
            ->assertSee('Old Airport One')
            ->assertSee('Old Airport Legacy')
            ->assertDontSee('Wakrah Canonical')
            ->assertDontSee('Wakrah Legacy')
            ->assertSee('id="complaintsResetFilterLink"', false);

        // Filtered by Al Wakrah (also testing display-label input normalization)
        $wkResp = $this->actingAs($admin)
            ->get(route('staffs.index', ['tab' => 'complaints', 'complaints_branch' => 'Al Wakrah']))
            ->assertOk()
            ->assertViewHas('complaintsBranchFilter', 'wakrah')
            ->assertViewHas('totalComplaintsCount', 4)
            ->assertViewHas('filteredComplaintsCount', 2);

        $wkResp->assertSee('Al Wakrah: 2 complaints (4 total)')
            ->assertSee('Wakrah Canonical')
            ->assertSee('Wakrah Legacy')
            ->assertDontSee('Old Airport One')
            ->assertDontSee('Old Airport Legacy');
    }

    public function test_combined_filters_and_pagination_preserve_branch_param_and_report_true_full_counts(): void
    {
        $admin = $this->createAdmin();

        $staffSara = Staff::create([
            'name' => 'Sara Stylist',
            'role' => 'Stylist',
            'branch' => 'old_airport',
            'bookable' => true,
        ]);

        $staffMona = Staff::create([
            'name' => 'Mona Specialist',
            'role' => 'Specialist',
            'branch' => 'wakrah',
            'bookable' => true,
        ]);

        // Seed 18 Old Airport complaints (spans 2 pages at 15 per page) + 3 Al Wakrah complaints = 21 total
        $targetComplaint = null;
        for ($i = 1; $i <= 18; $i++) {
            $c = $this->makeComplaint([
                'complaint_date' => $i === 1 ? '2026-12-04' : '2026-11-20',
                'branch' => 'old_airport',
                'customer_name' => $i === 1 ? 'VIP Nadia Target' : "Old Airport Client {$i}",
                'category' => 'Service Quality',
                'what_happened' => "Incident detail {$i}",
            ]);
            if ($i === 1) {
                $c->staffMembers()->attach($staffSara->id);
                $targetComplaint = $c;
            }
        }

        for ($j = 1; $j <= 3; $j++) {
            $wc = $this->makeComplaint([
                'complaint_date' => '2026-12-04',
                'branch' => 'wakrah',
                'customer_name' => "Wakrah Client {$j}",
                'category' => 'Wait Time',
                'what_happened' => "Wakrah detail {$j}",
            ]);
            $wc->staffMembers()->attach($staffMona->id);
        }

        // 1. Page 1 of Old Airport reports FULL filtered total (18), NOT just page count (15), and preserves complaints_branch in page 2 link
        $page1 = $this->actingAs($admin)
            ->get(route('staffs.index', ['tab' => 'complaints', 'complaints_branch' => 'old_airport']))
            ->assertOk()
            ->assertViewHas('totalComplaintsCount', 21)
            ->assertViewHas('filteredComplaintsCount', 18);

        $page1->assertSee('Old Airport: 18 complaints (21 total)')
            ->assertSee('complaints_branch=old_airport', false)
            ->assertSee('complaints_page=2', false)
            ->assertDontSee('Wakrah Client 1');
        $this->assertCount(15, $page1->viewData('complaints')->items());

        // 2. Page 2 of Old Airport returns remaining 3 rows while maintaining the exact 18 / 21 counts
        $page2 = $this->actingAs($admin)
            ->get(route('staffs.index', [
                'tab' => 'complaints',
                'complaints_branch' => 'old_airport',
                'complaints_page' => 2,
            ]))
            ->assertOk()
            ->assertViewHas('totalComplaintsCount', 21)
            ->assertViewHas('filteredComplaintsCount', 18);

        $page2->assertSee('Old Airport: 18 complaints (21 total)');
        $this->assertCount(3, $page2->viewData('complaints')->items());

        // 3. Combined branch + staff + from/to + search returns strictly 1 row and displays "Old Airport: 1 of 21 total"
        $combined = $this->actingAs($admin)
            ->get(route('staffs.index', [
                'tab' => 'complaints',
                'complaints_branch' => 'old_airport',
                'complaints_staff' => $staffSara->id,
                'complaints_from' => '2026-12-01',
                'complaints_to' => '2026-12-05',
                'complaints_search' => $targetComplaint->reference_number,
            ]))
            ->assertOk()
            ->assertViewHas('totalComplaintsCount', 21)
            ->assertViewHas('filteredComplaintsCount', 1);

        $combined->assertSee('Old Airport: 1 of 21 total')
            ->assertSee('VIP Nadia Target')
            ->assertDontSee('Old Airport Client 2')
            ->assertDontSee('Wakrah Client 1');

        // 4. Non-branch filter only (search without branch) displays "Showing 1 of 21 total"
        $searchOnly = $this->actingAs($admin)
            ->get(route('staffs.index', [
                'tab' => 'complaints',
                'complaints_search' => 'VIP Nadia Target',
            ]))
            ->assertOk()
            ->assertViewHas('totalComplaintsCount', 21)
            ->assertViewHas('filteredComplaintsCount', 1);

        $searchOnly->assertSee('Showing 1 of 21 total')
            ->assertSee('VIP Nadia Target');
    }
}
