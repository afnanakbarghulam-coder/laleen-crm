<?php

namespace App\Http\Controllers;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\Combo;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LeadController extends Controller
{
    const PERIOD_LABELS = [
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'this_week' => 'This Week',
        'last_7_days' => 'Last 7 Days',
        'this_month' => 'This Month',
        'last_30_days' => 'Last 30 Days',
        'last_month' => 'Last Month',
        'all_time' => 'All Time',
    ];

    private function isScopedSocialLeadAgent(?User $user): bool
    {
        return (bool) ($user && ! $user->isAdmin() && ($user->isSocialMediaAgent() || $user->isLegacySocialMediaSpecialist()));
    }

    private function rejectSocialMediaEditor(?User $user): void
    {
        if ($user && ! $user->isAdmin() && $user->isSocialMediaEditor() && ! $user->isSocialMediaAgent()) {
            abort(403, 'Social Media Editor does not have access to CRM Leads.');
        }
    }

    /**
     * Build the exact filtered Leads query shared between `index()` and admin
     * `bulkDestroy()` (`select_all_filtered`) so both views always stay in sync.
     */
    private function buildFilteredLeadsQuery(Request $request, bool $withRelations = true): array
    {
        $user = $request->user();
        $isOrganicEditor = $this->isScopedSocialLeadAgent($user);
        $today = Lead::salonToday();
        $todayDateStr = $today->toDateString();

        $query = Lead::query();
        if ($withRelations) {
            $query->with(['agent', 'customer', 'loggedBy:id,name', 'appointment:id,status', 'adLeadEntry:id,category,date', 'adLeadEntries:id,lead_id,category,date']);
        }
        if ($isOrganicEditor) {
            $query->organicSocial();
        }

        $tab = $request->input('tab');
        $alertFilter = $request->input('alert_filter');
        if (!$alertFilter && $request->input('followup_filter') === 'pending') {
            $alertFilter = 'pending_followups';
        }

        $hasExplicitNonDefaultParams = !empty($alertFilter)
            || in_array($tab, ['all', 'social_leads'], true)
            || $request->hasAny(['category', 'service_interest', 'followup_date', 'phone_number', 'start_date', 'end_date', 'agent_id', 'alert_filter', 'followup_filter', 'source']);

        $isDueTodayView = (!$isOrganicEditor && !$hasExplicitNonDefaultParams)
            || ($tab === 'due_today' && empty($alertFilter) && !$request->filled('followup_date'));

        $activeFollowupDate = null;

        if ($alertFilter === 'pending_followups') {
            $activeTab = 'pending_followups';
            $query->whereNotNull('next_followup_date')
                ->where(function ($q) use ($todayDateStr, $today) {
                    $q->where(function ($dueToday) use ($todayDateStr) {
                        $dueToday->whereDate('next_followup_date', $todayDateStr)->open();
                    })->orWhere(function ($overdue) use ($today) {
                        $overdue->overdue($today);
                    });
                });

            if (!$request->filled('agent_id') && Lead::shouldScopeFollowUpsToAssignedAgent($user)) {
                $query->where('assigned_agent_id', $user->id);
            }
        } elseif ($alertFilter === 'overdue') {
            $activeTab = 'overdue';
            $query->overdue($today);
        } elseif ($alertFilter === 'unscheduled') {
            $activeTab = 'unscheduled';
            $query->whereHasCategory(['no_show', 'cancel'])
                ->whereNull('next_followup_date')
                ->where(function ($q) {
                    $q->whereNull('needful_done')->orWhereNotIn('needful_done', Lead::CLOSED_STATUSES);
                });
        } elseif ($alertFilter === 'booked') {
            $activeTab = 'booked';
            $query->where(function ($q) {
                $q->where(function ($sub) {
                    $sub->where('needful_done', 'booked')
                        ->where(function ($aq) {
                            $aq->whereNull('appointment_id')
                                ->orWhereHas('appointment', fn ($ap) => $ap->whereNotIn('status', ['cancelled', 'no_show']))
                                ->orWhereDoesntHave('appointment');
                        });
                })->orWhereHas('appointment', fn ($ap) => $ap->whereNotIn('status', ['cancelled', 'no_show']));
            });
        } elseif ($tab === 'social_leads') {
            $activeTab = 'social_leads';
            $query->organicSocial();
        } elseif ($isDueTodayView) {
            // Default fresh /leads view: open leads whose next_followup_date equals today in Asia/Qatar
            $activeTab = 'due_today';
            $activeFollowupDate = $todayDateStr;
            $query->whereNotNull('next_followup_date')
                ->whereDate('next_followup_date', $todayDateStr)
                ->where(function ($q) {
                    $q->whereNull('needful_done')->orWhereNotIn('needful_done', Lead::CLOSED_STATUSES);
                });
        } elseif ($request->filled('followup_date')) {
            $activeFollowupDate = (string) $request->input('followup_date');
            $activeTab = $activeFollowupDate === $todayDateStr ? 'due_today' : 'date';
        } else {
            $activeTab = $isOrganicEditor ? 'social_leads' : 'all';
        }

        if ($request->filled('category')) {
            $query->whereHasCategory((array) $request->input('category'));
        }

        if ($request->filled('service_interest')) {
            $query->whereHasServiceInterest($request->input('service_interest'));
        }

        if ($request->filled('followup_date')) {
            $activeFollowupDate = (string) $request->input('followup_date');
            $query->whereDate('next_followup_date', $activeFollowupDate);
        }

        if ($request->filled('phone_number')) {
            $rawPhoneInput = (string) $request->input('phone_number');
            $normalizedLocal = Lead::normalizePhone($request->input('country_code'), $rawPhoneInput);
            $normalizedE164 = Lead::normalizePhoneE164($request->input('country_code'), $rawPhoneInput);
            $digitsOnly = preg_replace('/\D+/', '', $rawPhoneInput);
            [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$rawPhoneInput, $normalizedLocal, $normalizedE164]);
            $normSql = AdLeadEntry::normalizedPhoneSqlExpression('phone');

            $query->where(function ($pq) use ($exactVariants, $strippedDigits, $normalizedLocal, $digitsOnly, $normSql) {
                if (!empty($exactVariants) || !empty($strippedDigits)) {
                    AdLeadEntry::applyPhoneCohortClause($pq, $exactVariants, $strippedDigits, 'or', 'phone');
                }
                if ($normalizedLocal !== '') {
                    $pq->orWhere('phone', 'like', '%' . $normalizedLocal . '%')
                        ->orWhereRaw("{$normSql} LIKE ?", ['%' . $normalizedLocal . '%']);
                }
                if ($digitsOnly !== '' && $digitsOnly !== $normalizedLocal) {
                    $pq->orWhereRaw("{$normSql} LIKE ?", ['%' . $digitsOnly . '%']);
                }
            });
        }

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->input('end_date'));
        }

        if ($request->filled('agent_id')) {
            if ($request->input('agent_id') === 'unassigned') {
                $query->whereNull('assigned_agent_id');
            } else {
                $query->where('assigned_agent_id', $request->input('agent_id'));
            }
        }

        if ($request->filled('source') && Schema::hasColumn('leads', 'source')) {
            $reqSource = trim((string) $request->input('source'));
            if (!$isOrganicEditor || Lead::isOrganicSource($reqSource)) {
                $query->where('source', $reqSource);
            }
        }

        return [
            'query' => $query,
            'activeTab' => $activeTab,
            'alertFilter' => $alertFilter,
            'activeFollowupDate' => $activeFollowupDate,
            'today' => $today,
            'todayDateStr' => $todayDateStr,
            'isOrganicEditor' => $isOrganicEditor,
        ];
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $this->rejectSocialMediaEditor($user);

        [
            'query' => $query,
            'activeTab' => $activeTab,
            'alertFilter' => $alertFilter,
            'activeFollowupDate' => $activeFollowupDate,
            'today' => $today,
            'todayDateStr' => $todayDateStr,
            'isOrganicEditor' => $isOrganicEditor,
        ] = $this->buildFilteredLeadsQuery($request, true);

        if ($alertFilter === 'pending_followups') {
            $query->orderBy('next_followup_date', 'asc')->orderByDesc('id');
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $tableHeading = match (true) {
            $activeTab === 'social_leads' => 'Social Leads',
            $activeTab === 'overdue' => 'Overdue Follow-ups',
            $activeTab === 'unscheduled' => 'Needs Follow-up Date',
            $activeTab === 'booked' => 'Booked',
            $activeTab === 'pending_followups' => 'Pending Follow-ups',
            $activeTab === 'due_today' => "Today's Follow-ups · " . $today->format('d M Y'),
            $activeFollowupDate !== null => 'Follow-ups for ' . Carbon::parse($activeFollowupDate)->format('d M Y'),
            default => 'All Leads',
        };

        $leads = $query->get();
        $totalFilteredCount = $leads->count();
        $socialLeadsCount = Schema::hasColumn('leads', 'source')
            ? Lead::query()->organicSocial()->count()
            : 0;
        $agents = User::withRole('agent')->get();
        $services = Service::orderBy('name')->pluck('name');
        $serviceCombos = Combo::with('services:id,name')
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'active');
            })
            ->orderBy('name')
            ->get();

        if ($isOrganicEditor) {
            $overdueLeads = $this->overdueLeadsQuery()->organicSocial()->orderBy('next_followup_date')->get();
            $unscheduledLeads = $this->unscheduledLeadsQuery()->organicSocial()->orderByDesc('created_at')->get();
            $overdueCount = $overdueLeads->count();
            $unscheduledCount = $unscheduledLeads->count();
            $bookedCount = Lead::query()
                ->organicSocial()
                ->with('appointment:id,status')
                ->where(function ($q) {
                    $q->where('needful_done', 'booked')->orWhereNotNull('appointment_id');
                })
                ->get()
                ->filter(fn (Lead $l) => $l->isBookedConversion())
                ->count();
            $dueTodayCount = Lead::query()
                ->organicSocial()
                ->whereNotNull('next_followup_date')
                ->whereDate('next_followup_date', $todayDateStr)
                ->where(function ($q) {
                    $q->whereNull('needful_done')->orWhereNotIn('needful_done', Lead::CLOSED_STATUSES);
                })
                ->count();
        } else {
            $overdueLeads = $this->overdueLeadsQuery()->orderBy('next_followup_date')->get();
            $unscheduledLeads = $this->unscheduledLeadsQuery()->orderByDesc('created_at')->get();
            $overdueCount = $overdueLeads->count();
            $unscheduledCount = $unscheduledLeads->count();
            $bookedCount = Lead::with('appointment:id,status')
                ->where(function ($q) {
                    $q->where('needful_done', 'booked')->orWhereNotNull('appointment_id');
                })
                ->get()
                ->filter(fn (Lead $l) => $l->isBookedConversion())
                ->count();
            $dueTodayCount = Lead::query()
                ->whereNotNull('next_followup_date')
                ->whereDate('next_followup_date', $todayDateStr)
                ->where(function ($q) {
                    $q->whereNull('needful_done')->orWhereNotIn('needful_done', Lead::CLOSED_STATUSES);
                })
                ->count();
        }

        $pendingFollowupsSummary = Lead::pendingFollowUpsSummary($request->user());
        $pendingFollowupsCount = $pendingFollowupsSummary['total_count'];
        $pendingDueTodayCount = $pendingFollowupsSummary['due_today_count'];
        $pendingOverdueCount = $pendingFollowupsSummary['overdue_count'];
        $pendingFollowupItems = $pendingFollowupsSummary['items'];
        $pendingFollowupModels = $pendingFollowupsSummary['models'];
        $adLeadCategories = AdLeadEntry::availableCategories();
        $adLeadBranches = AdLeadEntry::BRANCHES;

        return view('leads.index', compact(
            'leads',
            'agents',
            'services',
            'serviceCombos',
            'overdueLeads',
            'unscheduledLeads',
            'overdueCount',
            'unscheduledCount',
            'dueTodayCount',
            'bookedCount',
            'alertFilter',
            'activeTab',
            'activeFollowupDate',
            'todayDateStr',
            'tableHeading',
            'pendingFollowupsCount',
            'pendingDueTodayCount',
            'pendingOverdueCount',
            'pendingFollowupItems',
            'pendingFollowupModels',
            'adLeadCategories',
            'adLeadBranches',
            'socialLeadsCount',
            'isOrganicEditor',
            'totalFilteredCount'
        ));
    }

    public function checkTodaysFollowUps(Request $request)
    {
        $summary = Lead::pendingFollowUpsSummary($request->user());

        return response()->json([
            'count' => $summary['total_count'],
            'due_today_count' => $summary['due_today_count'],
            'overdue_count' => $summary['overdue_count'],
            'today' => Lead::salonToday()->format('Y-m-d'),
            'leads' => $summary['items'],
        ]);
    }

    public function create()
    {
        //
    }

    /**
     * Standard `+ Add Lead` flow (WhatsApp, Walk-in, Referral).
     * Strictly separated from `+ Add Social Lead` (`storeSocial`) — rejects organic sources
     * and blocks Social Media Editor cleanly.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        $this->rejectSocialMediaEditor($user);
        if ($this->isScopedSocialLeadAgent($user)) {
            abort(403, 'Social Media Agent must submit organic leads via the Add Social Lead form.');
        }

        if ($request->filled('category')) {
            $normalizedCat = Lead::normalizeCategories([$request->input('category')])[0] ?? $request->input('category');
            $request->merge(['category' => $normalizedCat]);
        }
        if (is_array($request->input('service_interest'))) {
            $request->merge([
                'service_interest' => Lead::normalizeServiceInterests($request->input('service_interest')),
            ]);
        }

        $request->validate(array_merge(Lead::phoneValidationRules($request->input('country_code')), [
            'customer_name' => 'required|string|max:255',
            'assigned_agent_id' => 'nullable|exists:users,id',
            'category' => 'required|in:' . implode(',', array_keys(Lead::MANUAL_CATEGORIES)),
            'service_interest' => 'required|array|min:1',
            'service_interest.*' => 'string|max:255',
            'next_followup_date' => 'required|date',
            'customer_id' => 'nullable|exists:customers,id',
            'source' => [
                'nullable',
                'string',
                'max:120',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (Lead::isOrganicSource((string) $value)) {
                        $fail('Organic Social leads must be logged via the Add Social Lead form.');
                    }
                },
            ],
            'branch' => 'nullable|string|max:60',
            'needful_done' => 'nullable|in:' . implode(',', array_keys(Lead::MANUAL_NEEDFUL_STATUSES)),
            'lost_reason' => [
                Rule::requiredIf(fn () => $request->input('needful_done') === 'no'),
                'nullable',
                'string',
                'max:100',
            ],
            'lost_reason_note' => 'nullable|string|max:80',
            'disqualification_reason' => 'nullable|string|max:180',
        ]), [
            'needful_done.in' => 'Leads can only be marked as Booked automatically by creating a Calendar appointment.',
            'lost_reason.required' => 'Please select a reason when marking a lead as Lost.',
        ]);

        $normalizedPhone = Lead::normalizePhoneE164($request->country_code, $request->phone_number);
        $normalizedServiceInterests = Lead::normalizeServiceInterests((array) $request->service_interest);
        $customer = $this->resolveOrCreateCustomer($normalizedPhone, $request->customer_id, $request->customer_name);

        $sourceVal = $request->filled('source') ? trim((string) $request->source) : null;
        $existingLead = $this->findDuplicateLead($normalizedPhone, $request->category, $normalizedServiceInterests);

        if ($existingLead) {
            $existingServices = is_array($existingLead->service_interest) ? $existingLead->service_interest : [];
            $mergedServices = Lead::normalizeServiceInterests(array_merge($existingServices, $normalizedServiceInterests));

            $existingRemarks = trim((string) $existingLead->customer_remarks);
            $incomingRemarks = trim((string) $request->customer_remarks);
            $mergedRemarks = $existingRemarks;
            if ($incomingRemarks !== '' && !str_contains($existingRemarks, $incomingRemarks)) {
                $mergedRemarks = $existingRemarks !== '' ? $existingRemarks . ' | ' . $incomingRemarks : $incomingRemarks;
            }

            $mergedCategories = $existingLead->mergeCategories($request->category);
            $primaryCategory = Lead::resolvePrimaryCategory($mergedCategories);

            $existingUpdatePayload = [
                'phone' => $normalizedPhone ?: $existingLead->phone,
                'customer_id' => $existingLead->customer_id ?: $customer->id,
                'assigned_agent_id' => $request->assigned_agent_id ?: $existingLead->assigned_agent_id,
                'category' => $primaryCategory ?: $existingLead->category,
                'categories' => $mergedCategories,
                'customer_remarks' => $mergedRemarks !== '' ? $mergedRemarks : null,
                'service_interest' => !empty($mergedServices) ? $mergedServices : $existingLead->service_interest,
                'next_followup_date' => $request->next_followup_date ?: $existingLead->next_followup_date,
            ];
            if ($sourceVal !== null && Schema::hasColumn('leads', 'source') && !$existingLead->isOrganicSocialLead()) {
                $existingUpdatePayload['source'] = $sourceVal;
            }
            if ($request->filled('branch') && Schema::hasColumn('leads', 'branch')) {
                $normBranch = Customer::normalizeBranch((string) $request->branch);
                if ($normBranch) {
                    $existingUpdatePayload['branch'] = $normBranch;
                    Customer::syncBranchFromActivity($customer->id, $normalizedPhone, $normBranch);
                }
            }
            $existingLead->update($existingUpdatePayload);

            return redirect()->route('leads.index')
                ->with('existing_lead_id', $existingLead->id)
                ->with('warning', 'This client already has an open lead. Their services and details have been merged into the existing lead.');
        }

        $initialCategories = Lead::normalizeCategories([$request->category]);
        $initialNeedful = $request->input('needful_done') ?: null;

        $createPayload = [
            'phone' => $normalizedPhone,
            'customer_id' => $customer->id,
            'assigned_agent_id' => $request->assigned_agent_id,
            'category' => Lead::resolvePrimaryCategory($initialCategories) ?? $request->category,
            'categories' => $initialCategories,
            'customer_remarks' => $request->customer_remarks,
            'service_interest' => $normalizedServiceInterests,
            'needful_done' => $initialNeedful,
            'next_followup_date' => in_array($initialNeedful, Lead::CLOSED_STATUSES, true) ? null : $request->next_followup_date,
        ];
        if (Schema::hasColumn('leads', 'lost_reason')) {
            $createPayload['lost_reason'] = $initialNeedful === 'no' ? $this->resolveLostReasonInput($request) : null;
        }
        if (Schema::hasColumn('leads', 'disqualification_reason')) {
            $createPayload['disqualification_reason'] = $initialNeedful === 'disqualified' && $request->filled('disqualification_reason')
                ? trim((string) $request->input('disqualification_reason'))
                : null;
        }
        if (Schema::hasColumn('leads', 'logged_by_user_id') && $user) {
            $createPayload['logged_by_user_id'] = $user->id;
        }
        if ($sourceVal !== null && Schema::hasColumn('leads', 'source')) {
            $createPayload['source'] = $sourceVal;
        }
        if ($request->filled('branch') && Schema::hasColumn('leads', 'branch')) {
            $normBranch = Customer::normalizeBranch((string) $request->branch);
            if ($normBranch) {
                $createPayload['branch'] = $normBranch;
                Customer::syncBranchFromActivity($customer->id, $normalizedPhone, $normBranch);
            }
        }

        Lead::create($createPayload);

        return redirect()->back()->with('success', 'Lead added successfully.');
    }

    /**
     * Dedicated `+ Add Social Lead` flow (Organic Instagram, Organic TikTok, Organic Facebook).
     * Strictly accepts ONLY organic_* sources, auto-sets next_followup_date = today (Asia/Qatar),
     * initial status = New / Pending, and inbound_qualification_status = pending so the lead enters
     * the WhatsApp team's daily queue and feeds KPI 5 automatically upon contact.
     */
    public function storeSocial(Request $request)
    {
        $user = $request->user();
        $this->rejectSocialMediaEditor($user);
        $isOrganicEditor = $this->isScopedSocialLeadAgent($user);

        if (!$request->filled('phone_number') && $request->filled('phone')) {
            [$splitCc, $splitNum] = Lead::splitPhone((string) $request->input('phone'));
            $request->merge([
                'country_code' => $request->input('country_code') ?: $splitCc,
                'phone_number' => $splitNum,
            ]);
        }
        if (!$request->filled('country_code')) {
            $request->merge(['country_code' => '974']);
        }

        if ($isOrganicEditor) {
            if (
                $request->filled('needful_done')
                || ($request->filled('inbound_qualification_status')
                    && $request->input('inbound_qualification_status') !== Lead::INBOUND_QUAL_PENDING)
            ) {
                abort(403, 'Social Media Agent cannot set lead status or qualification.');
            }
        }

        $rawSource = strtolower(trim((string) $request->input('source', '')));
        if ($rawSource !== '' && !Lead::isOrganicSource($rawSource)) {
            if ($isOrganicEditor) {
                abort(403, 'Social Media Agent can only log Organic Social leads (Instagram, TikTok, or Facebook).');
            }
        }
        if ($rawSource !== '') {
            $request->merge(['source' => $rawSource]);
        }

        $rawInterest = $request->input('service_interest');
        if (is_string($rawInterest) && trim($rawInterest) !== '') {
            $request->merge(['service_interest' => [trim($rawInterest)]]);
        } elseif (is_array($rawInterest) && !empty($rawInterest)) {
            $request->merge(['service_interest' => Lead::normalizeServiceInterests($rawInterest)]);
        } else {
            $request->merge(['service_interest' => [Lead::GENERAL_INQUIRY_OPTION]]);
        }

        $request->validate(array_merge(Lead::phoneValidationRules($request->input('country_code')), [
            'customer_name' => 'required|string|max:255',
            'source' => ['required', Rule::in(array_keys(Lead::ORGANIC_SOCIAL_SOURCES))],
            'service_interest' => 'required|array|min:1',
            'service_interest.*' => 'string|max:255',
            'customer_id' => 'nullable|exists:customers,id',
            'customer_remarks' => 'nullable|string|max:2000',
        ]), [
            'source.in' => 'Social Leads must use Organic Instagram, Organic TikTok, or Organic Facebook.',
        ]);

        $normalizedPhone = Lead::normalizePhoneE164($request->country_code, $request->phone_number);
        $normalizedServiceInterests = Lead::normalizeServiceInterests((array) $request->service_interest);
        $customer = $this->resolveOrCreateCustomer($normalizedPhone, $request->customer_id, $request->customer_name);

        $todayDateStr = Lead::salonToday()->toDateString();

        $createPayload = [
            'phone' => $normalizedPhone,
            'customer_id' => $customer->id,
            'assigned_agent_id' => null,
            'category' => null,
            'categories' => null,
            'source' => $request->input('source'),
            'branch' => null,
            'customer_remarks' => filled($request->customer_remarks) ? trim((string) $request->customer_remarks) : null,
            'service_interest' => $normalizedServiceInterests,
            'needful_done' => null,
            'next_followup_date' => $todayDateStr,
        ];

        if (Schema::hasColumn('leads', 'logged_by_user_id') && $user) {
            $createPayload['logged_by_user_id'] = $user->id;
        }
        if (Schema::hasColumn('leads', 'inbound_qualification_status')) {
            $createPayload['inbound_qualification_status'] = Lead::INBOUND_QUAL_PENDING;
        }

        Lead::create($createPayload);

        return redirect()->route('leads.index', ['tab' => 'social_leads'])
            ->with('success', 'Social lead added to today\'s WhatsApp queue.');
    }

    public function show(Request $request, Lead $lead)
    {
        $this->rejectSocialMediaEditor($request->user());
        if ($this->isScopedSocialLeadAgent($request->user()) && !$lead->isOrganicSocialLead()) {
            abort(403, 'Social Media Agent can only view Organic Social leads.');
        }

        return redirect()->route('leads.index', [
            'tab' => $lead->isOrganicSocialLead() ? 'social_leads' : 'all',
            'highlight_lead' => $lead->id,
        ]);
    }

    public function edit(Request $request, Lead $lead)
    {
        $this->rejectSocialMediaEditor($request->user());
        if ($this->isScopedSocialLeadAgent($request->user())) {
            abort(403, 'Social Media Agent cannot edit leads after logging.');
        }

        return redirect()->route('leads.index', ['tab' => 'all', 'focus_lead' => $lead->id]);
    }

    public function update(Request $request, Lead $lead)
    {
        $this->rejectSocialMediaEditor($request->user());
        if ($this->isScopedSocialLeadAgent($request->user())) {
            abort(403, 'Social Media Agent cannot edit leads or change lead status.');
        }

        if ($request->filled('category')) {
            $normalizedCat = Lead::normalizeCategories([$request->input('category')])[0] ?? $request->input('category');
            $request->merge(['category' => $normalizedCat]);
        }
        if ($request->filled('categories') && is_array($request->input('categories'))) {
            $request->merge(['categories' => Lead::normalizeCategories($request->input('categories'))]);
        }
        if (is_array($request->input('service_interest'))) {
            $request->merge([
                'service_interest' => Lead::normalizeServiceInterests($request->input('service_interest')),
            ]);
        }

        $allowedCategories = array_unique(array_merge(
            array_keys(Lead::CATEGORIES),
            array_keys(Lead::MANUAL_CATEGORIES),
            $lead->categories_list
        ));

        $isSocialLead = $lead->isOrganicSocialLead();
        $allowedNeedfulStatuses = $isSocialLead
            ? array_keys(Lead::SOCIAL_LEAD_MANUAL_STATUSES)
            : array_keys(Lead::MANUAL_NEEDFUL_STATUSES);

        $request->validate(array_merge(Lead::phoneValidationRules($request->input('country_code')), [
            'customer_name' => 'required|string|max:255',
            'assigned_agent_id' => 'nullable|exists:users,id',
            'category' => ($isSocialLead ? 'nullable' : 'required_without:categories|nullable') . '|in:' . implode(',', $allowedCategories),
            'categories' => ($isSocialLead ? 'nullable' : 'required_without:category|nullable') . '|array' . ($isSocialLead ? '' : '|min:1'),
            'categories.*' => 'string|in:' . implode(',', $allowedCategories),
            'service_interest' => ($isSocialLead ? 'nullable' : 'required') . '|array' . ($isSocialLead ? '' : '|min:1'),
            'service_interest.*' => 'string|max:255',
            'next_followup_date' => [
                Rule::requiredIf(fn () => !in_array($request->has('needful_done') ? $request->input('needful_done') : $lead->needful_done, Lead::CLOSED_STATUSES, true)),
                'nullable',
                'date',
            ],
            'customer_id' => 'nullable|exists:customers,id',
            'source' => 'nullable|string|max:120',
            'branch' => 'nullable|string|max:60',
            'needful_done' => ['nullable', Rule::in($allowedNeedfulStatuses)],
            'lost_reason' => [
                Rule::requiredIf(fn () => $request->input('needful_done') === 'no' && !filled($lead->lost_reason)),
                'nullable',
                'string',
                'max:100',
            ],
            'lost_reason_note' => 'nullable|string|max:80',
            'disqualification_reason' => 'nullable|string|max:180',
        ]), [
            'needful_done.in' => $isSocialLead
                ? 'Social Leads can only be set to Pending or Contacted.'
                : 'Leads can only be marked as Booked automatically by creating a Calendar appointment.',
            'lost_reason.required' => 'Please select a reason when marking a lead as Lost.',
        ]);

        $normalizedPhone = Lead::normalizePhoneE164($request->country_code, $request->phone_number);
        $rawServiceInterest = $request->filled('service_interest')
            ? (array) $request->service_interest
            : (is_array($lead->service_interest) && !empty($lead->service_interest) ? $lead->service_interest : [Lead::GENERAL_INQUIRY_OPTION]);
        $normalizedServiceInterests = Lead::normalizeServiceInterests($rawServiceInterest);
        $customer = $this->resolveOrCreateCustomer($normalizedPhone, $request->customer_id, $request->customer_name);

        if ($request->filled('categories') && is_array($request->categories)) {
            $updatedCategories = Lead::normalizeCategories($request->categories);
        } elseif ($request->filled('category')) {
            // Preserve any secondary badges already on the lead when only a single `category` field is submitted
            $preservedAuto = array_intersect($lead->categories_list, ['no_show', 'cancel']);
            $updatedCategories = Lead::normalizeCategories(array_merge($preservedAuto, [$request->category]));
        } else {
            $updatedCategories = [];
        }
        $primaryCategory = !empty($updatedCategories) ? Lead::resolvePrimaryCategory($updatedCategories) : null;

        // needful_done is managed via the inline dropdown unless explicitly submitted here
        $data = [
            'phone' => $normalizedPhone,
            'customer_id' => $customer->id,
            'assigned_agent_id' => $request->assigned_agent_id ?: null,
            'category' => $primaryCategory,
            'categories' => !empty($updatedCategories) ? $updatedCategories : null,
            'customer_remarks' => $request->customer_remarks,
            'service_interest' => $normalizedServiceInterests,
            'next_followup_date' => $request->next_followup_date,
        ];
        $effectiveNeedful = $lead->needful_done;
        if ($request->has('needful_done') && !($lead->needful_done === 'booked' && $lead->hasVerifiedConversionActivity())) {
            $newNeedful = $request->input('needful_done') ?: null;
            $data['needful_done'] = $newNeedful;
            $effectiveNeedful = $newNeedful;
            if (in_array($newNeedful, Lead::CLOSED_STATUSES, true)) {
                $data['next_followup_date'] = null;
            }
        }
        if (Schema::hasColumn('leads', 'lost_reason')) {
            if ($effectiveNeedful === 'no') {
                if ($request->has('lost_reason') || $request->has('lost_reason_note')) {
                    $data['lost_reason'] = $this->resolveLostReasonInput($request, $lead->lost_reason);
                }
            } elseif ($request->has('needful_done')) {
                $data['lost_reason'] = null;
            }
        }
        if ($request->has('disqualification_reason') && Schema::hasColumn('leads', 'disqualification_reason')) {
            $data['disqualification_reason'] = $effectiveNeedful === 'disqualified'
                ? ($request->filled('disqualification_reason') ? trim((string) $request->input('disqualification_reason')) : null)
                : null;
        } elseif ($request->has('needful_done') && $effectiveNeedful !== 'disqualified' && Schema::hasColumn('leads', 'disqualification_reason')) {
            $data['disqualification_reason'] = null;
        }
        if ($request->has('source') && Schema::hasColumn('leads', 'source')) {
            $incomingSource = $request->filled('source') ? trim((string) $request->source) : null;
            if (!$lead->isOrganicSocialLead() || Lead::isOrganicSource($incomingSource)) {
                $data['source'] = $incomingSource;
            }
        }
        if ($request->has('branch') && Schema::hasColumn('leads', 'branch')) {
            $normBranch = Customer::normalizeBranch((string) $request->branch);
            $data['branch'] = $normBranch;
            if ($normBranch) {
                Customer::syncBranchFromActivity($customer->id, $normalizedPhone, $normBranch);
            }
        }

        $targetSource = array_key_exists('source', $data) ? $data['source'] : $lead->source;
        $existingLead = !Lead::isOrganicSource($targetSource)
            ? $this->findDuplicateLead($normalizedPhone, $primaryCategory, $normalizedServiceInterests, $lead->id)
            : null;

        // If another open lead already exists for this phone, merge into that one and remove the duplicate row.
        if ($existingLead) {
            $existingServices = is_array($existingLead->service_interest) ? $existingLead->service_interest : [];
            $mergedCats = $existingLead->mergeCategories($updatedCategories);

            $data['service_interest'] = Lead::normalizeServiceInterests(array_merge($existingServices, $normalizedServiceInterests));
            $data['assigned_agent_id'] = $request->assigned_agent_id ?: $existingLead->assigned_agent_id;
            $data['categories'] = $mergedCats;
            $data['category'] = Lead::resolvePrimaryCategory($mergedCats);

            if ($existingLead->isOrganicSocialLead() && Schema::hasColumn('leads', 'source')) {
                $data['source'] = $existingLead->source;
            } elseif ($lead->isOrganicSocialLead() && Schema::hasColumn('leads', 'source')) {
                $data['source'] = $lead->source;
            }

            if (Schema::hasColumn('leads', 'ad_lead_id') && ! $existingLead->ad_lead_id && $lead->ad_lead_id) {
                $data['ad_lead_id'] = $lead->ad_lead_id;
            }
            if (Schema::hasTable('ad_lead_entries') && Schema::hasColumn('ad_lead_entries', 'lead_id')) {
                AdLeadEntry::where('lead_id', $lead->id)->update(['lead_id' => $existingLead->id]);
            }

            $existingLead->update($data);
            $lead->delete();

            return redirect()->route('leads.index', $this->preservedReturnFilters($request))
                ->with('existing_lead_id', $existingLead->id)
                ->with('success', 'Lead updated and merged successfully.');
        }

        $lead->update($data);

        return redirect()->route('leads.index', $this->preservedReturnFilters($request))
            ->with('success', 'Lead updated successfully.');
    }

    /**
     * Preserve active Lead Management tab / follow-up date / filter query params across edit submissions.
     */
    private function preservedReturnFilters(Request $request): array
    {
        $raw = $request->input('return_filters', []);
        if (!is_array($raw) || empty($raw)) {
            return [];
        }

        $allowed = ['tab', 'alert_filter', 'followup_date', 'category', 'service_interest', 'agent_id', 'start_date', 'end_date', 'country_code', 'phone_number', 'source'];
        $clean = [];

        foreach ($allowed as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $val = $raw[$key];
            if (is_array($val)) {
                $filtered = array_values(array_filter($val, fn ($v) => $v !== null && $v !== ''));
                if (!empty($filtered)) {
                    $clean[$key] = $filtered;
                }
            } elseif ($val !== null && $val !== '') {
                $clean[$key] = $val;
            }
        }

        return $clean;
    }

    /**
     * Quick inline toggle from the leads table - no modal needed.
     */
    public function updateNeedfulDone(Request $request, Lead $lead)
    {
        $this->rejectSocialMediaEditor($request->user());
        if ($this->isScopedSocialLeadAgent($request->user())) {
            abort(403, 'Social Media Agent cannot change lead status or qualification.');
        }

        if ($lead->needful_done === 'booked' && $lead->hasVerifiedConversionActivity()) {
            return response()->json([
                'message' => 'Leads can only be marked as Booked automatically by creating a Calendar appointment.',
                'errors' => [
                    'needful_done' => ['This lead is already verified as Booked via the Calendar and cannot be manually overwritten.'],
                ],
            ], 422);
        }

        $isSocialLead = $lead->isOrganicSocialLead();
        $allowedStatuses = $isSocialLead
            ? array_keys(Lead::SOCIAL_LEAD_MANUAL_STATUSES)
            : array_keys(Lead::MANUAL_NEEDFUL_STATUSES);

        $request->validate([
            'needful_done' => ['nullable', Rule::in($allowedStatuses)],
            'lost_reason' => [
                Rule::requiredIf(fn () => $request->input('needful_done') === 'no' && !filled($lead->lost_reason)),
                'nullable',
                'string',
                'max:100',
            ],
            'lost_reason_note' => 'nullable|string|max:80',
            'disqualification_reason' => 'nullable|string|max:180',
        ], [
            'needful_done.in' => $isSocialLead
                ? 'Social Leads can only be set to Pending or Contacted.'
                : 'Leads can only be marked as Booked automatically by creating a Calendar appointment.',
            'lost_reason.required' => 'Please select a reason when marking a lead as Lost.',
        ]);

        $wasBooked = $lead->needful_done === 'booked';
        $newStatus = $request->needful_done ?: null;
        $payload = ['needful_done' => $newStatus];
        if (in_array($newStatus, Lead::CLOSED_STATUSES, true)) {
            $payload['next_followup_date'] = null;
        } elseif ($wasBooked && !$lead->next_followup_date) {
            $payload['next_followup_date'] = Lead::salonToday()->toDateString();
        }
        if (Schema::hasColumn('leads', 'lost_reason')) {
            $payload['lost_reason'] = $newStatus === 'no'
                ? $this->resolveLostReasonInput($request, $lead->lost_reason)
                : null;
        }
        if (Schema::hasColumn('leads', 'disqualification_reason')) {
            $payload['disqualification_reason'] = $newStatus === 'disqualified'
                ? ($request->filled('disqualification_reason') ? trim((string) $request->input('disqualification_reason')) : ($lead->disqualification_reason ?: null))
                : null;
        }

        $lead->update($payload);
        $lead->refresh();

        return response()->json([
            'success' => true,
            'inbound_qualification_status' => $lead->inbound_qualification_status,
            'lost_reason' => $lead->lost_reason,
            'disqualification_reason' => $lead->disqualification_reason,
        ]);
    }

    private function resolveLostReasonInput(Request $request, ?string $existingReason = null): ?string
    {
        $base = trim((string) $request->input('lost_reason', ''));
        $note = trim((string) $request->input('lost_reason_note', ''));

        if ($base === '') {
            return $existingReason !== null && trim($existingReason) !== '' ? trim($existingReason) : null;
        }

        if (strcasecmp($base, 'Other') === 0 && $note !== '') {
            return mb_substr('Other: ' . $note, 0, 100);
        }

        return mb_substr($base, 0, 100);
    }

    public function destroy(Request $request, Lead $lead)
    {
        $this->rejectSocialMediaEditor($request->user());
        if ($this->isScopedSocialLeadAgent($request->user())) {
            abort(403, 'Social Media Agent cannot delete leads.');
        }

        $lead->delete();

        return redirect()->back()->with('success', 'Lead deleted successfully.');
    }

    /**
     * Admin-only bulk deletion of selected leads (or all leads matching the
     * active filtered view minus excluded IDs). Deletes models inside a
     * database transaction so Lead::booted() deleting hooks fire cleanly.
     */
    public function bulkDestroy(Request $request)
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Only administrators can bulk delete leads.');

        $validated = $request->validate([
            'ids' => ['nullable', 'array'],
            'ids.*' => ['integer', 'exists:leads,id'],
            'select_all_filtered' => ['nullable', 'boolean'],
            'excluded_ids' => ['nullable', 'array'],
            'excluded_ids.*' => ['integer'],
        ]);

        $selectAllFiltered = filter_var($validated['select_all_filtered'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $excludedIds = array_values(array_unique(array_map('intval', $validated['excluded_ids'] ?? [])));

        if ($selectAllFiltered) {
            ['query' => $filteredQuery] = $this->buildFilteredLeadsQuery($request, false);
            if (!empty($excludedIds)) {
                $filteredQuery->whereNotIn('id', $excludedIds);
            }
            $targetIds = $filteredQuery->pluck('id')->map(fn ($id) => (int) $id)->all();
        } else {
            $targetIds = array_values(array_unique(array_map('intval', $validated['ids'] ?? [])));
        }

        if (empty($targetIds)) {
            throw ValidationException::withMessages([
                'ids' => 'Select at least one lead to delete.',
            ]);
        }

        $deletedCount = 0;

        DB::transaction(function () use ($targetIds, &$deletedCount): void {
            Lead::query()
                ->whereIn('id', $targetIds)
                ->orderBy('id')
                ->chunkById(100, function ($chunk) use (&$deletedCount): void {
                    foreach ($chunk as $lead) {
                        if ($lead->delete()) {
                            $deletedCount++;
                        }
                    }
                });
        });

        $message = 'Deleted ' . number_format($deletedCount) . ' ' . Str::plural('lead', $deletedCount);

        $request->session()->flash('success', $message);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'deleted_count' => $deletedCount,
                'message' => $message,
            ]);
        }

        return redirect()->back();
    }

    /**
     * Leads Analytics: category breakdown, needful-done ("conversion") status,
     * and follow-up performance (overdue/upcoming/completed), scoped to a
     * chosen creation-date period - except follow-up performance, which is
     * always a live, all-time snapshot since "overdue" is a right-now concept.
     */
    public function analytics(Request $request)
    {
        $this->rejectSocialMediaEditor($request->user());
        if ($this->isScopedSocialLeadAgent($request->user())) {
            abort(403, 'Social Media Agent does not have access to salon lead analytics.');
        }
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $isCustomRange = $request->filled('start_date') || $request->filled('end_date');

        if ($isCustomRange) {
            $from = $request->filled('start_date')
                ? Carbon::parse($startDate)->startOfDay()
                : (($earliest = Lead::min('created_at')) ? Carbon::parse($earliest)->startOfDay() : now()->startOfMonth());
            $to = $request->filled('end_date')
                ? Carbon::parse($endDate)->endOfDay()
                : now()->endOfDay();

            if ($from->gt($to)) {
                [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
            }

            $period = 'custom';
            $startDate = $from->format('Y-m-d');
            $endDate = $to->format('Y-m-d');
        } else {
            $period = $request->filled('period') && array_key_exists($request->period, self::PERIOD_LABELS)
                ? $request->period
                : 'this_month';
            [$from, $to] = $this->resolvePeriod($period);
        }

        $leads = $this->leadsForAnalyticsPeriod($from, $to);

        $totalLeads = $leads->count();

        $socialLeads = $leads->filter(fn (Lead $l) => $l->isOrganicSocialLead());
        $nonSocialLeads = $leads->reject(fn (Lead $l) => $l->isOrganicSocialLead());

        $bucketed = [];
        foreach (Lead::CATEGORIES as $key => $label) {
            $bucketed[$key] = collect();
        }
        $uncategorizedLeads = collect();

        foreach ($nonSocialLeads as $lead) {
            $primary = Lead::resolvePrimaryCategory($lead->categories_list);
            if ($primary === null && array_key_exists((string) $lead->category, Lead::CATEGORIES)) {
                $primary = (string) $lead->category;
            }

            if ($primary !== null && isset($bucketed[$primary])) {
                $bucketed[$primary]->push($lead);
            } else {
                $uncategorizedLeads->push($lead);
            }
        }

        $categoryCounts = [];
        $categoryBreakdown = [];
        foreach (Lead::CATEGORIES as $key => $label) {
            $matching = $bucketed[$key];
            $count = $matching->count();
            $categoryCounts[$key] = $count;

            if ($count > 0) {
                $share = $totalLeads > 0 ? round(($count / $totalLeads) * 100, 1) : 0.0;
                $categoryBreakdown[] = [
                    'key' => $key,
                    'label' => $label,
                    'count' => $count,
                    'booked' => $matching->filter(fn (Lead $l) => $l->isBookedConversion())->count(),
                    'share' => $share,
                    'bar_width' => max(2.0, min(100.0, $share)),
                    'always_visible' => false,
                ];
            }
        }

        $socialCount = $socialLeads->count();
        $socialShare = $totalLeads > 0 ? round(($socialCount / $totalLeads) * 100, 1) : 0.0;
        $categoryCounts['social_leads'] = $socialCount;
        $categoryBreakdown[] = [
            'key' => 'social_leads',
            'label' => 'Social leads',
            'count' => $socialCount,
            'booked' => $socialLeads->filter(fn (Lead $l) => $l->isBookedConversion())->count(),
            'share' => $socialShare,
            'bar_width' => $socialCount > 0 ? max(2.0, min(100.0, $socialShare)) : 0.0,
            'always_visible' => true,
        ];

        $uncategorized = $uncategorizedLeads->count();
        if ($uncategorized > 0) {
            $share = $totalLeads > 0 ? round(($uncategorized / $totalLeads) * 100, 1) : 0.0;
            $categoryBreakdown[] = [
                'key' => 'uncategorized',
                'label' => 'Uncategorized',
                'count' => $uncategorized,
                'booked' => $uncategorizedLeads->filter(fn (Lead $l) => $l->isBookedConversion())->count(),
                'share' => $share,
                'bar_width' => max(2.0, min(100.0, $share)),
                'always_visible' => false,
            ];
        }

        usort($categoryBreakdown, static function (array $a, array $b): int {
            return [$b['count'], $b['booked'], $a['label']] <=> [$a['count'], $a['booked'], $b['label']];
        });

        $categoryLabels = array_merge(array_values(Lead::CATEGORIES), ['Social leads', 'Uncategorized']);
        $categorySeries = array_merge(array_values($categoryCounts), [$uncategorized]);

        $needfulCounts = [
            'booked' => $leads->filter(fn (Lead $l) => $l->isBookedConversion())->count(),
            'yes' => $leads->filter(fn (Lead $l) => !$l->isBookedConversion() && $l->needful_done === 'yes')->count(),
            'no' => $leads->filter(fn (Lead $l) => !$l->isBookedConversion() && $l->needful_done === 'no')->count(),
            'unset' => $leads->filter(fn (Lead $l) => !$l->isBookedConversion() && $l->needful_done === null)->count(),
        ];

        $bookedLeadsCount = $needfulCounts['booked'];
        $conversionRate = $totalLeads > 0 ? round(($bookedLeadsCount / $totalLeads) * 100, 1) : 0.0;

        $winBackPool = $leads->filter(fn (Lead $l) => $l->hasCategory(['cancel', 'no_show']));
        $winBackTotal = $winBackPool->count();
        $winBackBooked = $winBackPool->filter(fn (Lead $l) => $l->isBookedConversion())->count();
        $winBackRate = $winBackTotal > 0 ? round(($winBackBooked / $winBackTotal) * 100, 1) : 0.0;

        $overdueCount = Lead::query()->overdue()->count();
        $followupPerformance = [
            'overdue' => $overdueCount,
        ];

        return view('leads.analytics', compact(
            'period',
            'from',
            'to',
            'startDate',
            'endDate',
            'isCustomRange',
            'totalLeads',
            'categoryCounts',
            'categoryBreakdown',
            'categoryLabels',
            'categorySeries',
            'uncategorized',
            'needfulCounts',
            'bookedLeadsCount',
            'conversionRate',
            'winBackTotal',
            'winBackBooked',
            'winBackRate',
            'followupPerformance',
            'overdueCount'
        ));
    }

    public function resolveDateRangeFromRequest(Request $request): array
    {
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $isCustomRange = $request->filled('start_date') || $request->filled('end_date');

        if ($isCustomRange) {
            $from = $request->filled('start_date')
                ? Carbon::parse($startDate)->startOfDay()
                : (($earliest = Lead::min('created_at')) ? Carbon::parse($earliest)->startOfDay() : now()->startOfMonth());
            $to = $request->filled('end_date')
                ? Carbon::parse($endDate)->endOfDay()
                : now()->endOfDay();

            if ($from->gt($to)) {
                [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
            }

            $period = 'custom';
            $startDate = $from->format('Y-m-d');
            $endDate = $to->format('Y-m-d');
        } else {
            $period = $request->filled('period') && array_key_exists($request->period, self::PERIOD_LABELS)
                ? $request->period
                : 'this_month';
            [$from, $to] = $this->resolvePeriod($period);
            $startDate = $from->format('Y-m-d');
            $endDate = $to->format('Y-m-d');
        }

        return [$period, $from, $to, $startDate, $endDate, $isCustomRange];
    }

    public static function buildServicePriceMap(): array
    {
        $map = [];
        foreach (Service::query()->get(['name', 'price']) as $service) {
            $key = strtolower(trim((string) $service->name));
            if ($key !== '') {
                $map[$key] = $service->price !== null && (float) $service->price > 0
                    ? (int) round((float) $service->price)
                    : 150;
            }
        }

        foreach (Combo::query()->get(['name', 'price']) as $combo) {
            $key = strtolower(trim((string) $combo->name));
            if ($key !== '') {
                $comboPrice = $combo->price !== null && (float) $combo->price > 0
                    ? (int) round((float) $combo->price)
                    : 250;
                $map[$key] = $comboPrice;
                $map['[combo] ' . $key] = $comboPrice;
            }
        }

        return $map;
    }

    public static function resolveServicePrice(string $serviceName, array $servicePriceMap): int
    {
        $norm = strtolower(trim($serviceName));
        if ($norm === '' || Lead::isGeneralInquiryLabel($serviceName)) {
            return 150;
        }

        if (isset($servicePriceMap[$norm])) {
            return $servicePriceMap[$norm];
        }

        foreach ($servicePriceMap as $nameKey => $price) {
            if (str_contains($nameKey, $norm) || str_contains($norm, $nameKey)) {
                return $price;
            }
        }

        return 150;
    }

    public static function estimateLeadQar(Lead $lead, array $servicePriceMap): int
    {
        $services = is_array($lead->service_interest) ? array_values(array_filter($lead->service_interest)) : [];
        if (empty($services)) {
            return 150;
        }

        $total = 0;
        foreach ($services as $srv) {
            $total += self::resolveServicePrice((string) $srv, $servicePriceMap);
        }

        return max(150, $total);
    }

    public function leadsForAnalyticsPeriod(Carbon $from, Carbon $to)
    {
        return Lead::with(['agent', 'customer', 'appointment:id,status'])
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('created_at', [$from, $to])
                    ->orWhere(function ($sub) use ($from, $to) {
                        $sub->whereBetween('updated_at', [$from, $to])
                            ->where(function ($rq) {
                                $rq->where('customer_remarks', 'like', '%[Refill Due]%')
                                    ->orWhere('customer_remarks', 'like', '%[Package Ending]%')
                                    ->orWhere('customer_remarks', 'like', '%[Missing VIP]%')
                                    ->orWhere('customer_remarks', 'like', '%[Retention Radar]%');
                            });
                    })
                    ->orWhere(function ($sub) use ($from, $to) {
                        $sub->whereBetween('next_followup_date', [$from->toDateString(), $to->toDateString()])
                            ->where(function ($rq) {
                                $rq->where('customer_remarks', 'like', '%[Refill Due]%')
                                    ->orWhere('customer_remarks', 'like', '%[Package Ending]%')
                                    ->orWhere('customer_remarks', 'like', '%[Missing VIP]%')
                                    ->orWhere('customer_remarks', 'like', '%[Retention Radar]%');
                            });
                    });
            })
            ->get();
    }

    public function buildMorningMoneyBrief(?int $overdueCount = null, ?int $unscheduledCount = null): array
    {
        $today = Lead::salonToday();
        $todayDateStr = $today->toDateString();
        $openLeads = Lead::with('customer')
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->where('phone', '!=', '-')
            ->where(function ($q) {
                $q->whereNull('needful_done')->orWhereNotIn('needful_done', Lead::CLOSED_STATUSES);
            })
            ->get()
            ->filter(function (Lead $lead) {
                $digits = preg_replace('/\D+/', '', (string) $lead->phone);
                return strlen($digits) >= 7;
            })
            ->values();

        $dueTodayCount = $openLeads
            ->filter(fn(Lead $l) => $l->next_followup_date && $l->next_followup_date->toDateString() === $todayDateStr)
            ->count();

        if ($overdueCount === null) {
            $overdueCount = $this->overdueLeadsQuery()->count();
        }
        if ($unscheduledCount === null) {
            $unscheduledCount = $this->unscheduledLeadsQuery()->count();
        }

        $servicePriceMap = self::buildServicePriceMap();
        $returningCustomerIds = Appointment::where('status', 'completed')
            ->whereNotNull('customer_id')
            ->pluck('customer_id')
            ->unique()
            ->flip()
            ->all();

        $customersByPhone = Customer::whereNotNull('phone')
            ->where('phone', '!=', '')
            ->get(['id', 'name', 'phone'])
            ->keyBy(fn (Customer $c) => Customer::normalizePhoneE164((string) $c->phone) ?: preg_replace('/\D+/', '', (string) $c->phone));

        $scoredLeads = $openLeads->map(function (Lead $lead) use ($servicePriceMap, $today, $returningCustomerIds, $customersByPhone) {
            $estimatedQar = self::estimateLeadQar($lead, $servicePriceMap);
            $bonus = 0;

            if ($lead->hasCategory(['cancel', 'no_show'])) {
                $bonus += 60;
            }
            if ($lead->next_followup_date && $lead->next_followup_date->lt($today) && $lead->isPendingStatus()) {
                $bonus += 50;
            } elseif ($lead->next_followup_date && $lead->next_followup_date->isSameDay($today)) {
                $bonus += 40;
            }
            if ($lead->customer_id && isset($returningCustomerIds[$lead->customer_id])) {
                $bonus += 30;
            }

            $services = is_array($lead->service_interest) && count($lead->service_interest)
                ? implode(', ', array_slice($lead->service_interest, 0, 2))
                : ($lead->category ? (Lead::CATEGORIES[$lead->category] ?? $lead->category) : 'Salon Service');

            $categories = $lead->categories_list;
            $catLabel = !empty($categories)
                ? implode(' + ', array_map(fn($c) => Lead::CATEGORIES[$c] ?? $c, $categories))
                : 'Inquiry';

            $rawName = trim((string) ($lead->customer?->name ?? ''));
            $isPlaceholder = ($rawName === '' || in_array(strtolower($rawName), ['guest', 'unnamed', 'unnamed client', '-', '—'], true));
            if ($isPlaceholder) {
                $phoneKey = Customer::normalizePhoneE164((string) $lead->phone) ?: preg_replace('/\D+/', '', (string) $lead->phone);
                $matchedCustomer = $phoneKey !== '' ? $customersByPhone->get($phoneKey) : null;
                $matchedName = trim((string) ($matchedCustomer?->name ?? ''));
                if ($matchedName !== '' && !in_array(strtolower($matchedName), ['guest', 'unnamed', 'unnamed client', '-', '—'], true)) {
                    $rawName = $matchedName;
                    $isPlaceholder = false;
                }
            }

            $clientName = !$isPlaceholder ? $rawName : trim((string) $lead->phone);

            return [
                'id' => $lead->id,
                'name' => $clientName,
                'phone' => $lead->phone,
                'services' => $services,
                'category_label' => $catLabel,
                'estimated_qar' => $estimatedQar,
                'priority_score' => $estimatedQar + $bonus,
            ];
        })
            ->sortByDesc(fn(array $item) => [$item['estimated_qar'], $item['priority_score'], $item['id']])
            ->values();

        $topMoneyLeads = $scoredLeads->take(3)->values();
        $topThreePotentialQar = (int) $topMoneyLeads->sum('estimated_qar');

        if ($topMoneyLeads->isNotEmpty()) {
            $callParts = [];
            foreach ($topMoneyLeads as $idx => $item) {
                $rank = $idx + 1;
                if ($item['name'] === $item['phone']) {
                    $callParts[] = "#{$rank} {$item['phone']} ({$item['services']}, ~{$item['estimated_qar']} QAR)";
                } else {
                    $callParts[] = "#{$rank} {$item['name']} ({$item['phone']} — {$item['services']}, ~{$item['estimated_qar']} QAR)";
                }
            }

            $count = $topMoneyLeads->count();
            $joinedCalls = count($callParts) > 1
                ? implode(', ', array_slice($callParts, 0, -1)) . ' and ' . end($callParts)
                : $callParts[0];
            $priorityWord = $count === 1 ? 'priority' : 'priorities';
            $briefText = "🧠 Today's Top Money Moves: Call {$joinedCalls}. Closing your top {$count} {$priorityWord} today recovers ~" . number_format($topThreePotentialQar) . " QAR.";
        } else {
            $briefText = "🧠 Today's Top Money Moves: All active leads are booked or closed—zero pending revenue sitting in the queue today.";
        }

        return [
            'due_today_count' => $dueTodayCount,
            'overdue_count' => $overdueCount,
            'unscheduled_count' => $unscheduledCount,
            'open_leads_count' => $openLeads->count(),
            'top_money_leads' => $topMoneyLeads->all(),
            'top_three_potential_qar' => $topThreePotentialQar,
            'brief_text' => $briefText,
        ];
    }

    public function buildAnalyticsDiagnosis(
        Carbon $from,
        Carbon $to,
        $leads = null,
        $agentLeaderboard = null,
        $overdueLeadsLive = null
    ): array {
        if ($leads === null) {
            $leads = $this->leadsForAnalyticsPeriod($from, $to);
        }
        if ($overdueLeadsLive === null) {
            $overdueLeadsLive = $this->overdueLeadsQuery()->get();
        }

        $servicePriceMap = self::buildServicePriceMap();
        $totalLeads = $leads->count();
        $unbookedLeads = $leads->filter(fn(Lead $l) => !$l->isBookedConversion())->values();
        $unbookedCount = $unbookedLeads->count();

        // 1. Service Bottleneck Math
        $serviceUnbookedCounts = [];
        foreach ($unbookedLeads as $lead) {
            $services = is_array($lead->service_interest) ? array_filter($lead->service_interest) : [];
            if (empty($services)) {
                $services = ['General Inquiry'];
            }
            foreach ($services as $srv) {
                $cleanSrv = trim((string) $srv);
                if ($cleanSrv !== '') {
                    $serviceUnbookedCounts[$cleanSrv] = ($serviceUnbookedCounts[$cleanSrv] ?? 0) + 1;
                }
            }
        }
        arsort($serviceUnbookedCounts);

        $topBottleneckService = !empty($serviceUnbookedCounts) ? (string) array_key_first($serviceUnbookedCounts) : 'Salon Treatment';
        $topBottleneckCount = !empty($serviceUnbookedCounts) ? (int) reset($serviceUnbookedCounts) : 0;
        $topBottleneckPct = $unbookedCount > 0 ? round(($topBottleneckCount / $unbookedCount) * 100, 1) : 0.0;
        $topBottleneckPriceQar = self::resolveServicePrice($topBottleneckService, $servicePriceMap);

        // 2. Customer Remarks & Lost Reasons
        $remarksList = $unbookedLeads
            ->map(function (Lead $l) {
                $raw = trim((string) $l->customer_remarks);
                $cleaned = trim((string) preg_replace('/\[(Auto-closed|Reopened):[^\]]*\]/i', '', $raw));
                return $cleaned;
            })
            ->filter(fn(string $r) => $r !== '')
            ->unique()
            ->take(6)
            ->values()
            ->all();

        $remarksSnippet = !empty($remarksList)
            ? 'Client notes cite: "' . implode('", "', array_slice($remarksList, 0, 2)) . '".'
            : 'Most unbooked leads have no objection note logged.';

        // 3. Speed & Follow-up Discipline Leak
        $unscheduledCancelNoShowCount = $this->unscheduledLeadsQuery()->count();
        $liveOverdueCount = $overdueLeadsLive->count();
        $avgUnbookedAgeDays = $unbookedCount > 0
            ? round($unbookedLeads->avg(fn(Lead $l) => max(0, (int) floor(($l->created_at ?? now())->diffInDays(now())))), 1)
            : 0.0;

        // 4. Cash Recovery Math (open/unbooked leads in period + live overdue/unscheduled queue)
        $openRecoverableLeads = Lead::query()
            ->where(function ($q) {
                $q->whereNull('needful_done')->orWhereNotIn('needful_done', Lead::CLOSED_STATUSES);
            })
            ->get();

        $recoverablePool = $openRecoverableLeads->isNotEmpty() ? $openRecoverableLeads : $unbookedLeads;
        $recoverableQar = (int) $recoverablePool->sum(fn(Lead $l) => self::estimateLeadQar($l, $servicePriceMap));
        $recoverableLeadCount = $recoverablePool->count();

        // Build the 3 deterministic Hormozi Executive Diagnostic Bullets
        $bottleneckText = $unbookedCount > 0
            ? "{$topBottleneckService} ({$topBottleneckPriceQar} QAR) accounts for {$topBottleneckCount} of {$unbookedCount} unbooked leads ({$topBottleneckPct}%). {$remarksSnippet} Value-Anchor Fix: Pair every {$topBottleneckService} quote with a complimentary 10-min senior specialist consultation or express blowdry/scalp finish so clients feel the luxury value before comparing price."
            : "0 unbooked service bottlenecks in this period ({$totalLeads} total leads). Keep pairing price quotes with a complimentary 10-min specialist consultation.";

        $speedAlertText = ($liveOverdueCount > 0 || $unscheduledCancelNoShowCount > 0 || $unbookedCount > 0)
            ? "{$liveOverdueCount} follow-up(s) are currently overdue, {$unscheduledCancelNoShowCount} cancelled/no-show lead(s) have no follow-up date set, and unbooked leads sit an average of {$avgUnbookedAgeDays} day(s). Fix Rule: Enforce a mandatory follow-up date within 2 hours of every cancellation or inquiry."
            : "0 overdue leads and 0 unscheduled cancellations right now (average unbooked age: {$avgUnbookedAgeDays}d). Maintain the 2-hour follow-up rule on all new inquiries.";

        $recoveryPlayText = $recoverableLeadCount > 0
            ? "~" . number_format($recoverableQar) . " QAR in salon revenue is sitting across {$recoverableLeadCount} unbooked/open lead(s) right now (led by {$topBottleneckService} at {$topBottleneckPriceQar} QAR). #1 Action Today: Have agents work the Overdue & Cancelled queue first using the Objection Crusher scripts to lock in morning/afternoon consultations."
            : "~0 QAR sitting in unbooked leads right now. #1 Action Today: Review completed appointments for rebooking opportunities.";

        return [
            'bottleneck' => $bottleneckText,
            'speed_alert' => $speedAlertText,
            'recovery_play' => $recoveryPlayText,
            'source' => 'deterministic',
            'metrics' => [
                'total_leads' => $totalLeads,
                'unbooked_count' => $unbookedCount,
                'top_bottleneck_service' => $topBottleneckService,
                'top_bottleneck_count' => $topBottleneckCount,
                'top_bottleneck_pct' => $topBottleneckPct,
                'top_bottleneck_price_qar' => $topBottleneckPriceQar,
                'service_unbooked_counts' => $serviceUnbookedCounts,
                'remarks_sample' => $remarksList,
                'live_overdue_count' => $liveOverdueCount,
                'unscheduled_cancel_noshow_count' => $unscheduledCancelNoShowCount,
                'avg_unbooked_age_days' => $avgUnbookedAgeDays,
                'recoverable_qar' => $recoverableQar,
                'recoverable_lead_count' => $recoverableLeadCount,
            ],
        ];
    }

    private function resolvePeriod(string $period): array
    {
        $now = now();

        return match ($period) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'yesterday' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            'this_week' => [$now->copy()->startOfWeek(Carbon::SUNDAY), $now->copy()->endOfDay()],
            'last_7_days' => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay()],
            'last_30_days' => [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay()],
            'last_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'all_time' => [
                ($earliest = Lead::min('created_at')) ? Carbon::parse($earliest)->startOfDay() : $now->copy()->startOfMonth(),
                $now->copy()->endOfDay(),
            ],
            default => [$now->copy()->startOfMonth(), $now->copy()->endOfDay()],
        };
    }

    /**
     * Strictly untouched Pending leads whose next follow-up date has passed
     * (in Asia/Qatar timezone). Excludes Contacted / In Progress ('yes') and closed statuses.
     */
    private function overdueLeadsQuery()
    {
        return Lead::with(['agent', 'customer'])->overdue();
    }

    /**
     * Cancelled/No-show leads (auto-logged from the Enhanced Calendar with no
     * follow-up date - see AppointmentController::syncLeadCategoryFromAppointment())
     * that still haven't had one set and aren't closed yet.
     */
    private function unscheduledLeadsQuery()
    {
        return Lead::with(['agent', 'customer'])
            ->whereHasCategory(['no_show', 'cancel'])
            ->whereNull('next_followup_date')
            ->where(function ($q) {
                $q->whereNull('needful_done')->orWhereNotIn('needful_done', Lead::CLOSED_STATUSES);
            });
    }

    /**
     * Enforce strictly ONE active (open) lead per normalized phone number,
     * regardless of whether category or service_interest differs. If an open
     * lead already exists for this phone, callers merge new services/remarks
     * into it instead of spawning a second open row.
     */
    private function findDuplicateLead(string $normalizedPhone, ?string $category = null, array $serviceInterest = [], ?int $excludeLeadId = null)
    {
        return Lead::findOpenLeadByPhone($normalizedPhone, null, $excludeLeadId);
    }

    /**
     * Link to the client the browser matched (if it's a real customer), fall
     * back to a phone match done server-side, or create a brand new client
     * profile so every lead ends up tied to a customer record. Refreshes the
     * stored name so the directory reflects the latest spelling given.
     */
    private function resolveOrCreateCustomer(string $normalizedPhone, ?int $requestedCustomerId, ?string $name): Customer
    {
        $canonicalE164 = Customer::normalizePhoneE164($normalizedPhone) ?: $normalizedPhone;
        $canonicalLocal = Customer::normalizePhone($normalizedPhone) ?: $normalizedPhone;
        [, $exactVariants, $strippedDigits] = \App\Models\AdLeadEntry::buildPhoneLookupSets([$normalizedPhone, $canonicalE164, $canonicalLocal]);

        $customer = null;
        if ($requestedCustomerId) {
            $candidate = Customer::find($requestedCustomerId);
            if ($candidate) {
                $candE164 = Customer::normalizePhoneE164((string) $candidate->phone);
                $candNorm = Customer::normalizePhone((string) $candidate->phone);
                $candDigits = preg_replace('/\D+/', '', (string) $candidate->phone);
                $phoneMatches = ($candE164 !== '' && $candE164 === $canonicalE164)
                    || ($candNorm !== '' && $candNorm === $canonicalLocal)
                    || in_array((string) $candidate->phone, $exactVariants, true)
                    || ($candDigits !== '' && in_array($candDigits, $strippedDigits, true));

                if ($phoneMatches) {
                    $customer = $candidate;
                }
            }
        }

        if (!$customer && (!empty($exactVariants) || !empty($strippedDigits))) {
            $customer = Customer::query()
                ->where(function ($q) use ($exactVariants, $strippedDigits) {
                    \App\Models\AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'and', 'phone');
                })
                ->orderByRaw('CASE WHEN phone = ? THEN 0 ELSE 1 END', [$canonicalE164])
                ->orderBy('id')
                ->first();
        }

        $trimmedName = trim((string) $name);

        if (!$customer) {
            return Customer::create([
                'phone' => $canonicalE164,
                'name' => $trimmedName !== '' ? $trimmedName : null,
            ]);
        }

        $dirty = false;
        if ($canonicalE164 !== '' && $customer->phone !== $canonicalE164 && !Customer::isCanonicalE164($customer->phone)) {
            $collision = Customer::where('phone', $canonicalE164)
                ->where('id', '!=', $customer->id)
                ->exists();
            if (!$collision) {
                $customer->phone = $canonicalE164;
                $dirty = true;
            }
        }

        $existingName = trim((string) ($customer->name ?? ''));
        $isPlaceholder = $existingName === ''
            || in_array(strtolower($existingName), ['walk-in', 'guest', 'unnamed', 'unnamed client', '-', '—'], true);

        if ($trimmedName !== '' && $isPlaceholder) {
            $customer->name = $trimmedName;
            $dirty = true;
        }

        if ($dirty) {
            $customer->save();
        }

        return $customer;
    }
}
