<?php

namespace App\Http\Controllers;

use App\Models\CrmIdea;
use App\Models\CrmIdeaVote;
use App\Models\CrmPresentation;
use App\Models\User;
use App\Support\RoleManualBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class GuideController extends Controller
{
    public function __construct(
        private readonly RoleManualBuilder $manualBuilder
    ) {}

    /**
     * Safely escape copy and convert [[Label]] tokens into sleek inline UI button chips.
     */
    public static function renderInlineChips(string $text): string
    {
        return RoleManualBuilder::renderInlineChips($text);
    }

    public function presentations(Request $request)
    {
        return $this->index($request, 'presentations');
    }

    public function ideas(Request $request)
    {
        return $this->index($request, 'ideas');
    }

    public function index(Request $request, ?string $forcedSection = null)
    {
        /** @var User $realUser */
        $realUser = $request->user();
        $isRealAdmin = $realUser->isAdmin();

        $viewerRoleKey = $this->manualBuilder->resolveUserRoleKey($realUser);
        $requestedRole = $request->query('role');
        if ($requestedRole === null || trim((string) $requestedRole) === '') {
            $requestedRole = $request->query('preview_role');
        }
        $activeRoleKey = $this->manualBuilder->resolveRequestedRoleKey(
            is_string($requestedRole) ? $requestedRole : null,
            $realUser
        );

        $roleSwitcher = $this->manualBuilder->roleSwitcherItems($realUser);
        $activeManual = $this->manualBuilder->buildManual($activeRoleKey, $realUser);

        $requestedTab = strtolower(trim((string) $request->query('tab', '')));
        $requestedSection = strtolower(trim((string) ($forcedSection ?? $request->query('section', ''))));

        if ($requestedSection === '' && in_array($requestedTab, ['presentations', 'ideas', 'guides'], true)) {
            $requestedSection = $requestedTab;
        }

        $activeSection = in_array($requestedSection, ['guides', 'presentations', 'ideas'], true)
            ? $requestedSection
            : 'guides';

        $presentations = collect();
        if (Schema::hasTable('crm_presentations')) {
            $presentations = CrmPresentation::with('creator:id,name')
                ->orderByDesc('is_pinned')
                ->orderByDesc('id')
                ->get();
        }

        $ideas = collect();
        $votedIdeaIds = [];
        if (Schema::hasTable('crm_ideas')) {
            $ideas = CrmIdea::with(['author:id,name,role', 'comments.user:id,name,role', 'opsTask:id,title,due_at,is_completed,pending_with_name'])
                ->orderByRaw("CASE status WHEN 'New Idea' THEN 1 WHEN 'Approved' THEN 2 WHEN 'Converted to Ops' THEN 3 ELSE 4 END ASC")
                ->orderByDesc('upvotes_count')
                ->orderByDesc('id')
                ->get();

            if (Schema::hasTable('crm_idea_votes')) {
                $votedIdeaIds = CrmIdeaVote::where('user_id', $realUser->id)
                    ->pluck('idea_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }
        }

        $canManagePresentations = CrmPresentationController::canManage($realUser);
        $canAdminIdeas = $isRealAdmin;

        $opsAssigneeUsers = collect();
        if ($canAdminIdeas) {
            $opsAssigneeUsers = User::where('is_active', true)
                ->orderByRaw("CASE role WHEN 'admin' THEN 1 WHEN 'ops_lead' THEN 2 WHEN 'sales_coordinator' THEN 3 WHEN 'salon_manager' THEN 4 WHEN 'manager' THEN 5 WHEN 'agent' THEN 6 ELSE 7 END ASC")
                ->orderBy('name')
                ->get(['id', 'name', 'role'])
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'role_label' => User::roleLabel($u->role),
                ]);
        }

        return view('guide.index', [
            'roleSwitcher' => $roleSwitcher,
            'activeRoleKey' => $activeRoleKey,
            'viewerRoleKey' => $viewerRoleKey,
            'activeManual' => $activeManual,
            'activeSection' => $activeSection,
            'presentations' => $presentations,
            'presentationCategories' => CrmPresentation::CATEGORIES,
            'presentationLayouts' => CrmPresentation::LAYOUTS,
            'canManagePresentations' => $canManagePresentations,
            'canDeletePresentations' => $canAdminIdeas,
            'ideas' => $ideas,
            'ideaCategories' => CrmIdea::CATEGORIES,
            'ideaStatuses' => CrmIdea::STATUSES,
            'votedIdeaIds' => $votedIdeaIds,
            'canAdminIdeas' => $canAdminIdeas,
            'opsAssigneeUsers' => $opsAssigneeUsers,
            'realUserId' => (int) $realUser->id,
        ]);
    }
}
