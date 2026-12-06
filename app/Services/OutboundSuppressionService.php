<?php

namespace App\Services;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\CustomerOutreachLog;
use App\Models\Lead;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Single source of truth for the Universal "No Double-Messaging" Suppression Waterfall.
 *
 * Excludes a customer from ALL outbound reactivation queues (Due Back, Silent Clients,
 * Legacy 7k DB, Package Renewals, Beauty Planner queue, Retention Radar, and Admin CSV export)
 * whenever ANY of the 6 shield conditions apply:
 *   1. Active future appointment (pending/confirmed/scheduled/arrived/in_progress, >= today Asia/Qatar)
 *   2. Active open Paid Ad lead in `ad_lead_entries` (status not in booked/lost AND branch is null)
 *   3. Active open Lead in `leads` (`->open()`, covering cancel/no_show/inquiry/follow_up/combos/organic_*)
 *   4. Permanent Do Not Disturb (`customers.dnd_at IS NOT NULL`)
 *   5. Active snooze (`snooze_until > now()`) OR 14-day outreach cooldown (`sent`/`no_answer` log or legacy timestamp)
 *   6. Invalid or missing phone (< 8 digits)
 *
 * Uses O(N) hash-set lookups over flat scalar queries (zero N+1, safe across 7,000+ rows on SQLite & MySQL).
 */
class OutboundSuppressionService
{
    public const ACTIVE_APPOINTMENT_STATUSES = [
        'pending',
        'confirmed',
        'scheduled',
        'arrived',
        'in_progress',
    ];

