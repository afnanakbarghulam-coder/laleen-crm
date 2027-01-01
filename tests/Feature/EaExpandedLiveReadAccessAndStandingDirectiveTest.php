<?php

namespace Tests\Feature;

use App\Models\AdCampaignMetric;
use App\Models\AdLeadEntry;
use App\Models\AgentShiftLog;
use App\Models\Appointment;
use App\Models\BranchEvaluation;
use App\Models\ClientFreebieCredit;
use App\Models\Combo;
use App\Models\Customer;
use App\Models\DailyBranchClose;
use App\Models\EaExecutiveMemory;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\EcommerceAbandonedCheckout;
use App\Models\EcommerceProduct;
use App\Models\EcommerceSale;
use App\Models\Expense;
use App\Models\KpiChatEvaluation;
use App\Models\Lead;
use App\Models\LegalDocument;
use App\Models\LegalTask;
use App\Models\MonthlyOffer;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStoryDay;
use App\Models\MonthlyStorySlot;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceFreebiePackage;
use App\Models\ShiftBlock;
use App\Models\ShiftPattern;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffBlock;
use App\Models\StaffDocument;
use App\Models\StaffLeave;
use App\Models\StaffNotice;
use App\Models\StockItem;
use App\Models\StockWeek;
use App\Models\StockWeekEntry;
use App\Models\User;
use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaChainOfCommandResolver;
use App\Services\Ea\EaExecutiveMemoryService;
use App\Services\Ea\EaLiveCrmReadService;
use App\Services\Ea\EaManagementChatService;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\GeminiEaService;
use App\Services\LaleenCommandCenterService;
use App\Services\OpsAuditService;
use App\Support\ContentCalendarBrand;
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

    public function test_tier_1_tools_finance_eod_ad_campaign_metrics_attendance_upsells_and_offers_services(): void
    {
        $now = Carbon::create(2026, 12, 30, 14, 0, 0, 'Asia/Qatar'); // Wednesday (dayOfWeek = 3)
        Carbon::setTestNow($now);
        $todayStr = $now->toDateString();
        $yesterdayStr = $now->copy()->subDay()->toDateString();

        // -----------------------------------------------------------------
        // 1. Finance, Expenses & Blind EOD Close (`read_finance_and_eod`)
        // -----------------------------------------------------------------
        $oaSale = Sale::create([
            'branch' => 'old_airport',
            'services_total' => 1000,
            'products_total' => 200,
            'packages_total' => 0,
            'discount_amount' => 50,
            'tip_amount' => 50,
            'total_amount' => 1200, // net = 1150
        ]);
        SalePayment::create(['sale_id' => $oaSale->id, 'method' => 'cash', 'amount' => 500]);
        SalePayment::create(['sale_id' => $oaSale->id, 'method' => 'card', 'amount' => 700]);

        Expense::create([
            'branch' => 'old_airport',
            'category' => 'Supplies',
            'description' => 'Hair supplies',
            'amount' => 300,
            'expense_date' => $todayStr,
        ]);
        // Payroll / salary expense MUST be masked under General Overhead
        Expense::create([
            'branch' => 'old_airport',
            'category' => 'Staff Salaries',
            'description' => 'Monthly payroll',
            'amount' => 400,
            'expense_date' => $todayStr,
        ]);

        // Old Airport submitted yesterday Blind EOD with a -150 QAR cash shortage; Wakrah missing yesterday EOD!
        DailyBranchClose::create([
            'branch' => 'old_airport',
            'close_date' => $yesterdayStr,
            'opening_float_qar' => 500,
            'entered_cash_qar' => 350,
            'entered_card_qar' => 700,
            'entered_transfer_qar' => 0,
            'expected_cash_qar' => 500,
            'expected_card_qar' => 700,
            'expected_transfer_qar' => 0,
            'cash_variance_qar' => -150,
            'card_variance_qar' => 0,
            'transfer_variance_qar' => 0,
            'total_variance_qar' => -150,
            'status' => DailyBranchClose::STATUS_SHORTAGE,
            'variance_note' => 'Missing cash receipt at close',
            'submitted_by' => $this->ahana->id,
            'submitted_at' => $now->copy()->subHours(16),
        ]);

        $voice = app(GeminiLiveVoiceService::class);
        $finRes = $voice->executeTool('read_finance_and_eod', ['branch' => 'all', 'date' => 'today']);
        $this->assertTrue($finRes['ok']);
        $this->assertSame(1150.0, $finRes['totals']['today_net_sales_qar']);
        $this->assertSame(700.0, $finRes['totals']['mtd_expenses_qar']);
        $this->assertSame(450.0, $finRes['totals']['mtd_net_profit_qar']);
        $this->assertSame(500.0, $finRes['totals']['payment_split_today']['cash']);
        $this->assertSame(700.0, $finRes['totals']['payment_split_today']['card']);
        $this->assertArrayHasKey('General Overhead', $finRes['expenses_by_category']);
        $this->assertArrayNotHasKey('Staff Salaries', $finRes['expenses_by_category']);
        $this->assertSame(1, $finRes['blind_eod']['shortage_count_7d']);
        $this->assertContains('Al Wakrah', $finRes['blind_eod']['missing_yesterday_branches']);
        $this->assertSame(-150.0, $finRes['blind_eod']['by_branch']['old_airport']['yesterday_close']['total_variance_qar']);

        // Ahana's Oversight telemetry includes branch-scoped Blind EOD status
        $ahanaScope = app(EaManagementChatService::class)->buildRoleScopedTelemetry($this->ahana, $now);
        $this->assertTrue($ahanaScope['metrics']['branch_ops']['blind_eod']['yesterday_submitted']);
        $this->assertSame(1, $ahanaScope['metrics']['branch_ops']['blind_eod']['last_7d_shortage_count']);

        // -----------------------------------------------------------------
        // 2. Imported Meta Ad Campaign Metrics (`read_ad_campaign_metrics`)
        // -----------------------------------------------------------------
        AdCampaignMetric::create([
            'workspace' => 'salon',
            'region' => 'qa',
            'branch' => 'old_airport',
            'campaign_name' => 'December Protein Hero QA',
            'normalized_campaign_key' => 'december-protein-hero-qa',
            'delivery_status' => 'active',
            'date_from' => '2026-12-20',
            'date_to' => '2026-12-30',
            'account_currency' => 'USD',
            'local_currency' => 'QAR',
            'fx_rate_to_local' => 3.64,
            'amount_spent' => 200,
            'amount_spent_qar' => 728,
            'leads_count' => 40,
            'cpl' => 5.0,
            'ctr' => 2.45,
            'cpc' => 0.85,
            'cpm' => 14.2,
            'roas' => 4.2,
            'frequency' => 1.8,
            'revenue_qar' => 3057.6,
        ]);
        // Meta summary footer row MUST be ignored!
        AdCampaignMetric::create([
            'workspace' => 'salon',
            'region' => 'qa',
            'campaign_name' => 'Results from 1 campaigns',
            'normalized_campaign_key' => 'results-from-1-campaigns',
            'amount_spent_qar' => 728,
            'leads_count' => 40,
        ]);

        $adCampRes = $voice->executeTool('read_ad_campaign_metrics', ['workspace' => 'salon']);
        $this->assertTrue($adCampRes['ok']);
        $this->assertSame(1, $adCampRes['totals']['campaigns_count']);
        $this->assertSame(728.0, $adCampRes['totals']['total_spent_qar']);
        $this->assertSame(40, $adCampRes['totals']['total_leads']);
        $this->assertSame(18.2, $adCampRes['totals']['blended_cpl_qar']);
        $this->assertSame(2.45, $adCampRes['totals']['avg_ctr_pct']);
        $this->assertSame(4.2, $adCampRes['totals']['blended_roas']);
        $this->assertSame(1.8, $adCampRes['totals']['avg_frequency']);

        // Also verified via Assistant Chat + Ayan Oversight telemetry
        $ccAdCamp = app(LaleenCommandCenterService::class)->executeTool('read_ad_campaign_metrics', ['workspace' => 'salon']);
        $this->assertSame(728.0, $ccAdCamp['totals']['total_spent_qar']);
        $ayanScope = app(EaManagementChatService::class)->buildRoleScopedTelemetry($this->ayan, $now);
        $this->assertSame(728.0, $ayanScope['metrics']['paid_ads']['imported_campaign_metrics']['total_spent_qar']);

        // -----------------------------------------------------------------
        // 3. Daily Attendance, Stylist Upsells & Notices (`read_daily_attendance_and_upsells`)
        // -----------------------------------------------------------------
        $st1 = Staff::create(['name' => 'Amira Late Stylist', 'branch' => 'old_airport', 'is_remote' => false, 'bookable' => true]);
        $st2 = Staff::create(['name' => 'Lina Absent Tech', 'branch' => 'old_airport', 'is_remote' => false, 'bookable' => true]);
        $st3 = Staff::create(['name' => 'Nora Unchecked Stylist', 'branch' => 'old_airport', 'is_remote' => false, 'bookable' => true]);

        $patNora = ShiftPattern::create(['staff_id' => $st3->id, 'start_date' => '2026-12-01']);
        ShiftBlock::create(['shift_pattern_id' => $patNora->id, 'day_of_week' => 3, 'start_time' => '10:00:00', 'end_time' => '18:00:00']);

        StaffAttendance::create([
            'staff_id' => $st1->id,
            'attendance_date' => $todayStr,
            'status' => StaffAttendance::STATUS_LATE,
            'scheduled_start_time' => '10:00:00',
            'checked_in_at' => Carbon::parse("{$todayStr} 10:25:00", 'Asia/Qatar'),
            'late_minutes' => 25,
        ]);
        StaffAttendance::create([
            'staff_id' => $st2->id,
            'attendance_date' => $todayStr,
            'status' => StaffAttendance::STATUS_ABSENT,
            'notes' => 'Unexcused absence',
        ]);
        StaffNotice::create([
            'staff_id' => $st1->id,
            'notice_date' => $todayStr,
            'type' => 'Written Warning',
            'subject' => 'Repeated late check-ins',
            'description' => 'Third late arrival this week.',
        ]);

        $attRes = $voice->executeTool('read_daily_attendance_and_upsells', ['date' => 'today', 'branch' => 'old_airport']);
        $this->assertTrue($attRes['ok']);
        $this->assertSame(1, $attRes['attendance_totals']['late_count']);
        $this->assertSame(1, $attRes['attendance_totals']['absent_count']);
        $this->assertSame(1, $attRes['attendance_totals']['not_checked_in_yet_count']);
        $this->assertSame(25, $attRes['attendance_by_branch']['old_airport']['late'][0]['late_minutes']);
        $this->assertSame('Nora Unchecked Stylist', $attRes['attendance_by_branch']['old_airport']['not_checked_in_yet'][0]['name']);
        $this->assertSame(1, $attRes['staff_notices']['mtd_count']);

        // -----------------------------------------------------------------
        // 4. Active Offers, Services, Combos & Freebies (`read_offers_and_services`)
        // -----------------------------------------------------------------
        $catHair = ServiceCategory::create(['name' => 'Hair Treatments']);
        $svcKeratin = Service::create(['name' => 'Diamond Keratin', 'category_id' => $catHair->id, 'price' => 550, 'duration' => 120]);
        $svcBlowout = Service::create(['name' => 'Signature Blowout', 'category_id' => $catHair->id, 'price' => 120, 'duration' => 45]);

        Combo::create([
            'name' => 'Keratin + Glow Combo',
            'price' => 620,
            'quantity_included' => 2,
            'validity_days' => 30,
            'status' => 'active',
        ]);
        $fbPkg = ServiceFreebiePackage::create([
            'name' => 'Keratin + 1 Free Add-on',
            'anchor_service_id' => $svcKeratin->id,
            'price' => 550,
            'free_choices_count' => 1,
            'validity_days' => 7,
            'is_active' => true,
        ]);
        $fbPkg->eligibleServices()->attach($svcBlowout->id);

        MonthlyOffer::create([
            'title' => '230 QAR Winter Keratin Glow Promo',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'promo_price_qar' => 230,
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'branch_scope' => 'all',
            'channels' => [MonthlyOffer::CHANNEL_PAID_ADS],
            'terms_and_conditions' => 'Valid Sun–Thu before 4 PM at Old Airport and Al Wakrah.',
            'dream_outcome' => 'Mirror-smooth frizz-free hair for 10 weeks.',
            'flyer_status' => MonthlyOffer::FLYER_READY,
            'workflow_status' => MonthlyOffer::WORKFLOW_LIVE,
            'is_active' => true,
        ]);

        $offerRes = $voice->executeTool('read_offers_and_services', ['query' => 'Keratin']);
        $this->assertTrue($offerRes['ok']);
        $this->assertSame(1, $offerRes['active_offers_count']);
        $this->assertSame(230.0, $offerRes['active_offers'][0]['promo_price_qar']);
        $this->assertStringContainsString('Sun–Thu', (string) $offerRes['active_offers'][0]['terms_and_conditions']);
        $this->assertSame('Diamond Keratin', $offerRes['services'][0]['name']);
        $this->assertSame(550.0, $offerRes['services'][0]['price_qar']);
        $this->assertSame('Keratin + Glow Combo', $offerRes['combos'][0]['name']);
        $this->assertSame('Keratin + 1 Free Add-on', $offerRes['service_freebie_packages'][0]['name']);
        $this->assertContains('Signature Blowout', $offerRes['service_freebie_packages'][0]['eligible_freebies']);
    }

    public function test_tier_2_tools_client_retention_rituals_ecommerce_content_schedule_lead_drilldown_and_sundus_co_owner(): void
    {
        $now = Carbon::create(2026, 12, 30, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);
        $todayStr = $now->toDateString();

        // -----------------------------------------------------------------
        // 1. Client Lookup + Expiring Freebie Credits + Retention Radar in Live Voice
        // -----------------------------------------------------------------
        $client = Customer::create([
            'name' => 'Maryam Al-Kuwari',
            'phone' => '+97450991122',
            'loyalty_points' => 350,
        ]);
        $cat = ServiceCategory::create(['name' => 'Hair']);
        $svc = Service::create(['name' => 'Hair Spa', 'category_id' => $cat->id, 'price' => 250, 'duration' => 60]);
        $fbPkg = ServiceFreebiePackage::create([
            'name' => 'Spa + Freebie Deal',
            'anchor_service_id' => $svc->id,
            'price' => 250,
            'free_choices_count' => 1,
            'validity_days' => 7,
            'is_active' => true,
        ]);
        $anchorAppt = Appointment::create([
            'customer_id' => $client->id,
            'customer_name' => $client->name,
            'phone' => $client->phone,
            'branch' => 'old_airport',
            'booking_date' => $todayStr,
            'start_time' => '11:00:00',
            'appointment_datetime' => Carbon::parse("{$todayStr} 11:00:00", 'Asia/Qatar'),
            'service_name' => 'Hair Spa',
            'price' => 250,
            'status' => 'completed',
            'paid_at' => $now,
        ]);
        ClientFreebieCredit::create([
            'customer_id' => $client->id,
            'package_id' => $fbPkg->id,
            'anchor_appointment_id' => $anchorAppt->id,
            'slot_number' => 1,
            'status' => ClientFreebieCredit::STATUS_AVAILABLE,
            'unlocked_at' => $now,
            'expires_at' => $now->copy()->addDays(3)->endOfDay(),
        ]);

        $voice = app(GeminiLiveVoiceService::class);
        $clientRes = $voice->executeTool('lookup_client', ['query' => 'Maryam Al-Kuwari']);
        $this->assertTrue($clientRes['ok']);
        $this->assertSame(1, $clientRes['clients_count']);
        $this->assertSame(1, $clientRes['clients'][0]['available_freebie_credits_count']);

        $retRes = $voice->executeTool('read_retention_and_cancellations', ['cancellation_days' => 14, 'freebie_window_days' => 7]);
        $this->assertTrue($retRes['ok']);
        $this->assertSame(1, $retRes['expiring_freebie_credits']['expiring_soon_count']);
        $this->assertSame('Maryam Al-Kuwari', $retRes['expiring_freebie_credits']['expiring_credits'][0]['client_name']);

        // -----------------------------------------------------------------
        // 2. Laleen Rituals Ecommerce (`read_rituals_ecommerce` in Live Voice)
        // -----------------------------------------------------------------
        $ritProd = EcommerceProduct::create([
            'name' => 'Hunza Apricot Hair Oil',
            'sku' => 'LR-OIL-01',
            'selling_price' => 4500,
            'selling_price_qar' => 145,
            'unit_cogs' => 1200,
            'stock_qatar' => 3, // low stock <= 5
            'stock_pakistan' => 12,
        ]);
        EcommerceSale::create([
            'ecommerce_product_id' => $ritProd->id,
            'order_group_id' => 'ORD-QA-001',
            'channel' => 'Qatar',
            'quantity' => 2,
            'unit_price' => 145,
            'total_price' => 290,
            'sale_date' => $todayStr,
        ]);
        EcommerceAbandonedCheckout::create([
            'shopify_checkout_id' => 'chk_001',
            'customer_name' => 'Hessa Shopper',
            'phone' => '+97450887766',
            'region' => 'qa',
            'currency' => 'QAR',
            'subtotal_price' => 290,
            'status' => 'abandoned',
            'abandoned_at' => $now->copy()->subHours(2),
        ]);

        $ritRes = $voice->executeTool('read_rituals_ecommerce', ['region' => 'all']);
        $this->assertTrue($ritRes['ok']);
        $this->assertSame(1, $ritRes['qatar_qar']['orders_count']);
        $this->assertSame(290.0, $ritRes['qatar_qar']['revenue_qar']);
        $this->assertSame(1, $ritRes['low_stock']['qatar_count']);
        $this->assertSame(1, $ritRes['abandoned_checkouts']['open_abandoned_count']);
        $this->assertSame(290.0, $ritRes['abandoned_checkouts']['open_value_qar']);

        // -----------------------------------------------------------------
        // 3. Upcoming 7-Day Content Schedule (`read_content_schedule`) & Lead Drill-Down (`read_lead_queue_details`)
        // -----------------------------------------------------------------
        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => $now->copy()->addDays(2)->toDateString(),
            'service_or_topic' => 'Bridal Hair Trial Transformation',
            'pillar' => 'Transformations & Proof',
            'status' => MonthlyReelItem::STATUS_EDITED,
            'cover_ready' => false,
        ]);
        $storyDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'day_number' => 1,
            'scheduled_date' => $now->copy()->addDay()->toDateString(),
            'theme' => 'Hunza Oil Frizz Ritual',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $storyDay->id,
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => $now->copy()->addDay()->toDateString(),
            'slot_number' => 1,
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        $contentRes = $voice->executeTool('read_content_schedule', ['days' => 7, 'brand' => 'all']);
        $this->assertTrue($contentRes['ok']);
        $this->assertSame(1, $contentRes['brands'][ContentCalendarBrand::SALON]['upcoming_reels_count']);
        $this->assertSame(1, $contentRes['brands'][ContentCalendarBrand::SALON]['missing_covers_count']);
        $this->assertSame('Bridal Hair Trial Transformation', $contentRes['brands'][ContentCalendarBrand::SALON]['missing_cover_reels'][0]['topic']);
        $this->assertCount(1, $contentRes['brands'][ContentCalendarBrand::RITUALS]['upcoming_story_days']);

        Lead::create([
            'phone' => '+97450998877',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'service_interest' => ['Keratin'],
            'needful_done' => null,
            'next_followup_date' => $now->copy()->subDays(2)->toDateString(),
            'customer_remarks' => 'Asked for weekend slot',
        ]);
        Lead::create([
            'phone' => '+97450998878',
            'assigned_agent_id' => $this->areeba->id,
            'category' => 'inquiry',
            'source' => 'WhatsApp',
            'needful_done' => 'no',
            'lost_reason' => 'Too expensive',
        ]);

        $leadDrill = $voice->executeTool('read_lead_queue_details', ['bucket' => 'overdue', 'agent_name' => 'Zoya']);
        $this->assertTrue($leadDrill['ok']);
        $this->assertSame(1, $leadDrill['queue_counts']['crm_overdue']);
        $this->assertSame(1, $leadDrill['matched_count']);
        $this->assertSame('Zoya', $leadDrill['leads'][0]['agent']);
        $this->assertSame(1, $leadDrill['lost_reasons_mtd']['Too expensive']);

        // -----------------------------------------------------------------
        // 4. Sundus Co-Owner Handling (Never Retired, Never Subordinate!)
        // -----------------------------------------------------------------
        $sundus = User::factory()->create([
            'name' => 'Sundus',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->assertFalse(EaRosterAndKpiTelemetryService::isLegacyRetiredName('Sundus'));
        $this->assertTrue(EaRosterAndKpiTelemetryService::isCoOwnerName('Sundus'));

        $rosterSvc = app(EaRosterAndKpiTelemetryService::class);
        $roster = $rosterSvc->activeRoster($now);
        $compact = $rosterSvc->compactRosterSnapshot($now);

        // Sundus appears cleanly in `co_owners` (Executive Leadership), NEVER in subordinate `crm_users` / `active_team`
        $this->assertNotEmpty($roster['co_owners']);
        $this->assertSame('Sundus', $roster['co_owners'][0]['name']);
        $this->assertSame(['Co-Owner'], $roster['co_owners'][0]['role_labels']);
        $this->assertSame('Sundus', $compact['co_owners'][0]['name']);
        $this->assertNotContains('Sundus', array_column($compact['active_team'], 'name'));

        // `findActiveMember('Sundus')` finds her as Co-Owner, and Chain of Command NEVER treats her as a subordinate direct report
        $foundSundus = $rosterSvc->findActiveMember('Sundus', $now);
        $this->assertNotNull($foundSundus);
        $this->assertTrue((bool) ($foundSundus['is_co_owner'] ?? false));
        $this->assertSame(['Co-Owner'], $foundSundus['role_labels']);
        $this->assertFalse(app(EaChainOfCommandResolver::class)->isDirectReport($sundus));
    }

    public function test_tier_3_compliance_docs_historical_kpis_qa_fail_reasons_branch_evals_stock_audits_remote_shifts_and_lost_reasons(): void
    {
        $now = Carbon::create(2026, 12, 30, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);
        $todayStr = $now->toDateString();

        $voice = app(GeminiLiveVoiceService::class);
        $cc = app(LaleenCommandCenterService::class);
        $oversight = app(EaManagementChatService::class);

        // -----------------------------------------------------------------
        // 1. Expiring Staff & Legal Documents (`read_expiring_documents`)
        // -----------------------------------------------------------------
        $oaStylist = Staff::create(['name' => 'Farah OA Stylist', 'branch' => 'old_airport', 'is_remote' => false, 'bookable' => true]);
        $wkStylist = Staff::create(['name' => 'Huda WK Stylist', 'branch' => 'wakrah', 'is_remote' => false, 'bookable' => true]);

        // Expired QID (-5 days) at Old Airport
        StaffDocument::create([
            'staff_id' => $oaStylist->id,
            'category' => 'qid',
            'title' => 'Farah QID',
            'expiry_date' => $now->copy()->subDays(5)->toDateString(),
            'file_path' => 'private/staff/farah_qid.pdf',
            'original_filename' => 'farah_qid.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 12000,
            'verification_status' => StaffDocument::STATUS_VERIFIED,
        ]);
        // Expiring within 30d (+18 days) Passport at Al Wakrah
        StaffDocument::create([
            'staff_id' => $wkStylist->id,
            'category' => 'passport',
            'title' => 'Huda Passport',
            'expiry_date' => $now->copy()->addDays(18)->toDateString(),
            'file_path' => 'private/staff/huda_pass.pdf',
            'original_filename' => 'huda_pass.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 14000,
            'verification_status' => StaffDocument::STATUS_VERIFIED,
        ]);
        // Expiring in 31–60d (+45 days) Legal CR for Old Airport
        LegalDocument::create([
            'scope' => 'old_airport',
            'category' => 'commercial_registration',
            'title' => 'Old Airport Commercial Registration',
            'expiry_date' => $now->copy()->addDays(45)->toDateString(),
            'file_path' => 'private/legal/oa_cr.pdf',
            'original_filename' => 'oa_cr.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 18000,
        ]);
        // Valid > 60d (+95 days) Trade License — MUST NOT be flagged inside 60d window!
        LegalDocument::create([
            'scope' => 'company',
            'category' => 'trade_license',
            'title' => 'HQ Trade License Valid',
            'expiry_date' => $now->copy()->addDays(95)->toDateString(),
            'file_path' => 'private/legal/hq_tl.pdf',
            'original_filename' => 'hq_tl.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 18000,
        ]);

        $docRes = $voice->executeTool('read_expiring_documents', ['horizon_days' => 60, 'scope' => 'all']);
        $this->assertTrue($docRes['ok']);
        $this->assertSame(1, $docRes['totals']['expired_count']);
        $this->assertSame(1, $docRes['totals']['expiring_30d_count']);
        $this->assertSame(1, $docRes['totals']['expiring_31_60d_count']);
        $this->assertSame(3, $docRes['totals']['total_flagged_count']);
        $this->assertSame(2, $docRes['totals']['staff_flagged_count']);
        $this->assertSame(1, $docRes['totals']['legal_flagged_count']);

        // Assistant Chat tool parity
        $ccDocs = $cc->executeTool('read_expiring_documents', ['horizon_days' => 30]);
        $this->assertSame(2, $ccDocs['totals']['total_flagged_count']);

        // Shaukat Oversight scope receives full expiring compliance docs
        $shaukatScope = $oversight->buildRoleScopedTelemetry($this->shaukat, $now);
        $this->assertSame(1, $shaukatScope['metrics']['legal']['expiring_documents']['expired_count']);
        $this->assertSame(1, $shaukatScope['metrics']['legal']['expiring_documents']['expiring_30d_count']);
        $this->assertSame(1, $shaukatScope['metrics']['legal']['expiring_documents']['expiring_31_60d_count']);

        // Ahana Oversight scope sees ONLY Old Airport's expired staff doc (NOT Al Wakrah's Huda!)
        $ahanaScope = $oversight->buildRoleScopedTelemetry($this->ahana, $now);
        $this->assertSame(1, $ahanaScope['metrics']['branch_ops']['expiring_staff_documents']['expired_count']);
        $this->assertSame(0, $ahanaScope['metrics']['branch_ops']['expiring_staff_documents']['expiring_30d_count']);
        $this->assertSame('Farah OA Stylist', $ahanaScope['metrics']['branch_ops']['expiring_staff_documents']['flagged_items'][0]['staff_name']);

        // -----------------------------------------------------------------
        // 2. Historical Monthly KPIs + QA Fail Reasons (`read_historical_kpis_and_qa`)
        // -----------------------------------------------------------------
        $allPass = [];
        foreach (array_keys(KpiChatEvaluation::QUESTIONS) as $qNum) {
            $allPass["q{$qNum}"] = 'pass';
        }
        $answersFailTwo = $allPass;
        $answersFailTwo['q2'] = 'fail'; // Asked for booking directly? (15 pts)
        $answersFailTwo['q4'] = 'fail'; // Followed up if client went quiet? (15 pts)

        // Last-month (Nov 2026) Chat QA evaluation for Areeba
        KpiChatEvaluation::create([
            'agent_id' => $this->areeba->id,
            'agent_ids' => [$this->areeba->id],
            'agent_names' => [$this->areeba->name],
            'evaluator_id' => $this->laden->id,
            'evaluation_date' => '2026-11-18',
            'answers' => $answersFailTwo,
            'total_score' => 140,
            'percentage' => 82.35,
            'notes' => 'Did not ask directly for a booking slot and let lead go cold.',
        ]);
        // Current-month (Dec 2026) Chat QA evaluation for Zoya
        KpiChatEvaluation::create([
            'agent_id' => $this->zoya->id,
            'agent_ids' => [$this->zoya->id],
            'agent_names' => [$this->zoya->name],
            'evaluator_id' => $this->laden->id,
            'evaluation_date' => '2026-12-22',
            'answers' => $answersFailTwo,
            'total_score' => 140,
            'percentage' => 82.35,
            'notes' => 'Missed booking close CTA on keratin inquiry.',
        ]);

        // Minal DM spot check failure in Dec 2026
        SocialMediaDmSpotCheck::create([
            'check_date' => '2026-12-24',
            'month_key' => '2026-12',
            'specialist_id' => $this->minal->id,
            'platforms_checked' => ['instagram', 'tiktok'],
            'replied_within_15_min' => false,
            'routed_to_whatsapp_100' => true,
            'notes' => 'Two Instagram DMs waited 38 minutes before response.',
        ]);

        // Historical month lookup (`2026-11` / `last_month`) via both Live Voice tools
        $histVoice = $voice->executeTool('read_historical_kpis_and_qa', [
            'staff_name' => 'Areeba',
            'month' => 'last_month',
            'compare_previous_month' => true,
        ]);
        $this->assertTrue($histVoice['ok']);
        $this->assertSame('2026-11', $histVoice['month']);
        $this->assertFalse($histVoice['is_current_month']);
        $this->assertSame(1, $histVoice['chat_qa_details']['evaluations_count']);
        $this->assertArrayHasKey('Asked for booking directly?', $histVoice['chat_qa_details']['top_failed_questions']);
        $this->assertArrayHasKey('Followed up if client went quiet?', $histVoice['chat_qa_details']['top_failed_questions']);
        $this->assertStringContainsString('booking slot', (string) $histVoice['chat_qa_details']['recent_evaluations'][0]['notes']);

        // Also test direct `month` arg on `get_staff_kpi_status` (Live Voice) & `read_team_roster_and_kpis` (Assistant Chat)
        $novKpi = $voice->executeTool('get_staff_kpi_status', ['staff_name' => 'Areeba', 'month' => '2026-11']);
        $this->assertSame('2026-11', $novKpi['month']);
        $this->assertFalse($novKpi['is_current_month']);
        $ccNovKpi = $cc->executeTool('read_team_roster_and_kpis', ['staff_name' => 'Areeba', 'month' => '2026-11']);
        $this->assertSame('2026-11', $ccNovKpi['month']);

        // Minal DM Spot Check fail reasons via Assistant Chat & Minal Oversight scope
        $minalQa = $cc->executeTool('read_historical_kpis_and_qa', ['staff_name' => 'Minal', 'month' => '2026-12']);
        $this->assertSame(1, $minalQa['social_dm_spot_checks']['failed_checks']);
        $this->assertSame(1, $minalQa['social_dm_spot_checks']['fail_reasons_breakdown']['Failed <=15 min Reply SLA']);
        $this->assertStringContainsString('38 minutes', (string) $minalQa['social_dm_spot_checks']['recent_checks'][0]['notes']);

        $minalScope = $oversight->buildRoleScopedTelemetry($this->minal, $now);
        $this->assertSame(1, $minalScope['metrics']['social_media_agent']['dm_spot_check_fail_reasons']['Failed <=15 min Reply SLA']);

        // -----------------------------------------------------------------
        // 3. Branch Evaluation Findings & Stock Shrinkage / Negative Usage / Pending Sheets
        // -----------------------------------------------------------------
        $beAnswers = [];
        foreach (BranchEvaluation::questionFields() as $qf) {
            $beAnswers[$qf] = 5;
        }
        $beAnswers['q5'] = 1; // Dress Code & Hygiene: spotless salon
        $beAnswers['q7'] = 1; // Customer Care: offered tea/coffee/water within 2 mins

        BranchEvaluation::create([
            'branch' => 'old_airport',
            'manager' => 'Ahana',
            'evaluation_date' => '2026-12-28',
            'answers' => $beAnswers,
            'remarks' => [
                'q5' => 'Hair clippings left near station 3 mirror.',
                'q7' => 'Reception did not offer water on arrival.',
            ],
            'total_score' => 127,
            'percentage' => 94.07,
            'grade' => 'Excellent',
            'action_plan' => 'Enforce 2-minute hospitality tray and immediate sweep between clients.',
        ]);

        $cmpEvalVoice = $voice->executeTool('read_branch_complaints_and_evals', ['branch' => 'old_airport']);
        $this->assertTrue($cmpEvalVoice['ok']);
        $this->assertNotEmpty($cmpEvalVoice['recent_branch_evaluations']);
        $latestBe = $cmpEvalVoice['branches']['old_airport']['branch_evaluations']['latest_evaluation'];
        $this->assertSame(94.1, $latestBe['percentage']);
        $this->assertSame(2, $latestBe['failed_findings_count']);
        $this->assertStringContainsString('station 3 mirror', (string) $latestBe['failed_findings'][0]['remark']);

        // Assistant Chat `read_staff_upsells_and_evaluations` also surfaces branch evaluation findings
        $ccStaffEval = $cc->executeTool('read_staff_upsells_and_evaluations', ['branch' => 'old_airport']);
        $this->assertSame(2, $ccStaffEval['branch_evaluations']['old_airport']['latest_evaluation']['failed_findings_count']);

        // Stock Shrinkage (`hasRetailShrinkage`), Negative Usage (`hasNegativeUsage`), and Pending Approval Sheet
        $bounds = StockWeek::weekBoundsFor($now);
        $stockWeek = StockWeek::create([
            'branch' => 'old_airport',
            'week_start_date' => $bounds['start_str'],
            'week_end_date' => $bounds['end_str'],
            'status' => StockWeek::STATUS_SUBMITTED,
            'submitted_by' => $this->ahana->id,
            'submitted_at' => $now->copy()->subHours(2),
        ]);
        $retailItem = StockItem::create([
            'name' => 'Laleen Gloss Serum Retail 100ml',
            'item_type' => StockItem::TYPE_RETAIL,
            'category' => 'retail',
            'unit' => 'Bottle',
            'par_old_airport' => 10,
            'par_al_wakrah' => 10,
            'is_active' => true,
        ]);
        $backbarItem = StockItem::create([
            'name' => 'Olaplex No.2 Backbar 500ml',
            'item_type' => StockItem::TYPE_BACKBAR,
            'category' => 'treatments',
            'unit' => 'Bottle',
            'par_old_airport' => 5,
            'par_al_wakrah' => 5,
            'is_active' => true,
        ]);
        // Retail Shrinkage: used_qty (4) > retail_sold_qty (1) -> unexplained gap of 3!
        StockWeekEntry::create([
            'stock_week_id' => $stockWeek->id,
            'stock_item_id' => $retailItem->id,
            'opening_qty' => 10,
            'received_qty' => 0,
            'transfer_net_qty' => 0,
            'closing_qty' => 6,
            'used_qty' => 4,
            'retail_sold_qty' => 1,
        ]);
        // Negative Usage: used_qty = -2
        StockWeekEntry::create([
            'stock_week_id' => $stockWeek->id,
            'stock_item_id' => $backbarItem->id,
            'opening_qty' => 4,
            'received_qty' => 0,
            'transfer_net_qty' => 0,
            'closing_qty' => 6,
            'used_qty' => -2,
            'retail_sold_qty' => 0,
        ]);

        $stockRes = $voice->executeTool('read_branch_stock', ['branch' => 'old_airport']);
        $this->assertTrue($stockRes['ok']);
        $this->assertSame(1, $stockRes['totals']['retail_shrinkage_count']);
        $this->assertSame(1, $stockRes['totals']['negative_usage_count']);
        $this->assertSame(1, $stockRes['totals']['pending_approval_sheets_count']);
        $this->assertSame(3.0, $stockRes['branches']['old_airport']['retail_shrinkage_items'][0]['unexplained_gap_qty']);
        $this->assertSame(-2.0, $stockRes['branches']['old_airport']['negative_usage_items'][0]['used_qty']);
        $this->assertSame('Pending Approval', $stockRes['branches']['old_airport']['pending_approval_sheets'][0]['status_label']);

        // Ahana Oversight telemetry also reflects both branch evaluation findings AND stock audit flags
        $ahanaScope2 = $oversight->buildRoleScopedTelemetry($this->ahana, $now);
        $this->assertSame(2, $ahanaScope2['metrics']['branch_ops']['latest_branch_evaluation']['failed_findings_count']);
        $this->assertSame(1, $ahanaScope2['metrics']['branch_ops']['branch_stock']['retail_shrinkage_count']);
        $this->assertSame(1, $ahanaScope2['metrics']['branch_ops']['branch_stock']['negative_usage_count']);
        $this->assertSame(1, $ahanaScope2['metrics']['branch_ops']['branch_stock']['pending_approval_sheets_count']);

        // -----------------------------------------------------------------
        // 4. Remote Agent Shift Logs (`agent_shift_logs`) & Lost/Disqualified Lead Breakdown (today / 7d / 30d)
        // -----------------------------------------------------------------
        AgentShiftLog::create([
            'user_id' => $this->areeba->id,
            'date' => $todayStr,
            'shift' => 'morning',
            'check_in_time' => '08:00:00',
            'check_out_time' => '16:00:00', // 480m >= 450m => full
        ]);
        AgentShiftLog::create([
            'user_id' => $this->zoya->id,
            'date' => $todayStr,
            'shift' => 'evening',
            'check_in_time' => '14:30:00',
            'check_out_time' => '18:30:00', // 240m < 450m => short
        ]);

        $attWithRemote = $voice->executeTool('read_daily_attendance_and_upsells', ['date' => 'today']);
        $this->assertSame(2, $attWithRemote['remote_agent_shift_logs']['logged_count']);
        $this->assertSame(1, $attWithRemote['remote_agent_shift_logs']['full_shift_count']);
        $this->assertSame(1, $attWithRemote['remote_agent_shift_logs']['short_shift_count']);

        $shiftsWithRemote = $cc->executeTool('read_shift_schedules', ['date' => 'today']);
        $this->assertSame(1, $shiftsWithRemote['remote_agent_shift_logs']['full_shift_count']);
        $this->assertSame(1, $shiftsWithRemote['remote_agent_shift_logs']['short_shift_count']);

        // Lost leads & disqualified social leads across today, 7d, and 30d
        Lead::create([
            'phone' => '+97455001101',
            'assigned_agent_id' => $this->areeba->id,
            'category' => 'inquiry',
            'source' => 'WhatsApp',
            'needful_done' => 'no',
            'lost_reason' => 'Too expensive',
        ]);
        $lost3d = Lead::create([
            'phone' => '+97455001102',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'inquiry',
            'source' => 'WhatsApp',
            'needful_done' => 'no',
            'lost_reason' => 'Too expensive',
        ]);
        Lead::withoutTimestamps(fn () => $lost3d->forceFill([
            'created_at' => $now->copy()->subDays(3),
            'updated_at' => $now->copy()->subDays(3),
        ])->save());

        $lost18d = Lead::create([
            'phone' => '+97455001103',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'inquiry',
            'source' => 'WhatsApp',
            'needful_done' => 'no',
            'lost_reason' => 'No slot available',
        ]);
        Lead::withoutTimestamps(fn () => $lost18d->forceFill([
            'created_at' => $now->copy()->subDays(18),
            'updated_at' => $now->copy()->subDays(18),
        ])->save());

        $disq2d = Lead::create([
            'phone' => '+97455001104',
            'logged_by_user_id' => $this->minal->id,
            'category' => 'inquiry',
            'source' => 'Instagram',
            'inbound_qualification_status' => Lead::INBOUND_QUAL_DISQUALIFIED,
            'disqualification_reason' => 'Spam / Fake',
        ]);
        Lead::withoutTimestamps(fn () => $disq2d->forceFill([
            'created_at' => $now->copy()->subDays(2),
            'updated_at' => $now->copy()->subDays(2),
        ])->save());

        $leadInsights = $voice->executeTool('read_lead_queue_details', ['bucket' => 'lost']);
        $this->assertTrue($leadInsights['ok']);
        $this->assertSame(1, $leadInsights['lost_and_disqualification_insights']['today']['lost_count']);
        $this->assertSame(2, $leadInsights['lost_and_disqualification_insights']['7d']['lost_count']);
        $this->assertSame('Too expensive', $leadInsights['lost_and_disqualification_insights']['7d']['top_lost_reason']);
        $this->assertSame(3, $leadInsights['lost_and_disqualification_insights']['30d']['lost_count']);
        $this->assertSame(1, $leadInsights['lost_and_disqualification_insights']['30d']['lost_reasons']['No slot available']);
        $this->assertSame(1, $leadInsights['lost_and_disqualification_insights']['7d']['disqualified_count']);
        $this->assertSame('Spam / Fake', $leadInsights['lost_and_disqualification_insights']['7d']['top_disqualification_reason']);
        $this->assertSame(3, $leadInsights['matched_count']);

        // Laden's Oversight telemetry gets remote agent shift logs + Chat QA fail reasons + 7d lost reasons!
        $ladenScope = $oversight->buildRoleScopedTelemetry($this->laden, $now);
        $this->assertSame(1, $ladenScope['metrics']['coordinator']['remote_agent_shift_logs_today']['full_shift_count']);
        $this->assertSame(1, $ladenScope['metrics']['coordinator']['remote_agent_shift_logs_today']['short_shift_count']);
        $this->assertArrayHasKey('Asked for booking directly?', $ladenScope['metrics']['coordinator']['chat_qa_top_fail_reasons']);
        $this->assertSame(2, $ladenScope['metrics']['coordinator']['lost_reasons_7d']['Too expensive']);
    }

    public function test_pre_opening_time_of_day_guard_pivots_to_yesterday_eod_and_pos_without_flagging_today_zero(): void
    {
        // 08:15 AM AST — salons are CLOSED (operating hours: 10:00 AM – 10:00 PM AST)
        $preOpen = Carbon::create(2026, 12, 30, 8, 15, 0, 'Asia/Qatar');
        Carbon::setTestNow($preOpen);
        $todayStr = $preOpen->toDateString();
        $yesterdayStr = $preOpen->copy()->subDay()->toDateString();

        // Today: 2 upcoming unpaid appointments (0 QAR POS today) + 1 scheduled stylist not yet checked in
        Appointment::create([
            'customer_name' => 'Morning Booking One',
            'phone' => '+97450112201',
            'branch' => 'old_airport',
            'booking_date' => $todayStr,
            'start_time' => '11:00:00',
            'appointment_datetime' => Carbon::parse("{$todayStr} 11:00:00", 'Asia/Qatar'),
            'service_name' => 'Blowout',
            'price' => 150,
            'status' => 'confirmed',
        ]);
        Appointment::create([
            'customer_name' => 'Morning Booking Two',
            'phone' => '+97450112202',
            'branch' => 'old_airport',
            'booking_date' => $todayStr,
            'start_time' => '13:00:00',
            'appointment_datetime' => Carbon::parse("{$todayStr} 13:00:00", 'Asia/Qatar'),
            'service_name' => 'Keratin',
            'price' => 500,
            'status' => 'confirmed',
        ]);

        $st = Staff::create(['name' => 'Salma Opening Stylist', 'branch' => 'old_airport', 'is_remote' => false, 'bookable' => true]);
        $pat = ShiftPattern::create(['staff_id' => $st->id, 'start_date' => '2026-12-01']);
        ShiftBlock::create(['shift_pattern_id' => $pat->id, 'day_of_week' => 3, 'start_time' => '10:00:00', 'end_time' => '20:00:00']);

        // Yesterday: 1 unpaid appointment (450 QAR) at Old Airport + Old Airport submitted EOD, Al Wakrah MISSING EOD
        Appointment::create([
            'customer_name' => 'Yesterday Unpaid Client',
            'phone' => '+97450112299',
            'branch' => 'old_airport',
            'booking_date' => $yesterdayStr,
            'start_time' => '18:00:00',
            'appointment_datetime' => Carbon::parse("{$yesterdayStr} 18:00:00", 'Asia/Qatar'),
            'service_name' => 'Protein Hair Treatment',
            'price' => 450,
            'status' => 'confirmed',
        ]);
        DailyBranchClose::create([
            'branch' => 'old_airport',
            'close_date' => $yesterdayStr,
            'entered_cash_qar' => 400,
            'entered_card_qar' => 600,
            'entered_transfer_qar' => 0,
            'expected_cash_qar' => 400,
            'expected_card_qar' => 600,
            'expected_transfer_qar' => 0,
            'cash_variance_qar' => 0,
            'card_variance_qar' => 0,
            'transfer_variance_qar' => 0,
            'total_variance_qar' => 0,
            'status' => DailyBranchClose::STATUS_BALANCED,
            'submitted_by' => $this->ahana->id,
            'submitted_at' => $preOpen->copy()->subHours(10),
        ]);

        // 1. Operating hours helper + Bible time rule
        $op = OpsAuditService::operatingHoursContext($preOpen);
        $this->assertTrue($op['is_pre_opening']);
        $this->assertSame('pre_opening', $op['window_state']);
        $this->assertSame('10:00 AM – 10:00 PM AST', $op['operating_hours']);
        $this->assertSame('yesterday', $op['eod_pos_focus_label']);
        $this->assertSame($yesterdayStr, $op['eod_pos_focus_date']);

        $timeRule = app(CrmOperationalBible::class)->timeAndDeadlineRule($preOpen);
        $this->assertStringContainsString('10:00 AM – 10:00 PM AST', $timeRule);
        $this->assertStringContainsString('PRE-OPENING RULE (BEFORE 10:00 AM AST', $timeRule);
        $this->assertStringContainsString('NEVER flag "0 POS revenue today"', $timeRule);

        // 2. Live Voice `get_branch_pulse` respects BOTH Pre-Opening AND Salon Floor POS Offline (default false):
        //    never flags unpaid POS checkouts while still surfacing yesterday's missing Blind EOD
        $voice = app(GeminiLiveVoiceService::class);
        $pulse = $voice->executeTool('get_branch_pulse', ['branch' => 'all', 'range' => 'today']);
        $this->assertTrue($pulse['ok']);
        $this->assertTrue($pulse['operating_hours']['is_pre_opening']);
        $this->assertFalse($pulse['salon_floor_pos_checkouts_enabled']);
        $diagText = implode(' ', (array) ($pulse['diagnostics'] ?? []));
        $this->assertStringNotContainsString('likely front desk missed POS checkout logging', $diagText);
        $this->assertStringNotContainsString('still unclosed from yesterday', $diagText);
        $this->assertStringContainsString('Salon floor POS checkouts are NOT yet rolled out', $diagText);
        $this->assertStringContainsString('Pre-opening', $diagText);
        $this->assertStringContainsString('Al Wakrah is missing yesterday\'s', $diagText);

        // When Owner explicitly enables Salon Floor POS checkouts, yesterday's 450 QAR unpaid gap surfaces cleanly
        config(['services.ea.salon_floor_pos_checkouts_enabled' => true]);
        $pulseEnabled = $voice->executeTool('get_branch_pulse', ['branch' => 'all', 'range' => 'today']);
        $this->assertTrue($pulseEnabled['salon_floor_pos_checkouts_enabled']);
        $this->assertStringContainsString('450 QAR', implode(' ', (array) ($pulseEnabled['diagnostics'] ?? [])));
        config(['services.ea.salon_floor_pos_checkouts_enabled' => false]);

        // 3. `read_finance_and_eod` & `read_daily_attendance_and_upsells` reflect pre-opening cleanly
        $fin = $voice->executeTool('read_finance_and_eod', ['branch' => 'all', 'date' => 'today']);
        $this->assertTrue($fin['operating_hours']['is_pre_opening']);
        $this->assertSame(1, $fin['yesterday_pos_gap']['unpaid_count']);
        $this->assertSame(450.0, $fin['yesterday_pos_gap']['unpaid_revenue_qar']);
        $this->assertStringContainsString('Pre-opening', $fin['spoken_summary']);

        $att = $voice->executeTool('read_daily_attendance_and_upsells', ['date' => 'today', 'branch' => 'old_airport']);
        $this->assertTrue($att['pre_opening_checkins_normal']);
        $this->assertStringContainsString('salons open 10:00 AM AST', $att['spoken_summary']);
    }

    public function test_team_oversight_closed_loop_done_verification_rejects_false_claims_and_resolves_only_when_db_clear(): void
    {
        // Force deterministic mode (no live Gemini HTTP calls needed for closed-loop DB verification assertions)
        config(['services.gemini.api_key' => '', 'services.gemini.key' => '']);

        $chatSvc = app(EaManagementChatService::class);
        $now = Carbon::create(2026, 12, 30, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        // -----------------------------------------------------------------
        // A. Lead Backlog (Laden) — false "Done, all cleared" rejected while 2 overdue CRM leads remain
        // -----------------------------------------------------------------
        $l1 = Lead::create([
            'phone' => '+97450880001',
            'assigned_agent_id' => $this->zoya->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'needful_done' => null,
            'next_followup_date' => $now->copy()->subDays(2)->toDateString(),
        ]);
        $l2 = Lead::create([
            'phone' => '+97450880002',
            'assigned_agent_id' => $this->areeba->id,
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'needful_done' => null,
            'next_followup_date' => $now->copy()->subDay()->toDateString(),
        ]);

        $leadThread = EaManagementThread::create([
            'staff_user_id' => $this->laden->id,
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'title' => 'Clear Chat Team Overdue Lead Backlog',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => $now->copy()->addHours(2),
            'is_test' => true,
        ]);

        $bluffRes = $chatSvc->handleStaffReply($leadThread, $this->laden, 'Done, all cleared!', false, $now);
        $this->assertFalse($bluffRes['db_verification']['verified']);
        $this->assertSame(2, $bluffRes['db_verification']['remaining_count']);
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $bluffRes['thread']->status);
        $this->assertSame('db_verification_failed', $bluffRes['ea_message']->metadata['guardrail_triggered']);
        $this->assertStringNotContainsString('Thanks', $bluffRes['ea_message']->body);
        $this->assertStringContainsString('2', $bluffRes['ea_message']->body);
        $this->assertStringContainsString('holding the', $bluffRes['ea_message']->body);

        // Now actually clear both leads in the DB and reply again -> resolves cleanly!
        $l1->update(['needful_done' => 'booked']);
        $l2->update(['needful_done' => 'booked']);
        $resolvedLead = $chatSvc->handleStaffReply($leadThread->fresh(), $this->laden, 'All cleared now', false, $now);
        $this->assertTrue($resolvedLead['db_verification']['verified']);
        $this->assertSame(0, $resolvedLead['db_verification']['remaining_count']);
        $this->assertSame(EaManagementThread::STATUS_RESOLVED, $resolvedLead['thread']->status);

        // -----------------------------------------------------------------
        // B. Monthly Offers Readiness (Laden) — false "Uploaded" rejected while offer flyer is still `to_design`
        // -----------------------------------------------------------------
        $offer = MonthlyOffer::create([
            'title' => 'January Keratin Launch Promo',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'promo_price_qar' => 230,
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'branch_scope' => 'all',
            'channels' => [MonthlyOffer::CHANNEL_PAID_ADS],
            'terms_and_conditions' => 'Valid at Old Airport and Al Wakrah.',
            'flyer_status' => MonthlyOffer::FLYER_TO_DESIGN,
            'workflow_status' => MonthlyOffer::WORKFLOW_TO_SETUP,
            'is_active' => true,
        ]);

        $offerThread = EaManagementThread::create([
            'staff_user_id' => $this->laden->id,
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'title' => 'Complete Offer Readiness (Graphic Post & Workflow)',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => $now->copy()->addHours(2),
            'is_test' => true,
        ]);

        $offerBluff = $chatSvc->handleStaffReply($offerThread, $this->laden, 'Uploaded and done.', false, $now);
        $this->assertFalse($offerBluff['db_verification']['verified']);
        $this->assertSame(1, $offerBluff['db_verification']['remaining_count']);
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $offerBluff['thread']->status);
        $this->assertStringNotContainsString('Thanks', $offerBluff['ea_message']->body);
        $this->assertStringContainsString('January Keratin Launch Promo', $offerBluff['ea_message']->body);

        // Mark offer ready in DB -> resolves on next completion reply!
        $offer->update([
            'flyer_status' => MonthlyOffer::FLYER_READY,
            'workflow_status' => MonthlyOffer::WORKFLOW_LIVE,
        ]);
        $offerDone = $chatSvc->handleStaffReply($offerThread->fresh(), $this->laden, 'Uploaded now', false, $now);
        $this->assertTrue($offerDone['db_verification']['verified']);
        $this->assertSame(EaManagementThread::STATUS_RESOLVED, $offerDone['thread']->status);

        // -----------------------------------------------------------------
        // C. Blind EOD Close Pre-Opening (Ahana at 08:30 AST) — verifies yesterday's `daily_branch_closes`
        // -----------------------------------------------------------------
        $preOpen = Carbon::create(2026, 12, 30, 8, 30, 0, 'Asia/Qatar');
        Carbon::setTestNow($preOpen);
        $yesterdayStr = $preOpen->copy()->subDay()->toDateString();

        $eodThread = EaManagementThread::create([
            'staff_user_id' => $this->ahana->id,
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
            'title' => 'Submit Missing Blind EOD Close — Old Airport',
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_CRITICAL,
            'due_at' => $preOpen->copy()->setTime(10, 0, 0),
            'is_test' => true,
        ]);

        $eodBluff = $chatSvc->handleStaffReply($eodThread, $this->ahana, 'Fixed, Blind EOD is closed.', false, $preOpen);
        $this->assertFalse($eodBluff['db_verification']['verified']);
        $this->assertSame(1, $eodBluff['db_verification']['remaining_count']);
        $this->assertSame(EaManagementThread::STATUS_ACTION_REQUIRED, $eodBluff['thread']->status);
        $this->assertStringContainsString('Blind EOD Close is still not submitted', $eodBluff['ea_message']->body);

        // Submit yesterday's Blind EOD Close -> resolves cleanly even with 0 QAR revenue today before 10:00 AM AST!
        DailyBranchClose::create([
            'branch' => 'old_airport',
            'close_date' => $yesterdayStr,
            'entered_cash_qar' => 500,
            'entered_card_qar' => 500,
            'entered_transfer_qar' => 0,
            'expected_cash_qar' => 500,
            'expected_card_qar' => 500,
            'expected_transfer_qar' => 0,
            'cash_variance_qar' => 0,
            'card_variance_qar' => 0,
            'transfer_variance_qar' => 0,
            'total_variance_qar' => 0,
            'status' => DailyBranchClose::STATUS_BALANCED,
            'submitted_by' => $this->ahana->id,
            'submitted_at' => $preOpen,
        ]);

        $eodResolved = $chatSvc->handleStaffReply($eodThread->fresh(), $this->ahana, 'Submitted', false, $preOpen);
        $this->assertTrue($eodResolved['db_verification']['verified']);
        $this->assertSame(EaManagementThread::STATUS_RESOLVED, $eodResolved['thread']->status);
    }

    public function test_bluf_opening_and_anti_repetition_rules_enforced_in_bible_live_voice_and_assistant_chat(): void
    {
        $now = Carbon::create(2026, 12, 30, 8, 30, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        $bible = app(CrmOperationalBible::class);
        $voicePersona = $bible->inCrmVoicePersonaPrompt();
        $this->assertLessThan(3600, mb_strlen($voicePersona));
        $this->assertStringContainsString('BLUF', $voicePersona);
        $this->assertStringContainsString('3–5 word cue', $voicePersona);
        $this->assertStringContainsString('never contradict yourself', $voicePersona);

        $audit = app(OpsAuditService::class)->runFullAudit($now);
        $this->assertTrue($audit['meta']['operating_hours']['is_pre_opening']);

        $voiceSys = app(GeminiLiveVoiceService::class)->buildVoiceSystemInstruction($audit, $this->afnan);
        $this->assertStringContainsString('ANTI-REPETITION & TOOL-CALL DISCIPLINE', $voiceSys);
        $this->assertStringContainsString('3-to-5-word cue', $voiceSys);
        $this->assertStringContainsString('Checking live numbers...', $voiceSys);
        $this->assertStringContainsString('NEVER repeat the same metrics', $voiceSys);
        $this->assertStringContainsString('ZERO SELF-CONTRADICTION ON ACTIONS', $voiceSys);
        $this->assertStringContainsString('PROACTIVE BLUF OPENING', $voiceSys);
        $this->assertStringContainsString('top 1–2 active operational leaks/risks', $voiceSys);
        $this->assertStringContainsString('NEVER open with passive prompts like "What would you like to tackle first?"', $voiceSys);
        $this->assertStringNotContainsString('or asking what Afnan would like to tackle first', $voiceSys);
        $this->assertStringContainsString('"operating_hours":', $voiceSys);
        $this->assertStringContainsString('10:00 AM – 10:00 PM AST', $voiceSys);

        $cc = app(LaleenCommandCenterService::class);
        $ccSys = $cc->buildSystemInstruction($cc->buildLiveTelemetrySnapshot(), [], 'fast', $now, $this->afnan);
        $this->assertStringContainsString('proactive BLUF opening first', $ccSys);
        $this->assertStringContainsString('PRE-OPENING RULE (BEFORE 10:00 AM AST)', $ccSys);
        $this->assertStringContainsString('ZERO SELF-CONTRADICTION ON ACTIONS', $ccSys);
    }

    public function test_session_12_edge_cases_same_session_thread_upsert_media_honesty_and_call_brief_formatting_attribution(): void
    {
        $now = Carbon::create(2026, 12, 30, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        $voice = app(GeminiLiveVoiceService::class);
        $cc = app(LaleenCommandCenterService::class);

        // -----------------------------------------------------------------
        // 1. Same-Session Thread Deduplication + Explicit `update_ea_thread` Tool
        // -----------------------------------------------------------------
        $first = $voice->executeTool('create_ea_management_thread', [
            'staff_name' => 'Laden',
            'title' => 'Finalize January Keratin Offer Readiness',
            'directive' => 'Upload the graphic post and CRM booking workflow for the January Keratin offer.',
            'deadline' => 'Today, 5:00 PM AST',
            'category' => 'ops_task',
            'priority' => 'high',
            'confirmed_by_owner' => true,
        ], null, $this->afnan);

        $this->assertTrue($first['ok']);
        $this->assertFalse($first['updated_existing']);
        $threadId = (int) $first['thread_id'];
        $this->assertGreaterThan(0, $threadId);
        $this->assertSame(1, EaManagementThread::production()->where('staff_user_id', $this->laden->id)->count());

        // 4 minutes later during the SAME call session: owner adds more details on the same topic
        Carbon::setTestNow($now->copy()->addMinutes(4));
        $second = $voice->executeTool('create_ea_management_thread', [
            'staff_name' => 'Laden',
            'title' => 'Add T&Cs to January Keratin Offer Readiness',
            'directive' => 'Also include Sun–Thu before 4 PM T&Cs and verify the WhatsApp booking script.',
            'deadline' => 'Today, 6:00 PM AST',
            'category' => 'ops_task',
            'priority' => 'high',
            'confirmed_by_owner' => true,
        ], null, $this->afnan);

        $this->assertTrue($second['ok']);
        $this->assertTrue($second['updated_existing']);
        $this->assertSame($threadId, (int) $second['thread_id']);
        // Zero duplicate thread created!
        $this->assertSame(1, EaManagementThread::production()->where('staff_user_id', $this->laden->id)->count());
        // Follow-up message appended cleanly to the existing thread
        $this->assertSame(2, EaManagementMessage::where('thread_id', $threadId)->count());
        $latestMsgBody = (string) EaManagementMessage::where('thread_id', $threadId)->latest('id')->value('body');
        $this->assertStringContainsString('Sun–Thu before 4 PM T&Cs', $latestMsgBody);

        // Explicit `update_ea_thread` gates on owner confirmation first, then updates cleanly when confirmed
        $unconfirmedUpd = $voice->executeTool('update_ea_thread', [
            'thread_id' => $threadId,
            'instructions' => 'Send final graphic preview to Afnan before publishing.',
            'confirmed_by_owner' => false,
        ], null, $this->afnan);
        $this->assertFalse($unconfirmedUpd['ok']);
        $this->assertTrue($unconfirmedUpd['requires_confirmation']);

        $confirmedUpd = $voice->executeTool('update_ea_thread', [
            'thread_id' => $threadId,
            'instructions' => 'Send final graphic preview to Afnan before publishing.',
            'deadline' => 'Today, 7:00 PM AST',
            'confirmed_by_owner' => true,
        ], null, $this->afnan);
        $this->assertTrue($confirmedUpd['ok']);
        $this->assertTrue($confirmedUpd['updated_existing']);
        $this->assertSame($threadId, (int) $confirmedUpd['thread_id']);
        $this->assertSame(3, EaManagementMessage::where('thread_id', $threadId)->count());

        // Assistant Chat `update_ea_thread` parity (resolved by staff_name + topic)
        $ccUpd = $cc->executeTool('update_ea_thread', [
            'staff_name' => 'Laden',
            'title' => 'January Keratin Offer Readiness',
            'instructions' => 'Confirm Ayan has tracking links ready too.',
        ]);
        $this->assertTrue($ccUpd['ok']);
        $this->assertSame($threadId, (int) $ccUpd['thread_id']);
        $this->assertSame(4, EaManagementMessage::where('thread_id', $threadId)->count());

        // A genuinely DIFFERENT topic for the same staff member MUST still open a separate thread
        $unrelated = $voice->executeTool('create_ea_management_thread', [
            'staff_name' => 'Laden',
            'title' => 'Post Senior Hair Stylist Job Opening and Filter CVs',
            'directive' => 'Post the replacement stylist role on Indeed and shortlist 3 candidates.',
            'deadline' => 'Tomorrow, 12:00 PM AST',
            'category' => 'ops_task',
            'priority' => 'high',
            'confirmed_by_owner' => true,
        ], null, $this->afnan);
        $this->assertTrue($unrelated['ok']);
        $this->assertFalse($unrelated['updated_existing']);
        $this->assertNotSame($threadId, (int) $unrelated['thread_id']);
        $this->assertSame(2, EaManagementThread::production()->where('staff_user_id', $this->laden->id)->count());

        // -----------------------------------------------------------------
        // 2. Strict Media Capability Honesty (No Over-Promising Video Review)
        // -----------------------------------------------------------------
        $bible = app(CrmOperationalBible::class);
        $voicePersona = $bible->inCrmVoicePersonaPrompt();
        $this->assertLessThan(3600, mb_strlen($voicePersona));
        $this->assertStringContainsString('MEDIA HONESTY', $voicePersona);
        $this->assertStringContainsString('written scripts, hooks, structure', $voicePersona);
        $this->assertStringContainsString('NOT uploaded recorded video clips or raw audio files', $voicePersona);

        $luxuryMode = $bible->luxuryContentDirectorMode();
        $this->assertStringContainsString('STRICT MEDIA CAPABILITY HONESTY', $luxuryMode);
        $this->assertStringContainsString('recorded video clips (MP4/MOV) or raw audio files', $luxuryMode);
        $this->assertStringContainsString('NEVER promise to watch uploaded video clips', $luxuryMode);

        $audit = app(OpsAuditService::class)->runFullAudit($now);
        $voiceSys = $voice->buildVoiceSystemInstruction($audit, $this->afnan);
        $this->assertStringContainsString('STRICT MEDIA CAPABILITY HONESTY', $voiceSys);
        $this->assertStringContainsString('update_ea_thread', $voiceSys);

        $ccSys = $cc->buildSystemInstruction($cc->buildLiveTelemetrySnapshot(), [], 'fast', $now, $this->afnan);
        $this->assertStringContainsString('Media Capability Honesty', $ccSys);
        $this->assertStringContainsString('recorded video clips (MP4/MOV)', $ccSys);

        // -----------------------------------------------------------------
        // 3. Call Brief Formatting (`(Thread 30)` Never Clipped to `(Thread`) & Co-Owner Sundus Attribution
        // -----------------------------------------------------------------
        // 3a. Long action-item title ending in `(Thread 30)` preserves complete `(Thread 30)` intact!
        $longTitleWithThread = 'Coordinate with Ayan and Ahana to finalize the January Winter Keratin Glow 230 QAR offer graphic post, update the CRM booking workflow, double-check all Sun–Thu T&Cs, align the WhatsApp closer script for Areeba and Zoya, and verify tracking before ads launch (Thread 30)';
        $sanitized = GeminiEaService::sanitizeExtractedActionItems([
            [
                'title' => $longTitleWithThread,
                'owner' => 'Laden',
                'deadline' => 'Today, 5:00 PM AST',
                'scope' => 'CRM & General',
                'priority' => 'urgent',
            ],
            [
                // Already-clipped dangling `(Thread` from model output with known `ea_thread_id` -> repaired cleanly!
                'title' => 'Submit missing Old Airport Blind EOD close and reconcile 450 QAR cash variance (Thread',
                'owner' => 'Ahana',
                'deadline' => 'Today, 10:00 AM AST',
                'scope' => 'Old Airport',
                'priority' => 'urgent',
                'ea_thread_id' => 31,
            ],
            [
                // Already-clipped dangling `(Thread` with NO thread_id -> cleanly stripped without leaving unclosed `(`
                'title' => 'Audit all overdue legal tasks and add missing filing deadlines (Thread',
                'owner' => 'Shaukat',
                'deadline' => 'Tomorrow, 10:00 AM AST',
                'scope' => 'CRM & General',
                'priority' => 'normal',
            ],
        ]);

        $this->assertCount(3, $sanitized);
        $this->assertStringEndsWith('(Thread 30)', $sanitized[0]['title']);
        $this->assertStringNotContainsString('(Thread', str_replace('(Thread 30)', '', $sanitized[0]['title']));
        $this->assertStringEndsWith('(Thread 31)', $sanitized[1]['title']);
        $this->assertStringNotContainsString('(', $sanitized[2]['title']);
        $this->assertSame('Audit all overdue legal tasks and add missing filing deadlines', $sanitized[2]['title']);

        // Telegram HTML brief also renders clean titles with zero broken `(Thread` fragments
        $tgHtml = app(GeminiEaService::class)->formatSummaryForTelegramHtml(
            kind: 'voice',
            title: 'Live Voice Session #12',
            summary: 'Aligned on offer readiness and Sundus founder reels.',
            actionItems: $sanitized
        );
        $this->assertStringContainsString('(Thread 30)', $tgHtml);
        $this->assertStringContainsString('(Thread 31)', $tgHtml);
        $this->assertDoesNotMatchRegularExpression('/\(Thread(?!\s*#?\d+\))/i', $tgHtml);

        // 3b. Co-Owner Handoff Detection & Speaker Attribution (Afnan hands mic to Sundus -> Sundus owns her reel scripts!)
        $transcriptWithHandoff = [
            ['speaker' => 'Owner (Afnan Akbar)', 'text' => 'Check Laden offer readiness and update Thread 30.'],
            ['speaker' => 'Nika (Laleen EA)', 'text' => 'Done, updated Thread 30 for Laden.'],
            ['speaker' => 'Owner (Afnan Akbar)', 'text' => 'Great, now Sundus will talk to you about her founder reel scripts.'],
            ['speaker' => 'Owner (Afnan Akbar)', 'text' => 'Hi Nika, it is Sundus. I will draft two bridal glow founder reel scripts tonight and share the written hooks tomorrow morning.'],
        ];

        $handoff = GeminiEaService::detectCoOwnerHandoffInTranscript(
            array_map(fn ($t) => $t['speaker'] . ': ' . $t['text'], $transcriptWithHandoff),
            'Afnan Akbar'
        );
        $this->assertNotNull($handoff);
        $this->assertSame('Sundus', $handoff['handoff_to']);
        $this->assertSame(3, $handoff['line_number']);

        // Fake Gemini Executive API response and verify exact system prompt carries CO-OWNER HANDOFF RULE + detected Sundus handoff
        config(['services.gemini.api_key' => 'test-key-session-12', 'services.gemini.key' => 'test-key-session-12']);
        $capturedSystemPrompt = '';
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => function (HttpClientRequest $req) use (&$capturedSystemPrompt) {
                $body = $req->data();
                $capturedSystemPrompt = (string) (
                    data_get($body, 'system_instruction.parts.0.text')
                    ?? data_get($body, 'systemInstruction.parts.0.text', '')
                );

                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'summary' => 'Afnan updated Laden on January Keratin offer readiness (Thread 30), then handed the call to Co-Owner Sundus who committed to drafting two bridal glow founder reel scripts by tomorrow morning.',
                                    'decisions' => ['Keep offer readiness consolidated in Thread 30', 'Sundus will share written founder reel hooks for review'],
                                    'action_items' => [
                                        [
                                            'title' => 'Draft two bridal glow founder reel scripts and share written hooks for review',
                                            'owner' => 'Sundus',
                                            'deadline' => 'Tomorrow, 10:00 AM AST',
                                            'scope' => 'Marketing & Ads',
                                            'priority' => 'normal',
                                        ],
                                    ],
                                    'executive_memories' => [],
                                ]),
                            ]],
                        ],
                    ]],
                ], 200);
            },
        ]);

        $brief = app(GeminiEaService::class)->generateCallOrMeetingSummary(
            kind: 'voice call',
            title: 'Live Voice Call #12',
            transcript: $transcriptWithHandoff,
            callerName: 'Afnan Akbar',
            callerRole: 'Owner'
        );

        $this->assertTrue($brief['ok']);
        $this->assertStringContainsString('CO-OWNER HANDOFF RULE', $capturedSystemPrompt);
        $this->assertStringContainsString('DETECTED CO-OWNER HANDOFF IN TRANSCRIPT', $capturedSystemPrompt);
        $this->assertStringContainsString('Co-Owner **Sundus**', $capturedSystemPrompt);
        $this->assertCount(1, $brief['action_items']);
        $this->assertSame('Sundus', $brief['action_items'][0]['owner']);
        $this->assertStringContainsString('founder reel scripts', $brief['action_items'][0]['title']);
    }

    /**
     * Regression test for all 4 fixes from the 10-question Owner Chief-of-Staff Stress Test:
     *  1. Strict write-action guardrail (strip write tools on analytical prompts) + hard anti-fabrication filter
     *  2. "this month vs last month" preloader window (current vs previous month) + plain-English output (no DB tables / LaTeX)
     *  3. Meta Ads `cpl_qar` / `avg_cpc_qar` currency separation + preloader regexes (`offers`, unified retention, `content`)
     *  4. Legal document/permit routing locked to Shaukat Ansari + unmistakable Net Sales vs. Net Profit labeling
     */
    public function test_regression_owner_audit_4_fixes_write_guardrail_mom_window_cpl_qar_and_shaukat_routing(): void
    {
        $now = Carbon::create(2026, 12, 31, 9, 15, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        /** @var LaleenCommandCenterService $cc */
        $cc = app(LaleenCommandCenterService::class);
        /** @var EaLiveCrmReadService $readSvc */
        $readSvc = app(EaLiveCrmReadService::class);

        // -----------------------------------------------------------------
        // 1. Strict Write-Action Guardrail + Anti-Fabrication Filter
        // -----------------------------------------------------------------
        $this->assertFalse($cc->promptExplicitlyRequestsWriteAction(
            'Compare Old Airport and Al Wakrah this month—net sales, expenses, Blind EOD variances, and stylist upsells.'
        ));
        $this->assertFalse($cc->promptExplicitlyRequestsWriteAction(
            'Check our staff documents and legal documents—are any QIDs, visas, health cards, or branch permits expired or expiring in the next 30 to 60 days?'
        ));
        $this->assertFalse($cc->promptExplicitlyRequestsWriteAction(
            "I'm thinking of running a blanket 50% New Year discount across all services tomorrow just to spike bookings. Push back on me if that's a bad idea."
        ));

        // Explicit write instructions & owner confirmations DO allow write tools
        $this->assertTrue($cc->promptExplicitlyRequestsWriteAction(
            'Open an EA Inbox thread for Laden Khan to clear the 4 overdue CRM leads by Today, 12:00 PM AST.'
        ));
        $this->assertTrue($cc->promptExplicitlyRequestsWriteAction(
            'Route this to Shaukat right now.'
        ));
        $this->assertTrue($cc->promptExplicitlyRequestsWriteAction(
            'Yes, go ahead and log it.',
            [['role' => 'assistant', 'content' => "Shall I log this in Shaukat's EA Management Inbox now?"]]
        ));

        // End-to-end HTTP fake: verify read-only analytical prompt strips write tools AND rewrites fabricated Thread #153
        config(['services.gemini.api_key' => 'test-key-owner-audit', 'services.gemini.key' => 'test-key-owner-audit']);
        $capturedDeclaredNames = [];
        $capturedSysPrompt = '';
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => function (HttpClientRequest $req) use (&$capturedDeclaredNames, &$capturedSysPrompt) {
                $body = $req->data();
                $decls = (array) data_get($body, 'tools.0.functionDeclarations', []);
                $capturedDeclaredNames = array_values(array_map(fn ($d) => (string) ($d['name'] ?? ''), $decls));
                $capturedSysPrompt = (string) data_get($body, 'systemInstruction.parts.0.text', '');

                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => "Afnan, I've opened a tracked CRM EA Management Inbox thread for **Laden Khan** to clear overdue leads.\n\n• **EA Inbox Thread #153** | **Laden Khan** | Due: Today, 10:00 AM AST | *Directive: Clear leads.*\n\nAlso checked (`kpi_chat_evaluations`) where Agent Chat QA requires \$\\ge\$85% and Blended Cpl is 3.35 QAR.",
                            ]],
                        ],
                    ]],
                ], 200);
            },
        ]);

        $res = $cc->ask(
            "I'm thinking of running a blanket 50% New Year discount across all services tomorrow just to spike bookings. Push back on me if that's a bad idea—use our actual numbers.",
            'fast',
            [],
            $this->afnan
        );

        $this->assertTrue($res['ai_live']);
        // Write tools stay wired in Deep Analysis (never stripped behind a brittle regex), while
        // server-side Owner confirmation gating & anti-fabrication keep 0 DB rows written until confirmed.
        $this->assertContains('create_ea_management_thread', $capturedDeclaredNames);
        $this->assertContains('update_ea_thread', $capturedDeclaredNames);
        $this->assertStringContainsString('CONFIRMATION REQUIRED BEFORE WRITING', $capturedSysPrompt);
        $this->assertStringNotContainsString('#153', $res['reply']);
        $this->assertStringNotContainsString('Directive: Clear leads.', $res['reply']);
        $this->assertStringNotContainsString("I've opened", $res['reply']);
        $this->assertStringNotContainsString('kpi_chat_evaluations', $res['reply']);
        $this->assertStringNotContainsString('$\\ge$', $res['reply']);
        $this->assertStringContainsString('≥85%', $res['reply']);
        $this->assertStringContainsString('Blended CPL', $res['reply']);
        $this->assertStringContainsString('shall i send it now?', strtolower($res['reply']));
        $this->assertSame(0, EaManagementThread::count());

        // Also test standalone sanitizer against "I have routed an urgent recovery directive..." (Q7 pattern)
        $sanitizedQ7 = $cc->sanitizeExecutiveReply(
            'I have routed an urgent recovery directive to **Laden Khan** to clear the overdue queue and check (`social_media_dm_spot_checks`).',
            [],
            []
        );
        $this->assertStringNotContainsString('I have routed', $sanitizedQ7);
        $this->assertStringNotContainsString('social_media_dm_spot_checks', $sanitizedQ7);
        $this->assertStringContainsString('approval', strtolower($sanitizedQ7));

        // -----------------------------------------------------------------
        // 2. "this month vs last month" Preloader Window (Dec vs Nov, NOT Nov vs Oct)
        // -----------------------------------------------------------------
        $capturedPreloadedJson = '';
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => function (HttpClientRequest $req) use (&$capturedPreloadedJson) {
                $sys = (string) data_get($req->data(), 'systemInstruction.parts.0.text', '');
                $pos = strpos($sys, 'QUERY-SPECIFIC CONTEXT (JSON):');
                $capturedPreloadedJson = $pos !== false ? substr($sys, $pos) : '';

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => 'Compared December MTD vs November KPIs cleanly.']]],
                    ]],
                ], 200);
            },
        ]);

        $q5Res = $cc->ask(
            "Compare Laden's and Ahana's KPI scores this month versus last month—and tell me the exact QA failure reasons for Areeba, Zoya, or Minal.",
            'fast',
            [],
            $this->afnan
        );
        $this->assertContains('read_historical_kpis_and_qa', $q5Res['tools_used']);
        $this->assertStringContainsString('"month":"2026-12"', $capturedPreloadedJson);
        $this->assertStringContainsString('"previous_month":"2026-11"', $capturedPreloadedJson);

        // Pure "last month" query without "this month / compare / vs" still targets 2026-11
        $qLastOnly = $cc->ask('How did Ahana score last month?', 'fast', [], $this->afnan);
        $this->assertContains('read_historical_kpis_and_qa', $qLastOnly['tools_used']);
        $this->assertStringContainsString('"month":"2026-11"', $capturedPreloadedJson);

        // -----------------------------------------------------------------
        // 3. Meta Ads `cpl_qar` / `avg_cpc_qar` Currency + Preloader Regexes (`offers`, unified retention, `content`)
        // -----------------------------------------------------------------
        AdCampaignMetric::create([
            'workspace' => 'salon',
            'region' => 'qa',
            'branch' => 'both',
            'campaign_name' => '5 Services 99 QAR',
            'normalized_campaign_key' => '5-services-99-qar',
            'delivery_status' => 'active',
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
            'account_currency' => 'USD',
            'local_currency' => 'QAR',
            'fx_rate_to_local' => 3.64,
            'amount_spent' => 278.20,
            'amount_spent_qar' => 1012.65,
            'leads_count' => 242,
            'cpl' => 1.15,
            'ctr' => 2.20,
            'cpc' => 0.40,
        ]);

        $adMetrics = $readSvc->readAdCampaignMetrics('salon', 'all', 'all', $now);
        $this->assertNotEmpty($adMetrics['campaigns']);
        $camp = $adMetrics['campaigns'][0];
        $this->assertSame(4.18, $camp['cpl_qar']);
        $this->assertSame(1.15, $camp['cpl_account_currency']);
        $this->assertSame('USD', $camp['cpl_account_currency_code']);
        $this->assertSame('4.18 QAR (1.15 USD)', $camp['cpl_display']);
        $this->assertSame(1.46, $adMetrics['totals']['avg_cpc_qar']);
        $this->assertStringContainsString('cpl_qar', (string) ($adMetrics['totals']['cpl_currency_note'] ?? ''));

        // Preloader regex regressions: plural `offers`, unified retention+cancellations, bare `content`
        $q2Res = $cc->ask(
            "What's our actual Meta Ads spend, CPL, and ROAS—and which active offers are worth putting New Year ad budget behind?",
            'fast',
            [],
            $this->afnan
        );
        $this->assertContains('read_ad_campaign_metrics', $q2Res['tools_used']);
        $this->assertContains('read_offers_and_services', $q2Res['tools_used']);

        $q7Res = $cc->ask(
            'Look at our Retention Radar and unrecovered cancellations—how many VIPs are missing or packages ending?',
            'fast',
            [],
            $this->afnan
        );
        $this->assertContains('read_retention_and_cancellations', $q7Res['tools_used']);

        $q8Res = $cc->ask(
            'Give me a 20-second audit of Laleen Rituals—orders, stock, abandoned checkouts, and content.',
            'fast',
            [],
            $this->afnan
        );
        $this->assertContains('read_rituals_ecommerce', $q8Res['tools_used']);
        $this->assertContains('read_content_schedule', $q8Res['tools_used']);

        // -----------------------------------------------------------------
        // 4. Legal Routing to Shaukat Ansari + Net Sales vs. Net Profit Clarity
        // -----------------------------------------------------------------
        LegalDocument::create([
            'scope' => 'al_wakrah',
            'category' => 'trade_license',
            'title' => 'Al Wakrah Baladiya / Trade License',
            'expiry_date' => $now->copy()->addDays(14)->toDateString(),
            'file_path' => 'test/wk-tl.pdf',
            'original_filename' => 'wk-tl.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'uploaded_by' => $this->afnan->id,
        ]);

        $docs = $readSvc->readExpiringDocuments(60, 'all', $now);
        $this->assertSame('Shaukat Ansari (Legal & Compliance)', $docs['compliance_owner']);
        $this->assertStringContainsString('Shaukat Ansari', $docs['routing_note']);
        $this->assertStringContainsString('Shaukat Ansari', $docs['spoken_summary']);

        $revPayload = $cc->read_revenue_and_bookings('all', 'today');
        $this->assertArrayHasKey('mtd_total_net_sales_ex_tips_qar', $revPayload);
        $this->assertStringContainsString('NEVER quote them as Net Profit', (string) ($revPayload['revenue_vs_profit_note'] ?? ''));

        $bible = app(CrmOperationalBible::class);
        $voicePersona = $bible->inCrmVoicePersonaPrompt();
        $this->assertLessThan(3600, mb_strlen($voicePersona));
        $this->assertStringContainsString('Shaukat', $voicePersona);
        $this->assertStringContainsString('Net Sales', $voicePersona);
        $this->assertStringContainsString('cpl_qar', $voicePersona);

        Carbon::setTestNow();
    }

    public function test_live_voice_session_13_fixes_pos_offline_neutral_fillers_org_fact_and_confirmation_wrapup(): void
    {
        $now = Carbon::create(2026, 12, 31, 15, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        // Seed an unpaid appointment today at Old Airport so we prove ZERO POS checkout alerts fire while POS is offline
        Appointment::create([
            'customer_name' => 'Session 13 Unpaid Client',
            'phone' => '+97450991313',
            'branch' => 'old_airport',
            'booking_date' => $now->toDateString(),
            'start_time' => '12:00:00',
            'appointment_datetime' => Carbon::parse($now->toDateString() . ' 12:00:00', 'Asia/Qatar'),
            'service_name' => 'Keratin Treatment',
            'price' => 650,
            'status' => 'confirmed',
            'paid_at' => null,
        ]);

        // 1. Standing Directive — Salon Floor POS Checkouts Offline across CrmOperationalBible, Live Voice, Chat, Telegram & Pre-Call Brief
        $this->assertFalse(CrmOperationalBible::isSalonFloorPosCheckoutsEnabled());
        $bible = app(CrmOperationalBible::class);
        foreach ([$bible->forExecutivePrompt(), $bible->forVoicePrompt(), $bible->meetStreamSystemPrompt()] as $prompt) {
            $this->assertStringContainsString('Salon floor POS checkouts are NOT yet rolled out in Laleen-CRM', $prompt);
            $this->assertStringContainsString('Exclude POS checkout completion from Branch Manager (Ahana/Rhea) reporting, daily briefs, and alerts until Owner explicitly enables it', $prompt);
            $this->assertStringContainsString('Weekly Staff Evaluations, 48h Complaints SLA, and Branch Stock Health', $prompt);
        }
        $this->assertStringContainsString('POS checkouts offline', $bible->forRoutineClassificationPrompt());
        $this->assertLessThan(1200, mb_strlen($bible->forRoutineClassificationPrompt()));

        // Live Voice open-hours `get_branch_pulse` omits POS checkout gap alerts while offline
        $voice = app(GeminiLiveVoiceService::class);
        $openPulse = $voice->executeTool('get_branch_pulse', ['branch' => 'all', 'range' => 'today']);
        $this->assertFalse($openPulse['salon_floor_pos_checkouts_enabled']);
        $openDiag = implode(' ', (array) ($openPulse['diagnostics'] ?? []));
        $this->assertStringContainsString('Salon floor POS checkouts are NOT yet rolled out in Laleen-CRM', $openDiag);
        $this->assertStringNotContainsString('likely front desk missed POS checkout logging', $openDiag);
        $this->assertStringNotContainsString('awaiting POS paid checkout', $openDiag);

        // Deterministic daily Telegram brief omits `Paid: 0` checkout noise while offline
        $audit = app(OpsAuditService::class)->runFullAudit($now);
        $detBrief = app(GeminiEaService::class)->buildDeterministicBriefHtml('evening', $audit);
        $this->assertStringNotContainsString('Paid: <b>0</b>', $detBrief);

        // Owner Command Center chat prompt embeds the POS offline directive
        $ccSystem = app(LaleenCommandCenterService::class)->buildSystemInstruction([], [], 'fast', $now, $this->afnan);
        $this->assertStringContainsString('STANDING OWNER DIRECTIVE — SALON FLOOR POS CHECKOUTS OFFLINE', $ccSystem);

        // Midday SLA Audit creates ZERO POS checkout alerts while POS is offline
        $midday = app(\App\Services\Ea\EaManagementTriggerService::class)->runMiddaySlaAudit($now);
        $this->assertSame(0, $midday['pos_audit_created']);

        // 2, 3, 4. Live Voice system prompt enforces neutral pre-tool cues, 2 branches / 6 departments fact,
        //          crisp confirmation before opening/updating threads, and short varied wrap-up goodbyes
        $voiceSystem = $voice->buildVoiceSystemInstruction($audit, $this->afnan);
        $this->assertStringContainsString('Checking live metrics now...', $voiceSystem);
        $this->assertStringContainsString('NEVER guess, predict, or state a directional outcome', $voiceSystem);
        $this->assertStringContainsString('evaluations are clearing', $voiceSystem);

        $this->assertStringContainsString('LOCKED ORGANIZATION FACT — 2 BRANCHES, 6 DEPARTMENTS', $voiceSystem);
        $this->assertStringContainsString('NEVER say "six branches"', $voiceSystem);

        $this->assertStringContainsString('Shall I log that now?', $voiceSystem);
        $this->assertStringContainsString('BEFORE stating you are opening or updating an EA Management Inbox thread', $voiceSystem);
        $this->assertStringContainsString('CRISP, VARIED WRAP-UP GOODBYES', $voiceSystem);
        $this->assertStringContainsString('NEVER repeat the exact same boilerplate closing sentence verbatim', $voiceSystem);

        Carbon::setTestNow();
    }

    public function test_universal_reporting_line_and_accurate_capability_phrasing_across_all_ea_surfaces(): void
    {
        $now = Carbon::create(2027, 1, 1, 14, 0, 0, 'Asia/Qatar');
        Carbon::setTestNow($now);

        $bible = app(CrmOperationalBible::class);
        $voice = app(GeminiLiveVoiceService::class);
        $cc = app(LaleenCommandCenterService::class);
        $mgmt = app(EaManagementChatService::class);

        // 1. Operational Bible across Executive, Voice, MeetStream & Routine locks universal chain
        //    (Team Member -> Laleen EA -> Owner Afnan) with zero middle-management escalation layer
        $execPrompt = $bible->forExecutivePrompt();
        $voicePrompt = $bible->forVoicePrompt();
        $meetPrompt = $bible->meetStreamSystemPrompt();
        $routinePrompt = $bible->forRoutineClassificationPrompt();

        foreach ([$execPrompt, $voicePrompt, $meetPrompt] as $prompt) {
            $this->assertStringContainsString(CrmOperationalBible::UNIVERSAL_ESCALATION_CHAIN, $prompt);
            $this->assertStringContainsString('queue reassignments/reroutes for Owner approval', $prompt);
            $this->assertStringNotContainsString('NEVER bypass a department manager', $prompt);
            $this->assertStringNotContainsString('NEVER bypasses department heads', $prompt);
        }

        $this->assertStringContainsString('Team Member -> Laleen EA', $routinePrompt);
        $this->assertStringContainsString('Never escalate via a middle manager', $routinePrompt);
        $this->assertStringNotContainsString('report to Laden', $routinePrompt);
        $this->assertLessThan(1200, mb_strlen($routinePrompt));
        $this->assertLessThan(3600, mb_strlen($bible->inCrmVoicePersonaPrompt()));

        // 2. Live Voice system prompt + tool declarations enforce universal reporting & honest capabilities
        $audit = app(OpsAuditService::class)->runFullAudit($now);
        $voiceSystem = $voice->buildVoiceSystemInstruction($audit, $this->afnan);
        $this->assertStringContainsString('UNIVERSAL REPORTING LINE & ESCALATION HIERARCHY', $voiceSystem);
        $this->assertStringContainsString(CrmOperationalBible::UNIVERSAL_ESCALATION_CHAIN, $voiceSystem);
        $this->assertStringContainsString('ACCURATE CAPABILITY PHRASING', $voiceSystem);
        $this->assertStringContainsString('queue reassignments/reroutes for Owner approval', $voiceSystem);
        $this->assertStringNotContainsString('NEVER bypass a department manager', $voiceSystem);

        $voiceToolsJson = json_encode($voice->toolDeclarations(), JSON_UNESCAPED_SLASHES) ?: '';
        $this->assertStringContainsString('UNIVERSAL REPORTING LINE', $voiceToolsJson);
        $this->assertStringNotContainsString('automatically route to their direct manager', $voiceToolsJson);

        // 3. Command Center system prompt enforces universal reporting & accurate capability phrasing
        $ccSystem = $cc->buildSystemInstruction([], [], 'fast', $now, $this->afnan);
        $this->assertStringContainsString('Universal Reporting & Escalation Hierarchy', $ccSystem);
        $this->assertStringContainsString(CrmOperationalBible::UNIVERSAL_ESCALATION_CHAIN, $ccSystem);
        $this->assertStringContainsString('ACCURATE CAPABILITY PHRASING', $ccSystem);
        $this->assertStringContainsString('queue reassignments/reroutes for Owner approval', $ccSystem);
        $this->assertStringNotContainsString('NEVER bypass department managers', $ccSystem);

        // 4. EaManagementChatService telemetry & escalation never route escalations through a middle manager
        $areebaTelemetry = $mgmt->buildRoleScopedTelemetry($this->areeba, $now, true);
        $this->assertSame('Laleen EA (AI Chief of Staff)', $areebaTelemetry['metrics']['chat_agent']['reports_to'] ?? null);
        $this->assertSame(CrmOperationalBible::UNIVERSAL_ESCALATION_CHAIN, $areebaTelemetry['metrics']['chat_agent']['escalation_chain'] ?? null);

        Carbon::setTestNow();
    }
}
