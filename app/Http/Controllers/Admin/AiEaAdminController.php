<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiEaLog;
use App\Models\AiEaNudge;
use App\Models\AiEaStaffMapping;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\AiEaBriefingService;
use App\Services\GeminiEaService;
use App\Services\TelegramBotService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class AiEaAdminController extends Controller
{
    public function __construct(
        private readonly TelegramBotService $telegram,
        private readonly GeminiEaService $gemini,
        private readonly AiEaBriefingService $briefingService
    ) {
    }

    public function index(Request $request)
    {
        $config = TelegramConfig::current();
        $refresh = $request->boolean('refresh');

        $botInfo = null;
        $botError = null;
        $webhookInfo = null;
        $webhookError = null;

        if ($this->telegram->isConfigured()) {
            $mePayload = ($refresh || app()->runningUnitTests())
                ? $this->telegram->getMe()
                : Cache::remember('ai_ea_telegram_get_me', now()->addMinutes(5), fn () => $this->telegram->getMe());

            if (! empty($mePayload['ok'])) {
                $botInfo = $mePayload['bot'] ?? null;
            } else {
                $botError = $mePayload['error'] ?? 'Could not reach Telegram getMe().';
            }

            $whPayload = ($refresh || app()->runningUnitTests())
                ? $this->telegram->getWebhookInfo()
                : Cache::remember('ai_ea_telegram_webhook_info', now()->addMinutes(5), fn () => $this->telegram->getWebhookInfo());

            if (! empty($whPayload['ok'])) {
                $webhookInfo = $whPayload['raw']['result'] ?? null;
            } else {
                $webhookError = $whPayload['error'] ?? null;
            }
        }

        $mappings = AiEaStaffMapping::with('user:id,name,email,role')
            ->orderByRaw("CASE role WHEN 'owner' THEN 1 WHEN 'social_editor' THEN 2 WHEN 'sales_coordinator' THEN 3 WHEN 'chat_agent' THEN 4 WHEN 'b2b_partner' THEN 5 ELSE 6 END")
            ->orderBy('name')
            ->get();

        $crmUsers = User::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role']);

        $logs = AiEaLog::query()
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $openNudgesCount = AiEaNudge::whereIn('status', AiEaNudge::OPEN_STATUSES)->count();
        $escalatedNudgesCount = AiEaNudge::where('status', AiEaNudge::STATUS_ESCALATED)->count();

        $defaultWebhookUrl = rtrim((string) config('app.url', ''), '/') . '/api/telegram/webhook';

        return view('admin.ai-ea.index', [
            'config' => $config,
            'topicIds' => $config->resolvedTopicIds(),
            'topicLabels' => TelegramConfig::TOPIC_KEYS,
            'geminiConfigured' => $this->gemini->isConfigured(),
            'geminiBriefModel' => $this->gemini->briefModel(),
            'geminiFastModel' => $this->gemini->fastModel(),
            'telegramConfigured' => $this->telegram->isConfigured(),
            'botInfo' => $botInfo,
            'botError' => $botError,
            'webhookInfo' => $webhookInfo,
            'webhookError' => $webhookError,
            'defaultWebhookUrl' => $defaultWebhookUrl,
            'mappings' => $mappings,
            'roleOptions' => AiEaStaffMapping::ROLES,
            'crmUsers' => $crmUsers,
            'logs' => $logs,
            'openNudgesCount' => $openNudgesCount,
            'escalatedNudgesCount' => $escalatedNudgesCount,
        ]);
    }

    public function updateConfig(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'owner_chat_id' => ['nullable', 'integer'],
            'hq_group_id' => ['nullable', 'integer'],
            'bot_enabled' => ['nullable', 'boolean'],
            'topic_ids' => ['nullable', 'array'],
            'topic_ids.*' => ['nullable', 'integer'],
        ]);

        $config = TelegramConfig::current();
        $config->owner_chat_id = array_key_exists('owner_chat_id', $validated) && $validated['owner_chat_id'] !== null
            ? (int) $validated['owner_chat_id']
            : null;
        $config->hq_group_id = array_key_exists('hq_group_id', $validated) && $validated['hq_group_id'] !== null
            ? (int) $validated['hq_group_id']
            : null;
        $config->bot_enabled = $request->boolean('bot_enabled', false);

        $topicMap = TelegramConfig::emptyTopicMap();
        foreach (array_keys(TelegramConfig::TOPIC_KEYS) as $key) {
            $raw = $validated['topic_ids'][$key] ?? null;
            $topicMap[$key] = ($raw !== null && $raw !== '') ? (int) $raw : null;
        }
        $config->topic_ids = $topicMap;
        $config->save();

        return redirect()->route('admin.ai-ea.index')
            ->with('success', 'AI Chief of Staff Telegram bindings saved.');
    }

    public function storeStaffMapping(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'name' => ['required', 'string', 'max:120'],
            'role' => ['required', Rule::in(array_keys(AiEaStaffMapping::ROLES))],
            'telegram_user_id' => ['nullable', 'integer'],
            'telegram_username' => ['nullable', 'string', 'max:80'],
            'active' => ['nullable', 'boolean'],
        ]);

        AiEaStaffMapping::create([
            'user_id' => $validated['user_id'] ?? null,
            'name' => trim($validated['name']),
            'role' => $validated['role'],
            'telegram_user_id' => isset($validated['telegram_user_id']) && $validated['telegram_user_id'] !== ''
                ? (int) $validated['telegram_user_id']
                : null,
            'telegram_username' => filled($validated['telegram_username'] ?? null)
                ? ltrim(trim((string) $validated['telegram_username']), '@')
                : null,
            'active' => $request->has('active') ? $request->boolean('active') : true,
        ]);

        return redirect()->route('admin.ai-ea.index')
            ->with('success', 'Staff Telegram mapping added.');
    }

    public function updateStaffMapping(Request $request, AiEaStaffMapping $mapping): RedirectResponse
    {
        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'name' => ['required', 'string', 'max:120'],
            'role' => ['required', Rule::in(array_keys(AiEaStaffMapping::ROLES))],
            'telegram_user_id' => ['nullable', 'integer'],
            'telegram_username' => ['nullable', 'string', 'max:80'],
            'active' => ['nullable', 'boolean'],
        ]);

        $mapping->update([
            'user_id' => $validated['user_id'] ?? null,
            'name' => trim($validated['name']),
            'role' => $validated['role'],
            'telegram_user_id' => isset($validated['telegram_user_id']) && $validated['telegram_user_id'] !== ''
                ? (int) $validated['telegram_user_id']
                : null,
            'telegram_username' => filled($validated['telegram_username'] ?? null)
                ? ltrim(trim((string) $validated['telegram_username']), '@')
                : null,
            'active' => $request->boolean('active', false),
        ]);

        return redirect()->route('admin.ai-ea.index')
            ->with('success', "Updated Telegram mapping for {$mapping->name}.");
    }

    public function destroyStaffMapping(AiEaStaffMapping $mapping): RedirectResponse
    {
        $name = $mapping->name;
        $mapping->delete();

        return redirect()->route('admin.ai-ea.index')
            ->with('success', "Removed Telegram mapping for {$name}.");
    }

    public function seedDefaultRoster(): RedirectResponse
    {
        $defaults = [
            ['name' => 'Afnan', 'role' => 'social_editor'],
            ['name' => 'Laden', 'role' => 'sales_coordinator'],
            ['name' => 'Zoya', 'role' => 'chat_agent'],
            ['name' => 'Areeba', 'role' => 'chat_agent'],
            ['name' => 'B2B Partner', 'role' => 'b2b_partner'],
        ];

        $added = 0;
        foreach ($defaults as $row) {
            $exists = AiEaStaffMapping::whereRaw('LOWER(name) = ?', [strtolower($row['name'])])->exists();
            if ($exists) {
                continue;
            }

            $matchedUser = User::whereRaw('LOWER(name) LIKE ?', ['%' . strtolower($row['name']) . '%'])->first();
            AiEaStaffMapping::create([
                'user_id' => $matchedUser?->id,
                'name' => $row['name'],
                'role' => $row['role'],
                'active' => true,
            ]);
            $added++;
        }

        return redirect()->route('admin.ai-ea.index')
            ->with('success', $added > 0 ? "Added {$added} remote team entries (Afnan mapped as Social Media Editor). Fill in Telegram User IDs via /whoami." : 'Default remote team roster is already mapped.');
    }

    public function sendTestBrief(Request $request): RedirectResponse
    {
        $config = TelegramConfig::current();
        if (! $config->owner_chat_id) {
            return redirect()->route('admin.ai-ea.index')
                ->with('error', 'Owner Chat ID is not bound yet. Send /start to @Laleen_bot in a private chat or enter Owner Chat ID below.');
        }

        $type = strtolower((string) $request->input('brief_type', 'morning')) === 'evening' ? 'evening' : 'morning';
        $res = $type === 'evening'
            ? $this->briefingService->runEveningBrief(dryRun: false)
            : $this->briefingService->runMorningBrief(dryRun: false, ownerOnly: true);

        if (! $res['owner_sent']) {
            return redirect()->route('admin.ai-ea.index')
                ->with('error', 'Brief generated (' . $res['model_used'] . ') but Telegram delivery failed: ' . ($res['owner_error'] ?: 'Unknown error'));
        }

        return redirect()->route('admin.ai-ea.index')
            ->with('success', ucfirst($type) . " Test Brief sent to Owner DM via {$res['model_used']} ({$res['tokens_in']} in / {$res['tokens_out']} out tokens).");
    }

    public function registerWebhook(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'webhook_url' => ['required', 'url', 'max:500'],
        ]);

        $res = $this->telegram->setWebhook($validated['webhook_url']);
        Cache::forget('ai_ea_telegram_webhook_info');

        if (! $res['ok']) {
            return redirect()->route('admin.ai-ea.index')
                ->with('error', 'Webhook registration failed: ' . ($res['error'] ?: 'Unknown error'));
        }

        return redirect()->route('admin.ai-ea.index')
            ->with('success', 'Telegram webhook registered cleanly.');
    }
}
