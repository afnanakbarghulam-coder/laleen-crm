/**
 * Laleen Motion-Graphics Orb (`<x-laleen-orb />`) — Zero-Dependency HTML5 2D Canvas Renderer.
 *
 * Visual Language (Dark Luxury Blush-Rose on #140F10):
 *  - Luminous 3D-projected sphere woven from 7 intersecting, orbiting bezier light ribbons
 *    with additive (`lighter`) glow blending.
 *  - Translucent horizontal silk-wave ribbons flowing smoothly behind the sphere (`showWaves`).
 *  - Subtle drifting ambient blush/whisper sparkle particles.
 *
 * Performance & Accessibility:
 *  - DPR-scaled (capped at 2x) for razor-sharp Retina & mobile screens at 60fps.
 *  - Automatically pauses requestAnimationFrame when the document tab is hidden,
 *    when the host element is invisible (`display: none`), or scrolled off-screen.
 *  - Respects `prefers-reduced-motion: reduce` with a serene static luxury render.
 */
(function (global) {
    'use strict';

    const PALETTE = {
        blush: [221, 162, 158],      // #DDA29E
        roseGold: [242, 196, 190],   // #F2C4BE
        whisper: [252, 248, 248],    // #FCF8F8
        deepMauve: [92, 58, 61],     // #5C3A3D
        surface: [20, 15, 16],       // #140F10
    };

    const VALID_STATES = ['idle', 'listening', 'thinking', 'speaking'];
    const VALID_SIZES = ['sm', 'md', 'lg'];

    // 7 distinct 3D orbital planes forming a cohesive woven luminous sphere
    const RIBBON_CONFIGS = [
        { tiltX: 0.34, tiltY: 0.18, tiltZ: 0.00, speed: 0.52, phase: 0.00, harmonic: 2, color: PALETTE.roseGold, width: 2.3, alpha: 0.78 },
        { tiltX: -0.58, tiltY: 0.42, tiltZ: 0.85, speed: -0.44, phase: 1.15, harmonic: 3, color: PALETTE.blush, width: 2.1, alpha: 0.72 },
        { tiltX: 0.96, tiltY: -0.35, tiltZ: 1.62, speed: 0.61, phase: 2.10, harmonic: 2, color: PALETTE.whisper, width: 1.5, alpha: 0.62 },
        { tiltX: -1.12, tiltY: -0.48, tiltZ: 2.40, speed: -0.56, phase: 3.05, harmonic: 3, color: PALETTE.roseGold, width: 2.0, alpha: 0.74 },
        { tiltX: 0.18, tiltY: 1.08, tiltZ: 3.15, speed: 0.47, phase: 4.18, harmonic: 2, color: PALETTE.blush, width: 2.4, alpha: 0.70 },
        { tiltX: -0.78, tiltY: 0.88, tiltZ: 4.08, speed: 0.68, phase: 5.02, harmonic: 4, color: PALETTE.whisper, width: 1.35, alpha: 0.56 },
        { tiltX: 1.24, tiltY: 0.25, tiltZ: 5.12, speed: -0.39, phase: 5.80, harmonic: 2, color: PALETTE.roseGold, width: 2.2, alpha: 0.68 },
    ];

    const WAVE_CONFIGS = [
        { ampRatio: 0.16, freq: 1.65, speed: 0.55, yOffset: -0.05, phase: 0.2, color: PALETTE.blush, alpha: 0.24, thickness: 28 },
        { ampRatio: 0.13, freq: 2.15, speed: -0.42, yOffset: 0.04, phase: 1.9, color: PALETTE.roseGold, alpha: 0.20, thickness: 20 },
        { ampRatio: 0.10, freq: 1.30, speed: 0.36, yOffset: 0.01, phase: 3.5, color: PALETTE.whisper, alpha: 0.14, thickness: 12 },
        { ampRatio: 0.18, freq: 2.45, speed: -0.62, yOffset: -0.02, phase: 4.8, color: PALETTE.deepMauve, alpha: 0.34, thickness: 36 },
    ];

    const STATE_PROFILES = {
        idle:      { speedMul: 0.78, waveAmp: 0.72, glow: 0.78, radiusScale: 0.98, ripple: 0.032, focusTighten: 0.0 },
        listening: { speedMul: 1.10, waveAmp: 1.08, glow: 0.96, radiusScale: 1.02, ripple: 0.065, focusTighten: 0.0 },
        thinking:  { speedMul: 1.72, waveAmp: 0.92, glow: 1.08, radiusScale: 0.94, ripple: 0.075, focusTighten: 0.14 },
        speaking:  { speedMul: 1.42, waveAmp: 1.42, glow: 1.24, radiusScale: 1.08, ripple: 0.115, focusTighten: 0.0 },
    };

    const instances = new Map();

    function rgba(rgb, alpha) {
        const a = Math.max(0, Math.min(1, alpha));
        return 'rgba(' + rgb[0] + ',' + rgb[1] + ',' + rgb[2] + ',' + a.toFixed(3) + ')';
    }

    function lerp(a, b, t) {
        return a + (b - a) * t;
    }

    function clamp01(v) {
        const n = Number(v);
        if (!Number.isFinite(n)) return 0;
        return Math.max(0, Math.min(1, n));
    }

    function createParticles(count) {
        const list = [];
        for (let i = 0; i < count; i++) {
            const seed = (i * 137.508) % 360;
            const rad = (seed * Math.PI) / 180;
            list.push({
                angle: rad,
                orbitRatio: 0.86 + ((i * 29) % 58) / 100, // 0.86 .. 1.44 of sphere radius
                orbitSpeed: (i % 2 === 0 ? 1 : -1) * (0.14 + ((i * 17) % 24) / 100),
                driftPhase: i * 1.31,
                twinkleSpeed: 1.1 + ((i * 19) % 18) / 10,
                size: 0.85 + ((i * 13) % 16) / 10,
                color: i % 3 === 0 ? PALETTE.whisper : (i % 2 === 0 ? PALETTE.roseGold : PALETTE.blush),
            });
        }
        return list;
    }

    function createOrbInstance(hostEl, initialOptions) {
        const opts = initialOptions || {};
        const canvas = hostEl.querySelector('canvas.laleen-orb-canvas') || hostEl.querySelector('canvas');
        if (!canvas) {
            return null;
        }
        const ctx = canvas.getContext('2d', { alpha: true });
        if (!ctx) {
            return null;
        }

        const reducedMotionQuery = (typeof window.matchMedia === 'function')
            ? window.matchMedia('(prefers-reduced-motion: reduce)')
            : null;

        let prefersReducedMotion = Boolean(reducedMotionQuery && reducedMotionQuery.matches);

        let state = VALID_STATES.indexOf(opts.state || hostEl.getAttribute('data-state')) !== -1
            ? (opts.state || hostEl.getAttribute('data-state'))
            : 'idle';

        let size = VALID_SIZES.indexOf(opts.size || hostEl.getAttribute('data-size')) !== -1
            ? (opts.size || hostEl.getAttribute('data-size'))
            : 'md';

        const rawShowWaves = opts.showWaves !== undefined
            ? opts.showWaves
            : hostEl.getAttribute('data-show-waves');
        let showWaves = rawShowWaves === true || rawShowWaves === 'true' || rawShowWaves === '1';

        let targetAudio = clamp01(opts.audioLevel !== undefined ? opts.audioLevel : (hostEl.getAttribute('data-audio-level') || 0));
        let smoothAudio = targetAudio;

        // Smoothed kinematic parameters (prevents jarring snaps on state changes)
        const cur = {
            speedMul: STATE_PROFILES[state].speedMul,
            waveAmp: STATE_PROFILES[state].waveAmp,
            glow: STATE_PROFILES[state].glow,
            radiusScale: STATE_PROFILES[state].radiusScale,
            ripple: STATE_PROFILES[state].ripple,
            focusTighten: STATE_PROFILES[state].focusTighten,
        };

        let cssW = 0;
        let cssH = 0;
        let dpr = 1;
        let time = 0;
        let lastTs = 0;
        let rafId = null;
        let isDestroyed = false;
        let isIntersecting = true;

        const particles = createParticles(size === 'sm' ? 6 : (size === 'md' ? 16 : 22));

        function applyHostClasses() {
            hostEl.classList.remove('is-sm', 'is-md', 'is-lg', 'has-waves', 'no-waves');
            hostEl.classList.add('is-' + size, showWaves ? 'has-waves' : 'no-waves');
            hostEl.setAttribute('data-state', state);
            hostEl.setAttribute('data-size', size);
            hostEl.setAttribute('data-show-waves', showWaves ? 'true' : 'false');
        }

        function syncCanvasSize() {
            const rect = hostEl.getBoundingClientRect();
            const w = Math.max(0, Math.round(rect.width));
            const h = Math.max(0, Math.round(rect.height));
            if (w === 0 || h === 0) {
                cssW = 0;
                cssH = 0;
                return false;
            }
            const nextDpr = Math.min(window.devicePixelRatio || 1, 2);
            if (w !== cssW || h !== cssH || nextDpr !== dpr) {
                cssW = w;
                cssH = h;
                dpr = nextDpr;
                canvas.width = Math.max(1, Math.round(w * dpr));
                canvas.height = Math.max(1, Math.round(h * dpr));
            }
            return true;
        }

        function drawSilkWaves(cx, cy, radius, t, audio) {
            if (!showWaves || size === 'sm' || cssW < 120) {
                return;
            }

            ctx.save();
            const spanW = cssW;
            const steps = Math.min(64, Math.max(28, Math.round(spanW / 12)));

            for (let wIdx = 0; wIdx < WAVE_CONFIGS.length; wIdx++) {
                const wc = WAVE_CONFIGS[wIdx];
                const amp = radius * wc.ampRatio * cur.waveAmp * (1 + audio * 0.85);
                const baseY = cy + radius * wc.yOffset;
                const phase = t * wc.speed + wc.phase;

                // Horizontal edge-feathered linear gradient so silk waves dissolve seamlessly into #140F10
                const strokeGrad = ctx.createLinearGradient(0, baseY, spanW, baseY);
                const peakAlpha = wc.alpha * (0.78 + audio * 0.48) * cur.glow;
                strokeGrad.addColorStop(0.00, rgba(wc.color, 0));
                strokeGrad.addColorStop(0.16, rgba(wc.color, peakAlpha * 0.45));
                strokeGrad.addColorStop(0.50, rgba(wc.color, peakAlpha));
                strokeGrad.addColorStop(0.84, rgba(wc.color, peakAlpha * 0.45));
                strokeGrad.addColorStop(1.00, rgba(wc.color, 0));

                ctx.beginPath();
                for (let i = 0; i <= steps; i++) {
                    const u = i / steps;
                    const x = u * spanW;
                    const env = Math.sin(u * Math.PI); // 0 at edges, 1 at center
                    const y = baseY
                        + Math.sin(u * Math.PI * 2 * wc.freq + phase) * amp * env
                        + Math.cos(u * Math.PI * 3.1 - phase * 0.7) * (amp * 0.32) * env;
                    if (i === 0) {
                        ctx.moveTo(x, y);
                    } else {
                        ctx.lineTo(x, y);
                    }
                }

                // Soft glowing silk curtain pass
                ctx.globalCompositeOperation = 'lighter';
                ctx.strokeStyle = strokeGrad;
                ctx.lineWidth = wc.thickness * (size === 'lg' ? 1 : 0.78);
                ctx.lineCap = 'round';
                ctx.stroke();

                // Crisp edge-feathered silk highlight crest (dissolves smoothly to 0 at both edges)
                const crestGrad = ctx.createLinearGradient(0, baseY, spanW, baseY);
                const crestAlpha = peakAlpha * 0.44;
                crestGrad.addColorStop(0.00, rgba(PALETTE.whisper, 0));
                crestGrad.addColorStop(0.18, rgba(PALETTE.whisper, crestAlpha * 0.5));
                crestGrad.addColorStop(0.50, rgba(PALETTE.whisper, crestAlpha));
                crestGrad.addColorStop(0.82, rgba(PALETTE.whisper, crestAlpha * 0.5));
                crestGrad.addColorStop(1.00, rgba(PALETTE.whisper, 0));

                ctx.strokeStyle = crestGrad;
                ctx.lineWidth = 1.1;
                ctx.stroke();
            }

            ctx.restore();
        }

        function drawAmbientGlowAndCore(cx, cy, radius, t, audio) {
            ctx.save();

            // 1. Soft atmospheric dark-luxury bloom behind sphere
            const haloRadius = radius * (1.85 + audio * 0.32);
            const halo = ctx.createRadialGradient(cx, cy, radius * 0.12, cx, cy, haloRadius);
            const gBoost = cur.glow * (1 + audio * 0.35);
            halo.addColorStop(0.00, rgba(PALETTE.roseGold, 0.24 * gBoost));
            halo.addColorStop(0.36, rgba(PALETTE.blush, 0.16 * gBoost));
            halo.addColorStop(0.68, rgba(PALETTE.deepMauve, 0.20 * gBoost));
            halo.addColorStop(1.00, rgba(PALETTE.surface, 0));

            ctx.fillStyle = halo;
            ctx.beginPath();
            ctx.arc(cx, cy, haloRadius, 0, Math.PI * 2);
            ctx.fill();

            // 2. Inner 3D deep-mauve volume sphere
            const corePulse = 1 + Math.sin(t * (state === 'thinking' ? 3.2 : 1.5)) * 0.025 + audio * 0.06;
            const coreR = radius * 0.96 * corePulse;
            const coreGrad = ctx.createRadialGradient(
                cx - coreR * 0.22,
                cy - coreR * 0.24,
                coreR * 0.08,
                cx,
                cy,
                coreR
            );
            coreGrad.addColorStop(0.00, rgba(PALETTE.whisper, 0.30 * gBoost));
            coreGrad.addColorStop(0.32, rgba(PALETTE.roseGold, 0.26 * gBoost));
            coreGrad.addColorStop(0.68, rgba(PALETTE.deepMauve, 0.44));
            coreGrad.addColorStop(0.93, rgba(PALETTE.blush, 0.22 * gBoost));
            coreGrad.addColorStop(1.00, rgba(PALETTE.deepMauve, 0.02));

            ctx.fillStyle = coreGrad;
            ctx.beginPath();
            ctx.arc(cx, cy, coreR, 0, Math.PI * 2);
            ctx.fill();

            // 3. Delicate glass-pearl rim stroke
            ctx.globalCompositeOperation = 'lighter';
            ctx.strokeStyle = rgba(PALETTE.roseGold, 0.22 * gBoost);
            ctx.lineWidth = size === 'sm' ? 1.0 : 1.3;
            ctx.beginPath();
            ctx.arc(cx, cy, coreR, 0, Math.PI * 2);
            ctx.stroke();

            ctx.restore();
        }

        function drawOrbitingRibbons(cx, cy, radius, t, audio) {
            ctx.save();
            ctx.globalCompositeOperation = 'lighter';
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';

            const isSmall = size === 'sm';
            const segments = isSmall ? 34 : 56;
            const ribbonCount = isSmall ? 6 : RIBBON_CONFIGS.length;
            const widthScale = isSmall ? 0.52 : (size === 'md' ? 0.85 : 1.05);
            const rippleStrength = cur.ripple + audio * 0.14;
            const tighten = 1 - cur.focusTighten * (0.5 + 0.5 * Math.sin(t * 2.8));

            for (let r = 0; r < ribbonCount; r++) {
                const cfg = RIBBON_CONFIGS[r];
                const rotA = t * cfg.speed * cur.speedMul + cfg.phase;
                const rotB = t * cfg.speed * 0.55 + cfg.tiltY;
                const tiltX = cfg.tiltX + Math.sin(t * 0.42 + cfg.phase) * 0.22;
                const tiltZ = cfg.tiltZ + rotA * 0.35;

                const cosX = Math.cos(tiltX);
                const sinX = Math.sin(tiltX);
                const cosY = Math.cos(rotB);
                const sinY = Math.sin(rotB);
                const cosZ = Math.cos(tiltZ);
                const sinZ = Math.sin(tiltZ);

                const pts = [];
                for (let s = 0; s <= segments; s++) {
                    const theta = (s / segments) * Math.PI * 2;
                    const waveMod = 1
                        + Math.sin(theta * cfg.harmonic + rotA * 2.2) * rippleStrength
                        + Math.cos(theta * (cfg.harmonic + 1) - t * 2.6 + r) * (audio * 0.09);

                    const rr = radius * 0.94 * tighten * waveMod;

                    // Base point on great circle in XY plane
                    let x = Math.cos(theta) * rr;
                    let y = Math.sin(theta) * rr;
                    let z = Math.sin(theta * 2 + rotA) * rr * 0.14;

                    // Rotate around X
                    const y1 = y * cosX - z * sinX;
                    const z1 = y * sinX + z * cosX;
                    y = y1;
                    z = z1;

                    // Rotate around Y
                    const x2 = x * cosY + z * sinY;
                    const z2 = -x * sinY + z * cosY;
                    x = x2;
                    z = z2;

                    // Rotate around Z
                    const x3 = x * cosZ - y * sinZ;
                    const y3 = x * sinZ + y * cosZ;
                    x = x3;
                    y = y3;

                    // Gentle perspective projection
                    const depth = z / Math.max(1, radius);
                    const persp = 1 + depth * 0.11;
                    pts.push({
                        x: cx + x * persp,
                        y: cy + y * persp,
                        depth: depth,
                    });
                }

                // Build smooth closed quadratic bezier path
                function traceRibbonPath() {
                    ctx.beginPath();
                    const firstMidX = (pts[0].x + pts[1].x) * 0.5;
                    const firstMidY = (pts[0].y + pts[1].y) * 0.5;
                    ctx.moveTo(firstMidX, firstMidY);
                    for (let i = 1; i < segments; i++) {
                        const midX = (pts[i].x + pts[i + 1].x) * 0.5;
                        const midY = (pts[i].y + pts[i + 1].y) * 0.5;
                        ctx.quadraticCurveTo(pts[i].x, pts[i].y, midX, midY);
                    }
                    ctx.quadraticCurveTo(pts[0].x, pts[0].y, firstMidX, firstMidY);
                    ctx.closePath();
                }

                const alphaBase = cfg.alpha * cur.glow * (0.76 + audio * 0.34);

                // Pass 1: Wide diffused blush-rose luminescence
                traceRibbonPath();
                ctx.strokeStyle = rgba(cfg.color, alphaBase * 0.24);
                ctx.lineWidth = (cfg.width * 4.2 + audio * 3.5) * widthScale;
                ctx.stroke();

                // Pass 2: Primary rose-gold silk ribbon stroke
                traceRibbonPath();
                ctx.strokeStyle = rgba(cfg.color, alphaBase * 0.62);
                ctx.lineWidth = (cfg.width * 1.45 + audio * 1.2) * widthScale;
                ctx.stroke();

                // Pass 3: Whisper-blush specular filament core
                if (!isSmall || r % 2 === 0) {
                    traceRibbonPath();
                    ctx.strokeStyle = rgba(PALETTE.whisper, alphaBase * 0.44);
                    ctx.lineWidth = Math.max(0.65, cfg.width * 0.48 * widthScale);
                    ctx.stroke();
                }
            }

            // Soft central luminous shimmer core (stronger when thinking or speaking)
            const centerShimmerR = radius * (0.36 + audio * 0.16);
            const shimmerAlpha = (state === 'thinking' ? 0.30 : (state === 'speaking' ? 0.34 : 0.18)) * cur.glow;
            const shimmer = ctx.createRadialGradient(cx, cy, 0, cx, cy, centerShimmerR);
            shimmer.addColorStop(0, rgba(PALETTE.whisper, shimmerAlpha + audio * 0.18));
            shimmer.addColorStop(0.5, rgba(PALETTE.roseGold, shimmerAlpha * 0.45));
            shimmer.addColorStop(1, rgba(PALETTE.blush, 0));
            ctx.fillStyle = shimmer;
            ctx.beginPath();
            ctx.arc(cx, cy, centerShimmerR, 0, Math.PI * 2);
            ctx.fill();

            ctx.restore();
        }

        function drawSparkles(cx, cy, radius, t, audio) {
            ctx.save();
            ctx.globalCompositeOperation = 'lighter';

            for (let i = 0; i < particles.length; i++) {
                const p = particles[i];
                const ang = p.angle + t * p.orbitSpeed * (0.85 + cur.speedMul * 0.25);
                const dist = radius * (p.orbitRatio + Math.sin(t * 0.9 + p.driftPhase) * 0.08 + audio * 0.16);
                const px = cx + Math.cos(ang) * dist;
                const py = cy + Math.sin(ang) * dist * (showWaves && size !== 'sm' ? 0.74 : 0.94);

                if (px < 2 || px > cssW - 2 || py < 2 || py > cssH - 2) {
                    continue;
                }

                const twinkle = 0.22 + 0.78 * Math.pow(0.5 + 0.5 * Math.sin(t * p.twinkleSpeed + p.driftPhase), 2);
                const pAlpha = twinkle * (0.48 + audio * 0.40) * (size === 'sm' ? 0.72 : 1);
                const pSize = p.size * (size === 'sm' ? 0.65 : (size === 'lg' ? 1.15 : 0.95));

                const g = ctx.createRadialGradient(px, py, 0, px, py, pSize * 3.1);
                g.addColorStop(0, rgba(PALETTE.whisper, pAlpha));
                g.addColorStop(0.42, rgba(p.color, pAlpha * 0.55));
                g.addColorStop(1, rgba(p.color, 0));

                ctx.fillStyle = g;
                ctx.beginPath();
                ctx.arc(px, py, pSize * 3.1, 0, Math.PI * 2);
                ctx.fill();
            }

            ctx.restore();
        }

        function renderFrame(dt) {
            if (!syncCanvasSize()) {
                return;
            }

            const profile = STATE_PROFILES[state] || STATE_PROFILES.idle;
            const k = Math.min(1, dt * 5.2);

            cur.speedMul = lerp(cur.speedMul, profile.speedMul, k);
            cur.waveAmp = lerp(cur.waveAmp, profile.waveAmp, k);
            cur.glow = lerp(cur.glow, profile.glow, k);
            cur.radiusScale = lerp(cur.radiusScale, profile.radiusScale, k);
            cur.ripple = lerp(cur.ripple, profile.ripple, k);
            cur.focusTighten = lerp(cur.focusTighten, profile.focusTighten, k);

            // Fast attack, silky decay on audio level
            const audioK = targetAudio > smoothAudio ? Math.min(1, dt * 16) : Math.min(1, dt * 7.5);
            smoothAudio = lerp(smoothAudio, targetAudio, audioK);

            if (!prefersReducedMotion) {
                time += dt;
            }

            ctx.save();
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            ctx.clearRect(0, 0, cssW, cssH);

            const cx = cssW * 0.5;
            const cy = cssH * 0.5;
            const baseRadius = size === 'sm'
                ? Math.min(cssW, cssH) * 0.37
                : (size === 'lg'
                    ? Math.min(cssW * 0.36, cssH * 0.39)
                    : Math.min(cssW * 0.36, cssH * 0.37));
            const radius = Math.max(8, baseRadius * cur.radiusScale * (1 + smoothAudio * 0.09));

            drawSilkWaves(cx, cy, radius, time, smoothAudio);
            drawAmbientGlowAndCore(cx, cy, radius, time, smoothAudio);
            drawOrbitingRibbons(cx, cy, radius, time, smoothAudio);
            drawSparkles(cx, cy, radius, time, smoothAudio);

            ctx.restore();
        }

        function canAnimate() {
            if (isDestroyed || document.hidden || !isIntersecting) {
                return false;
            }
            if (!hostEl.isConnected) {
                return false;
            }
            // Pause seamlessly when hidden via CSS (e.g. collapsed empty-state hero orb)
            if (hostEl.offsetParent === null && window.getComputedStyle(hostEl).position !== 'fixed') {
                return false;
            }
            return true;
        }

        function tick(ts) {
            rafId = null;
            if (!canAnimate()) {
                lastTs = 0;
                return;
            }

            const dt = lastTs ? Math.min(0.05, Math.max(0.004, (ts - lastTs) / 1000)) : 0.016;
            lastTs = ts;
            renderFrame(dt);

            if (!prefersReducedMotion && !isDestroyed) {
                rafId = window.requestAnimationFrame(tick);
            }
        }

        function startLoop() {
            if (isDestroyed || rafId !== null) {
                return;
            }
            if (!canAnimate()) {
                return;
            }
            if (prefersReducedMotion) {
                renderFrame(0.016);
                return;
            }
            lastTs = 0;
            rafId = window.requestAnimationFrame(tick);
        }

        function stopLoop() {
            if (rafId !== null) {
                window.cancelAnimationFrame(rafId);
                rafId = null;
            }
            lastTs = 0;
        }

        function onVisibilityChange() {
            if (document.hidden) {
                stopLoop();
            } else {
                startLoop();
            }
        }

        function onMotionChange(e) {
            prefersReducedMotion = Boolean(e && e.matches);
            if (prefersReducedMotion) {
                stopLoop();
                renderFrame(0.016);
            } else {
                startLoop();
            }
        }

        const resizeObserver = (typeof ResizeObserver !== 'undefined')
            ? new ResizeObserver(function () {
                if (syncCanvasSize()) {
                    if (prefersReducedMotion) {
                        renderFrame(0.016);
                    } else {
                        startLoop();
                    }
                } else {
                    stopLoop();
                }
            })
            : null;

        const intersectionObserver = (typeof IntersectionObserver !== 'undefined')
            ? new IntersectionObserver(function (entries) {
                const entry = entries[0];
                isIntersecting = Boolean(!entry || entry.isIntersecting);
                if (isIntersecting) {
                    startLoop();
                } else {
                    stopLoop();
                }
            }, { threshold: 0.01 })
            : null;

        applyHostClasses();
        if (resizeObserver) resizeObserver.observe(hostEl);
        if (intersectionObserver) intersectionObserver.observe(hostEl);
        document.addEventListener('visibilitychange', onVisibilityChange);
        if (reducedMotionQuery && typeof reducedMotionQuery.addEventListener === 'function') {
            reducedMotionQuery.addEventListener('change', onMotionChange);
        }

        // Paint immediately and start loop if visible
        renderFrame(0.016);
        startLoop();

        const controller = {
            el: hostEl,
            setState: function (nextState) {
                const norm = String(nextState || 'idle').toLowerCase();
                state = VALID_STATES.indexOf(norm) !== -1 ? norm : 'idle';
                hostEl.setAttribute('data-state', state);
                if (prefersReducedMotion) {
                    renderFrame(0.016);
                } else {
                    startLoop();
                }
            },
            setAudioLevel: function (level) {
                targetAudio = clamp01(level);
                if (prefersReducedMotion) {
                    renderFrame(0.016);
                }
            },
            setShowWaves: function (flag) {
                showWaves = Boolean(flag);
                applyHostClasses();
                renderFrame(0.016);
            },
            setSize: function (nextSize) {
                if (VALID_SIZES.indexOf(nextSize) !== -1) {
                    size = nextSize;
                    applyHostClasses();
                    syncCanvasSize();
                    renderFrame(0.016);
                }
            },
            wake: function () {
                syncCanvasSize();
                startLoop();
            },
            pause: function () {
                stopLoop();
            },
            destroy: function () {
                isDestroyed = true;
                stopLoop();
                if (resizeObserver) resizeObserver.disconnect();
                if (intersectionObserver) intersectionObserver.disconnect();
                document.removeEventListener('visibilitychange', onVisibilityChange);
                if (reducedMotionQuery && typeof reducedMotionQuery.removeEventListener === 'function') {
                    reducedMotionQuery.removeEventListener('change', onMotionChange);
                }
                instances.delete(hostEl);
            },
        };

        instances.set(hostEl, controller);
        return controller;
    }

    function resolveEl(target) {
        if (!target) return null;
        if (typeof target === 'string') {
            return document.getElementById(target) || document.querySelector(target);
        }
        return target;
    }

    const LaleenOrb = {
        mount: function (target, options) {
            const el = resolveEl(target);
            if (!el) return null;
            if (instances.has(el)) {
                const existing = instances.get(el);
                if (options && options.state) existing.setState(options.state);
                if (options && options.audioLevel !== undefined) existing.setAudioLevel(options.audioLevel);
                if (options && options.showWaves !== undefined) existing.setShowWaves(options.showWaves);
                if (options && options.size) existing.setSize(options.size);
                return existing;
            }
            return createOrbInstance(el, options);
        },
        get: function (target) {
            const el = resolveEl(target);
            if (!el) return null;
            return instances.get(el) || createOrbInstance(el, {});
        },
        mountAll: function (root) {
            const scope = root || document;
            scope.querySelectorAll('[data-laleen-orb]').forEach(function (el) {
                LaleenOrb.mount(el, {});
            });
        },
    };

    global.LaleenOrb = LaleenOrb;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            LaleenOrb.mountAll(document);
        });
    } else {
        LaleenOrb.mountAll(document);
    }
})(window);
