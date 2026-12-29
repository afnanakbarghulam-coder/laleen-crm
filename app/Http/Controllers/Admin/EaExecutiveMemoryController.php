<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EaExecutiveMemory;
use App\Services\Ea\EaExecutiveMemoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Owner-Only Executive Memory CRUD (`ea_executive_memories`).
 *
 * Allows Afnan to view active curated executive memories, manually add durable
 * directives/exceptions/context, or expire/delete any entry in one click.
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

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403, 'You do not have permission to access this section.');

        $validated = $request->validate([
            'category' => ['required', 'string', Rule::in(array_keys(EaExecutiveMemory::CATEGORIES))],
            'subject' => ['nullable', 'string', 'max:120'],
            'content' => ['required', 'string', 'min:6', 'max:300'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $subject = trim((string) ($validated['subject'] ?? ''));
        $content = trim((string) preg_replace('/\s+/', ' ', (string) $validated['content']));

        $memory = EaExecutiveMemory::create([
            'category' => $validated['category'],
            'subject' => $subject !== '' ? $subject : null,
            'content' => $content,
            'source' => EaExecutiveMemory::SOURCE_MANUAL,
            'expires_at' => ! empty($validated['expires_at'])
                ? \Illuminate\Support\Carbon::parse($validated['expires_at'], 'Asia/Qatar')->endOfDay()
                : null,
            'is_active' => true,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'memory' => [
                    'id' => (int) $memory->id,
                    'category' => $memory->category,
                    'category_label' => $memory->categoryLabel(),
                    'subject' => $memory->subject,
                    'content' => $memory->content,
                    'source' => $memory->source,
                    'source_label' => $memory->sourceLabel(),
                    'expires_label' => $memory->expiresLabelAst(),
                ],
            ], 201);
        }

        return back()->with('success', 'Executive memory saved — Laleen EA will apply it across future calls and chats.');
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
