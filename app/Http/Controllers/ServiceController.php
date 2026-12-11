<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\ClientPackageService;
use App\Models\Combo;
use App\Models\Lead;
use App\Models\MonthlyOffer;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceFreebiePackage;
use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ServiceController extends Controller
{
    public function index(Request $request)
    {
        $categories = ServiceCategory::withCount('services')->orderBy('sort_order')->get();
        $uncategorizedCount = Service::whereNull('category_id')->count();
        $totalServicesCount = (int) $categories->sum('services_count') + $uncategorizedCount;

        $query = Service::with(['category', 'staff'])->orderBy('name');

        $categoryFilter = $request->query('category_id');
        if ($categoryFilter === 'uncategorized') {
            $query->whereNull('category_id');
        } elseif ($request->filled('category_id') && is_numeric($categoryFilter)) {
            $query->where('category_id', (int) $categoryFilter);
        }

        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->search . '%');
        }

        $services = $query->get()->groupBy(fn($s) => $s->category->name ?? 'Uncategorized');
        $staffList = Staff::orderBy('name')->get();

        // Flat master Services catalog (not grouped) for the Combos & Service + Freebies tabs' pickers.
        $allServices = Service::with(['category', 'staff'])->orderBy('name')->get();
        $combos = Combo::with('services')->orderBy('name')->orderBy('price')->orderBy('id')->get();
        $freebiePackages = ServiceFreebiePackage::with([
            'anchorService.category',
            'anchorService.staff',
            'eligibleServices.category',
        ])->orderBy('name')->orderBy('price')->orderBy('id')->get();

        $monthlyOffers = MonthlyOffer::with([
            'combo.services:id,name,price,duration',
            'combos.services:id,name,price,duration',
            'freebiePackage.anchorService:id,name,price,duration',
            'freebiePackage.eligibleServices:id,name,price,duration',
            'serviceFreebiePackages.anchorService:id,name,price,duration',
            'serviceFreebiePackages.eligibleServices:id,name,price,duration',
            'services:id,name,category_id,price,duration',
            'services.category:id,name',
            'creator:id,name',
            'quotaParent:id,title,campaign_group',
        ])
            ->orderByDesc('is_active')
            ->orderBy('valid_until')
            ->orderByDesc('id')
            ->get();

        $todayQatar = Carbon::now('Asia/Qatar');

        return view('services.index', compact(
            'categories',
            'uncategorizedCount',
            'totalServicesCount',
            'services',
            'staffList',
            'allServices',
            'combos',
            'freebiePackages',
            'monthlyOffers',
            'todayQatar'
        ));
    }

    /**
     * Atomically assign a menu category (or null for Uncategorized) to multiple services at once.
     * Updates ONLY `category_id` so prices, durations, staff skills, rebooking intervals, combos,
     * and bookings remain completely untouched.
     */
    public function bulkUpdateCategory(Request $request)
    {
        $validated = $request->validate([
            'service_ids' => ['required', 'array', 'min:1'],
            'service_ids.*' => ['required', 'integer', 'exists:services,id'],
            'category_id' => ['nullable', 'integer', 'exists:service_categories,id'],
        ]);

        $uniqueIds = array_values(array_unique(array_map('intval', $validated['service_ids'])));
        $targetCategoryId = isset($validated['category_id']) && $validated['category_id'] !== null
            ? (int) $validated['category_id']
            : null;

        $targetCategory = $targetCategoryId !== null
            ? ServiceCategory::findOrFail($targetCategoryId)
            : null;

        $targetCategoryName = $targetCategory ? $targetCategory->name : 'Uncategorized';

        DB::transaction(function () use ($uniqueIds, $targetCategoryId) {
            Service::whereIn('id', $uniqueIds)->update([
                'category_id' => $targetCategoryId,
            ]);
        });

        $count = count($uniqueIds);
        $noun = $count === 1 ? 'service' : 'services';
        $message = "Moved {$count} {$noun} to {$targetCategoryName}";

        if ($request->expectsJson() || $request->ajax()) {
            $updatedCategories = ServiceCategory::withCount('services')->orderBy('sort_order')->get();
            $uncategorizedCount = Service::whereNull('category_id')->count();

            return response()->json([
                'success' => true,
                'updated_count' => $count,
                'category_id' => $targetCategoryId,
                'category_name' => $targetCategoryName,
                'message' => $message,
                'category_counts' => $updatedCategories->pluck('services_count', 'id'),
                'uncategorized_count' => $uncategorizedCount,
                'total_count' => (int) $updatedCategories->sum('services_count') + $uncategorizedCount,
            ]);
        }

        return back()->with('success', $message);
    }

    public function store(Request $request)
    {
        $validated = $this->validated($request, true);
        $photoPath = $this->handlePhoto($request);

        $service = Service::create(array_merge($validated, ['photo' => $photoPath]));
        $service->staff()->sync($request->input('staff_ids', []));

        return back()->with('success', 'Service added successfully.');
    }

    public function update(Request $request, Service $service)
    {
        $validated = $this->validated($request, false);
        $oldName = trim((string) $service->name);
        $oldPhoto = $service->photo;

        if ($request->hasFile('photo')) {
            $validated['photo'] = $this->handlePhoto($request);
            $this->deletePhotoFile($oldPhoto);
        }

        DB::transaction(function () use ($service, $validated, $request, $oldName) {
            $service->update($validated);
            $service->staff()->sync($request->input('staff_ids', []));

            $newName = trim((string) $service->name);
            if ($oldName !== '' && strcasecmp($oldName, $newName) !== 0 || $oldName !== $newName) {
                $this->propagateServiceRename($service, $oldName, $newName);
            }
        });

        return back()->with('success', 'Service updated successfully.');
    }

    /**
     * Dedicated endpoint allowing Admin, full Services editors, Sales Coordinators,
     * Chat Agents, and Salon Managers to add, update, or reorder treatment steps
     * without exposing price, duration, team, or catalog-delete permissions.
     */
    public function updateSteps(Request $request, Service $service)
    {
        abort_unless(
            $request->user()?->canEditServiceSteps(),
            403,
            'You do not have permission to update service steps.'
        );

        $validated = $request->validate([
            'steps' => ['nullable', 'array', 'max:50'],
            'steps.*' => ['nullable', 'string', 'max:255'],
        ]);

        $cleanSteps = Service::normalizeSteps($validated['steps'] ?? []);

        $service->update([
            'steps' => empty($cleanSteps) ? null : $cleanSteps,
        ]);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Service steps updated successfully.',
                'service_id' => $service->id,
                'steps' => $cleanSteps,
                'steps_count' => count($cleanSteps),
            ]);
        }

        return back()->with('success', 'Service steps updated successfully.');
    }

    public function destroy(Service $service)
    {
        $usages = [];
        if ($service->combos()->exists()) {
            $usages[] = 'combo packages';
        }
        if ($service->appointmentServices()->exists()) {
            $usages[] = 'bookings';
        }
        if ($service->clientPackageServices()->exists()) {
            $usages[] = 'client package redemptions';
        }
        if ($service->upsells()->exists()) {
            $usages[] = 'appointment upsells';
        }
        if ($service->complaints()->exists()) {
            $usages[] = 'staff complaints';
        }
        if ($service->anchoredFreebiePackages()->exists() || $service->freebiePackages()->exists()) {
            $usages[] = 'Service + Freebies packages';
        }
        if ($service->freebieCredits()->exists()) {
            $usages[] = 'client freebie redemptions';
        }

        if (!empty($usages)) {
            return back()->with(
                'error',
                sprintf('Cannot delete "%s" because it is linked to existing %s.', $service->name, implode(', ', $usages))
            );
        }

        $this->deletePhotoFile($service->photo);
        $service->delete();

        return back()->with('success', 'Service deleted successfully.');
    }

    private function propagateServiceRename(Service $service, string $oldName, string $newName): void
    {
        // 1. Update open/non-completed AppointmentService rows and resync parent Appointment.service_name
        $openLines = AppointmentService::query()
            ->where(function ($q) use ($service, $oldName) {
                $q->where('service_id', $service->id)
                    ->orWhere('name', $oldName);
            })
            ->whereHas('appointment', fn ($q) => $q->where('status', '!=', 'completed'))
            ->get();

        $affectedAppointmentIds = $openLines->pluck('appointment_id')->unique()->filter()->values();
        if ($openLines->isNotEmpty()) {
            AppointmentService::whereIn('id', $openLines->pluck('id'))
                ->update([
                    'service_id' => $service->id,
                    'name' => $newName,
                ]);

            foreach (Appointment::whereIn('id', $affectedAppointmentIds)->get() as $appointment) {
                $appointment->syncFromServices();
            }
        }

        // Also update any bare open appointments (without appointment_services rows) whose flat service_name mentions $oldName
        $bareAppointments = Appointment::query()
            ->where('status', '!=', 'completed')
            ->whereDoesntHave('appointmentServices')
            ->where('service_name', 'like', '%' . $oldName . '%')
            ->get();

        foreach ($bareAppointments as $appointment) {
            $parts = array_map('trim', explode(',', (string) $appointment->service_name));
            $updatedParts = array_map(
                fn ($p) => strcasecmp($p, $oldName) === 0 ? $newName : $p,
                $parts
            );
            $newServiceString = implode(', ', $updatedParts);
            if ($newServiceString !== $appointment->service_name) {
                $appointment->update(['service_name' => $newServiceString]);
            }
        }

        // 2. Update ClientPackageService rows referencing this service
        ClientPackageService::where('service_id', $service->id)
            ->update(['service_name' => $newName]);

        // 3. Update open Leads whose service_interest array includes the old service name
        $openLeads = Lead::open()
            ->whereNotNull('service_interest')
            ->get();

        foreach ($openLeads as $lead) {
            $interests = $lead->service_interest;
            if (!is_array($interests)) {
                continue;
            }
            $changed = false;
            $updatedInterests = array_map(function ($item) use ($oldName, $newName, &$changed) {
                if (is_string($item) && strcasecmp(trim($item), $oldName) === 0) {
                    $changed = true;
                    return $newName;
                }
                return $item;
            }, $interests);

            if ($changed) {
                $lead->update(['service_interest' => array_values(array_unique($updatedInterests))]);
            }
        }
    }

    private function deletePhotoFile(?string $photoPath): void
    {
        if (!$photoPath) {
            return;
        }
        $fullPath = public_path($photoPath);
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    private function validated(Request $request, bool $isCreate = false): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'category_id' => 'nullable|exists:service_categories,id',
            'treatment_type' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:1000',
            'price' => 'required|numeric|min:0',
            'duration' => 'required|integer|min:1',
            'rebooking_interval_days' => 'nullable|integer|min:1|max:730',
            'exclude_from_beauty_planner' => 'nullable|boolean',
            'steps' => ['nullable', 'array', 'max:50'],
            'steps.*' => ['nullable', 'string', 'max:255'],
        ]);

        $excludeFromPlanner = $request->boolean('exclude_from_beauty_planner');
        $data['exclude_from_beauty_planner'] = $excludeFromPlanner;
        if ($excludeFromPlanner) {
            $data['rebooking_interval_days'] = null;
        }

        if ($isCreate || $request->has('steps') || $request->boolean('steps_submitted')) {
            $cleanSteps = Service::normalizeSteps($data['steps'] ?? []);
            $data['steps'] = empty($cleanSteps) ? null : $cleanSteps;
        } else {
            unset($data['steps']);
        }

        $data['price_type'] = 'fixed';

        return $data;
    }

    private function handlePhoto(Request $request): ?string
    {
        if (!$request->hasFile('photo')) {
            return null;
        }

        $destinationPath = public_path('services/photos');
        if (!file_exists($destinationPath)) {
            mkdir($destinationPath, 0755, true);
        }

        $file = $request->file('photo');
        $fileName = time() . '_' . $file->getClientOriginalName();
        $file->move($destinationPath, $fileName);

        return 'services/photos/' . $fileName;
    }
}
