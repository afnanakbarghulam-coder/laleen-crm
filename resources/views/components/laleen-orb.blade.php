@props([
    'id' => null,
    'state' => 'idle',
    'audioLevel' => 0,
    'size' => 'md',
    'showWaves' => true,
    'label' => 'Laleen EA luminous orb',
])

@php
    $safeState = in_array($state, ['idle', 'listening', 'thinking', 'speaking'], true) ? $state : 'idle';
    $safeSize = in_array($size, ['sm', 'md', 'lg'], true) ? $size : 'md';
    $wavesBool = filter_var($showWaves, FILTER_VALIDATE_BOOLEAN);
    $clampedAudio = max(0, min(1, (float) $audioLevel));
@endphp

@once
    <style>
        .laleen-orb-host {
            position: relative;
            display: block;
            margin: 0 auto;
            pointer-events: none;
            user-select: none;
            flex-shrink: 0;
        }
        .laleen-orb-host.is-sm {
            width: 34px;
            height: 34px;
            margin: 0;
        }
        .laleen-orb-host.is-md.has-waves {
            width: min(100%, 420px);
            height: 176px;
        }
        .laleen-orb-host.is-md.no-waves {
            width: 140px;
            height: 140px;
        }
        .laleen-orb-host.is-lg.has-waves {
            width: min(100%, 640px);
            height: 272px;
        }
        .laleen-orb-host.is-lg.no-waves {
            width: 240px;
            height: 240px;
        }
        .laleen-orb-canvas {
            display: block;
            width: 100%;
            height: 100%;
        }
        @media (max-width: 767.98px) {
            .laleen-orb-host.is-md.has-waves {
                width: 100%;
                max-width: 340px;
                height: 144px;
            }
            .laleen-orb-host.is-lg.has-waves {
                width: 100%;
                max-width: 100%;
                height: 236px;
            }
        }
    </style>
    <script defer src="{{ asset('js/laleen-orb.js') }}?v={{ @filemtime(public_path('js/laleen-orb.js')) ?: '1' }}"></script>
@endonce

<div
    @if ($id) id="{{ $id }}" @endif
    {{ $attributes->merge(['class' => 'laleen-orb-host is-' . $safeSize . ($wavesBool ? ' has-waves' : ' no-waves')]) }}
    data-laleen-orb="1"
    data-state="{{ $safeState }}"
    data-size="{{ $safeSize }}"
    data-show-waves="{{ $wavesBool ? 'true' : 'false' }}"
    data-audio-level="{{ $clampedAudio }}"
    role="img"
    aria-label="{{ $label }}"
>
    <canvas class="laleen-orb-canvas" aria-hidden="true"></canvas>
</div>
