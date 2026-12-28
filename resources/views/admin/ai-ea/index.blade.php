@extends('layouts.app')

@section('title', 'AI Chief of Staff — @Laleen_bot')

@section('content')
    <div class="ea-shell">
        {{-- HEADER ROW --}}
        <header class="ea-header no-print">
            <div>
                <h1 class="ea-title">AI Chief of Staff</h1>
                <p class="ea-subtitle">
                    Remote Operations Lead (@Laleen_bot) &middot; Doha Time (Asia/Qatar) &middot; Briefs at 09:00 &amp; 21:30, Nudges at 14:00 &amp; 18:00
                </p>
            </div>
            <div class="ea-header-actions">
                <a href="{{ route('admin.ai-ea.index', ['refresh' => 1]) }}" class="ea-btn-ghost">
                    <i class="bx bx-refresh"></i> Refresh Status
                </a>
                <form action="{{ route('admin.ai-ea.test-brief') }}" method="POST" class="m-0 d-inline-flex gap-2">
                    @csrf
                    <input type="hidden" name="brief_type" value="morning">
                    <button type="submit" class="ea-btn-primary" {{ $config->owner_chat_id ? '' : 'disabled' }}
                            title="{{ $config->owner_chat_id ? 'Send live Morning Executive Brief to Owner DM' : 'Bind Owner Chat ID first' }}">
                        <i class="bx bx-paper-plane"></i> Send Test Brief to Owner DM
                    </button>
                </form>
            </div>
        </header>

        {{-- ZONE 1: CONNECTION STATUS STRIP (SINGLE-LEVEL SURFACE, ZERO NESTED BOXES) --}}
        <section class="ea-surface mb-4" aria-label="Connection Status">
            <div class="ea-status-grid">
                <div class="ea-stat-cell">
                    <span class="ea-stat-label">Gemini API</span>
                    <div class="ea-stat-value">
                        @if ($geminiConfigured)
                            <span class="ea-dot is-emerald"></span>
                            <span>Connected</span>
                        @else
                            <span class="ea-dot is-rose"></span>
                            <span>Key Missing</span>
                        @endif
                    </div>
                    <span class="ea-stat-meta">{{ $geminiBriefModel }} &middot; {{ $geminiFastModel }}</span>
                </div>

                <div class="ea-stat-cell">
                    <span class="ea-stat-label">Telegram Bot</span>
                    <div class="ea-stat-value">
                        @if ($botInfo)
                            <span class="ea-dot is-emerald"></span>
                            <span>{{ '@' . ($botInfo['username'] ?? 'Laleen_bot') }}</span>
                        @elseif ($telegramConfigured)
                            <span class="ea-dot is-amber"></span>
                            <span>Token Set</span>
                        @else
                            <span class="ea-dot is-rose"></span>
                            <span>Token Missing</span>
                        @endif
                    </div>
                    <span class="ea-stat-meta">
                        @if ($botInfo)
                            Bot ID {{ $botInfo['id'] ?? '' }}
                        @elseif ($botError)
                            {{ \Illuminate\Support\Str::limit($botError, 46) }}
                        @else
                            Set TELEGRAM_BOT_TOKEN in server env
                        @endif
                    </span>
                </div>

                <div class="ea-stat-cell">
                    <span class="ea-stat-label">Webhook</span>
                    <div class="ea-stat-value">
                        @if (! empty($webhookInfo['url']))
                            <span class="ea-dot is-emerald"></span>
                            <span>Active</span>
                        @else
                            <span class="ea-dot is-amber"></span>
                            <span>Not Registered</span>
                        @endif
                    </div>
                    <span class="ea-stat-meta">
                        @if (! empty($webhookInfo['url']))
                            {{ (int) ($webhookInfo['pending_update_count'] ?? 0) }} pending updates
                        @else
                            Run <code>ea:set-webhook</code> or register below
                        @endif
                    </span>
                </div>

                <div class="ea-stat-cell">
                    <span class="ea-stat-label">Accountability Queue</span>
                    <div class="ea-stat-value ea-num">
                        <span class="ea-dot {{ $escalatedNudgesCount > 0 ? 'is-rose' : ($config->bot_enabled ? 'is-emerald' : 'is-amber') }}"></span>
                        <span>{{ $openNudgesCount }} Open &middot; {{ $escalatedNudgesCount }} Escalated</span>
                    </div>
                    <span class="ea-stat-meta">Bot {{ $config->bot_enabled ? 'Enabled' : 'Paused' }}</span>
                </div>
            </div>
        </section>

        {{-- ZONE 2: TELEGRAM BINDINGS & 5 HQ TOPIC IDS --}}
        <section class="ea-surface mb-4" aria-label="Telegram Bindings">
            <div class="ea-card-head">
                <div>
                    <h2 class="ea-card-title">Owner DM, HQ Group &amp; Topic Bindings</h2>
                    <p class="ea-card-sub">
                        Auto-captured via <code>/start</code> (Owner DM) and <code>/bind_topic &lt;key&gt;</code> inside Laleen Ops HQ topics, or edit manually below.
                    </p>
                </div>
                <form action="{{ route('admin.ai-ea.set-webhook') }}" method="POST" class="d-flex align-items-center gap-2 flex-wrap no-print">
                    @csrf
                    <input type="url" name="webhook_url" class="form-control form-control-sm ea-input" style="min-width: 260px;"
                           value="{{ old('webhook_url', $webhookInfo['url'] ?? $defaultWebhookUrl) }}" required>
                    <button type="submit" class="ea-btn-ghost ea-btn-sm">Register Webhook</button>
                </form>
            </div>

            <form action="{{ route('admin.ai-ea.config.update') }}" method="POST" class="ea-card-body">
                @csrf
                @method('PUT')

                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="ea-label" for="eaOwnerChatId">Owner Chat ID (Afnan DM)</label>
                        <input type="number" id="eaOwnerChatId" name="owner_chat_id" class="form-control ea-input ea-num"
                               value="{{ old('owner_chat_id', $config->owner_chat_id) }}" placeholder="Captured on /start">
                    </div>
                    <div class="col-md-4">
                        <label class="ea-label" for="eaHqGroupId">HQ Group ID (Laleen Ops HQ)</label>
                        <input type="number" id="eaHqGroupId" name="hq_group_id" class="form-control ea-input ea-num"
                               value="{{ old('hq_group_id', $config->hq_group_id) }}" placeholder="e.g. -100...">
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <label class="form-check form-switch d-inline-flex align-items-center gap-2 mb-2" style="cursor:pointer;">
                            <input type="hidden" name="bot_enabled" value="0">
                            <input type="checkbox" class="form-check-input m-0" name="bot_enabled" value="1" {{ $config->bot_enabled ? 'checked' : '' }}>
                            <span class="small fw-semibold" style="color: #f8efe6;">Enable @Laleen_bot automation &amp; webhook</span>
                        </label>
                    </div>
                </div>

                <div class="ea-hairline my-3"></div>
                <div class="ea-section-eyebrow mb-2">5 HQ Topic Thread IDs</div>

                <div class="row g-3">
                    @foreach ($topicLabels as $tKey => $tLabel)
                        <div class="col-6 col-md">
                            <label class="ea-label" for="topic_{{ $tKey }}">{{ $tLabel }}</label>
                            <input type="number" id="topic_{{ $tKey }}" name="topic_ids[{{ $tKey }}]"
                                   class="form-control ea-input ea-num"
                                   value="{{ old("topic_ids.{$tKey}", $topicIds[$tKey] ?? '') }}"
                                   placeholder="{{ $tKey }}">
                        </div>
                    @endforeach
                </div>

                <div class="d-flex justify-content-end mt-3 pt-2 no-print">
                    <button type="submit" class="ea-btn-primary">Save Bindings</button>
                </div>
            </form>
        </section>

        {{-- ZONE 3: STAFF TELEGRAM MAPPINGS --}}
        <section class="ea-surface mb-4" aria-label="Staff Telegram Mappings">
            <div class="ea-card-head">
                <div>
                    <h2 class="ea-card-title">Staff Telegram Mappings</h2>
                    <p class="ea-card-sub">
                        Map remote team members (Laden, Zoya, Areeba, B2B Partner, and Afnan as Social Media Editor) to their Telegram User IDs (have each member send <code>/whoami</code> to the bot).
                    </p>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap no-print">
                    <form action="{{ route('admin.ai-ea.mappings.seed-defaults') }}" method="POST" class="m-0">
                        @csrf
                        <button type="submit" class="ea-btn-ghost ea-btn-sm">
                            <i class="bx bx-group"></i> Load Default Roster
                        </button>
                    </form>
                </div>
            </div>

            <div class="ea-table-scroll">
                <table class="table ea-table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Name &amp; CRM Link</th>
                            <th>Role</th>
                            <th>Telegram User ID</th>
                            <th>@Username</th>
                            <th>Status</th>
                            <th class="text-end no-print">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($mappings as $m)
                            @php $fId = 'editMapForm' . $m->id; @endphp
                            <tr>
                                <td style="min-width: 220px;">
                                    <input type="text" name="name" form="{{ $fId }}" value="{{ $m->name }}" class="form-control form-control-sm ea-input mb-1" required>
                                    <select name="user_id" form="{{ $fId }}" class="ea-input ea-select">
                                        <option value="">Unlinked CRM Account</option>
                                        @foreach ($crmUsers as $u)
                                            <option value="{{ $u->id }}" {{ (int) $m->user_id === (int) $u->id ? 'selected' : '' }}>
                                                {{ $u->name }} ({{ $u->roleBadgeLabel() }})
                                            </option>
                                        @endforeach
                                    </select>
                                </td>
                                <td style="min-width: 185px;">
                                    <select name="role" form="{{ $fId }}" class="ea-input ea-select" required>
                                        @foreach ($roleOptions as $rKey => $rLabel)
                                            <option value="{{ $rKey }}" {{ $m->role === $rKey ? 'selected' : '' }}>{{ $rLabel }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td style="min-width: 145px;">
                                    <input type="number" name="telegram_user_id" form="{{ $fId }}" value="{{ $m->telegram_user_id }}"
                                           class="form-control form-control-sm ea-input ea-num" placeholder="e.g. 123456789">
                                </td>
                                <td style="min-width: 126px;">
                                    <input type="text" name="telegram_username" form="{{ $fId }}" value="{{ $m->telegram_username }}"
                                           class="form-control form-control-sm ea-input" placeholder="username">
                                </td>
                                <td>
                                    <label class="form-check form-switch m-0 d-inline-flex align-items-center gap-2">
                                        <input type="hidden" name="active" form="{{ $fId }}" value="0">
                                        <input type="checkbox" name="active" form="{{ $fId }}" value="1" class="form-check-input m-0" {{ $m->active ? 'checked' : '' }}>
                                        <span class="small" style="color: {{ $m->active ? '#6ee7b7' : '#9b857e' }};">
                                            {{ $m->active ? 'Active' : 'Off' }}
                                        </span>
                                    </label>
                                </td>
                                <td class="text-end no-print">
                                    <div class="d-inline-flex align-items-center gap-1">
                                        <form action="{{ route('admin.ai-ea.mappings.update', $m) }}" method="POST" id="{{ $fId }}" class="m-0">
                                            @csrf
                                            @method('PUT')
                                            <button type="submit" class="ea-btn-ghost ea-btn-sm">Save</button>
                                        </form>
                                        <form action="{{ route('admin.ai-ea.mappings.destroy', $m) }}" method="POST" class="m-0"
                                              onsubmit="return confirm('Remove this Telegram mapping?');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="ea-icon-danger" title="Remove" aria-label="Remove">
                                                <i class="bx bx-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-4" style="color: #9b857e;">
                                    No staff mapped yet. Click <strong>Load Default Roster</strong> or add a team member below.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Add New Staff Mapping Row --}}
            <form action="{{ route('admin.ai-ea.mappings.store') }}" method="POST" class="ea-card-body ea-add-bar no-print">
                @csrf
                <div class="ea-section-eyebrow mb-2">Add Staff Mapping</div>
                <div class="row g-2 align-items-end">
                    <div class="col-md-2">
                        <label class="ea-label" for="newMapName">Name *</label>
                        <input type="text" id="newMapName" name="name" class="form-control form-control-sm ea-input" placeholder="e.g. Zoya" required>
                    </div>
                    <div class="col-md-2">
                        <label class="ea-label" for="newMapRole">Role *</label>
                        <select id="newMapRole" name="role" class="ea-input ea-select" required>
                            @foreach ($roleOptions as $rKey => $rLabel)
                                <option value="{{ $rKey }}">{{ $rLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="ea-label" for="newMapUser">CRM Account (Optional)</label>
                        <select id="newMapUser" name="user_id" class="ea-input ea-select">
                            <option value="">Optional</option>
                            @foreach ($crmUsers as $u)
                                <option value="{{ $u->id }}">{{ $u->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="ea-label" for="newMapTgId">Telegram User ID</label>
                        <input type="number" id="newMapTgId" name="telegram_user_id" class="form-control form-control-sm ea-input ea-num" placeholder="Numeric ID">
                    </div>
                    <div class="col-md-2">
                        <label class="ea-label" for="newMapTgUser">@Username</label>
                        <input type="text" id="newMapTgUser" name="telegram_username" class="form-control form-control-sm ea-input" placeholder="without @">
                    </div>
                    <div class="col-md-1 d-grid">
                        <button type="submit" class="ea-btn-primary ea-btn-sm justify-content-center">Add</button>
                    </div>
                </div>
            </form>
        </section>

        {{-- ZONE 4: RECENT AI EA LOGS & TOKEN USAGE --}}
        <section class="ea-surface" aria-label="Recent AI EA Logs">
            <div class="ea-card-head">
                <div>
                    <h2 class="ea-card-title">Recent AI Chief of Staff Logs</h2>
                    <p class="ea-card-sub">Latest 30 Gemini &amp; Telegram interactions with exact hybrid model routing and token telemetry.</p>
                </div>
                <span class="ea-pill ea-num">
                    {{ number_format((int) $logs->sum('tokens_in')) }} in &middot; {{ number_format((int) $logs->sum('tokens_out')) }} out tokens
                </span>
            </div>

            <div class="ea-table-scroll">
                <table class="table ea-table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Time (AST)</th>
                            <th>Channel</th>
                            <th>Model</th>
                            <th class="text-end">Tokens (In / Out)</th>
                            <th>Summary</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($logs as $log)
                            <tr>
                                <td class="ea-num text-nowrap" style="color: #b8a29a; font-size: 0.78rem;">
                                    {{ $log->created_at?->copy()->timezone('Asia/Qatar')->format('d M, g:i A') }}
                                </td>
                                <td class="text-nowrap">
                                    <span class="ea-pill {{ $log->direction === 'in' ? 'is-champagne' : 'is-rose' }}">
                                        {{ strtoupper($log->direction) }} &middot; {{ strtoupper($log->channel) }}
                                    </span>
                                </td>
                                <td class="text-nowrap" style="font-size: 0.78rem; color: #f3d9a4;">
                                    {{ $log->model_used ?: '—' }}
                                </td>
                                <td class="text-end ea-num text-nowrap" style="font-size: 0.78rem; color: #e5d5ce;">
                                    {{ number_format((int) $log->tokens_in) }} / {{ number_format((int) $log->tokens_out) }}
                                </td>
                                <td style="font-size: 0.8rem;">
                                    @if ($log->prompt_summary)
                                        <div style="color: #f8efe6;">{{ \Illuminate\Support\Str::limit($log->prompt_summary, 110) }}</div>
                                    @endif
                                    @if ($log->response_summary)
                                        <div style="color: #9b857e; font-size: 0.75rem;">{{ \Illuminate\Support\Str::limit($log->response_summary, 130) }}</div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-center py-4" style="color: #9b857e;">
                                    No logs recorded yet. Click <strong>Send Test Brief to Owner DM</strong> or run <code>php artisan ea:test-brief --dry-run</code>.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <style>
        .ea-shell {
            max-width: 1120px;
            margin: 0 auto;
            padding: 4px 2px 56px;
            color: #f8efe6;
        }
        .ea-num { font-variant-numeric: tabular-nums; }
        .ea-header {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 14px;
            margin-bottom: 18px;
        }
        .ea-title {
            font-size: 1.55rem;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: #f8efe6;
            margin: 0 0 4px;
        }
        .ea-subtitle {
            font-size: 0.84rem;
            color: #b8a29a;
            margin: 0;
        }
        .ea-header-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }
        .ea-btn-primary {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: linear-gradient(135deg, #e5b8a8 0%, #d98f83 100%);
            color: #191013;
            border: none;
            border-radius: 999px;
            padding: 8px 16px;
            font-size: 0.81rem;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
        }
        .ea-btn-primary:disabled { opacity: 0.45; cursor: not-allowed; }
        .ea-btn-ghost {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(255, 255, 255, 0.03);
            color: #e5d5ce;
            border: 1px solid rgba(229, 184, 168, 0.24);
            border-radius: 999px;
            padding: 7px 14px;
            font-size: 0.8rem;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
        }
        .ea-btn-ghost:hover { border-color: rgba(229, 184, 168, 0.45); color: #f8efe6; }
        .ea-btn-sm { padding: 5px 12px; font-size: 0.75rem; }

        .ea-alert {
            padding: 10px 14px;
            border-radius: 12px;
            font-size: 0.83rem;
            font-weight: 600;
        }
        .ea-alert.is-success {
            background: rgba(110, 231, 183, 0.11);
            border: 1px solid rgba(110, 231, 183, 0.34);
            color: #6ee7b7;
        }
        .ea-alert.is-error {
            background: rgba(253, 164, 175, 0.11);
            border: 1px solid rgba(253, 164, 175, 0.36);
            color: #fda4af;
        }

        .ea-surface {
            background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
            border: 1px solid rgba(229, 184, 168, 0.14);
            border-radius: 16px;
            overflow: hidden;
        }
        .ea-status-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
        }
        .ea-stat-cell {
            padding: 16px 20px;
            border-right: 1px solid rgba(255, 255, 255, 0.06);
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .ea-stat-cell:last-child { border-right: none; }
        .ea-stat-label {
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.07em;
            color: #9b857e;
        }
        .ea-stat-value {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            font-size: 0.94rem;
            font-weight: 700;
            color: #f8efe6;
        }
        .ea-stat-meta { font-size: 0.74rem; color: #b8a29a; }
        .ea-dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; }
        .ea-dot.is-emerald { background: #6ee7b7; }
        .ea-dot.is-amber { background: #fbbf24; }
        .ea-dot.is-rose { background: #fda4af; }

        .ea-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            padding: 16px 20px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        }
        .ea-card-title { font-size: 0.98rem; font-weight: 700; color: #f8efe6; margin: 0 0 2px; }
        .ea-card-sub { font-size: 0.78rem; color: #b8a29a; margin: 0; }
        .ea-card-body { padding: 18px 20px; }
        .ea-add-bar {
            border-top: 1px solid rgba(255, 255, 255, 0.06);
            background: rgba(14, 9, 12, 0.28);
        }
        .ea-hairline { border-top: 1px solid rgba(255, 255, 255, 0.06); }
        .ea-section-eyebrow {
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.07em;
            text-transform: uppercase;
            color: #d4a373;
        }
        .ea-label {
            display: block;
            font-size: 0.74rem;
            font-weight: 600;
            color: #c7b4ad;
            margin-bottom: 5px;
        }
        .ea-input {
            background-color: #130d0f !important;
            color: #f8efe6 !important;
            border: 1px solid rgba(229, 184, 168, 0.22) !important;
            border-radius: 10px !important;
            font-size: 0.82rem !important;
        }
        .ea-input.form-control-sm,
        select.ea-select {
            height: 32px !important;
            min-height: 32px !important;
            line-height: 1.25 !important;
            padding-top: 0.25rem !important;
            padding-bottom: 0.25rem !important;
        }
        select.ea-select {
            display: block;
            width: 100%;
            appearance: none !important;
            -webkit-appearance: none !important;
            -moz-appearance: none !important;
            white-space: nowrap !important;
            overflow: hidden !important;
            text-overflow: ellipsis !important;
            padding-left: 0.65rem !important;
            padding-right: 2.15rem !important;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 16 16' fill='none'%3E%3Cpath d='M4 6l4 4 4-4' stroke='%23e5b8a8' stroke-width='1.75' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") !important;
            background-repeat: no-repeat !important;
            background-position: right 0.65rem center !important;
            background-size: 12px 12px !important;
        }
        select.ea-select::picker-icon { display: none !important; }
        .ea-input option { background: #130d0f; color: #f8efe6; }
        .ea-table-scroll { overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .ea-table thead th {
            font-size: 0.69rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: #9b857e;
            padding: 10px 16px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
            background: rgba(16, 10, 13, 0.4);
        }
        .ea-table tbody td {
            padding: 11px 16px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            vertical-align: middle;
        }
        .ea-table tbody tr:last-child td { border-bottom: none; }
        .ea-pill {
            display: inline-flex;
            align-items: center;
            padding: 2px 9px;
            border-radius: 999px;
            font-size: 0.7rem;
            font-weight: 700;
            background: rgba(255, 255, 255, 0.06);
            color: #d8c2b9;
        }
        .ea-pill.is-rose { background: rgba(229, 184, 168, 0.14); color: #e5b8a8; }
        .ea-pill.is-champagne { background: rgba(212, 163, 115, 0.14); color: #f3d9a4; }
        .ea-icon-danger {
            background: none;
            border: none;
            color: #9b857e;
            padding: 4px 6px;
            cursor: pointer;
        }
        .ea-icon-danger:hover { color: #fda4af; }

        @media (max-width: 991.98px) {
            .ea-status-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .ea-stat-cell { border-bottom: 1px solid rgba(255, 255, 255, 0.06); }
        }
        @media (max-width: 575.98px) {
            .ea-status-grid { grid-template-columns: 1fr; }
            .ea-stat-cell { border-right: none; }
        }
        @media print {
            .no-print { display: none !important; }
            .ea-shell, .ea-surface { background: #ffffff !important; color: #111111 !important; border-color: #dddddd !important; }
            .ea-title, .ea-card-title, .ea-stat-value { color: #111111 !important; }
        }
    </style>
@endsection
