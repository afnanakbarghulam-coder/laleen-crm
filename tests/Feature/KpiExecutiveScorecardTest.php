<?php

namespace Tests\Feature;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\BranchEvaluation;
use App\Models\Customer;
use App\Models\KpiChatEvaluation;
use App\Models\KpiMonthlyAd;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\SocialContentPlan;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\User;
use Carbon\CarbonPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class KpiExecutiveScorecardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Super Admin',
            'email' => 'afnanakbarghulam@gmail.com',
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    public function test_kpis_executive_scorecard_calculates_ayan_laden_and_sana_metrics_and_late_replies_sla(): void
    {
        // Pin mid-month so week_start_date (Monday), subDays(2), and elapsed Mondays all remain deterministically in-month.
        Carbon::setTestNow(Carbon::parse('2026-11-18 14:00:00', 'Asia/Qatar'));

        try {
        $now = now();
        $weekMonday = $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString();

        // 1. Seed Ayan's AdLeadEntry rows across Old Airport (15,000 QAR) and Wakrah (7,500 QAR)
        AdLeadEntry::create([
            'date' => $now->toDateString(),
            'customer_name' => 'OA Ad Client',
            'phone' => '+97455001122',
            'category' => 'Facial',
            'branch' => 'old_airport',
            'ticket_amount' => 15000,
        ]);

        AdLeadEntry::create([
            'date' => $now->toDateString(),
            'customer_name' => 'Wakrah Ad Client',
            'phone' => '+97455001133',
            'category' => 'Hair Treatment',
            'branch' => 'wakrah',
            'ticket_amount' => 7500,
        ]);

        // Unbooked ad lead (1 unbooked, 2 booked = 66.7% ad conversion >= 20% target)
        AdLeadEntry::create([
            'date' => $now->toDateString(),
            'customer_name' => 'Unbooked Ad Lead',
            'phone' => '+97455001144',
            'category' => 'Nails',
            'branch' => null,
            'ticket_amount' => 0,
        ]);

        KpiMonthlyAd::create([
            'ad_name' => 'Scaling Facial Promo',
            'person_responsible' => 'Ayan',
            'offer' => 'HydraFacial',
            'plan_month' => $now->format('Y-m'),
            'target_branch' => 'Old Airport',
            'phase' => 'Scaling',
            'total_budget' => 2500,
        ]);

        // 2. Seed Chat Agents (Areeba & Zoya) and Laden's 13/day Bookings, 85% Chat Evaluation, 30% Lead Conversion, and 48h Complaint SLA
        $areebaUser = User::factory()->create([
            'name' => 'Areeba Khan',
            'email' => 'areeba@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        $zoyaUser = User::factory()->create([
            'name' => 'Zoya Ali',
            'email' => 'zoya@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        // 3B. Seed Ahana (Old Airport) & Rhea (Wakrah) Branch Manager stylists first so scheduled appointments link to real staff
        $oaStylist1 = Staff::create(['name' => 'OA Stylist 1', 'branch' => 'old_airport', 'bookable' => true]);
        $oaStylist2 = Staff::create(['name' => 'OA Stylist 2', 'branch' => 'old_airport', 'bookable' => true]);
        $wkStylist1 = Staff::create(['name' => 'WK Stylist 1', 'branch' => 'wakrah', 'bookable' => true]);
        $wkStylist2 = Staff::create(['name' => 'WK Stylist 2', 'branch' => 'wakrah', 'bookable' => true]);

        // Areeba books 13 paid/completed appointments today (100% of today's 13/day target)
        $firstCompletedAppt = null;
        for ($i = 1; $i <= 13; $i++) {
            $apptDt = $now->copy()->setTime(10 + ($i % 8), 0);
            $branchName = $i % 2 === 0 ? 'old_airport' : 'wakrah';
            $appt = Appointment::create([
                'customer_name' => "Areeba Client {$i}",
                'phone' => '+9746600' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'service_name' => 'Manicure',
                'appointment_datetime' => $apptDt,
                'booking_date' => $now->toDateString(),
                'start_time' => $apptDt->format('H:i:s'),
                'staff_id' => $branchName === 'old_airport' ? $oaStylist1->id : $wkStylist1->id,
                'branch' => $branchName,
                'booking_agent_id' => $areebaUser->id,
                'created_by' => $areebaUser->id,
                'status' => 'completed',
                'paid_at' => $now,
                'price' => 150,
            ]);
            if ($i === 1) {
                $firstCompletedAppt = $appt;
            }
        }

        // Zoya books 6 paid/completed appointments today
        for ($j = 1; $j <= 6; $j++) {
            $zoyaDt = $now->copy()->setTime(11 + ($j % 6), 0);
            $zoyaBranch = $j % 2 === 0 ? 'old_airport' : 'wakrah';
            Appointment::create([
                'customer_name' => "Zoya Client {$j}",
                'phone' => '+9746699' . str_pad((string) $j, 4, '0', STR_PAD_LEFT),
                'service_name' => 'Pedicure',
                'appointment_datetime' => $zoyaDt,
                'booking_date' => $now->toDateString(),
                'start_time' => $zoyaDt->format('H:i:s'),
                'staff_id' => $zoyaBranch === 'old_airport' ? $oaStylist2->id : $wkStylist2->id,
                'branch' => $zoyaBranch,
                'booking_agent_id' => $zoyaUser->id,
                'created_by' => $zoyaUser->id,
                'status' => 'completed',
                'paid_at' => $now,
                'price' => 180,
            ]);
        }

        KpiChatEvaluation::create([
            'agent_id' => $areebaUser->id,
            'evaluator_id' => $this->admin->id,
            'evaluation_date' => $now->toDateString(),
            'answers' => [],
            'total_score' => 92,
            'percentage' => 92.00,
        ]);

        KpiChatEvaluation::create([
            'agent_id' => $zoyaUser->id,
            'evaluator_id' => $this->admin->id,
            'evaluation_date' => $now->toDateString(),
            'answers' => [],
            'total_score' => 88,
            'percentage' => 88.00,
        ]);

        // 2 leads total, 1 paid/completed = 50% conversion (>= 30% floor)
        Lead::create([
            'phone' => '+97477001111',
            'appointment_id' => $firstCompletedAppt?->id,
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'needful_done' => 'booked',
        ]);
        Lead::create([
            'phone' => '+97477002222',
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'needful_done' => null,
        ]);

        // 2 complaints: 1 resolved within 12h (<= 48h SLA pass), 1 open created 60h ago (> 48h SLA breach)
        $resolvedComplaint = StaffComplaint::create([
            'complaint_date' => $now->toDateString(),
            'branch' => 'old_airport',
            'customer_name' => 'Resolved Guest',
            'customer_phone' => '+97455110000',
            'category' => 'Wait Time',
            'description' => 'Waited 15 mins',
            'what_happened' => 'Waited 15 mins',
            'is_staff_mistake' => false,
        ]);
        $resolvedComplaint->forceFill([
            'created_at' => $now->copy()->subHours(24),
            'updated_at' => $now->copy()->subHours(12),
        ])->saveQuietly();

        $openBreachingComplaint = StaffComplaint::create([
            'complaint_date' => $now->copy()->subDays(2)->toDateString(),
            'branch' => 'wakrah',
            'customer_name' => 'Open Guest',
            'customer_phone' => '+97455119999',
            'category' => 'Service Quality',
            'description' => 'Follow up needed',
            'what_happened' => 'Follow up needed',
            'is_staff_mistake' => null,
        ]);
        $openBreachingComplaint->forceFill([
            'created_at' => $now->copy()->subHours(60),
            'updated_at' => $now->copy()->subHours(60),
        ])->saveQuietly();

        // 3. Seed Sana's Weekly Content Plan across all overlapping MTD weeks (4 Reels + 7 Stories per week = 100% Execution, 0 Late Replies)
        $cursorMonday = $now->copy()->startOfMonth()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $endMonday = Carbon::parse($weekMonday)->startOfDay();
        while ($cursorMonday->lte($endMonday)) {
            $seedWeekMonday = $cursorMonday->toDateString();
            foreach (SocialContentPlan::DAYS_OF_WEEK as $idx => $dayName) {
                SocialContentPlan::create([
                    'week_start_date' => $seedWeekMonday,
                    'day_of_week' => $dayName,
                    'reel_content' => $idx < 4 ? "Reel #{$idx}" : null,
                    'is_reel_posted' => $idx < 4,
                    'is_reel_skipped' => $idx >= 4,
                    'stories_content' => "Story #{$idx}",
                    'are_stories_posted' => true,
                    'late_replies_count' => 0,
                ]);
            }
            $cursorMonday->addWeek();
        }

        // 3B. Seed Ahana (Old Airport) & Rhea (Wakrah) Branch Manager KPIs
        $mondaysInMtd = [];
        foreach (CarbonPeriod::create($now->copy()->startOfMonth()->startOfDay(), $now->copy()->startOfDay()) as $day) {
            if ($day->isMonday()) {
                $mondaysInMtd[] = $day->toDateString();
            }
        }

        // Ahana evaluates 100% of Old Airport stylists on every Monday elapsed MTD
        foreach ($mondaysInMtd as $mondayDate) {
            foreach ([$oaStylist1, $oaStylist2] as $stylist) {
                KpiStaffEvaluation::create([
                    'staff_id' => $stylist->id,
                    'evaluator_id' => $this->admin->id,
                    'branch' => 'old_airport',
                    'evaluation_date' => $mondayDate,
                    'score_cleanliness' => 5,
                    'score_dress_code' => 5,
                    'score_attitude' => 5,
                    'score_sales' => 5,
                    'score_teamwork' => 5,
                    'score_communication' => 5,
                    'overall_average' => 5.00,
                ]);
            }
            // Rhea evaluates 1 of 2 Wakrah stylists on every Monday elapsed MTD (50% compliance when Mondays > 0)
            KpiStaffEvaluation::create([
                'staff_id' => $wkStylist1->id,
                'evaluator_id' => $this->admin->id,
                'branch' => 'wakrah',
                'evaluation_date' => $mondayDate,
                'score_cleanliness' => 5,
                'score_dress_code' => 5,
                'score_attitude' => 5,
                'score_sales' => 5,
                'score_teamwork' => 5,
                'score_communication' => 5,
                'overall_average' => 5.00,
            ]);
        }

        // Branch Mystery Shopper Evaluations:
        // Ahana (Old Airport): 2 visits averaging 90.0% (88.0% + 92.0%) -> PASS (>= 85%)
        BranchEvaluation::create([
            'branch' => 'old_airport',
            'manager' => 'Ahana',
            'evaluation_date' => $now->copy()->startOfMonth()->toDateString(),
            'answers' => [],
            'total_score' => 119,
            'percentage' => 88.00,
            'grade' => 'Pass',
        ]);
        BranchEvaluation::create([
            'branch' => 'old_airport',
            'manager' => 'Ahana',
            'evaluation_date' => $now->toDateString(),
            'answers' => [],
            'total_score' => 124,
            'percentage' => 92.00,
            'grade' => 'Excellent',
        ]);

        // Rhea (Wakrah): 2 visits averaging 80.0% (75.0% + 85.0%) -> BELOW 85% TARGET
        BranchEvaluation::create([
            'branch' => 'wakrah',
            'manager' => 'Rhea',
            'evaluation_date' => $now->copy()->startOfMonth()->toDateString(),
            'answers' => [],
            'total_score' => 101,
            'percentage' => 75.00,
            'grade' => 'Pass',
        ]);
        BranchEvaluation::create([
            'branch' => 'wakrah',
            'manager' => 'Rhea',
            'evaluation_date' => $now->toDateString(),
            'answers' => [],
            'total_score' => 115,
            'percentage' => 85.00,
            'grade' => 'Pass',
        ]);

        // Verify GET /kpis loads HTTP 200 with exact scorecard metrics and clean dark-luxury UI
        $response = $this->actingAs($this->admin)->get(route('kpi.hub', ['month' => $now->format('Y-m')]));
        $response->assertOk();
        $response->assertSee('Executive KPI Dashboard');
        $response->assertSee('Key indicators. Clear insights. Smarter decisions.');
        $response->assertSee('Ayan');
        $response->assertSee('Laden');
        $response->assertSee('Sana');
        $response->assertSee('Ahana');
        $response->assertSee('Rhea');
        $response->assertSee('Areeba');
        $response->assertSee('Zoya');
        $response->assertSee('Customer Service Chat Agent');
        $response->assertSee('MTD Booking Quota');
        $response->assertSee("Today's Daily Booking Target", false);
        $response->assertDontSee('Individual Chat Evaluation Score');
        $response->assertSee('Old Airport Branch Manager');
        $response->assertSee('Wakrah Branch Manager');
        $response->assertSee('Monday Staff Evaluation Compliance');
        $response->assertSee('Branch Mystery Shopper Score');
        $response->assertSee('KPIs PASSING');
        $response->assertSee('Click to inspect individual KPIs');
        $response->assertSee('Back to All Staff Scorecards');
        $response->assertSee('Old Airport Ad Revenue');
        $response->assertSee('Wakrah Ad Revenue');
        $response->assertSee('Ad Booking Conversion');
        $response->assertSee('Daily Booking Quota');
        $response->assertSee('Agent Chat Quality');
        $response->assertSee('Lead Conversion Rate');
        $response->assertSee('Complaint Resolution SLA');
        $response->assertSee('Organic Content Plan (MTD)');
        $response->assertSee('Social Reply SLA');
        $response->assertSee('Select Staff Scorecard');
        $response->assertDontSee('>Ads Kanban<', false);
        $response->assertDontSee('>Chat Audits<', false);
        $response->assertDontSee('>Content Plan<', false);
        $response->assertDontSee('Operations (Customer Service & Marketing)');
        $response->assertDontSee('Organic & Social Demand');
        $response->assertDontSee('Paid Ads & Growth Engine');
        $response->assertDontSee('Bookings, Chat QA & Retention');
        $response->assertDontSee('Formula:');
        $response->assertDontSee('Weighted Score');
        $response->assertDontSee('BELOW FLOOR');

        $scorecard = $response->viewData('scorecard');
        $expectedDaysElapsed = max(1, (int) $now->day);
        $expectedDaysInMonth = max(1, (int) $now->daysInMonth);
        $expectedMtdBranchTarget = round((15000.0 / $expectedDaysInMonth) * $expectedDaysElapsed, 0);
        $expectedAgentMtdBookingsTarget = 13 * $expectedDaysElapsed;
        $expectedLadenMtdBookingsTarget = 26 * $expectedDaysElapsed;

        $this->assertSame($expectedDaysElapsed, $scorecard['days_elapsed']);
        $this->assertSame($expectedDaysInMonth, $scorecard['days_in_month']);
        $response->assertSee($now->copy()->startOfMonth()->format('M j') . ' – ' . $now->format('M j, Y'));

        // Assert Ayan's metrics (15,000 QAR per branch monthly, prorated MTD target)
        $this->assertSame(15000.0, (float) $scorecard['ayan']['branch_target_qar']);
        $this->assertSame($expectedMtdBranchTarget, (float) $scorecard['ayan']['mtd_branch_target_qar']);
        $this->assertSame($expectedMtdBranchTarget * 2, (float) $scorecard['ayan']['mtd_combined_target_qar']);
        $this->assertSame(15000.0, (float) $scorecard['ayan']['old_airport_ad_revenue_qar']);
        $this->assertSame(100.0, (float) $scorecard['ayan']['old_airport_target_pct']);
        $this->assertSame(100.0, (float) $scorecard['ayan']['old_airport_mtd_pct']);
        $this->assertSame(7500.0, (float) $scorecard['ayan']['wakrah_ad_revenue_qar']);
        $this->assertSame(50.0, (float) $scorecard['ayan']['wakrah_target_pct']);
        $this->assertSame(66.7, (float) $scorecard['ayan']['ad_conversion_pct']);
        $this->assertArrayNotHasKey('social_oversight_passing', $scorecard['ayan']);
        $this->assertSame(3, $scorecard['ayan']['total_kpis_count']);
        $expectedWkMtdPct = min(100.0, round((7500.0 / max(1.0, $expectedMtdBranchTarget)) * 100, 1));
        $this->assertSame($expectedWkMtdPct, (float) $scorecard['ayan']['wakrah_mtd_pct']);
        $this->assertSame(round((100.0 + $expectedWkMtdPct + 100.0) / 3, 1), (float) $scorecard['ayan']['overall_score_pct']);

        // Assert Laden's metrics (26/day team bookings prorated MTD, 85% chat eval, 30% lead conversion, 48h complaint SLA)
        $this->assertSame(26, $scorecard['laden']['daily_booking_target']);
        $this->assertSame($expectedLadenMtdBookingsTarget, $scorecard['laden']['mtd_target_bookings']);
        $this->assertSame(19, $scorecard['laden']['today_bookings_count']);
        $this->assertSame(round((19 / 26) * 100, 1), (float) $scorecard['laden']['today_booking_quota_pct']);
        $this->assertSame(26 * $now->daysInMonth, $scorecard['laden']['full_month_target_bookings']);
        $this->assertSame(90.0, (float) $scorecard['laden']['chat_eval_avg_pct']);
        $this->assertSame(90.0, (float) $scorecard['laden']['average_score_percent']);
        $this->assertSame('PASS', $scorecard['laden']['chat_status_label']);
        $this->assertTrue($scorecard['laden']['chat_passing']);
        $this->assertGreaterThanOrEqual(30.0, (float) $scorecard['laden']['lead_conversion_pct']);
        $this->assertSame('ON TRACK', $scorecard['laden']['lead_status_label']);
        $this->assertTrue($scorecard['laden']['lead_conv_passing']);
        $this->assertArrayNotHasKey('unassigned_leads_count', $scorecard['laden']);
        $this->assertArrayHasKey('overdue_followups_count', $scorecard['laden']);
        $this->assertSame(2, $scorecard['laden']['total_complaints_count']);
        $this->assertSame(1, $scorecard['laden']['resolved_within_48h_count']);
        $this->assertSame(50.0, (float) $scorecard['laden']['complaint_sla_pct']);
        $this->assertSame(1, $scorecard['laden']['open_complaints_count']);
        $this->assertGreaterThanOrEqual(60, $scorecard['laden']['oldest_open_age_hours']);

        $this->assertSame(4, $scorecard['laden']['total_kpis_count']);
        $this->assertSame(2, $scorecard['laden']['passing_kpis_count']);
        $expectedMtdBkPct = min(100.0, round(($scorecard['laden']['mtd_bookings_count'] / max(1, $expectedLadenMtdBookingsTarget)) * 100, 1));
        $this->assertSame(round(($expectedMtdBkPct + 100.0 + 100.0 + 50.0) / 4, 1), (float) $scorecard['laden']['overall_score_pct']);

        // Assert Sana's metrics (4 Reels + 7 Stories, 0 Late Replies)
        $this->assertSame(4, $scorecard['sana']['published_reels']);
        $this->assertSame(7, $scorecard['sana']['published_stories']);
        $this->assertSame(100.0, (float) $scorecard['sana']['weekly_execution_pct']);
        $this->assertSame(0, $scorecard['sana']['late_replies_count']);
        $this->assertTrue($scorecard['sana']['replies_sla_passing']);
        $this->assertTrue($scorecard['sana']['is_passing_all']);
        $this->assertSame(2, $scorecard['sana']['total_kpis_count']);
        $this->assertSame(2, $scorecard['sana']['passing_kpis_count']);
        $this->assertSame(100.0, (float) $scorecard['sana']['overall_score_pct']);

        // Assert Ahana's metrics (Old Airport Branch Manager: 100% Monday Staff Eval Compliance + 90.0% Mystery Shopper Avg + 100% Branch Complaints SLA)
        $nowQatar = now('Asia/Qatar');
        $expectedMondaysCount = count($mondaysInMtd);
        $expectedAhanaEvalPct = $expectedMondaysCount > 0 ? 100.0 : 0.0;
        $this->assertSame('Ahana', $scorecard['ahana']['owner']);
        $this->assertSame('old_airport', $scorecard['ahana']['branch']);
        $this->assertSame(2, $scorecard['ahana']['active_staff_count']);
        $this->assertSame($expectedMondaysCount, $scorecard['ahana']['mondays_elapsed_count']);
        $this->assertSame(2 * $expectedMondaysCount, $scorecard['ahana']['expected_evaluations_mtd']);
        $this->assertSame(2 * $expectedMondaysCount, $scorecard['ahana']['completed_evaluations_mtd']);
        $this->assertSame($expectedAhanaEvalPct, (float) $scorecard['ahana']['eval_compliance_pct']);
        $this->assertSame($expectedMondaysCount > 0, $scorecard['ahana']['eval_compliance_passing']);
        $this->assertSame(2, $scorecard['ahana']['audits_count_mtd']);
        $this->assertSame(90.0, (float) $scorecard['ahana']['mystery_shopper_avg_pct']);
        $this->assertSame(100.0, (float) $scorecard['ahana']['mystery_shopper_attainment_pct']);
        $this->assertTrue($scorecard['ahana']['mystery_shopper_passing']);
        $this->assertSame(1, $scorecard['ahana']['total_complaints_count']);
        $this->assertSame(0, $scorecard['ahana']['open_complaints_count']);
        $this->assertSame(100.0, (float) $scorecard['ahana']['complaint_sla_pct']);
        $this->assertTrue($scorecard['ahana']['complaint_passing']);
        $this->assertSame($expectedMondaysCount > 0 ? 3 : 2, $scorecard['ahana']['passing_kpis_count']);
        $this->assertSame(3, $scorecard['ahana']['total_kpis_count']);
        $this->assertSame(round(($expectedAhanaEvalPct + 100.0 + 100.0) / 3, 1), (float) $scorecard['ahana']['overall_score_pct']);

        // Assert Rhea's metrics (Wakrah Branch Manager: 50% Monday Staff Eval Compliance + 80.0% Mystery Shopper Avg + 0% Branch Complaints SLA due to 1 open Wakrah complaint)
        $expectedRheaMondays = (($nowQatar->isMonday() || $nowQatar->isTuesday()) && $expectedMondaysCount > 1)
            ? ($expectedMondaysCount - 1)
            : $expectedMondaysCount;
        $this->assertSame('Rhea', $scorecard['rhea']['owner']);
        $this->assertSame('wakrah', $scorecard['rhea']['branch']);
        $this->assertSame(2, $scorecard['rhea']['active_staff_count']);
        $this->assertSame($expectedRheaMondays, $scorecard['rhea']['mondays_elapsed_count']);
        $this->assertSame(2 * $expectedRheaMondays, $scorecard['rhea']['expected_evaluations_mtd']);
        $this->assertSame(1 * $expectedRheaMondays, $scorecard['rhea']['completed_evaluations_mtd']);
        $expectedRheaEvalPct = $expectedRheaMondays > 0 ? 50.0 : 0.0;
        $this->assertSame($expectedRheaEvalPct, (float) $scorecard['rhea']['eval_compliance_pct']);
        $this->assertSame(2, $scorecard['rhea']['audits_count_mtd']);
        $this->assertSame(80.0, (float) $scorecard['rhea']['mystery_shopper_avg_pct']);
        $this->assertFalse($scorecard['rhea']['mystery_shopper_passing']);
        $expectedRheaMysteryAttainment = min(100.0, round((80.0 / 85.0) * 100, 1));
        $this->assertSame($expectedRheaMysteryAttainment, (float) $scorecard['rhea']['mystery_shopper_attainment_pct']);
        $this->assertSame(1, $scorecard['rhea']['total_complaints_count']);
        $this->assertSame(1, $scorecard['rhea']['open_complaints_count']);
        $this->assertSame(0.0, (float) $scorecard['rhea']['complaint_sla_pct']);
        $this->assertFalse($scorecard['rhea']['complaint_passing']);
        $this->assertSame(3, $scorecard['rhea']['total_kpis_count']);
        $this->assertSame(round(($expectedRheaEvalPct + $expectedRheaMysteryAttainment + 0.0) / 3, 1), (float) $scorecard['rhea']['overall_score_pct']);

        // Assert Areeba's metrics (13 bookings today = 100% today target, 13 / (13 * days_elapsed) MTD quota)
        $this->assertSame('Areeba', $scorecard['areeba']['owner']);
        $this->assertSame(13, $scorecard['areeba']['daily_target']);
        $this->assertSame(13, $scorecard['areeba']['today_bookings']);
        $this->assertSame(100.0, (float) $scorecard['areeba']['today_attainment_pct']);
        $this->assertSame(13, $scorecard['areeba']['mtd_bookings']);
        $this->assertSame($expectedAgentMtdBookingsTarget, $scorecard['areeba']['mtd_target']);
        $this->assertSame(13 * $expectedDaysInMonth, $scorecard['areeba']['full_month_target']);
        $expectedAreebaMtdPct = min(100.0, round((13 / max(1, $expectedAgentMtdBookingsTarget)) * 100, 1));
        $this->assertSame($expectedAreebaMtdPct, (float) $scorecard['areeba']['mtd_attainment_pct']);
        $this->assertSame($expectedAreebaMtdPct, (float) $scorecard['areeba']['overall_score_pct']);
        $this->assertSame(1, $scorecard['areeba']['total_kpis_count']);
        $this->assertArrayNotHasKey('chat_eval_count', $scorecard['areeba']);
        $this->assertArrayNotHasKey('chat_eval_avg_pct', $scorecard['areeba']);
        $this->assertArrayNotHasKey('chat_eval_passing', $scorecard['areeba']);

        // Assert Zoya's metrics (6 bookings today = 46.2% today target, 6 / (13 * days_elapsed) MTD quota)
        $this->assertSame('Zoya', $scorecard['zoya']['owner']);
        $this->assertSame(13, $scorecard['zoya']['daily_target']);
        $this->assertSame(6, $scorecard['zoya']['today_bookings']);
        $this->assertSame(round((6 / 13) * 100, 1), (float) $scorecard['zoya']['today_attainment_pct']);
        $this->assertSame(6, $scorecard['zoya']['mtd_bookings']);
        $this->assertSame($expectedAgentMtdBookingsTarget, $scorecard['zoya']['mtd_target']);
        $this->assertSame(13 * $expectedDaysInMonth, $scorecard['zoya']['full_month_target']);
        $expectedZoyaMtdPct = min(100.0, round((6 / max(1, $expectedAgentMtdBookingsTarget)) * 100, 1));
        $this->assertSame($expectedZoyaMtdPct, (float) $scorecard['zoya']['mtd_attainment_pct']);
        $this->assertSame($expectedZoyaMtdPct, (float) $scorecard['zoya']['overall_score_pct']);
        $this->assertSame(1, $scorecard['zoya']['total_kpis_count']);
        $this->assertArrayNotHasKey('chat_eval_count', $scorecard['zoya']);
        $this->assertArrayNotHasKey('chat_eval_avg_pct', $scorecard['zoya']);
        $this->assertArrayNotHasKey('chat_eval_passing', $scorecard['zoya']);

        // 4. Test POST /kpis/late-replies increment -> breaches Sana's KPI 2 AND Ayan's KPI 3
        $this->actingAs($this->admin)
            ->post(route('kpi.late-replies.update'), [
                'action' => 'increment',
                'week_start_date' => $weekMonday,
                'month' => $now->format('Y-m'),
            ])
            ->assertRedirect(route('kpi.hub', ['month' => $now->format('Y-m')]));

        $afterInc = $this->actingAs($this->admin)->get(route('kpi.hub', ['month' => $now->format('Y-m')]))->viewData('scorecard');
        $this->assertSame(1, $afterInc['sana']['late_replies_count']);
        $this->assertFalse($afterInc['sana']['replies_sla_passing']);
        $this->assertSame(3, $afterInc['ayan']['total_kpis_count']);

        // 5. Test POST /kpis/late-replies decrement -> restores 0 late replies & PASS status
        $this->actingAs($this->admin)
            ->post(route('kpi.late-replies.update'), [
                'action' => 'decrement',
                'week_start_date' => $weekMonday,
                'month' => $now->format('Y-m'),
            ])
            ->assertRedirect(route('kpi.hub', ['month' => $now->format('Y-m')]));

        $afterDec = $this->actingAs($this->admin)->get(route('kpi.hub', ['month' => $now->format('Y-m')]))->viewData('scorecard');
        $this->assertSame(0, $afterDec['sana']['late_replies_count']);
        $this->assertTrue($afterDec['sana']['replies_sla_passing']);

        // 6. Verify standalone GET /operations loads the clean 3-department Operations Hub and legacy /kpis/operations redirects
        $opsResponse = $this->actingAs($this->admin)->get(route('operations.index'));
        $opsResponse->assertOk();
        $opsResponse->assertSee('Operations Hub');
        $opsResponse->assertDontSee('KPIs (Executive Scorecards)');
        $opsResponse->assertSee('Operations');
        $opsResponse->assertDontSee('Operations (Customer Service & Marketing)');
        $opsResponse->assertSee('Marketing');
        $opsResponse->assertSee('Customer Service');
        $opsResponse->assertSee('Salon Staff');
        $opsResponse->assertSee('Manage monthly salon staff evaluations and comprehensive branch assessments.');
        $opsResponse->assertDontSee('Marketing & Content Operations');
        $opsResponse->assertDontSee('Customer Service & QA Operations');
        $opsResponse->assertDontSee('Salon Staff Operations');

        $this->actingAs($this->admin)->get(route('kpi.operations'))
            ->assertRedirect(route('operations.index'));
        $this->actingAs($this->admin)->get(route('kpi.hub', ['tab' => 'operations']))
            ->assertRedirect(route('operations.index'));

        // 7. Verify GET /kpis/salon-staff shows only Salon Staff Evaluation & Branch Evaluation (no Staff Sales Performance)
        $salonStaffResponse = $this->actingAs($this->admin)->get(route('kpi.salon-staff.index'));
        $salonStaffResponse->assertOk();
        $salonStaffResponse->assertSee('Manage monthly salon staff evaluations and comprehensive branch assessments.');
        $salonStaffResponse->assertSee('Salon Staff Evaluation');
        $salonStaffResponse->assertSee('Branch Evaluation');
        $salonStaffResponse->assertDontSee('Staff Sales Performance');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_all_nine_boss_approved_kpi_and_operations_fixes(): void
    {
        $now = now();

        // Fix #1 & #2: Agent booking created today for next month's booking_date counts ONCE today by created_at,
        // and KpiAgentTargetReport credits bookings even without shift clock-out.
        $areeba = User::factory()->create([
            'name' => 'Areeba Khan',
            'email' => 'areeba.fix@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        $fixStylist = Staff::create(['name' => 'Fix Stylist', 'branch' => 'old_airport', 'bookable' => true]);

        $futureAppt = Appointment::create([
            'customer_name' => 'Future Visit Client',
            'phone' => '+97455770001',
            'service_name' => 'Facial',
            'appointment_datetime' => $now->copy()->addMonth()->setTime(14, 0),
            'booking_date' => $now->copy()->addMonth()->toDateString(),
            'start_time' => '14:00:00',
            'staff_id' => $fixStylist->id,
            'branch' => 'old_airport',
            'booking_agent_id' => $areeba->id,
            'created_by' => $areeba->id,
            'status' => 'confirmed',
            'price' => 300,
        ]);
        $futureAppt->forceFill(['created_at' => $now])->saveQuietly();

        // Agent & Supervisor Booking Rule: Active bookings (confirmed, completed, no_show) count as +1; cancelled bookings are excluded (0)
        foreach (['confirmed' => 1, 'completed' => 1, 'cancelled' => 0, 'no_show' => 1] as $statusToTest => $expectedCount) {
            $futureAppt->update(['status' => $statusToTest]);

            $report = new \App\Models\KpiAgentTargetReport([
                'date_from' => $now->copy()->startOfDay(),
                'date_to' => $now->copy()->endOfDay(),
            ]);
            $this->assertSame($expectedCount, $report->combined()['bookings'], "Agent booking count mismatch when status is {$statusToTest}");

            $liveAgentCards = \App\Models\KpiAgentTargetReport::liveAgentScorecards();
            $areebaLive = collect($liveAgentCards)->firstWhere('id', $areeba->id);
            $this->assertNotNull($areebaLive);
            $this->assertSame($expectedCount, $areebaLive['today_bookings'], "Live today_bookings mismatch when status is {$statusToTest}");
            $this->assertSame($expectedCount, $areebaLive['mtd_bookings'], "Live mtd_bookings mismatch when status is {$statusToTest}");

            $statusScorecard = $this->actingAs($this->admin)
                ->get(route('kpi.hub', ['month' => $now->format('Y-m')]))
                ->viewData('scorecard');
            $this->assertSame($expectedCount, $statusScorecard['areeba']['today_bookings'], "Areeba today_bookings mismatch when status is {$statusToTest}");
            $this->assertSame($expectedCount, $statusScorecard['areeba']['mtd_bookings'], "Areeba mtd_bookings mismatch when status is {$statusToTest}");
            $this->assertSame($expectedCount, $statusScorecard['laden']['today_bookings_count'], "Laden today_bookings_count mismatch when status is {$statusToTest}");
            $this->assertSame($expectedCount, $statusScorecard['laden']['mtd_bookings_count'], "Laden mtd_bookings_count mismatch when status is {$statusToTest}");
        }

        // Cancelled / no-show linked appointment must NOT count as a converted lead until active/confirmed
        $convertedLeadOnCancelledAppt = Lead::create([
            'phone' => '55770001',
            'appointment_id' => $futureAppt->id,
            'category' => 'cancel',
            'categories' => ['cancel'],
            'needful_done' => null,
        ]);
        $leadCheckScorecard = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $now->format('Y-m')]))
            ->viewData('scorecard');
        $this->assertSame(0, $leadCheckScorecard['laden']['booked_leads_count'], 'Lead pointing to a cancelled/no-show appointment must not inflate booked_leads_count');
        $convertedLeadOnCancelledAppt->delete();

        // Phone normalization rule: '974', '+974', and '00974' all normalize identically to 8-digit local number
        $this->assertSame('55901001', Customer::normalizePhone('55901001'));
        $this->assertSame('55901001', Customer::normalizePhone('+97455901001'));
        $this->assertSame('55901001', Customer::normalizePhone('97455901001'));
        $this->assertSame('55901001', Customer::normalizePhone('0097455901001'));
        $this->assertSame('55901001', Lead::normalizePhone('974', '55901001'));
        $this->assertSame('55901001', Lead::normalizePhone('+974', '55901001'));
        $this->assertSame('55901001', Lead::normalizePhone('00974', '55901001'));

        // Fix #4: /leads and /kpis/ads are 100% separate modules (sharing only canonical Customer); standalone POS Sale attributes to logged AdLeadEntry via Customer
        $product = \App\Models\Product::create([
            'name' => 'Luxury Hair Mask',
            'price' => 250,
            'stock_quantity' => 10,
            'status' => 'active',
        ]);

        $this->actingAs($this->admin)
            ->post(route('leads.store'), [
                'country_code' => '974',
                'phone_number' => '55881122',
                'customer_name' => 'Instagram Ad Client',
                'category' => 'inquiry',
                'source' => 'Instagram',
                'service_interest' => ['Hair Treatment'],
                'next_followup_date' => $now->toDateString(),
                'customer_remarks' => 'Instagram Ad inquiry',
            ])
            ->assertRedirect();

        $this->assertNull(AdLeadEntry::where('phone', '55881122')->first(), 'Creating a Lead in /leads must NEVER auto-create an AdLeadEntry');

        $sharedCust = Customer::where('phone', '+97455881122')->firstOrFail();
        $autoEntry = AdLeadEntry::create([
            'date' => $now->toDateString(),
            'customer_id' => $sharedCust->id,
            'customer_name' => $sharedCust->name,
            'phone' => '55881122',
            'category' => 'Hair Treatment',
            'branch' => null,
            'ticket_amount' => 0,
        ]);
        $this->assertFalse($autoEntry->isBooked(), 'Unbooked AdLeadEntry with 0 ticket_amount must not count as booked');

        // A 0 QAR Decide-in-Salon booking with valid branch counts as Booked under the booking-driven rule
        $zeroTicketBooked = AdLeadEntry::create([
            'date' => $now->toDateString(),
            'customer_name' => 'Zero Ticket Decide In Salon',
            'phone' => '55889900',
            'category' => 'Facial',
            'branch' => 'old_airport',
            'ticket_amount' => 0,
        ]);
        $this->assertTrue($zeroTicketBooked->isBooked());

        // Standalone walk-in Sale via SaleController::store() (no appointment_id) must NOT credit AdLeadEntry
        $this->actingAs($this->admin)
            ->post(route('sales.store'), [
                'customer_id' => $autoEntry->customer_id,
                'branch' => 'wakrah',
                'products' => [
                    ['product_id' => $product->id, 'quantity' => 2],
                ],
                'payments' => ['card' => 500],
            ])
            ->assertRedirect(route('appointments.revenue.index'));

        $autoEntry->refresh();
        $this->assertFalse($autoEntry->isBooked());
        $this->assertNull($autoEntry->branch);
        $this->assertSame(0.0, (float) $autoEntry->ticket_amount);

        // Fix #7: Open overdue follow-up lead with category = 'cancel' IS counted in Laden's overdue_followups_count (P0-8), while closed ('no') cancelled lead is excluded
        Lead::create([
            'phone' => '55990011',
            'category' => 'cancel',
            'categories' => ['cancel'],
            'next_followup_date' => $now->copy()->subDays(2)->toDateString(),
            'needful_done' => null,
        ]);
        Lead::create([
            'phone' => '55990033',
            'category' => 'cancel',
            'categories' => ['cancel'],
            'next_followup_date' => $now->copy()->subDays(2)->toDateString(),
            'needful_done' => 'no',
        ]);
        Lead::create([
            'phone' => '55990022',
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'next_followup_date' => $now->copy()->subDays(2)->toDateString(),
            'needful_done' => null,
        ]);

        // Fix #8: Complaint resolved within 4h keeps <= 48h SLA pass even if updated_at is modified 5 days later
        $complaint = StaffComplaint::create([
            'complaint_date' => $now->toDateString(),
            'branch' => 'old_airport',
            'customer_name' => 'SLA Protected Client',
            'customer_phone' => '55443322',
            'category' => 'Service Quality',
            'description' => 'Resolved quickly',
            'what_happened' => 'Resolved quickly',
            'is_staff_mistake' => false,
        ]);
        $complaint->forceFill([
            'created_at' => $now->copy()->subHours(10),
            'resolved_at' => $now->copy()->subHours(6), // resolved in 4 hours (<= 48h)
            'updated_at' => $now->copy()->addDays(5),   // edited 5 days later
        ])->saveQuietly();

        $scorecard = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $now->format('Y-m')]))
            ->viewData('scorecard');

        $this->assertSame(2, $scorecard['laden']['overdue_followups_count'], 'Open cancelled lead with overdue follow-up date must be counted while closed lead is excluded');
        $this->assertSame(1, $scorecard['laden']['resolved_within_48h_count'], 'resolved_at must protect complaint 48h SLA from later note edits');
        $this->assertTrue($scorecard['laden']['complaint_passing']);
    }
}