    /**
     * Return a flipped lookup collection [customer_id => true] of every customer ID
     * currently suppressed from outbound promotional/retention queues.
     *
     * @param  list<int>|null  $scopedCustomerIds  Optional subset of customer IDs to evaluate
     * @param  int  $cooldownDays  Rolling outreach cooldown window (default 14 days)
     * @return Collection<int, bool>
     */
    public function suppressedCustomerLookup(?array $scopedCustomerIds = null, int $cooldownDays = Customer::RETENTION_COOLDOWN_DAYS): Collection
    {
        $todayQatar = Lead::salonToday();
        $todayDate = $todayQatar->toDateString();
        $todayStartUtc = $todayQatar->copy()->timezone(config('app.timezone', 'Asia/Qatar'));
        $cutoff = now()->subDays($cooldownDays);

        $suppressedIds = [];
        $blockedPhoneKeys = [];

        $addPhoneKeys = static function (?string $phone) use (&$blockedPhoneKeys): void {
            if ($phone === null || trim($phone) === '') {
                return;
            }
            $e164 = Customer::normalizePhoneE164($phone);
            if ($e164 !== '') {
                $blockedPhoneKeys[$e164] = true;
            }
            $norm = Customer::normalizePhone($phone);
            if ($norm !== '') {
                $blockedPhoneKeys[$norm] = true;
            }
        };

        // 1. Active Future Appointments (>= today start in Asia/Qatar)
        if (Schema::hasTable('appointments')) {
            $futureAppts = DB::table('appointments')
                ->whereIn('status', self::ACTIVE_APPOINTMENT_STATUSES)
                ->where(function ($q) use ($todayStartUtc, $todayDate) {
                    $q->where('appointment_datetime', '>=', $todayStartUtc->format('Y-m-d H:i:s'))
                        ->orWhereDate('appointment_datetime', '>=', $todayDate)
                        ->orWhere(function ($sub) use ($todayDate) {
                            $sub->whereNull('appointment_datetime')
                                ->whereDate('booking_date', '>=', $todayDate);
                        });
                })
                ->get(['customer_id', 'phone']);

            foreach ($futureAppts as $appt) {
                if (!empty($appt->customer_id)) {
                    $suppressedIds[(int) $appt->customer_id] = true;
                }
                $addPhoneKeys($appt->phone ?? null);
            }
        }

        // 2. Active Open Paid Ad Leads (`ad_lead_entries`: status NOT IN (booked, lost) AND branch IS NULL)
        if (Schema::hasTable('ad_lead_entries')) {
            $openAds = DB::table('ad_lead_entries')
                ->where(function ($q) {
                    $q->whereNull('branch')->orWhere('branch', '');
                })
                ->where(function ($q) {
                    $q->whereNull('status')->orWhereNotIn('status', ['booked', 'lost']);
                })
                ->get(['customer_id', 'phone']);

            foreach ($openAds as $ad) {
                if (!empty($ad->customer_id)) {
                    $suppressedIds[(int) $ad->customer_id] = true;
                }
                $addPhoneKeys($ad->phone ?? null);
            }
        }

        // 3. Active Open Leads in `/leads` (`Lead::scopeOpen()`)
        if (Schema::hasTable('leads')) {
            $openLeads = Lead::query()
                ->open()
                ->get(['customer_id', 'phone']);

            foreach ($openLeads as $lead) {
                if (!empty($lead->customer_id)) {
                    $suppressedIds[(int) $lead->customer_id] = true;
                }
                $addPhoneKeys($lead->phone ?? null);
            }
        }

        // 4, 5 (legacy), 6 & Phone-Cohort Cross-Match across Customers in one flat scan
        $hasDndCol = Schema::hasColumn('customers', 'dnd_at');
        $hasLegacyCooldownCol = Schema::hasColumn('customers', 'last_retention_contacted_at');
        $selectCols = ['id', 'phone'];
        if ($hasDndCol) {
            $selectCols[] = 'dnd_at';
        }
        if ($hasLegacyCooldownCol) {
            $selectCols[] = 'last_retention_contacted_at';
        }

        $scopedSet = $scopedCustomerIds !== null
            ? array_flip(array_map('intval', $scopedCustomerIds))
            : null;

        $customerRows = DB::table('customers')->select($selectCols)->get();
        foreach ($customerRows as $row) {
            $cid = (int) $row->id;
            if ($scopedSet !== null && !isset($scopedSet[$cid])) {
                continue;
            }
            if (isset($suppressedIds[$cid])) {
                continue;
            }

            // Rule 4: Permanent DND
            if ($hasDndCol && !empty($row->dnd_at)) {
                $suppressedIds[$cid] = true;
                continue;
            }

            // Rule 5 (legacy column): last_retention_contacted_at within cooldown window
            if ($hasLegacyCooldownCol && !empty($row->last_retention_contacted_at)) {
                try {
                    if (Carbon::parse($row->last_retention_contacted_at)->gte($cutoff)) {
                        $suppressedIds[$cid] = true;
                        continue;
                    }
                } catch (\Throwable) {
                    // Ignore malformed legacy timestamp
                }
            }

            // Rule 6: Missing or invalid phone (< 8 digits)
            $digits = preg_replace('/\D+/', '', (string) ($row->phone ?? ''));
            if (strlen($digits) < 8) {
                $suppressedIds[$cid] = true;
                continue;
            }

            // Rules 1, 2, 3 phone cohort match (E.164 & normalized local key)
            if (!empty($blockedPhoneKeys)) {
                $e164 = Customer::normalizePhoneE164($row->phone);
                $norm = Customer::normalizePhone($row->phone);
                if (($e164 !== '' && isset($blockedPhoneKeys[$e164]))
                    || ($norm !== '' && isset($blockedPhoneKeys[$norm]))) {
                    $suppressedIds[$cid] = true;
                }
            }
        }

        // 5 (outreach logs): Active snooze (`snooze_until > now()`) OR recent `sent`/`no_answer` within cooldown
        if (Schema::hasTable('customer_outreach_logs')) {
            $nowStr = now()->format('Y-m-d H:i:s');
            $cutoffStr = $cutoff->format('Y-m-d H:i:s');

            $logIds = DB::table('customer_outreach_logs')
                ->where(function ($q) use ($nowStr, $cutoffStr) {
                    $q->where(function ($snoozeQ) use ($nowStr) {
                        $snoozeQ->whereNotNull('snooze_until')
                            ->where('snooze_until', '>', $nowStr);
                    })->orWhere(function ($coolQ) use ($cutoffStr) {
                        $coolQ->whereIn('outcome', CustomerOutreachLog::COOLDOWN_OUTCOMES)
                            ->where('created_at', '>=', $cutoffStr);
                    });
                })
                ->distinct()
                ->pluck('customer_id');

            foreach ($logIds as $rawId) {
                $cid = (int) $rawId;
                if ($scopedSet === null || isset($scopedSet[$cid])) {
                    $suppressedIds[$cid] = true;
                }
            }
        }

        if ($scopedSet !== null) {
            $suppressedIds = array_intersect_key($suppressedIds, $scopedSet);
        }

        return collect($suppressedIds);
    }

    /**
     * Convenience helper for checking a single customer against all 6 shield rules.
     */
    public function isSuppressed(Customer $customer, int $cooldownDays = Customer::RETENTION_COOLDOWN_DAYS): bool
    {
        return $this->suppressedCustomerLookup([(int) $customer->id], $cooldownDays)->has((int) $customer->id);
    }

    /**
     * Convenience helper returning whether a raw phone string passes Rule 6 (>= 8 digits).
     */
    public static function hasValidPhone(?string $phone): bool
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return strlen($digits) >= 8;
    }
}
