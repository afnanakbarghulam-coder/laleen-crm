<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EaExecutiveMemory;
use App\Services\Ea\EaExecutiveMemoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Owner-Only Executive Memory Management (`ea_executive_memories`).
 *
 * Memories are automatically captured from Live Voice sessions only.
 * Afnan can view active memories and expire or delete stale entries in one click.
 */
class EaExecutiveMemoryController extends Controller
{
    public function index(Request $request, EaExecutiveMemoryService $memoryService): JsonResponse
    {
        abort_unless($request->user()?->isAdmin(), 403, 'You do not have permission to access this section.');

        $memories = $memoryService->activeMemories(50)->map(static fn (EaExecutiveMemory $m): array => [
            'id' => (int) $m->id,
            'category' => $m->category,
            'category_label' => $m->categoryLabel(),
            'subject' => $m->subject,
            'content' => $m->content,
            'source' => $m->source,
            'source_label' => $m->sourceLabel(),
            'expires_at' => $m->expires_at?->toIso8601String(),
            'expires_label' => $m->expiresLabelAst(),
            'is_active' => (bool) $m->is_active,
        ])->values();

        return response()->json([
            'ok' => true,
            'count' => $memories->count(),
            'memories' => $memories,
        ]);
    }

    public function expire(Request $request, EaExecutiveMemory $memory): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403, 'You do not have permission to access this section.');

        $memory->update([
            'is_active' => false,
            'expires_at' => now(),
        ]);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'id' => (int) $memory->id, 'expired' => true]);
        }

        return back()->with('success', 'Executive memory expired and removed from active EA context.');
    }

    public function destroy(Request $request, EaExecutiveMemory $memory): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403, 'You do not have permission to access this section.');

        $id = (int) $memory->id;
        $memory->delete();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'id' => $id, 'deleted' => true]);
        }

        return back()->with('success', 'Executive memory deleted.');
    }
}
