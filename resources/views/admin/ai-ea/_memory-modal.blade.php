@php
    $memories = $activeExecutiveMemories ?? collect();
    $memoryCats = $executiveMemoryCategories ?? \App\Models\EaExecutiveMemory::CATEGORIES;
@endphp

<style>
    .em-trigger-btn {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 6px 14px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 600;
        color: #f4e6de;
        background: rgba(27, 22, 21, 0.92);
        border: 1px solid rgba(221, 162, 158, 0.28);
        cursor: pointer;
        transition: border-color 0.15s ease, background 0.15s ease;
    }
    .em-trigger-btn:hover {
        border-color: rgba(221, 162, 158, 0.62);
        background: rgba(221, 162, 158, 0.10);
        color: #ffffff;
    }
    .em-count-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 19px;
        height: 19px;
        padding: 0 6px;
        border-radius: 999px;
        font-size: 0.68rem;
        font-weight: 700;
        background: rgba(221, 162, 158, 0.18);
        color: #DDA29E;
    }
    .em-modal-content {
        background: #141111;
        border: 1px solid rgba(221, 162, 158, 0.22);
        border-radius: 16px;
        color: #f8efe6;
        box-shadow: 0 24px 64px rgba(0, 0, 0, 0.65);
    }
    .em-modal-header {
        padding: 18px 22px 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px;
    }
    .em-modal-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.18rem;
        font-weight: 700;
        color: #f8efe6;
        margin: 0 0 2px;
    }
    .em-modal-sub {
        font-size: 0.77rem;
        color: #a8948d;
        margin: 0;
    }
    .em-modal-body {
        padding: 18px 22px 22px;
    }
    .em-form-block {
        padding-bottom: 18px;
        margin-bottom: 18px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .em-field-label {
        display: block;
        font-size: 0.72rem;
        font-weight: 600;
        color: #c9b5ad;
        margin-bottom: 5px;
    }
    .em-input {
        width: 100%;
        background: #1b1615 !important;
        border: 1px solid rgba(221, 162, 158, 0.22) !important;
        color: #f8efe6 !important;
        border-radius: 10px !important;
        font-size: 0.82rem !important;
        padding: 8px 11px !important;
    }
    .em-input:focus {
        border-color: rgba(221, 162, 158, 0.58) !important;
        box-shadow: 0 0 0 2px rgba(221, 162, 158, 0.14) !important;
        outline: none !important;
    }
    .em-input::placeholder { color: #7e6c66 !important; }
    .em-list {
        display: flex;
        flex-direction: column;
        max-height: 360px;
        overflow-y: auto;
    }
    .em-row {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 14px;
        padding: 13px 4px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .em-row:last-child { border-bottom: none; }
    .em-cat-badge {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 0.67rem;
        font-weight: 700;
        letter-spacing: 0.03em;
        text-transform: uppercase;
    }
    .em-cat-badge.is-owner_directive { background: rgba(221, 162, 158, 0.18); color: #f2c3bf; }
    .em-cat-badge.is-team_context { background: rgba(56, 189, 248, 0.15); color: #bae6fd; }
    .em-cat-badge.is-temporary_exception { background: rgba(245, 158, 11, 0.16); color: #fde68a; }
    .em-cat-badge.is-strategic_decision { background: rgba(16, 185, 129, 0.16); color: #a7f3d0; }
    .em-subject-tag {
        font-size: 0.72rem;
        font-weight: 600;
        color: #DDA29E;
    }
    .em-content {
        font-size: 0.84rem;
        line-height: 1.5;
        color: #f4ebe6;
        margin: 5px 0 4px;
    }
    .em-meta {
        font-size: 0.71rem;
        color: #8f7b74;
    }
    .em-row-actions {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-shrink: 0;
    }
    .em-action-btn {
        border: 1px solid rgba(255, 255, 255, 0.10);
        background: transparent;
        color: #b8a29a;
        font-size: 0.71rem;
        font-weight: 600;
        padding: 4px 10px;
        border-radius: 999px;
        cursor: pointer;
        transition: all 0.14s ease;
    }
    .em-action-btn:hover {
        border-color: rgba(221, 162, 158, 0.44);
        color: #f8efe6;
    }
    .em-action-btn.is-danger:hover {
        border-color: rgba(244, 63, 94, 0.55);
        color: #fda4af;
        background: rgba(244, 63, 94, 0.10);
    }
</style>

<div class="modal fade" id="executiveMemoryModal" tabindex="-1" aria-labelledby="executiveMemoryModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content em-modal-content">
            <div class="em-modal-header">
                <div>
                    <h5 class="em-modal-title" id="executiveMemoryModalLabel">Executive Memory</h5>
                    <p class="em-modal-sub">
                        Active standing directives, team context, and temporary exceptions injected across Live Voice, Chat, and Google Meet.
                    </p>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="em-modal-body">
                {{-- Add Memory Form --}}
                <form action="{{ route('ai-ea.memories.store') }}" method="POST" class="em-form-block">
                    @csrf
                    <div class="row g-2 mb-2">
                        <div class="col-md-4">
                            <label class="em-field-label" for="emCategory">Category</label>
                            <select name="category" id="emCategory" class="form-select em-input" required>
                                @foreach ($memoryCats as $catKey => $catLabel)
                                    <option value="{{ $catKey }}">{{ $catLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="em-field-label" for="emSubject">Subject <span style="opacity:0.6;">(optional)</span></label>
                            <input type="text" name="subject" id="emSubject" maxlength="120" class="form-control em-input"
                                   placeholder="e.g. Old Airport, Laden, Offers">
                        </div>
                        <div class="col-md-4">
                            <label class="em-field-label" for="emExpiresAt">Expires On <span style="opacity:0.6;">(optional)</span></label>
                            <input type="date" name="expires_at" id="emExpiresAt" class="form-control em-input">
                        </div>
                    </div>

                    <div class="d-flex align-items-end gap-2">
                        <div class="flex-grow-1">
                            <label class="em-field-label" for="emContent">Durable Fact or Directive <span style="opacity:0.6;">(max 300 chars)</span></label>
                            <input type="text" name="content" id="emContent" maxlength="300" required class="form-control em-input"
                                   placeholder="e.g. New receptionist at Old Airport is onboarding this week — route POS corrections through Ahana.">
                        </div>
                        <button type="submit" class="ea-p2-btn-primary ea-p2-btn-sm" style="height: 37px; white-space: nowrap;">
                            <i class="bx bx-plus"></i> Save Memory
                        </button>
                    </div>
                </form>

                {{-- Active Memories List --}}
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span style="font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #b8a29a;">
                        Active Memories ({{ $memories->count() }})
                    </span>
                    <span style="font-size: 0.71rem; color: #8f7b74;">Top 20 active memories auto-injected into EA</span>
                </div>

                @if ($memories->isEmpty())
                    <div class="text-center py-4" style="font-size: 0.82rem; color: #8f7b74;">
                        No active executive memories yet. Add a standing directive above or wrap up a Live Voice call to auto-capture key decisions.
                    </div>
                @else
                    <div class="em-list">
                        @foreach ($memories as $mem)
                            <div class="em-row">
                                <div class="flex-grow-1 min-w-0">
                                    <div class="d-flex align-items-center flex-wrap gap-2">
                                        <span class="em-cat-badge is-{{ $mem->category }}">{{ $mem->categoryLabel() }}</span>
                                        @if ($mem->subject)
                                            <span class="em-subject-tag">{{ $mem->subject }}</span>
                                        @endif
                                    </div>
                                    <div class="em-content">{{ $mem->content }}</div>
                                    <div class="em-meta ea-num">
                                        {{ $mem->sourceLabel() }} &middot; {{ $mem->expiresLabelAst() }}
                                    </div>
                                </div>
                                <div class="em-row-actions">
                                    <form action="{{ route('ai-ea.memories.expire', $mem) }}" method="POST" class="m-0">
                                        @csrf
                                        @method('PATCH')
                                        <button type="submit" class="em-action-btn" title="Expire immediately">Expire</button>
                                    </form>
                                    <form action="{{ route('ai-ea.memories.destroy', $mem) }}" method="POST" class="m-0">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="em-action-btn is-danger" title="Delete permanently">Delete</button>
                                    </form>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
