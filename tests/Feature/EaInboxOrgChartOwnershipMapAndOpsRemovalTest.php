<?php

namespace Tests\Feature;

use App\Models\EaExecutiveMemory;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\OpsActionItem;
use App\Models\Staff;
use App\Models\User;
use App\Services\Ea\EaManagementTriggerService;
use App\Services\Ea\EaPreCallBriefBuilder;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\LaleenCommandCenterService;
use App\Services\OpsAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class EaInboxOrgChartOwnershipMapAndOpsRemovalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $ahana;
    private User $rhea;
    private User $laden;
    private User $zoya;
    private User $areeba;
    private User $ayan;
    private User $minal;
    private User $shaukat;
    private Staff $ahanaStaff;
    private Staff $oaStylist;
    private Staff $wkStylist;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Afnan',
            'email' => 'afnan@laleen.qa',
            'role' => 'admin',
            'additional_roles' => ['social_media_editor'],
            'is_active' => true,
        ]);

        $this->ahana = User::factory()->create([
            'name' => 'Ahana Sharma',
            'email' => 'ahana@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('salon_manager'),
        ]);

        $this->rhea = User::factory()->create([
            'name' => 'Rhea Jacob',
            'email' => 'rhea@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('salon_manager'),
        ]);

        $this->laden = User::factory()->create([
            'name' => 'Laden Coordinator',
            'email' => 'laden@laleen.qa',
            'role' => 'sales_coordinator',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('sales_coordinator'),
        ]);

        $this->zoya = User::factory()->create([
            'name' => 'Zoya Agent',
            'email' => 'zoya@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('agent'),
        ]);

        $this->areeba = User::factory()->create([
            'name' => 'Areeba Agent',
            'email' => 'areeba@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('agent'),
        ]);

        $this->ayan = User::factory()->create([
            'name' => 'Ayan Ads',
            'email' => 'ayan@laleen.qa',
            'role' => 'marketing_specialist',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('marketing_specialist'),
        ]);

        $this->minal = User::factory()->create([
            'name' => 'Minal Abid Hussain',
            'email' => 'minal@laleen.qa',
            'role' => 'social_media_agent',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('social_media_agent'),
        ]);

        $this->shaukat = User::factory()->create([
            'name' => 'Shaukat Legal',
            'email' => 'shaukat@laleen.qa',
            'role' => 'legal_team',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('legal_team'),
        ]);

        $this->ahanaStaff = Staff::create([
            'name' => 'Ahana Sharma',
            'branch' => 'old_airport',
            'employment_type' => 'Salon Manager',
            'is_remote' => false,
            'bookable' => false,
            'user_id' => $this->ahana->id,
        ]);

        Staff::create([
            'name' => 'Rhea Jacob',
            'branch' => 'wakrah',
            'employment_type' => 'Salon Manager',
            'is_remote' => false,
            'bookable' => false,
            'user_id' => $this->rhea->id,
        ]);

        $this->oaStylist = Staff::create([
            'name' => 'Maya Stylist',
            'branch' => 'old_airport',
            'employment_type' => 'full_time',
            'is_remote' => false,
            'bookable' => true,
        ]);

        $this->wkStylist = Staff::create([
            'name' => 'Nadia Nail Tech',
            'branch' => 'wakrah',
            'employment_type' => 'part_time',
            'is_remote' => false,
            'bookable' => true,
        ]);
    }

    // =========================================================================
    // 1. TEAM OVERSIGHT NAVIGATION CLEANUP
    // =========================================================================

    public function test_team_oversight_navigation_removes_duplicate_escalations_tab_and_manual_trigger_buttons(): void
    {
        $resp = $this->actingAs($this->admin)
            ->get(route('command-center.index', ['tab' => 'oversight']))
            ->assertOk();

        // Retains Live Team Inbox + Simulator mode tabs and single Escalations filter pill inside left rail
        $resp->assertSee('Live Team Inbox');
        $resp->assertSee('Simulator');
        $resp->assertSee('status=escalations', false);

        // Removes duplicate Escalations top-mode tab and manual trigger buttons
        $resp->assertDontSee('view=escalations', false);
        $resp->assertDontSee('Morning Briefs');
        $resp->assertDontSee('Midday SLA');
        $resp->assertDontSee('Escalation Sweep');
    }

    // =========================================================================
    // 2. EXECUTIVE MEMORY — VOICE AUTO-CAPTURE ONLY
    // =========================================================================

    public function test_executive_memory_modal_is_voice_auto_capture_only_with_expire_and_delete(): void
    {
        // Route for manual creation is removed
        $this->assertFalse(Route::has('ai-ea.memories.store'));
        $this->actingAs($this->admin)
            ->postJson('/ai-ea/memories', [
                'category' => 'owner_directive',
                'content' => 'Manual creation disabled.',
            ])
            ->assertStatus(405);

        // Empty state copy explicitly references Live Voice sessions only & hides manual add form
        EaExecutiveMemory::query()->delete();
        $emptyResp = $this->actingAs($this->admin)
            ->get(route('command-center.index'))
            ->assertOk();

        $emptyResp->assertSee('executiveMemoryModal', false);
        $emptyResp->assertSee('automatically captured from');
        $emptyResp->assertSee('Live Voice');
        $emptyResp->assertDontSee('eaMemAddForm', false);
        $emptyResp->assertDontSee('Save Memory');
        $emptyResp->assertDontSee('Durable Fact or Directive');

        // Seed a Voice-captured memory -> renders in read-only list with 1-click Expire & Delete
        $mem = EaExecutiveMemory::create([
            'category' => EaExecutiveMemory::CATEGORY_OWNER_DIRECTIVE,
            'subject' => 'Old Airport',
            'content' => 'Escalate any same-day POS gap above 300 QAR directly to Ahana.',
            'source' => EaExecutiveMemory::SOURCE_LIVE_VOICE,
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)
            ->get(route('command-center.index'))
            ->assertOk()
            ->assertSee('Escalate any same-day POS gap above 300 QAR directly to Ahana.')
            ->assertSee('Expire')
            ->assertSee('Delete');

        $this->actingAs($this->admin)
            ->patchJson(route('ai-ea.memories.expire', $mem))
            ->assertOk()
            ->assertJsonPath('expired', true);

        $this->actingAs($this->admin)
            ->deleteJson(route('ai-ea.memories.destroy', $mem))
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertDatabaseMissing('ea_executive_memories', ['id' => $mem->id]);
    }

    // =========================================================================
    // 3. STAFF PROFILE `EA INBOX` TAB & DIRECT ROUTING
    // =========================================================================

    public function test_staff_profile_ea_inbox_tab_displays_unread_badge_threads_and_accepts_replies(): void
    {
        $now = Carbon::create(2026, 12, 29, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        try {
            $ahanaThread = EaManagementThread::create([
                'staff_user_id' => $this->ahana->id,
                'category' => EaManagementThread::CATEGORY_POS_AUDIT,
                'title' => 'Reconcile Old Airport 0 QAR checkouts',
                'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
                'priority' => EaManagementThread::PRIORITY_HIGH,
                'due_at' => $now->copy()->addHours(2),
                'last_ea_message_at' => $now->copy()->subMinutes(10),
                'is_test' => false,
            ]);
            EaManagementMessage::create([
                'thread_id' => $ahanaThread->id,
                'sender_type' => EaManagementMessage::SENDER_EA,
                'body' => 'Hi Ahana — please reconcile all unpaid checkouts before EOD.',
            ]);

            // Other staff thread & test thread MUST NOT appear in Ahana's Profile EA Inbox
            EaManagementThread::create([
                'staff_user_id' => $this->rhea->id,
                'category' => EaManagementThread::CATEGORY_POS_AUDIT,
                'title' => 'RHEA PRIVATE AL WAKRAH THREAD',
                'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
                'priority' => EaManagementThread::PRIORITY_HIGH,
                'is_test' => false,
            ]);
            EaManagementThread::create([
                'staff_user_id' => $this->ahana->id,
                'category' => EaManagementThread::CATEGORY_POS_AUDIT,
                'title' => 'SIMULATOR TEST THREAD HIDDEN',
                'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
                'priority' => EaManagementThread::PRIORITY_HIGH,
                'is_test' => true,
            ]);

            // Self-service `/my-profile?tab=ea_inbox` shows tab pill, live unread count badge (1), and thread
            $selfResp = $this->actingAs($this->ahana)
                ->get('/my-profile?tab=ea_inbox')
                ->assertOk()
                ->assertSee('EA Inbox')
                ->assertSee('Reconcile Old Airport 0 QAR checkouts')
                ->assertSee('Hi Ahana — please reconcile all unpaid checkouts before EOD.')
                ->assertDontSee('RHEA PRIVATE AL WAKRAH THREAD')
                ->assertDontSee('SIMULATOR TEST THREAD HIDDEN');

            // Sidebar EA link for staff routes directly to Profile EA Inbox tab
            $selfResp->assertSee('/my-profile?tab=ea_inbox', false);
            $this->assertSame(1, (int) $selfResp->viewData('eaInboxUnreadCount'));

            // Direct link `/ea-management/threads/{id}` redirects cleanly into Profile EA Inbox tab
            $this->actingAs($this->ahana)
                ->get(route('ea-management.show', $ahanaThread))
                ->assertRedirect(route('portal.profile', ['tab' => 'ea_inbox', 'thread' => $ahanaThread->id]));

            // Admin preview via Staff model (`/staff-portal-preview/{staff}?tab=ea_inbox`) works
            $this->actingAs($this->admin)
                ->get(route('portal.admin-preview', ['staff' => $this->ahanaStaff->id, 'tab' => 'ea_inbox']))
                ->assertOk()
                ->assertSee('Reconcile Old Airport 0 QAR checkouts');

            // Admin preview via User model (`/staff-portal-preview/user/{user}?tab=ea_inbox`) works for remote staff without Staff row
            EaManagementThread::create([
                'staff_user_id' => $this->laden->id,
                'category' => EaManagementThread::CATEGORY_MONTHLY_PREP,
                'title' => 'Monthly Promo Readiness Audit',
                'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
                'priority' => EaManagementThread::PRIORITY_HIGH,
                'is_test' => false,
            ]);
            $this->actingAs($this->admin)
                ->get(route('portal.admin-preview-user', ['user' => $this->laden->id, 'tab' => 'ea_inbox']))
                ->assertOk()
                ->assertSee('Monthly Promo Readiness Audit');

            // Non-admin blocked from admin-preview-user
            $this->actingAs($this->zoya)
                ->get(route('portal.admin-preview-user', ['user' => $this->laden->id, 'tab' => 'ea_inbox']))
                ->assertForbidden();
        } finally {
            Carbon::setTestNow();
        }
    }

    // =========================================================================
    // 4. `OWNERSHIP MAP` TAB IN EXECUTIVE KPI DASHBOARD (`/kpis`)
    // =========================================================================

    public function test_kpi_hub_includes_ownership_map_tab_next_to_legal_team_with_all_owners(): void
    {
        $resp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['team' => 'ownership_map']))
            ->assertOk();

        $html = $resp->getContent();
        $legalPos = strpos($html, 'data-team-filter="legal"');
        $mapPos = strpos($html, 'data-team-filter="ownership_map"');
        $this->assertNotFalse($legalPos);
        $this->assertNotFalse($mapPos);
        $this->assertGreaterThan($legalPos, $mapPos, 'Ownership Map pill must appear immediately after Legal Team.');

        $resp->assertSee('Ownership Map')
            ->assertSee('Non-KPI Operational Ownership Map')
            ->assertSee('Laden')
            ->assertSee('Ayan')
            ->assertSee('Ahana Sharma &amp; Rhea Jacob', false)
            ->assertSee('Offer Readiness:')
            ->assertSee('Make sure every active offer has its graphic post and Offer Workflow ready in the CRM before ads go live.')
            ->assertSee('Google Reviews (Old Airport &amp; Al Wakrah):', false)
            ->assertSee('Checked by EA every Mon &amp; Thu at 10:00 AM AST.', false)
            ->assertSee('Backup Chat Coverage:')
            ->assertSee('Weekend CRM Coverage (Fri–Sat):')
            ->assertSee('Hiring &amp; Recruitment:', false)
            ->assertSee('schedule interviews with Afnan or Sundus.')
            ->assertSee('Marketing Coordination (with Ayan):')
            ->assertSee('Ad &amp; Content Scripts:', false)
            ->assertSee('Prepare scripts for paid ads and supporting content.')
            ->assertSee('Budget Allocation &amp; Monthly Tracking:', false)
            ->assertSee('Assign budgets to ad campaigns and monitor overall monthly ad spend against the monthly budget.')
            ->assertSee('Creative Testing &amp; Scaling:', false)
            ->assertSee('Continuously test ad creatives and scale winning ads.')
            ->assertSee('Ads Performance Analysis:')
            ->assertSee('Analyze live ad performance metrics (CPL, CTR, spend efficiency, and campaign results) to guide optimization.')
            ->assertSee('Sales Coordination (with Laden):')
            ->assertSee('Coordinate with the Sales Coordinator on lead conversion and bookings—using real conversion and objection feedback to optimize targeting, scripts, and creatives.')
            ->assertDontSee('Offer ad readiness, pre-launch creative/tracking verification, and monthly ad research')
            ->assertSee('Front-desk POS checkout discipline')
            ->assertSee('24th of every month');
    }

    // =========================================================================
    // 5. `ORG CHART` SUB-TAB IN `STAFF MANAGEMENT -> DIRECTORY & PROFILES`
    // =========================================================================

    public function test_staff_directory_org_chart_displays_live_active_hierarchy_and_excludes_inactive_users(): void
    {
        // Seed inactive & retired accounts that MUST NOT appear on the Org Chart
        User::factory()->create([
            'name' => 'Retired Ex-Manager',
            'email' => 'retired@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => false,
        ]);
        User::factory()->create([
            'name' => 'Arbab Legacy',
            'email' => 'arbab.legacy@laleen.qa',
            'role' => 'ops_lead',
            'is_active' => true,
        ]);

        // Seed an unread EA Inbox thread for Minal so her live EA Inbox unread badge renders on the Org Chart
        EaManagementThread::create([
            'staff_user_id' => $this->minal->id,
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'title' => 'Confirm weekly influencer outreach pipeline',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'is_test' => false,
        ]);

        $resp = $this->actingAs($this->admin)
            ->get(route('staffs.index', ['tab' => 'org_chart']))
            ->assertOk();

        $resp->assertSee('Org Chart')
            ->assertSee('Executive Leadership')
            ->assertSee('Laleen EA')
            ->assertSee('AI Chief of Staff')
            ->assertSee('Afnan')
            ->assertSee('Sundus')
            ->assertSee('Co-Owner')
            ->assertSee('Ahana Sharma')
            ->assertSee('Maya Stylist')
            ->assertSee('Rhea Jacob')
            ->assertSee('Nadia Nail Tech')
            ->assertSee('Laden Coordinator')
            ->assertSee('Zoya Agent')
            ->assertSee('Areeba Agent')
            ->assertSee('Ayan Ads')
            ->assertSee('Social Media')
            ->assertSee('Minal Abid Hussain')
            ->assertSee('Social Media Agent')
            ->assertSee('Shaukat Legal')
            ->assertDontSee('Retired Ex-Manager');

        // Confirm 3-tier vertical hierarchy order: Tier 1 (Executive) -> Tier 2 (Laleen EA Bridge) -> Tier 3 (5 Departments)
        $html = $resp->getContent();
        $tier1Pos = strpos($html, 'data-org-tier="executive"');
        $tier2Pos = strpos($html, 'data-org-tier="operations-bridge"');
        $tier3Pos = strpos($html, 'data-org-tier="departments"');
        $this->assertNotFalse($tier1Pos);
        $this->assertNotFalse($tier2Pos);
        $this->assertNotFalse($tier3Pos);
        $this->assertLessThan($tier2Pos, $tier1Pos, 'Tier 1 Executive Leadership must render above Tier 2 Operations Bridge.');
        $this->assertLessThan($tier3Pos, $tier2Pos, 'Tier 2 Laleen EA Operations Bridge must render above Tier 3 Departments.');

        // Confirm Org Chart payload strictly excludes both inactive and retired legacy accounts
        // AND normalizes raw employment slugs (`full_time`, `part_time`) to `Salon Staff`
        $orgChartData = $resp->viewData('orgChartData');
        $this->assertSame('Sundus', $orgChartData['leadership'][1]['name'] ?? null);
        $this->assertSame('S', $orgChartData['leadership'][1]['initials'] ?? null);
        $this->assertSame('Co-Owner', $orgChartData['leadership'][1]['role_label'] ?? null);
        $this->assertCount(6, $orgChartData['departments'] ?? []);
        $smDept = collect($orgChartData['departments'])->firstWhere('key', 'social_media');
        $this->assertNotNull($smDept);
        $this->assertSame('Minal Abid Hussain', $smDept['lead']['name'] ?? null);
        $this->assertSame('Social Media Agent', $smDept['lead']['role_label'] ?? null);
        $this->assertSame(1, (int) ($smDept['lead']['ea_unread'] ?? 0));
        $this->assertSame(route('portal.admin-preview-user', ['user' => $this->minal->id]), $smDept['lead']['profile_url'] ?? null);
        $orgChartJson = json_encode($orgChartData, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Retired Ex-Manager', $orgChartJson);
        $this->assertStringNotContainsString('Arbab Legacy', $orgChartJson);
        $this->assertStringNotContainsString('full_time', $orgChartJson);
        $this->assertStringNotContainsString('part_time', $orgChartJson);
        $this->assertStringContainsString('"role_label":"Salon Staff"', $orgChartJson);
        $this->assertStringContainsString('Ahana Sharma', $orgChartJson);
        $this->assertStringContainsString('Maya Stylist', $orgChartJson);
        $this->assertStringContainsString('Rhea Jacob', $orgChartJson);
        $this->assertStringContainsString('Nadia Nail Tech', $orgChartJson);
        $this->assertStringContainsString('Laden Coordinator', $orgChartJson);
        $this->assertStringContainsString('Zoya Agent', $orgChartJson);
        $this->assertStringContainsString('Areeba Agent', $orgChartJson);
        $this->assertStringContainsString('Ayan Ads', $orgChartJson);
        $this->assertStringContainsString('Shaukat Legal', $orgChartJson);

        // Clickable staff profile links present for floor and remote staff (including Minal)
        $resp->assertSee(route('portal.admin-preview', ['staff' => $this->ahanaStaff->id]), false);
        $resp->assertSee(route('portal.admin-preview-user', ['user' => $this->laden->id]), false);
        $resp->assertSee(route('portal.admin-preview-user', ['user' => $this->minal->id]), false);

        // Verify redesigned single-viewport 6-column luxury layout, equal-height executive cards,
        // 6-branch SVG connectors, department accent tints, click-to-inspect drawer, and removal of top toolbar
        $resp->assertDontSee('id="ocToolbar"', false)
            ->assertDontSee('id="ocSearchInput"', false)
            ->assertDontSee('id="ocToggleFloorBtn"', false)
            ->assertDontSee('data-oc-layout="panorama"', false)
            ->assertDontSee('id="ocZoomToggleBtn"', false)
            ->assertSee('grid-template-columns: repeat(6, minmax(0, 1fr))', false)
            ->assertSee('id="ocSvgExecToEa"', false)
            ->assertSee('id="ocSvgEaToDepts"', false)
            ->assertSee('id="ocInspectorDrawer"', false)
            ->assertSee('prefers-reduced-motion: reduce', false)
            ->assertSee('data-dept-accent="blush"', false)
            ->assertSee('data-dept-accent="champagne"', false)
            ->assertSee('data-dept-accent="emerald"', false)
            ->assertSee('data-dept-accent="coral"', false)
            ->assertSee('data-dept-accent="lavender"', false);

        // Verify enriched payload carries live KPI links, reporting lines, and Non-KPI Operational Ownership
        $salesDept = collect($orgChartData['departments'])->firstWhere('key', 'sales_cs');
        $this->assertNotNull($salesDept);
        $this->assertSame('Laleen EA', $salesDept['lead']['reports_to']['name'] ?? null);
        $this->assertNotEmpty($salesDept['lead']['direct_reports'] ?? []);
        $this->assertNotEmpty($salesDept['lead']['ownership_items'] ?? []);
        $this->assertStringContainsString('owner=laden', (string) ($salesDept['lead']['kpi_url'] ?? ''));
        $this->assertStringContainsString('tab=ea_inbox', (string) ($salesDept['lead']['ea_inbox_url'] ?? ''));

        $oaDept = collect($orgChartData['departments'])->firstWhere('key', 'old_airport');
        $this->assertTrue((bool) ($oaDept['collapsible_reports'] ?? false));
        $this->assertSame('Ahana Sharma', $oaDept['reports'][0]['reports_to']['name'] ?? null);
        $this->assertNotEmpty($orgChartData['ea_node']['direct_reports'] ?? []);
        $this->assertNotEmpty($orgChartData['ea_node']['ownership_items'] ?? []);
    }

    // =========================================================================
    // 6. COMPLETE `OPS & ACTION TRACKER` REMOVAL FROM UI & EA BACKEND
    // =========================================================================

    public function test_ops_and_action_tracker_removed_from_staff_ui_and_disconnected_from_all_ea_services(): void
    {
        $now = Carbon::create(2026, 12, 29, 15, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        try {
            // Seed an overdue legacy OpsActionItem that MUST be completely ignored everywhere
            OpsActionItem::create([
                'title' => 'LEGACY OPS ITEM MUST BE IGNORED',
                'scope' => 'Old Airport',
                'priority' => 'urgent',
                'pending_with_type' => 'owner',
                'pending_with_name' => 'Afnan',
                'assigned_names' => ['Laden', 'Afnan'],
                'assigned_user_ids' => [$this->laden->id, $this->admin->id],
                'sla_hours' => 24,
                'ball_assigned_at' => $now->copy()->subDays(2),
                'due_at' => $now->copy()->subHours(10),
                'is_completed' => false,
            ]);

            // 1. Staff Management -> Shifts & Ops Actions shows ONLY Scheduled Shifts, Attendance Log, Leave Requests
            $staffResp = $this->actingAs($this->admin)
                ->get(route('staffs.index', ['tab' => 'shifts']))
                ->assertOk();

            $staffResp->assertSee('Scheduled Shifts')
                ->assertSee('Attendance Log')
                ->assertSee('Leave Requests')
                ->assertDontSee('Ops &amp; Action Tracker', false)
                ->assertDontSee('Ops & Action Tracker')
                ->assertDontSee('Pending Owner')
                ->assertDontSee('LEGACY OPS ITEM MUST BE IGNORED');

            // 2. OpsAuditService ignores legacy ops_action_items completely
            $audit = app(OpsAuditService::class)->runFullAudit($now);
            $this->assertSame(0, $audit['ops_tracker']['open_count']);
            $this->assertSame(0, $audit['ops_tracker']['overdue_count']);

            // 3. EaManagementTriggerService midday sweep ignores legacy ops_action_items
            $sweep = app(EaManagementTriggerService::class)->runMiddaySlaAudit($now);
            $this->assertSame(0, $sweep['ops_task_created']);

            // 4. EaPreCallBriefBuilder ignores legacy ops_action_items
            $brief = app(EaPreCallBriefBuilder::class)->build('Standup', $now);
            $this->assertStringNotContainsString('LEGACY OPS ITEM MUST BE IGNORED', $brief['brief']);
            $this->assertStringContainsString('OPEN EA INBOX ACTION ITEMS (OVERDUE / DUE TODAY): 0.', $brief['brief']);

            // 5. LaleenCommandCenterService ignores legacy ops_action_items & exposes no create_ops_task tool
            $ccSvc = app(LaleenCommandCenterService::class);
            $opsSummary = $ccSvc->read_ops_actions();
            $this->assertSame(0, $opsSummary['open_count']);
            $this->assertNotContains('create_ops_task', array_column($ccSvc->geminiFunctionDeclarations(), 'name'));

            // 6. GeminiLiveVoiceService exposes no legacy ops tools & ignores legacy ops_action_items
            $voiceSvc = app(GeminiLiveVoiceService::class);
            $voiceTools = array_column($voiceSvc->toolDeclarations(), 'name');
            $this->assertNotContains('read_ops_actions', $voiceTools);
            $this->assertNotContains('create_ops_action_item', $voiceTools);
            $this->assertContains('read_ea_management_threads', $voiceTools);
            $this->assertContains('create_ea_management_thread', $voiceTools);

            // 7. MeetStream `POST /api/ea/tools/create-ops-task` routes strictly into ea_management_threads (zero new OpsActionItem)
            config()->set('services.meetstream.tools_token', 'ops-retired-token');
            $beforeOpsCount = OpsActionItem::count();
            $msResp = $this->withToken('ops-retired-token')
                ->postJson('/api/ea/tools/create-ops-task', [
                    'title' => 'Verify Al Wakrah closing checklist',
                    'owner' => 'Rhea',
                    'deadline' => 'Tomorrow, 10:00 AM AST',
                ])
                ->assertOk()
                ->assertJsonPath('ok', true);

            $this->assertSame($beforeOpsCount, OpsActionItem::count(), 'MeetStream tool must NEVER insert into legacy ops_action_items.');
            $this->assertDatabaseHas('ea_management_threads', [
                'id' => (int) $msResp->json('thread_id'),
                'staff_user_id' => $this->rhea->id,
                'title' => 'Verify Al Wakrah closing checklist',
                'is_test' => false,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }
}
