{{-- Phase 2B: Google Meet Live Participant (MeetStream.ai + Gemini Live Voice Pipeline) --}}
<div class="ea-meetings-wrap">

    @if (session('success'))
        <div class="ea-flash is-success mb-3">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="ea-flash is-error mb-3">{{ session('error') }}</div>
    @endif

    {{-- MEETSTREAM.AI STATUS STRIP --}}
    <section class="ea-p2-surface mb-4" aria-label="MeetStream.ai Integration Status">
        <div class="ea-p2-status-strip">
            <div class="ea-p2-stat-item">
                <span class="ea-p2-eyebrow">MeetStream.ai API</span>
                <div class="ea-p2-stat-val">
                    <span class="ea-voice-dot {{ $meetStreamConfigured ? 'is-live' : 'is-error' }}"></span>
                    <span>{{ $meetStreamConfigured ? 'Connected (API v1)' : 'MEETSTREAM_API_KEY Missing' }}</span>
                </div>
            </div>
            <div class="ea-p2-stat-item">
                <span class="ea-p2-eyebrow">Participant Name</span>
                <div class="ea-p2-stat-val">{{ $meetStreamBotName }}</div>
            </div>
            <div class="ea-p2-stat-item">
                <span class="ea-p2-eyebrow">Telegram Shortcut</span>
                <div class="ea-p2-stat-val"><code>/join_meet &lt;url&gt;</code></div>
            </div>
            <div class="ea-p2-stat-item">
                <span class="ea-p2-eyebrow">MeetStream Webhook</span>
                <div class="ea-p2-stat-val"><code class="small">{{ $meetStreamWebhookUrl }}</code></div>
            </div>
        </div>
    </section>

    {{-- JOIN GOOGLE MEET DISPATCH CARD --}}
    <section class="ea-p2-surface mb-4" aria-label="Join Google Meet">
        <div class="ea-p2-head">
            <div>
                <h2 class="ea-p2-title mb-0">Join Google Meet</h2>
                <p class="ea-p2-sub mt-1 mb-0">
                    Paste any <code>meet.google.com</code> link to dispatch <strong>{{ $meetStreamBotName }}</strong> via MeetStream.ai for diarized transcription and automated post-meeting executive briefs to Owner DM.
                </p>
            </div>
        </div>

        <form action="{{ route('ai-ea.meetings.store') }}" method="POST" class="ea-p2-form-body">
            @csrf
            <div class="row g-3">
                <div class="col-md-5">
                    <label class="ea-p2-label" for="eaMeetUrl">Google Meet URL *</label>
                    <input type="url"
                           id="eaMeetUrl"
                           name="meet_url"
                           class="form-control ea-p2-input"
                           value="{{ old('meet_url') }}"
                           placeholder="https://meet.google.com/abc-defg-hij"
                           required>
                </div>
                <div class="col-md-4">
                    <label class="ea-p2-label" for="eaMeetTitle">Meeting Title *</label>
                    <input type="text"
                           id="eaMeetTitle"
                           name="title"
                           class="form-control ea-p2-input"
                           value="{{ old('title') }}"
                           placeholder="e.g. Weekly Branch Sync"
                           required>
                </div>
                <div class="col-md-3">
                    <label class="ea-p2-label" for="eaMeetTopic">Also Post Brief To (Optional)</label>
                    <select id="eaMeetTopic" name="target_topic_key" class="form-select ea-p2-input ea-p2-select">
                        <option value="">Owner DM Only</option>
                        @foreach ($topicLabels as $tKey => $tLabel)
                            <option value="{{ $tKey }}" {{ old('target_topic_key') === $tKey ? 'selected' : '' }}>
                                {{ $tLabel }}
                            </option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mt-3 pt-2">
                <div class="d-flex align-items-center gap-4 flex-wrap">
                    <label class="form-check form-switch d-inline-flex align-items-center gap-2 m-0" style="cursor:pointer;">
                        <input type="hidden" name="auto_create_ops_tasks" value="0">
                        <input type="checkbox" class="form-check-input m-0" name="auto_create_ops_tasks" value="1" {{ old('auto_create_ops_tasks') ? 'checked' : '' }}>
                        <span class="small" style="color: #e5d5ce;">Auto-open EA Inbox threads on end</span>
                    </label>
                    <label class="form-check form-switch d-inline-flex align-items-center gap-2 m-0" style="cursor:pointer;">
                        <input type="hidden" name="voice_enabled" value="0">
                        <input type="checkbox" class="form-check-input m-0" name="voice_enabled" value="1" {{ old('voice_enabled', '1') ? 'checked' : '' }}>
                        <span class="small" style="color: #e5d5ce;">
                            Enable MeetStream MIA Voice Agent (Sulafat)
                            @if (empty($meetStreamVoiceAgentConfigured))
                                <span style="color: #9e8a84;">(set <code>MEETSTREAM_AGENT_CONFIG_ID</code>)</span>
                            @endif
                        </span>
                    </label>
                </div>

                <button type="submit" class="ea-p2-btn-primary">
                    <i class="bx bx-video-plus"></i>
                    <span>Send Laleen EA to Meeting</span>
                </button>
            </div>
        </form>
    </section>

    {{-- MEETINGS & AUTOMATED EXECUTIVE BRIEFS --}}
    <section class="ea-p2-surface" aria-label="Google Meet Sessions">
        <div class="ea-p2-head">
            <div>
                <h2 class="ea-p2-title mb-0">Meeting History &amp; Automated Briefs</h2>
                <p class="ea-p2-sub mt-1 mb-0">Live MeetStream.ai status updates, diarized transcripts, and Gemini executive summaries.</p>
            </div>
            <span class="ea-p2-chip ea-num">{{ $meetings->count() }} Meetings</span>
        </div>

        @forelse ($meetings as $m)
            @php
                $mActions = is_array($m->action_items_json) ? $m->action_items_json : [];
                $mTranscript = is_array($m->transcript_json) ? $m->transcript_json : [];
            @endphp
            <div class="ea-p2-list-row">
                <div class="d-flex align-items-start justify-content-between gap-3 flex-wrap">
                    <div style="min-width: 0; flex: 1;">
                        <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                            <span class="ea-p2-row-title">{{ $m->title }}</span>
                            <span class="ea-p2-status is-{{ $m->status }}">{{ $m->statusLabel() }}</span>
                            @if ($m->recall_bot_id)
                                <code class="ea-p2-bot-code" title="MeetStream Bot ID">{{ \Illuminate\Support\Str::limit($m->recall_bot_id, 18) }}</code>
                            @endif
                            @if ($m->transcript_id)
                                <code class="ea-p2-bot-code" title="Transcript ID">tx:{{ \Illuminate\Support\Str::limit($m->transcript_id, 14) }}</code>
                            @endif
                            @if ($m->target_topic_key)
                                <span class="ea-badge-soft">+ {{ $topicLabels[$m->target_topic_key] ?? $m->target_topic_key }}</span>
                            @endif
                            @if ($m->summary_sent_to_owner_at)
                                <span class="ea-p2-sent-pill">Brief Sent to Owner DM</span>
                            @endif
                        </div>

                        <div class="ea-p2-meta mb-2">
                            <a href="{{ $m->meet_url }}" target="_blank" rel="noopener noreferrer" style="color: #e5b8a8; text-decoration: none;">
                                {{ $m->meet_url }}
                            </a>
                            &middot; {{ optional($m->started_at ?? $m->created_at)->timezone('Asia/Qatar')->format('d M Y, g:i A') }} AST
                        </div>

                        @if ($m->error_message)
                            <div class="ea-voice-error mb-2">{{ $m->error_message }}</div>
                        @endif

                        @if ($m->summary)
                            <p class="ea-p2-summary-copy mb-2">{{ $m->summary }}</p>
                        @endif

                        @if (! empty($mActions))
                            <ul class="ea-p2-action-list mb-2">
                                @foreach ($mActions as $act)
                                    <li>
                                        <strong>{{ $act['title'] ?? 'Action Item' }}</strong>
                                        — {{ $act['owner'] ?? 'Ops Team' }}
                                        <span class="ea-badge-soft">{{ $act['scope'] ?? 'CRM & General' }}</span>
                                        @if (! empty($act['ea_thread_id']))
                                            <span class="ea-badge-ops">EA #{{ (int) $act['ea_thread_id'] }}</span>
                                        @elseif (! empty($act['ops_task_id']))
                                            <span class="ea-badge-ops">EA #{{ (int) $act['ops_task_id'] }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        @if (! empty($mTranscript))
                            <details class="ea-p2-details">
                                <summary>Meeting Transcript ({{ count($mTranscript) }} turns)</summary>
                                <div class="ea-p2-transcript-dump">
                                    @foreach ($mTranscript as $turn)
                                        <div class="ea-p2-dump-line">
                                            <strong>{{ $turn['speaker'] ?? 'Participant' }}:</strong>
                                            {{ $turn['text'] ?? '' }}
                                        </div>
                                    @endforeach
                                </div>
                            </details>
                        @endif
                    </div>

                    <div class="d-flex align-items-center gap-2 flex-wrap flex-shrink-0">
                        @if (in_array($m->status, ['joining', 'in_call'], true) && $m->recall_bot_id)
                            <form action="{{ route('ai-ea.meetings.leave', $m) }}" method="POST" class="m-0">
                                @csrf
                                <button type="submit" class="ea-p2-btn-danger ea-p2-btn-sm">
                                    <i class="bx bx-log-out-circle"></i> Leave Call
                                </button>
                            </form>
                        @endif
                        @if (! empty($mActions))
                            <form action="{{ route('ai-ea.meetings.create-ops', $m) }}" method="POST" class="m-0">
                                @csrf
                                <button type="submit" class="ea-p2-btn-ghost ea-p2-btn-sm">
                                    <i class="bx bx-task"></i> Send to EA Inbox
                                </button>
                            </form>
                        @endif
                        @if ($m->summary)
                            <form action="{{ route('ai-ea.meetings.send-summary', $m) }}" method="POST" class="m-0">
                                @csrf
                                <button type="submit" class="ea-p2-btn-primary ea-p2-btn-sm">
                                    <i class="bx bx-paper-plane"></i> Send to Owner DM
                                </button>
                            </form>
                        @endif
                        <form action="{{ route('ai-ea.meetings.destroy', $m) }}" method="POST" class="m-0"
                              onsubmit="return confirm('Delete this meeting record?');">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="ea-p2-icon-danger" title="Remove" aria-label="Remove">
                                <i class="bx bx-trash"></i>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        @empty
            <div class="ea-p2-empty">
                No Google Meet sessions dispatched yet. Paste a <code>meet.google.com</code> URL above or run <code>/join_meet &lt;url&gt;</code> in your Owner Telegram DM.
            </div>
        @endforelse
    </section>
</div>
