<?php

namespace Tests\Feature;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\EaExecutiveMemory;
use App\Models\Lead;
use App\Models\LegalTask;
use App\Models\ShiftBlock;
use App\Models\ShiftPattern;
use App\Models\Staff;
use App\Models\StaffBlock;
use App\Models\StaffLeave;
use App\Models\StockItem;
use App\Models\StockWeek;
use App\Models\StockWeekEntry;
use App\Models\User;
use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaExecutiveMemoryService;
use App\Services\Ea\EaLiveCrmReadService;
use App\Services\Ea\EaManagementChatService;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\LaleenCommandCenterService;
use App\Services\OpsAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EaExpandedLiveReadAccessAndStandingDirectiveTest extends TestCase
{
    use RefreshDatabase;

    private User $afnan;
    private User $ahana;
    private User $rhea;
    private User $laden;
    private User $zoya;
    private User $areeba;
    private User $ayan;
    private User $minal;
    private User $shaukat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->afnan = User::factory()->create([
            'name' => 'Afnan Akbar',
            'role' => 'admin',
            'additional_roles' => ['social_media_editor'],
            'is_active' => true,
        ]);
        $this->ahana = User::factory()->create([
            'name' => 'Ahana',
            'role' => 'salon_manager',
            'is_active' => true,
        ]);
        $this->rhea = User::factory()->create([
            'name' => 'Rhea',
            'role' => 'salon_manager',
            'is_active' => true,
        ]);
        $this->laden = User::factory()->create([
            'name' => 'Laden Khan',
            'role' => 'sales_coordinator',
            'is_active' => true,
        ]);
        $this->zoya = User::factory()->create([
            'name' => 'Zoya',
            'role' => 'agent',
            'is_active' => true,
        ]);
        $this->areeba = User::factory()->create([
            'name' => 'Areeba',
            'role' => 'agent',
            'is_active' => true,
        ]);
        $this->ayan = User::factory()->create([
            'name' => 'Ayan',
            'role' => 'marketing_specialist',
            'is_active' => true,
        ]);
        $this->minal = User::factory()->create([
            'name' => 'Minal Abid Hussain',
            'role' => 'social_media_agent',
            'is_active' => true,
        ]);
        $this->shaukat = User::factory()->create([
            'name' => 'Shaukat Ansari',
            'role' => 'legal_team',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_social_leads_live_read_tool_accuracy_across_voice_chat_and_oversight(): void
    {
        $now = Carbon::create(2026, 12, 30, 14, 0, 0, 'Asia/Qatar'); // Wednesday
        Carbon::setTestNow($now);

        // Active appointment linked to a converted organic lead
        $bookedAppt = Appointment::create([
            'customer_name' => 'Nadia IG',
            'phone' => '+97450110001',
            'branch' => 'old_airport',
            'booking_date' => $now->toDateString(),
            'start_time' => '15:00:00',
            'appointment_datetime' => Carbon::parse($now->toDateString() . ' 15:00:00', 'Asia/Qatar'),
            'service_name' => 'Protein Hair Treatment',
            'price' => 450,
            'status' => 'confirmed',
        ]);

        // Cancelled appointment MUST NOT count as converted
        $cancelledAppt = Appointment::create([
            'customer_name' => 'Reem TT',
            'phone' => '+97450110002',
            'branch' => 'wakrah',
            'booking_date' => $now->toDateString(),
            'start_time' => '16:00:00',
            'appointment_datetime' => Carbon::parse($now->toDateString() . ' 16:00:00', 'Asia/Qatar'),
            'service_name' => 'Manicure',
            'price' => 120,
            'status' => 'cancelled',
        ]);

        // 1. Today (logged by Minal, IG, booked via active appointment)
        $l1 = Lead::create([
            'phone' => '+97450110001',
            'source' => 'organic_instagram',
            'logged_by_user_id' => $this->minal->id,
            'assigned_agent_id' => $this->areeba->id,
            'appointment_id' => $bookedAppt->id,
            'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
            'needful_done' => 'booked',
            'service_interest' => ['Protein Hair Treatment'],
        ]);
        Lead::where('id', $l1->id)->update(['created_at' => $now->copy()->subHours(2)]);

        // 2. Today (logged by Minal, TikTok, uncontacted pending — cancelled appt does not convert)
        $l2 = Lead::create([
            'phone' => '+97450110002',
            'source' => 'organic_tiktok',
            'logged_by_user_id' => $this->minal->id,
            'assigned_agent_id' => $this->zoya->id,
            'appointment_id' => $cancelledAppt->id,
            'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
            'needful_done' => null,
            'service_interest' => ['Manicure'],
        ]);
        Lead::where('id', $l2->id)->update(['created_at' => $now->copy()->subHour()]);

        // 3. This week (Monday, logged by Minal, IG, contacted not booked)
        $l3 = Lead::create([
            'phone' => '+97450110003',
            'source' => 'organic_instagram',
            'logged_by_user_id' => $this->minal->id,
            'assigned_agent_id' => $this->areeba->id,
            'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
            'needful_done' => 'yes',
            'service_interest' => ['Highlights'],
        ]);
        Lead::where('id', $l3->id)->update(['created_at' => $now->copy()->subDays(2)]);

        // 4. Earlier this month (Dec 10, logged by Minal, FB, booked)
        $l4 = Lead::create([
            'phone' => '+97450110004',
            'source' => 'organic_facebook',
            'logged_by_user_id' => $this->minal->id,
            'assigned_agent_id' => $this->zoya->id,
            'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
            'needful_done' => 'booked',
            'service_interest' => ['Bridal Glam'],
        ]);
        Lead::where('id', $l4->id)->update(['created_at' => Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Qatar')]);

        // 5. Earlier this month (Dec 15, logged by Laden, IG, uncontacted pending)
        $l5 = Lead::create([
            'phone' => '+97450110005',
            'source' => 'organic_instagram',
            'logged_by_user_id' => $this->laden->id,
            'assigned_agent_id' => null,
            'inbound_qualification_status' => Lead::INBOUND_QUAL_PENDING,
            'needful_done' => null,
            'service_interest' => ['Facial'],
        ]);
        Lead::where('id', $l5->id)->update(['created_at' => Carbon::create(2026, 12, 15, 11, 0, 0, 'Asia/Qatar')]);

        // 6. Standard WhatsApp lead MUST NOT count as an organic social lead
        Lead::create([
            'phone' => '+97450110006',
            'source' => 'WhatsApp',
            'logged_by_user_id' => $this->minal->id,
            'needful_done' => 'booked',
        ]);

        // Verify via Live Voice tool
        /** @var GeminiLiveVoiceService $voice */
        $voice = app(GeminiLiveVoiceService::class);
        $voiceAll = $voice->executeTool('read_social_leads', ['period' => 'month']);
        $this->assertTrue($voiceAll['ok']);
        $this->assertSame(2, $voiceAll['periods']['today']['logged_count']);
        $this->assertSame(3, $voiceAll['periods']['this_week']['logged_count']);
        $this->assertSame(5, $voiceAll['periods']['this_month']['logged_count']);
        $this->assertSame(2, $voiceAll['periods']['this_month']['converted_bookings_count']);
        $this->assertSame(40.0, $voiceAll['periods']['this_month']['conversion_rate_pct']);
        $this->assertSame(2, $voiceAll['periods']['this_month']['uncontacted_pending_count']);

        // Staff filter for Minal specifically: 4 logged MTD, 2 booked (50.0%), 1 uncontacted pending
        $voiceMinal = $voice->executeTool('read_social_leads', ['period' => 'month', 'staff_name' => 'Minal']);
        $this->assertSame(4, $voiceMinal['summary']['logged_count']);
        $this->assertSame(2, $voiceMinal['summary']['converted_bookings_count']);
        $this->assertSame(50.0, $voiceMinal['summary']['conversion_rate_pct']);
        $this->assertSame(1, $voiceMinal['summary']['uncontacted_pending_count']);

        // Verify identical output via Command Center Assistant tool
        /** @var LaleenCommandCenterService $cc */
        $cc = app(LaleenCommandCenterService::class);
        $ccSocial = $cc->executeTool('read_social_leads', ['period' => 'month', 'staff_name' => 'Minal']);
        $this->assertSame(4, $ccSocial['summary']['logged_count']);
        $this->assertSame(50.0, $ccSocial['summary']['conversion_rate_pct']);

        // Verify Team Oversight role-scoped telemetry gives Minal exact live Social Leads (zero need to self-report!)
        $minalScope = app(EaManagementChatService::class)->buildRoleScopedTelemetry($this->minal, $now);
        $this->assertSame(2, $minalScope['metrics']['social_media_agent']['social_leads_live']['logged_today']);
        $this->assertSame(5, $minalScope['metrics']['social_media_agent']['social_leads_live']['logged_this_month']);
        $this->assertSame(2, $minalScope['metrics']['social_media_agent']['social_leads_live']['converted_bookings_mtd']);
        $this->assertSame(40.0, $minalScope['metrics']['social_media_agent']['social_leads_live']['conversion_rate_pct']);
    }

    public function test_date_scoped_ad_leads_tool_reports_today_yesterday_7d_and_14d_accurately(): void
    {
        $now = Carbon::create(2026, 12, 30, 15, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        // Today: 2 ad leads (1 booked OA 350 QAR, 1 pending unbooked)
        AdLeadEntry::create([
            'date' => '2026-12-30',
            'customer_name' => 'Today Booked',
            'phone' => '+97450220001',
            'category' => 'Hair Treatment',
            'branch' => 'old_airport',
            'status' => 'booked',
            'old_airport_amount' => 350,
            'wakrah_amount' => 0,
            'ticket_amount' => 350,
        ]);
        AdLeadEntry::create([
            'date' => '2026-12-30',
            'customer_name' => 'Today Pending',
            'phone' => '+97450220002',
            'category' => 'Hair Treatment',
            'branch' => null,
            'status' => 'pending',
        ]);

        // Yesterday: 1 booked Wakrah 500 QAR
        AdLeadEntry::create([
            'date' => '2026-12-29',
            'customer_name' => 'Yesterday Booked',
            'phone' => '+97450220003',
            'category' => 'Facial',
            'branch' => 'wakrah',
            'status' => 'booked',
            'old_airport_amount' => 0,
            'wakrah_amount' => 500,
            'ticket_amount' => 500,
        ]);

        // 5 days ago (inside 7d & 14d): 1 unbooked lost
        AdLeadEntry::create([
            'date' => '2026-12-25',
            'customer_name' => 'Five Days Lost',
            'phone' => '+97450220004',
            'category' => 'Nails',
            'branch' => null,
            'status' => 'lost',
        ]);

        // 11 days ago (inside 14d ONLY): 1 booked OA 200 QAR
        AdLeadEntry::create([
            'date' => '2026-12-19',
            'customer_name' => 'Eleven Days Booked',
            'phone' => '+97450220005',
            'category' => 'Hair Color',
            'branch' => 'old_airport',
            'status' => 'booked',
            'old_airport_amount' => 200,
            'wakrah_amount' => 0,
            'ticket_amount' => 200,
        ]);

        // 25 days ago (outside 14d): MUST NOT enter 14d window
        AdLeadEntry::create([
            'date' => '2026-12-05',
            'customer_name' => 'Old Month Booked',
            'phone' => '+97450220006',
            'category' => 'Makeup',
            'branch' => 'old_airport',
            'status' => 'booked',
            'old_airport_amount' => 900,
            'wakrah_amount' => 0,
            'ticket_amount' => 900,
        ]);

        $voice = app(GeminiLiveVoiceService::class);
        $todayRes = $voice->executeTool('read_ad_leads', ['range' => 'today']);
        $this->assertTrue($todayRes['ok']);
        $this->assertSame(2, $todayRes['selected']['ad_leads_logged']);
        $this->assertSame(1, $todayRes['selected']['booked_ad_leads']);
        $this->assertSame(1, $todayRes['selected']['uncontacted_pending_ad_leads']);
        $this->assertSame(350.0, $todayRes['selected']['total_attributed_revenue_qar']);
        // Always includes 14d comparison alongside today
        $this->assertSame(5, $todayRes['rolling_14d']['ad_leads_logged']);
        $this->assertSame(3, $todayRes['rolling_14d']['booked_ad_leads']);
        $this->assertSame(1050.0, $todayRes['rolling_14d']['total_attributed_revenue_qar']);

        $yestRes = $voice->executeTool('read_ad_leads', ['range' => 'yesterday']);
        $this->assertSame(1, $yestRes['selected']['ad_leads_logged']);
        $this->assertSame(500.0, $yestRes['selected']['wakrah_revenue_qar']);

        $sevenRes = app(LaleenCommandCenterService::class)->executeTool('read_ad_leads', ['range' => '7d']);
        $this->assertSame(4, $sevenRes['selected']['ad_leads_logged']);
        $this->assertSame(2, $sevenRes['selected']['booked_ad_leads']);
        $this->assertSame(850.0, $sevenRes['selected']['total_attributed_revenue_qar']);

        // `get_branch_pulse` also exposes today's ad leads alongside 14d
        $pulse = $voice->executeTool('get_branch_pulse', ['branch' => 'all', 'range' => 'today']);
        $this->assertSame(2, $pulse['ad_leads_today']['ad_leads_logged']);
        $this->assertSame(350.0, $pulse['ad_leads_today']['total_attributed_revenue_qar']);
    }

    public function test_bookings_calendar_drilldown_branch_stock_shift_schedules_and_legal_tasks_read_tools(): void
    {
        $now = Carbon::create(2026, 12, 30, 11, 0, 0, 'Asia/Qatar'); // Wednesday (dayOfWeek = 3)
        Carbon::setTestNow($now);
        $todayStr = $now->toDateString();
        $tomorrowStr = $now->copy()->addDay()->toDateString();

        // -----------------------------------------------------------------
        // A. Bookings & Calendar Drill-Down + Shift Schedules
        // -----------------------------------------------------------------
        $stylistOa = Staff::create([
            'name' => 'Maryam Stylist',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => true,
        ]);
        $stylistOaLeave = Staff::create([
            'name' => 'Huda Nail Tech',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => true,
        ]);
        $stylistWkOff = Staff::create([
            'name' => 'Sara Hair Specialist',
            'branch' => 'wakrah',
            'is_remote' => false,
            'bookable' => true,
        ]);
        // Remote staff MUST NEVER appear in salon shift schedules
        Staff::create([
            'name' => 'Zoya Remote Chat',
            'branch' => 'remote',
            'is_remote' => true,
            'bookable' => false,
            'user_id' => $this->zoya->id,
        ]);

        // Maryam works Wednesday (3) & Thursday (4) 10:00–18:00
        $patMaryam = ShiftPattern::create([
            'staff_id' => $stylistOa->id,
            'start_date' => '2026-12-01',
            'end_date' => null,
        ]);
        ShiftBlock::create([
            'shift_pattern_id' => $patMaryam->id,
            'day_of_week' => 3, // Wed (today)
            'start_time' => '10:00:00',
            'end_time' => '18:00:00',
        ]);
        ShiftBlock::create([
            'shift_pattern_id' => $patMaryam->id,
            'day_of_week' => 4, // Thu (tomorrow)
            'start_time' => '11:00:00',
            'end_time' => '19:00:00',
        ]);

        // Sara works Thursday ONLY -> Off Day on Wednesday (today), On Shift tomorrow!
        $patSara = ShiftPattern::create([
            'staff_id' => $stylistWkOff->id,
            'start_date' => '2026-12-01',
            'end_date' => null,
        ]);
        ShiftBlock::create([
            'shift_pattern_id' => $patSara->id,
            'day_of_week' => 4, // Thu (tomorrow)
            'start_time' => '12:00:00',
            'end_time' => '20:00:00',
        ]);

        // Huda is on Approved Sick Leave today
        StaffLeave::create([
            'staff_id' => $stylistOaLeave->id,
            'leave_type' => StaffLeave::TYPE_SICK,
            'start_date' => $todayStr,
            'end_date' => $todayStr,
            'total_days' => 1,
            'status' => StaffLeave::STATUS_APPROVED,
        ]);

        // Maryam has a 12:00–13:00 appointment today + a 15:00–16:00 staff block today
        Appointment::create([
            'customer_name' => 'Fatima Al-Thani',
            'phone' => '+97450330001',
            'branch' => 'old_airport',
            'staff_id' => $stylistOa->id,
            'booking_date' => $todayStr,
            'start_time' => '12:00:00',
            'appointment_datetime' => Carbon::parse("{$todayStr} 12:00:00", 'Asia/Qatar'),
            'service_name' => 'Signature Keratin',
            'hold_duration' => 60,
            'price' => 650,
            'status' => 'confirmed',
            'paid_at' => null,
        ]);
        StaffBlock::create([
            'staff_id' => $stylistOa->id,
            'date' => $todayStr,
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
            'reason' => 'Lunch & Setup',
        ]);

        // Tomorrow booking at Wakrah (paid)
        Appointment::create([
            'customer_name' => 'Aisha Tomorrow',
            'phone' => '+97450330002',
            'branch' => 'wakrah',
            'staff_id' => $stylistWkOff->id,
            'booking_date' => $tomorrowStr,
            'start_time' => '13:00:00',
            'appointment_datetime' => Carbon::parse("{$tomorrowStr} 13:00:00", 'Asia/Qatar'),
            'service_name' => 'Bridal Trial',
            'hold_duration' => 90,
            'price' => 900,
            'status' => 'completed',
            'paid_at' => $now,
        ]);

        $voice = app(GeminiLiveVoiceService::class);
        $calToday = $voice->executeTool('read_bookings_and_calendar', ['date' => 'today', 'branch' => 'old_airport']);
        $this->assertTrue($calToday['ok']);
        $this->assertSame(1, $calToday['totals']['bookings_count']);
        $this->assertSame(1, $calToday['totals']['unpaid_count']);
        $oaBookings = $calToday['branches']['old_airport']['bookings'];
        $this->assertCount(1, $oaBookings);
        $this->assertSame('Fatima Al-Thani', $oaBookings[0]['client_name']);
        $this->assertSame('Signature Keratin', $oaBookings[0]['service']);
        $this->assertSame('Maryam Stylist', $oaBookings[0]['stylist']);
        $this->assertSame('unpaid', $oaBookings[0]['payment_status']);

        // Maryam's open slots inside 10:00–18:00 minus 12:00–13:00 booking and 15:00–16:00 block:
        // 10:00 AM – 12:00 PM, 1:00 PM – 3:00 PM, 4:00 PM – 6:00 PM
        $maryamAvail = collect($calToday['branches']['old_airport']['stylist_availability'])
            ->firstWhere('stylist_name', 'Maryam Stylist');
        $this->assertNotNull($maryamAvail);
        $this->assertSame('on_shift', $maryamAvail['shift_status']);
        $this->assertSame([
            '10:00 AM – 12:00 PM',
            '1:00 PM – 3:00 PM',
            '4:00 PM – 6:00 PM',
        ], $maryamAvail['open_slots']);

        // Tomorrow calendar drill-down at Wakrah
        $calTomorrow = app(LaleenCommandCenterService::class)->executeTool('read_bookings_and_calendar', ['date' => 'tomorrow', 'branch' => 'wakrah']);
        $this->assertSame(1, $calTomorrow['totals']['bookings_count']);
        $this->assertSame('Aisha Tomorrow', $calTomorrow['branches']['wakrah']['bookings'][0]['client_name']);
        $this->assertSame('paid', $calTomorrow['branches']['wakrah']['bookings'][0]['payment_status']);

        // Shift Schedules tool: Today (Maryam on shift, Huda on Sick Leave, Sara Off Day; Zoya remote EXCLUDED)
        $shiftsToday = $voice->executeTool('read_shift_schedules', ['date' => 'today', 'branch' => 'all']);
        $this->assertTrue($shiftsToday['ok']);
        $this->assertSame(3, $shiftsToday['totals']['total_branch_staff'], 'Remote staff must be excluded from branch shift schedules.');
        $this->assertSame(1, $shiftsToday['totals']['on_shift_count']);
        $this->assertSame(1, $shiftsToday['totals']['off_duty_count']);
        $this->assertSame(1, $shiftsToday['totals']['on_leave_count']);
        $this->assertSame('Maryam Stylist', $shiftsToday['branches']['old_airport']['on_shift'][0]['name']);
        $this->assertSame('Huda Nail Tech', $shiftsToday['branches']['old_airport']['on_leave'][0]['name']);
        $this->assertSame('Sara Hair Specialist', $shiftsToday['branches']['wakrah']['off_duty'][0]['name']);

        // Shift Schedules tool: Tomorrow (Maryam + Sara both on shift!)
        $shiftsTomorrow = app(LaleenCommandCenterService::class)->executeTool('read_shift_schedules', ['date' => 'tomorrow', 'branch' => 'all']);
        $this->assertSame(2, $shiftsTomorrow['totals']['on_shift_count']);

        // -----------------------------------------------------------------
        // B. Branch Stock (`/stock`) — Strictly Read-Only Low/Out Alerts
        // -----------------------------------------------------------------
        $bounds = StockWeek::weekBoundsFor($now);
        $oaWeek = StockWeek::create([
            'branch' => 'old_airport',
            'week_start_date' => $bounds['start_str'],
            'week_end_date' => $bounds['end_str'],
            'status' => StockWeek::STATUS_OPEN,
        ]);
        $wkWeek = StockWeek::create([
            'branch' => 'al_wakrah',
            'week_start_date' => $bounds['start_str'],
            'week_end_date' => $bounds['end_str'],
            'status' => StockWeek::STATUS_OPEN,
        ]);

        $itemColor = StockItem::create([
            'name' => 'Wella Blondor Powder',
            'item_type' => StockItem::TYPE_BACKBAR,
            'category' => 'hair_color',
            'unit' => 'Jar',
            'par_level_old_airport' => 6,
            'par_level_al_wakrah' => 4,
            'is_active' => true,
        ]);
        $itemKeratin = StockItem::create([
            'name' => 'Brazilian Protein 1L',
            'item_type' => StockItem::TYPE_BACKBAR,
            'category' => 'treatments',
            'unit' => 'Bottle',
            'par_level_old_airport' => 5,
            'par_level_al_wakrah' => 5,
            'is_active' => true,
        ]);

        // Old Airport: Blondor = 0 (OUT), Keratin = 2 (LOW, par 5 -> need 3)
        StockWeekEntry::create([
            'stock_week_id' => $oaWeek->id,
            'stock_item_id' => $itemColor->id,
            'opening_qty' => 2,
            'used_qty' => 2,
            'closing_qty' => 0,
        ]);
        StockWeekEntry::create([
            'stock_week_id' => $oaWeek->id,
            'stock_item_id' => $itemKeratin->id,
            'opening_qty' => 5,
            'used_qty' => 3,
            'closing_qty' => 2,
        ]);
        // Al Wakrah: Blondor = 5 (HEALTHY >= 4), Keratin = 1 (LOW, par 5 -> need 4)
        StockWeekEntry::create([
            'stock_week_id' => $wkWeek->id,
            'stock_item_id' => $itemColor->id,
            'opening_qty' => 5,
            'used_qty' => 0,
            'closing_qty' => 5,
        ]);
        StockWeekEntry::create([
            'stock_week_id' => $wkWeek->id,
            'stock_item_id' => $itemKeratin->id,
            'opening_qty' => 3,
            'used_qty' => 2,
            'closing_qty' => 1,
        ]);

        $stockWeeksBefore = StockWeek::count();
        $stockRes = $voice->executeTool('read_branch_stock', ['branch' => 'all']);
        $this->assertTrue($stockRes['ok']);
        $this->assertSame($stockWeeksBefore, StockWeek::count(), 'read_branch_stock must be strictly read-only.');
        $this->assertSame(1, $stockRes['totals']['out_of_stock_count']);
        $this->assertSame(2, $stockRes['totals']['low_stock_count']);
        $this->assertSame(1, $stockRes['totals']['healthy_count']);
        $this->assertSame('Wella Blondor Powder', $stockRes['branches']['old_airport']['out_of_stock_items'][0]['name']);
        $this->assertSame(3.0, $stockRes['branches']['old_airport']['low_stock_items'][0]['need_to_order_qty']);

        $stockCatRes = app(LaleenCommandCenterService::class)->executeTool('read_branch_stock', ['branch' => 'al_wakrah', 'category' => 'treatments']);
        $this->assertSame(0, $stockCatRes['totals']['out_of_stock_count']);
        $this->assertSame(1, $stockCatRes['totals']['low_stock_count']);

        // -----------------------------------------------------------------
        // C. Legal & Compliance Tasks (`legal_tasks`, Shaukat)
        // -----------------------------------------------------------------
        LegalTask::query()->delete();

        LegalTask::create([
            'nature_of_work' => 'Old Airport Trade License Renewal',
            'deadline' => $now->copy()->subDays(3)->toDateString(),
            'status' => LegalTask::STATUS_PENDING,
            'person_responsible' => 'Shaukat Ansari',
        ]);
        LegalTask::create([
            'nature_of_work' => 'Al Wakrah Civil Defense Inspection Filing',
            'deadline' => $now->copy()->addDays(4)->toDateString(),
            'status' => LegalTask::STATUS_UNDER_PROCESS,
            'person_responsible' => 'Shaukat Ansari',
        ]);
        LegalTask::create([
            'nature_of_work' => 'Laleen Rituals Trademark Filing',
            'deadline' => null,
            'status' => LegalTask::STATUS_HOLD,
            'person_responsible' => 'Shaukat Ansari',
        ]);
        LegalTask::create([
            'nature_of_work' => 'Commercial Registration Update',
            'deadline' => $now->copy()->subDays(5)->toDateString(),
            'status' => LegalTask::STATUS_COMPLETED,
            'completed_at' => $now->copy()->subDays(6),
            'person_responsible' => 'Shaukat Ansari',
        ]);

        $legalRes = $voice->executeTool('read_legal_tasks', ['status' => 'open']);
        $this->assertTrue($legalRes['ok']);
        $this->assertSame('overdue_alert', $legalRes['kpi_status']);
        $this->assertSame(3, $legalRes['counts']['open']);
        $this->assertSame(1, $legalRes['counts']['overdue']);
        $this->assertSame(1, $legalRes['counts']['upcoming']);
        $this->assertSame(1, $legalRes['counts']['due_this_week']);
        $this->assertSame(1, $legalRes['counts']['undated']);
        $this->assertSame(1, $legalRes['counts']['completed_mtd']);
        $this->assertSame('Old Airport Trade License Renewal', $legalRes['overdue_tasks'][0]['title']);
        $this->assertSame('Laleen Rituals Trademark Filing', $legalRes['undated_tasks'][0]['title']);

        $legalOverdueOnly = app(LaleenCommandCenterService::class)->executeTool('read_legal_tasks', ['status' => 'overdue']);
        $this->assertCount(1, $legalOverdueOnly['tasks']);
        $this->assertSame('Old Airport Trade License Renewal', $legalOverdueOnly['tasks'][0]['title']);
    }

    public function test_live_voice_snapshot_lead_counts_match_lead_management_1_to_1_without_unassigned_drift(): void
    {
        $now = Carbon::create(2026, 12, 30, 14, 30, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);
        $todayStr = $now->toDateString();

        // Seed 150 historical open unassigned leads with NULL next_followup_date
        // (Previously caused Live Voice to hallucinate "149+ unassigned leads"!)
        for ($i = 1; $i <= 150; $i++) {
            $oldLead = Lead::create([
                'phone' => sprintf('+9745580%04d', $i),
                'assigned_agent_id' => null,
                'category' => 'inquiry',
                'source' => 'WhatsApp',
                'needful_done' => null,
                'next_followup_date' => null,
            ]);
            Lead::where('id', $oldLead->id)->update(['created_at' => $now->copy()->subDays(20)]);
        }

        // Seed 29 Due Today leads (26 assigned + 3 unassigned)
        for ($i = 1; $i <= 26; $i++) {
            Lead::create([
                'phone' => sprintf('+9745581%04d', $i),
                'assigned_agent_id' => $i % 2 === 0 ? $this->zoya->id : $this->areeba->id,
                'category' => 'follow_up',
                'source' => 'WhatsApp',
                'needful_done' => null,
                'next_followup_date' => $todayStr,
            ]);
        }
        for ($i = 1; $i <= 3; $i++) {
            Lead::create([
                'phone' => sprintf('+9745582%04d', $i),
                'assigned_agent_id' => null,
                'category' => 'inquiry',
                'source' => 'WhatsApp',
                'needful_done' => null,
                'next_followup_date' => $todayStr,
            ]);
        }

        // Seed 1 genuine Overdue pending CRM lead (Zoya)
        Lead::create([
            'phone' => '+97455830001',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'needful_done' => null,
            'next_followup_date' => $now->copy()->subDay()->toDateString(),
        ]);

        // Seed 2 recent 48h Meta Ads leads + 10 older >48h Meta Ads leads
        for ($i = 1; $i <= 2; $i++) {
            $ad = AdLeadEntry::create([
                'date' => $todayStr,
                'customer_name' => "Fresh Meta {$i}",
                'phone' => sprintf('+9745584%04d', $i),
                'category' => 'Facial',
                'status' => 'pending',
                'assigned_agent_id' => null,
            ]);
            $ad->forceFill(['created_at' => $now->copy()->subHours(5)])->saveQuietly();
        }
        for ($i = 1; $i <= 10; $i++) {
            $oldAd = AdLeadEntry::create([
                'date' => $now->copy()->subDays(10)->toDateString(),
                'customer_name' => "Stale Meta {$i}",
                'phone' => sprintf('+9745585%04d', $i),
                'category' => 'Facial',
                'status' => 'pending',
                'assigned_agent_id' => null,
            ]);
            $oldAd->forceFill(['created_at' => $now->copy()->subDays(10)])->saveQuietly();
        }

        // Ground truth from `/leads` (`LeadController::index()`)
        $leadsResp = $this->actingAs($this->afnan)
            ->get(route('leads.index'))
            ->assertOk();
        $pageOverdue = (int) $leadsResp->viewData('overdueCount');
        $pageDueToday = (int) $leadsResp->viewData('dueTodayCount');
        $this->assertSame(1, $pageOverdue);
        $this->assertSame(29, $pageDueToday);

        // Live Voice snapshot via `get_live_ops_audit` MUST match `/leads` 1:1 (NEVER 153 unassigned!)
        $voice = app(GeminiLiveVoiceService::class);
        $auditRes = $voice->executeTool('get_live_ops_audit');
        $chatLeads = $auditRes['audit']['chat_leads'] ?? [];

        $this->assertSame($pageOverdue, $chatLeads['crm_overdue']);
        $this->assertSame($pageDueToday, $chatLeads['crm_due_today']);
        $this->assertSame(3, $chatLeads['unassigned_today']);
        $this->assertSame(3, $chatLeads['crm_unassigned']);
        $this->assertSame(3, $chatLeads['unassigned_open_leads_count'], 'Live Voice must NEVER quote historical unscheduled leads like 149+ unassigned.');
        $this->assertSame(2, $chatLeads['recent_meta_ads_uncontacted']);

        // Assistant Chat `read_leads_and_money_brief` also matches `/leads` 1:1
        $ccLeads = app(LaleenCommandCenterService::class)->read_leads_and_money_brief();
        $this->assertSame($pageOverdue, $ccLeads['crm_overdue']);
        $this->assertSame($pageDueToday, $ccLeads['crm_due_today']);
        $this->assertSame(3, $ccLeads['unassigned_today']);
        $this->assertSame(3, $ccLeads['unassigned_open_leads_count']);
        $this->assertSame(2, $ccLeads['recent_meta_ads_uncontacted']);
    }

    public function test_standing_no_self_reporting_directive_is_in_all_ea_prompts_executive_memory_and_tool_declarations(): void
    {
        $now = Carbon::create(2026, 12, 30, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        // 1. Standing directive is persisted in Executive Memory (`ea_executive_memories`) out of the box via migration
        $this->assertDatabaseHas('ea_executive_memories', [
            'category' => EaExecutiveMemory::CATEGORY_OWNER_DIRECTIVE,
            'subject' => CrmOperationalBible::STANDING_NO_SELF_REPORTING_SUBJECT,
            'is_active' => true,
            'expires_at' => null,
        ]);

        // Idempotency check: calling ensureStandingOwnerDirectives() twice never creates duplicates
        app(EaExecutiveMemoryService::class)->ensureStandingOwnerDirectives();
        $this->assertSame(
            1,
            EaExecutiveMemory::where('subject', CrmOperationalBible::STANDING_NO_SELF_REPORTING_SUBJECT)->count()
        );

        // 2. Shared CrmOperationalBible prompts across all channels embed the standing directive
        $bible = app(CrmOperationalBible::class);
        $this->assertStringContainsString('NEVER ask staff members to self-report their own KPIs', $bible->forExecutivePrompt());
        $this->assertStringContainsString('NEVER ask staff members to self-report their own KPIs', $bible->forVoicePrompt());
        $this->assertStringContainsString('NEVER ask any staff member to self-report their own KPIs', $bible->meetStreamSystemPrompt());

        // 3. Live Voice prompt & tool declarations include the directive, Executive Memory, and all 6 new tools
        $voice = app(GeminiLiveVoiceService::class);
        $voiceTools = array_column($voice->toolDeclarations(), 'name');
        foreach ([
            'read_social_leads',
            'read_ad_leads',
            'read_bookings_and_calendar',
            'read_branch_stock',
            'read_shift_schedules',
            'read_legal_tasks',
        ] as $expectedTool) {
            $this->assertContains($expectedTool, $voiceTools, "Live Voice missing tool declaration: {$expectedTool}");
        }

        $audit = app(OpsAuditService::class)->runFullAudit($now);
        $voiceSystem = $voice->buildVoiceSystemInstruction($audit, $this->afnan);
        $this->assertStringContainsString('NEVER ASK STAFF TO SELF-REPORT KPIS', $voiceSystem);
        $this->assertStringContainsString(CrmOperationalBible::STANDING_NO_SELF_REPORTING_SUBJECT, $voiceSystem);
        $this->assertStringContainsString('read_social_leads', $voiceSystem);
        $this->assertStringContainsString('read_ad_leads', $voiceSystem);
        $this->assertStringContainsString('read_bookings_and_calendar', $voiceSystem);
        $this->assertStringContainsString('read_branch_stock', $voiceSystem);
        $this->assertStringContainsString('read_shift_schedules', $voiceSystem);
        $this->assertStringContainsString('read_legal_tasks', $voiceSystem);

        // 4. Assistant Chat prompt & tool declarations include the directive, Executive Memory, and all 6 new tools
        $cc = app(LaleenCommandCenterService::class);
        $ccTools = array_column($cc->geminiFunctionDeclarations(), 'name');
        foreach ([
            'read_social_leads',
            'read_ad_leads',
            'read_bookings_and_calendar',
            'read_branch_stock',
            'read_shift_schedules',
            'read_legal_tasks',
        ] as $expectedTool) {
            $this->assertContains($expectedTool, $ccTools, "Assistant Chat missing tool declaration: {$expectedTool}");
        }

        $ccSystem = $cc->buildSystemInstruction([], [], 'fast', $now, $this->afnan);
        $this->assertStringContainsString('NEVER ASK STAFF TO SELF-REPORT KPIS', $ccSystem);
        $this->assertStringContainsString(CrmOperationalBible::STANDING_NO_SELF_REPORTING_SUBJECT, $ccSystem);

        // 5. Team Oversight / Simulator prompts also enforce the standing no-self-reporting directive
        config(['services.gemini.key' => 'test-oversight-directive-key']);
        $capturedSysPrompts = [];
        Http::fake(function (HttpClientRequest $request) use (&$capturedSysPrompts) {
            $capturedSysPrompts[] = (string) data_get($request->data(), 'system_instruction.parts.0.text', '');

            return Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => 'Hi Minal — checking your live CRM social leads pace for this month.']],
                    ],
                ]],
            ], 200);
        });

        $mgmt = app(EaManagementChatService::class);
        $simThread = $mgmt->launchSimulatorScenario($this->minal, 'minal_inbound_queries', $now);
        $mgmt->handleStaffReply($simThread, $this->minal, 'Got it, focusing on Instagram DM follow-ups today.', false, $now);

        $this->assertNotEmpty($capturedSysPrompts);
        $this->assertStringContainsString('NEVER ASK STAFF TO SELF-REPORT KPIS', $capturedSysPrompts[0]);
    }
}
