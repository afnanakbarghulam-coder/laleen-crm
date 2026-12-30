<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Belt-and-braces sweep for the combo package expiration engine - the real
// enforcement happens inline at redemption/checkout time regardless of
// whether this has run, but this keeps stored statuses accurate for
// anything just browsing (customer profile, reports) between visits.
Schedule::command('packages:expire')->daily();

// AI Chief of Staff (@Laleen_bot) — Doha Time (Asia/Qatar) Owner DM Executive Briefs
// Legacy Telegram HQ topic kickoffs and 14:00/18:00 topic nudge cycles are disabled so they do
// not duplicate the CRM EA Management Inbox (`ea:management`) below.
Schedule::command('ea:run-brief morning --owner-only')
    ->dailyAt('09:00')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping();

Schedule::command('ea:run-brief evening')
    ->dailyAt('21:30')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping();

// Safety-net sweep for pending MeetStream post-call transcripts (+30s / +90s retry window)
Schedule::command('ea:sync-meetstream-transcript --pending')
    ->everyMinute()
    ->withoutOverlapping();

// EA-Led CRM Team Management & Accountability Inbox (Asia/Qatar)
Schedule::command('ea:management morning-brief')
    ->dailyAt('09:30')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping();

Schedule::command('ea:management midday-sla')
    ->dailyAt('15:00')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping();

Schedule::command('ea:management escalation-sweep')
    ->hourly()
    ->between('09:00', '22:00')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping();

// Automated Monthly Sales & Marketing Meeting Prep (24th of every month at 10:00 AM AST)
Schedule::command('ea:monthly-sales-prep')
    ->monthlyOn(24, '10:00')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping();

// Automated Google Business Profile Reviews Check-In (Mon & Thu at 10:00 AM AST)
Schedule::command('ea:google-reviews-checkin')
    ->days([\Illuminate\Console\Scheduling\Schedule::MONDAY, \Illuminate\Console\Scheduling\Schedule::THURSDAY])
    ->at('10:00')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping();

// Autonomous KPI & Non-KPI Operational Ownership Follow-Up & Live CRM Verification Engine (Asia/Qatar)
// Runs at 10:00 AM, 2:00 PM, and 6:00 PM AST daily (10:00 AM checkpoint also covers Mon & Thu Google Reviews
// with shared date-scoped deduplication, plus live auto-verification & auto-resolution across all roles).
Schedule::command('ea:autonomous-followup --checkpoint=morning')
    ->dailyAt('10:00')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping();

Schedule::command('ea:autonomous-followup --checkpoint=midday')
    ->dailyAt('14:00')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping();

Schedule::command('ea:autonomous-followup --checkpoint=evening')
    ->dailyAt('18:00')
    ->timezone('Asia/Qatar')
    ->withoutOverlapping();
