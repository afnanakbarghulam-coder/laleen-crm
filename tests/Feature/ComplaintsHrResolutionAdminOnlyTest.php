<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\StaffDeduction;
use App\Models\StaffNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ComplaintsHrResolutionAdminOnlyTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected Service $service;
    protected Staff $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin User',
            'role' => 'admin',
            'email' => 'admin-hr@laleen.test',
            'is_active' => true,
        ]);

        $this->service = Service::create([
            'name' => 'Signature Keratin',
            'category' => 'Hair',
            'price' => 350,
            'duration' => 120,
        ]);

        $this->staff = Staff::create([
            'name' => 'Areeba Stylist',
            'first_name' => 'Areeba',
            'branch' => 'old_airport',
            'bookable' => true,
        ]);
    }

    private function createComplaint(array $overrides = []): StaffComplaint
    {
        $complaint = StaffComplaint::create(array_merge([
            'complaint_date' => '2026-12-08',
            'branch' => 'old_airport',
            'customer_name' => 'Fatima Client',
            'customer_phone' => '+97455112233',
            'service_id' => $this->service->id,
            'category' => 'Service Quality',
            'description' => 'Finish did not match client consultation.',
            'what_happened' => 'Finish did not match client consultation.',
        ], $overrides));

        $complaint->staffMembers()->sync([$this->staff->id]);

        return $complaint;
    }

    public function test_admin_can_submit_and_edit_hr_resolutions_and_values_persist(): void
    {
        $complaint = $this->createComplaint();

        // 1. Admin submits initial HR resolution with Staff Mistake + Deduction + Notice
        $this->actingAs($this->admin)
            ->post(route('complaints.resolve', $complaint), [
                'staff' => [
                    $this->staff->id => [
                        'mistake' => 'yes',
                        'deduction' => 'yes',
                        'deduction_amount' => 75.50,
                        'notice' => '1',
                        'corrective_action' => 'Complete color consultation checklist before every session.',
                    ],
                ],
            ])
            ->assertRedirect(route('staffs.index', ['tab' => 'complaints']));

        $complaint->refresh();
        $this->assertTrue($complaint->is_staff_mistake);
        $this->assertNotNull($complaint->resolved_at);
        $this->assertSame('Y', $complaint->deduction_applied);
        $this->assertSame(75.5, (float) $complaint->deduction_amount);

        $this->assertDatabaseHas('staff_deductions', [
            'complaint_id' => $complaint->id,
            'staff_id' => $this->staff->id,
            'amount' => 75.50,
        ]);
        $this->assertDatabaseHas('staff_notices', [
            'complaint_id' => $complaint->id,
            'staff_id' => $this->staff->id,
            'corrective_actions' => 'Complete color consultation checklist before every session.',
        ]);

        // 2. Admin edits HR resolution via JSON endpoint to No Mistake / No Deduction / No Notice
        $this->actingAs($this->admin)
            ->postJson(route('staff-complaints.resolve', $complaint), [
                'staff' => [
                    $this->staff->id => [
                        'mistake' => 'no',
                        'deduction' => 'no',
                        'notice' => '0',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $complaint->refresh();
        $this->assertFalse($complaint->is_staff_mistake);
        $this->assertNotNull($complaint->resolved_at);
        $this->assertSame('N', $complaint->deduction_applied);
        $this->assertNull($complaint->deduction_amount);
        $this->assertDatabaseMissing('staff_deductions', ['complaint_id' => $complaint->id]);
        $this->assertDatabaseMissing('staff_notices', ['complaint_id' => $complaint->id]);
    }

    public function test_non_admin_roles_receive_403_on_all_hr_resolution_endpoints(): void
    {
        $complaint = $this->createComplaint();

        $nonAdminCases = [
            [
                'role' => 'ops_lead',
                'permissions' => ['staff_management' => 'edit', 'operations' => 'edit'],
            ],
            [
                'role' => 'salon_manager',
                'permissions' => ['staff_management' => 'edit', 'operations' => 'edit'],
            ],
            [
                'role' => 'sales_coordinator',
                'permissions' => ['staff_management' => 'edit', 'operations' => 'edit'],
            ],
            [
                'role' => 'agent',
                'permissions' => ['staff_management' => 'view'],
            ],
            [
                'role' => 'marketing_specialist',
                'permissions' => ['staff_management' => 'view'],
            ],
        ];

        $resolvePayload = [
            'staff' => [
                $this->staff->id => [
                    'mistake' => 'yes',
                    'deduction' => 'yes',
                    'deduction_amount' => 100,
                    'notice' => '1',
                    'corrective_action' => 'Unauthorized attempt.',
                ],
            ],
        ];

        $noticePayload = [
            'staff_ids' => [$this->staff->id],
            'type' => 'Written Warning',
            'subject' => 'Unauthorized Notice',
            'summary' => 'Should be blocked.',
        ];

        foreach ($nonAdminCases as $index => $case) {
            $user = User::factory()->create([
                'role' => $case['role'],
                'email' => "nonadmin-{$case['role']}-{$index}@laleen.test",
                'permissions' => $case['permissions'],
                'is_active' => true,
            ]);

            // Web & JSON resolve routes
            $this->actingAs($user)
                ->post(route('complaints.resolve', $complaint), $resolvePayload)
                ->assertForbidden();

            $this->actingAs($user)
                ->postJson(route('complaints.resolve', $complaint), $resolvePayload)
                ->assertForbidden();

            $this->actingAs($user)
                ->post(route('staff-complaints.resolve', $complaint), $resolvePayload)
                ->assertForbidden();

            $this->actingAs($user)
                ->postJson(route('staff-complaints.resolve', $complaint), $resolvePayload)
                ->assertForbidden();

            // Notice generation & AI draft routes
            $this->actingAs($user)
                ->postJson(route('staff-complaints.generate-notice', $complaint), $noticePayload)
                ->assertForbidden();

            $this->actingAs($user)
                ->postJson(route('staff-complaints.draft-notice-ai', $complaint), [])
                ->assertForbidden();
        }

        // Complaint remains completely untouched
        $complaint->refresh();
        $this->assertNull($complaint->is_staff_mistake);
        $this->assertNull($complaint->resolved_at);
        $this->assertSame('N', $complaint->deduction_applied);
        $this->assertNull($complaint->deduction_amount);
        $this->assertDatabaseCount('staff_deductions', 0);
        $this->assertDatabaseCount('staff_notices', 0);
    }

    public function test_non_admin_cannot_overwrite_hr_resolution_via_general_complaint_update_or_store(): void
    {
        $complaint = $this->createComplaint();

        // Admin resolves the complaint first
        $this->actingAs($this->admin)
            ->post(route('complaints.resolve', $complaint), [
                'staff' => [
                    $this->staff->id => [
                        'mistake' => 'yes',
                        'deduction' => 'yes',
                        'deduction_amount' => 120,
                        'notice' => '1',
                        'corrective_action' => 'Admin-set coaching step.',
                    ],
                ],
            ])
            ->assertRedirect();

        $complaint->refresh();
        $originalResolvedAt = $complaint->resolved_at?->toDateTimeString();

        $opsLead = User::factory()->create([
            'role' => 'ops_lead',
            'email' => 'ops-edit@laleen.test',
            'permissions' => ['staff_management' => 'edit', 'operations' => 'edit'],
            'is_active' => true,
        ]);

        // 1. Modal edit payload with smuggled HR fields -> allowed fields save, HR fields stay intact
        $this->actingAs($opsLead)
            ->put(route('staff-complaints.update', $complaint), [
                'what_happened' => 'Updated incident description from branch manager.',
                'corrective_action' => 'Manager added follow-up note.',
                'manager_feedback' => 'Client was called and offered a complimentary touch-up.',
                'is_staff_mistake' => 0,
                'staff_mistake' => 'no',
                'deduction' => 'no',
                'deduction_applied' => 'N',
                'deduction_amount' => 0,
                'notice' => '0',
                'hr_resolution' => 'cleared',
                'resolutions' => [],
                'resolved_at' => null,
            ])
            ->assertRedirect(route('staffs.index', ['tab' => 'complaints']));

        $complaint->refresh();
        $this->assertSame('Updated incident description from branch manager.', $complaint->what_happened);
        $this->assertSame('Client was called and offered a complimentary touch-up.', $complaint->manager_feedback);
        $this->assertTrue($complaint->is_staff_mistake);
        $this->assertSame('Y', $complaint->deduction_applied);
        $this->assertSame(120.0, (float) $complaint->deduction_amount);
        $this->assertSame($originalResolvedAt, $complaint->resolved_at?->toDateTimeString());
        $this->assertDatabaseHas('staff_deductions', ['complaint_id' => $complaint->id, 'amount' => 120]);
        $this->assertDatabaseHas('staff_notices', ['complaint_id' => $complaint->id, 'corrective_actions' => 'Admin-set coaching step.']);

        // 2. Full complaint update payload with staff_ids + smuggled HR fields -> allowed fields save, HR fields & synced deductions stay intact
        $this->actingAs($opsLead)
            ->putJson(route('staff-complaints.update', $complaint), [
                'staff_ids' => [$this->staff->id],
                'complaint_date' => '2026-12-08',
                'branch' => 'old_airport',
                'customer_name' => 'Fatima Client',
                'service_id' => $this->service->id,
                'category' => 'Service Quality',
                'what_happened' => 'Full edit incident update by ops lead.',
                'is_staff_mistake' => false,
                'deduction_applied' => 'N',
                'deduction_amount' => 0,
                'resolved_at' => null,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $complaint->refresh();
        $this->assertSame('Full edit incident update by ops lead.', $complaint->what_happened);
        $this->assertTrue($complaint->is_staff_mistake);
        $this->assertSame('Y', $complaint->deduction_applied);
        $this->assertSame(120.0, (float) $complaint->deduction_amount);
        $this->assertDatabaseHas('staff_deductions', ['complaint_id' => $complaint->id, 'amount' => 120]);
        $this->assertDatabaseHas('staff_notices', ['complaint_id' => $complaint->id, 'corrective_actions' => 'Admin-set coaching step.']);

        // 3. Direct PUT attempting ONLY HR Resolution fields -> 403 Forbidden
        $this->actingAs($opsLead)
            ->putJson(route('staff-complaints.update', $complaint), [
                'is_staff_mistake' => false,
                'deduction_applied' => 'N',
                'deduction_amount' => 0,
            ])
            ->assertForbidden();

        // 4. Non-admin store cannot pre-set is_staff_mistake or deduction fields
        $this->actingAs($opsLead)
            ->postJson(route('staff-complaints.store'), [
                'staff_ids' => [$this->staff->id],
                'complaint_date' => '2026-12-09',
                'branch' => 'old_airport',
                'customer_name' => 'Noor Client',
                'service_id' => $this->service->id,
                'category' => 'Wait Time',
                'what_happened' => 'Client waited 25 minutes.',
                'is_staff_mistake' => true,
                'deduction_applied' => 'Y',
                'deduction_amount' => 90,
            ])
            ->assertOk();

        $logged = StaffComplaint::where('customer_name', 'Noor Client')->firstOrFail();
        $this->assertNull($logged->is_staff_mistake);
        $this->assertNull($logged->resolved_at);
        $this->assertSame('N', $logged->deduction_applied);
        $this->assertNull($logged->deduction_amount);
    }

    public function test_complaints_page_shows_interactive_hr_controls_for_admin_and_readonly_summary_for_non_admins(): void
    {
        $resolvedComplaint = $this->createComplaint([
            'customer_name' => 'Resolved Client',
            'complaint_date' => '2026-12-07',
        ]);
        $this->actingAs($this->admin)
            ->post(route('complaints.resolve', $resolvedComplaint), [
                'staff' => [
                    $this->staff->id => [
                        'mistake' => 'yes',
                        'deduction' => 'yes',
                        'deduction_amount' => 50,
                        'notice' => '1',
                        'corrective_action' => 'Review consultation steps with manager.',
                    ],
                ],
            ])
            ->assertRedirect();

        $pendingComplaint = $this->createComplaint([
            'customer_name' => 'Pending Client',
            'complaint_date' => '2026-12-08',
        ]);

        // 1. Admin sees full interactive HR Resolution controls
        $adminHtml = $this->actingAs($this->admin)
            ->get(route('staffs.index', ['tab' => 'complaints']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Save Resolutions', $adminHtml);
        $this->assertStringContainsString('Edit HR Resolution', $adminHtml);
        $this->assertStringContainsString(route('complaints.resolve', $pendingComplaint->id), $adminHtml);
        $this->assertStringContainsString('name="staff[' . $this->staff->id . '][mistake]"', $adminHtml);
        $this->assertStringContainsString('id="generateNoticeModal"', $adminHtml);
        $this->assertStringContainsString('const CAN_MANAGE_HR_RESOLUTION = true;', $adminHtml);

        // 2. Non-admin WITH staff_management edit (ops_lead) & non-admin WITH view (salon_manager)
        $nonAdmins = [
            User::factory()->create([
                'role' => 'ops_lead',
                'email' => 'ops-view@laleen.test',
                'permissions' => ['staff_management' => 'edit', 'operations' => 'edit'],
                'is_active' => true,
            ]),
            User::factory()->create([
                'role' => 'salon_manager',
                'email' => 'manager-view@laleen.test',
                'permissions' => ['staff_management' => 'view'],
                'is_active' => true,
            ]),
        ];

        foreach ($nonAdmins as $user) {
            $html = $this->actingAs($user)
                ->get(route('staffs.index', ['tab' => 'complaints']))
                ->assertOk()
                ->getContent();

            // Clean read-only summary + Admin Only badge visible
            $this->assertStringContainsString('Admin Only', $html);
            $this->assertStringContainsString('Pending Admin Review', $html);
            $this->assertStringContainsString('Areeba Stylist', $html);
            $this->assertStringContainsString('QAR 50.00', $html);
            $this->assertStringContainsString('Issued', $html);
            $this->assertStringContainsString('View Generated Staff Notice', $html);
            $this->assertStringContainsString('const CAN_MANAGE_HR_RESOLUTION = false;', $html);

            // ZERO editable HR Resolution controls, forms, or buttons in HTML
            $this->assertStringNotContainsString('Save Resolutions', $html);
            $this->assertStringNotContainsString('Edit HR Resolution', $html);
            $this->assertStringNotContainsString(route('complaints.resolve', $pendingComplaint->id), $html);
            $this->assertStringNotContainsString(route('complaints.resolve', $resolvedComplaint->id), $html);
            $this->assertStringNotContainsString('name="staff[' . $this->staff->id . '][mistake]"', $html);
            $this->assertStringNotContainsString('id="generateNoticeModal"', $html);
        }

        // Confirm ops_lead (with staff_management=edit) STILL retains general incident Edit button
        $opsHtml = $this->actingAs($nonAdmins[0])
            ->get(route('staffs.index', ['tab' => 'complaints']))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString("openEditComplaintModal({$pendingComplaint->id})", $opsHtml);
    }
}
