(() => {
    const SPEED = 16;
    const FPS = 24;
    const FRAME_INTERVAL = 1000 / FPS;
    const GAP = '        ';
    const SAMPLE_COUNT = 90;
    const DPR_LIMIT = 1.25;

    const rowStyles = [
        { size: 6.8, alpha: 0.30 },
        { size: 7.6, alpha: 0.42 },
        { size: 8.4, alpha: 0.56 },
        { size: 9.1, alpha: 0.70 },
        { size: 10, alpha: 0.84 },
        { size: 10, alpha: 0.84 },
        { size: 10, alpha: 0.84 },
        { size: 9.1, alpha: 0.70 },
        { size: 8.4, alpha: 0.56 },
        { size: 7.6, alpha: 0.42 },
        { size: 6.8, alpha: 0.30 },
    ];

    // The same versioned entry is also the worker; no separate asset URL can become stale.
    const scriptUrl = typeof document !== 'undefined' ? document.currentScript?.src : null;
    let visible = true;
    let lastFrameTime = 0;

    function pointOnCubic(path, t) {
        const mt = 1 - t;
        const mt2 = mt * mt;
        const t2 = t * t;

        return {
            x: mt2 * mt * path.x0 + 3 * mt2 * t * path.x1 + 3 * mt * t2 * path.x2 + t2 * t * path.x3,
            y: mt2 * mt * path.y0 + 3 * mt2 * t * path.y1 + 3 * mt * t2 * path.y2 + t2 * t * path.y3,
        };
    }

    function tangentOnCubic(path, t) {
        const mt = 1 - t;

        return {
            x: 3 * mt * mt * (path.x1 - path.x0) + 6 * mt * t * (path.x2 - path.x1) + 3 * t * t * (path.x3 - path.x2),
            y: 3 * mt * mt * (path.y1 - path.y0) + 6 * mt * t * (path.y2 - path.y1) + 3 * t * t * (path.y3 - path.y2),
        };
    }

    function parseCubicPath(pathElement) {
        const d = pathElement.getAttribute('d') || '';
        const values = d.match(/-?\d+(?:\.\d+)?/g)?.map(Number) || [];

        if (values.length < 8) {
            return null;
        }

        return {
            x0: values[0],
            y0: values[1],
            x1: values[2],
            y1: values[3],
            x2: values[4],
            y2: values[5],
            x3: values[6],
            y3: values[7],
        };
    }

    function buildSamples(path) {
        const samples = [];
        let previous = pointOnCubic(path, 0);
        let length = 0;

        samples.push({ t: 0, length: 0, ...previous });

        for (let i = 1; i <= SAMPLE_COUNT; i++) {
            const t = i / SAMPLE_COUNT;
            const point = pointOnCubic(path, t);
            length += Math.hypot(point.x - previous.x, point.y - previous.y);
            samples.push({ t, length, ...point });
            previous = point;
        }

        return { samples, length };
    }
    function buildPointCache(path, samples, pathLength) {
        const cache = [];
        const maxLength = Math.ceil(pathLength);
        let sampleIndex = 1;

        for (let distance = 0; distance <= maxLength; distance++) {
            while (sampleIndex < samples.length - 1 && samples[sampleIndex].length < distance) {
                sampleIndex++;
            }

            const current = samples[sampleIndex];
            const previous = samples[sampleIndex - 1] || samples[0];
            const segmentLength = current.length - previous.length || 1;
            const progress = Math.max(0, Math.min(1, (distance - previous.length) / segmentLength));
            const t = previous.t + (current.t - previous.t) * progress;
            const point = pointOnCubic(path, t);
            const tangent = tangentOnCubic(path, t);
            const angle = Math.atan2(tangent.y, tangent.x);

            cache.push({
                ...point,
                angle,
                cos: Math.cos(angle),
                sin: Math.sin(angle),
            });
        }

        return cache;
    }

    function getPointAtLength(row, targetLength) {
        if (row.pointCache?.length) {
            const cacheIndex = Math.max(0, Math.min(row.pointCache.length - 1, Math.round(targetLength)));
            return row.pointCache[cacheIndex];
        }

        if (targetLength <= 0) {
            const point = pointOnCubic(row.path, 0);
            const tangent = tangentOnCubic(row.path, 0);

            return {
                ...point,
                angle: Math.atan2(tangent.y, tangent.x),
            };
        }

        if (targetLength >= row.length) {
            const point = pointOnCubic(row.path, 1);
            const tangent = tangentOnCubic(row.path, 1);

            return {
                ...point,
                angle: Math.atan2(tangent.y, tangent.x),
            };
        }

        let low = 1;
        let high = row.samples.length - 1;

        while (low < high) {
            const middle = (low + high) >> 1;

            if (row.samples[middle].length < targetLength) {
                low = middle + 1;
            } else {
                high = middle;
            }
        }

        const current = row.samples[low];
        const previous = row.samples[low - 1];

        if (current && previous) {
            const segmentLength = current.length - previous.length || 1;
            const progress = (targetLength - previous.length) / segmentLength;
            const t = previous.t + (current.t - previous.t) * progress;
            const point = pointOnCubic(row.path, t);
            const tangent = tangentOnCubic(row.path, t);

            return {
                ...point,
                angle: Math.atan2(tangent.y, tangent.x),
            };
        }

        const point = pointOnCubic(row.path, 1);
        const tangent = tangentOnCubic(row.path, 1);

        return {
            ...point,
            angle: Math.atan2(tangent.y, tangent.x),
        };
    }

    function measureCharacters(ctx, phrase) {
        let offset = 0;

        return Array.from(phrase).map((char) => {
            const width = Math.max(ctx.measureText(char).width, 2);
            const character = {
                char,
                width,
                offset: offset + width / 2,
                drawable: char.trim().length > 0,
            };

            offset += width;

            return character;
        });
    }

    function prepareRows(svg, ctx) {
        const paths = Array.from(svg.querySelectorAll('defs path'));
        const textPaths = Array.from(svg.querySelectorAll('textPath'));

        return textPaths.map((textPath, index) => {
            const path = parseCubicPath(paths[index]);
            const style = rowStyles[index] || rowStyles[rowStyles.length - 1];
            const phrase = `${textPath.textContent.trim()}${GAP}`;

            ctx.font = `800 ${style.size}px Consolas, "Courier New", monospace`;

            const characters = measureCharacters(ctx, phrase);
            const phraseWidth = characters.reduce((sum, character) => sum + character.width, 0);
            const geometry = path ? buildSamples(path) : null;

            return {
                path,
                characters,
                phraseWidth,
                phaseShift: index * 22,
                size: style.size,
                alpha: style.alpha,
                samples: geometry?.samples || [],
                length: geometry?.length || 260,
                pointCache: geometry ? buildPointCache(path, geometry.samples, geometry.length) : [],
            };
        }).filter((row) => row.path && row.characters.length > 0);
    }

    function drawRow(ctx, row, elapsedSeconds, scaleX, scaleY, part = 'all', pixelOffset = 0) {
        ctx.font = `800 ${row.size}px Consolas, "Courier New", monospace`;
        ctx.fillStyle = `rgba(238, 241, 255, ${row.alpha})`;
        ctx.textBaseline = 'middle';
        ctx.textAlign = 'center';

        const phase = (elapsedSeconds * SPEED + row.phaseShift) % row.phraseWidth;
        const safePadding = 26;
        const firstRepeat = Math.floor((-safePadding - phase) / row.phraseWidth) - 1;
        const lastRepeat = Math.ceil((row.length + safePadding - phase) / row.phraseWidth) + 1;

        for (let repeat = firstRepeat; repeat <= lastRepeat; repeat++) {
            const repeatOffset = repeat * row.phraseWidth + phase;

            for (const character of row.characters) {
                if (!character.drawable) {
                    continue;
                }

                const center = repeatOffset + character.offset;

                if (center < -safePadding || center > row.length + safePadding) {
                    continue;
                }

                const point = getPointAtLength(row, center);
                // Keep a conservative full-glyph margin inside the circular clip.
                const edge = Math.hypot(point.x - 130, point.y - 130) + row.size * 1.5 + 3 >= 128;
                if ((part === 'inner' && edge)
                    || (part === 'before' && (!edge || point.x >= 130))
                    || (part === 'after' && (!edge || point.x < 130))) continue;
                const cos = point.cos ?? Math.cos(point.angle || 0);
                const sin = point.sin ?? Math.sin(point.angle || 0);

                ctx.setTransform(
                    scaleX * cos,
                    scaleY * sin,
                    -scaleX * sin,
                    scaleY * cos,
                    scaleX * point.x + pixelOffset,
                    scaleY * point.y
                );
                ctx.fillText(character.char, 0, 0);
            }
        }
    }


    function renderFrame(ctx, rows, elapsedSeconds, scaleX, scaleY, bitmap = null, frameOffset = 0) {
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.clearRect(0, 0, ctx.canvas.width, ctx.canvas.height);
        function paint(part) {
            ctx.setTransform(scaleX, 0, 0, scaleY, 0, 0);
            ctx.save();
            ctx.beginPath();
            ctx.arc(130, 130, 130, 0, Math.PI * 2);
            ctx.clip();
            rows.forEach(row => drawRow(ctx, row, elapsedSeconds, scaleX, scaleY, part));
            ctx.restore();
        }
        if (bitmap) {
            // OffscreenCanvas clips can rasterize their edge differently. Preserve the
            // original left-edge / interior / right-edge order and main-canvas clip.
            paint('before');
            ctx.setTransform(1, 0, 0, 1, 0, 0);
            ctx.drawImage(bitmap, frameOffset, 0, ctx.canvas.width, ctx.canvas.height, 0, 0, ctx.canvas.width, ctx.canvas.height);
            paint('after');
        } else paint('all');
    }
    if (typeof document === 'undefined') {
        let context = null;
        let rows = [];
        self.onmessage = ({ data }) => {
            try {
                if (data.type === 'init') {
                    context = new OffscreenCanvas(1, 1).getContext('2d', { alpha: true });
                    if (!context) throw new Error('Canvas 2D unavailable');
                    rows = data.rows;
                    self.postMessage({ type: 'ready' });
                } else if (data.type === 'frame' && context) {
                    if (context.canvas.width !== data.width * data.frames.length) context.canvas.width = data.width * data.frames.length;
                    if (context.canvas.height !== data.height) context.canvas.height = data.height;
                    context.setTransform(1, 0, 0, 1, 0, 0);
                    context.clearRect(0, 0, context.canvas.width, data.height);
                    data.frames.forEach((frame, index) => rows.forEach(row => drawRow(context, row, frame.elapsedSeconds, data.scaleX, data.scaleY, 'inner', index * data.width)));
                    const bitmap = context.canvas.transferToImageBitmap();
                    self.postMessage({ type: 'frame', sequence: data.sequence, epoch: data.epoch,
                        frames: data.frames, width: data.width, bitmap }, [bitmap]);
                }
            } catch (_) { self.postMessage({ type: 'failed' }); }
        };
        return;
    }

    function initSphereCodeLoop() {
        const svg = document.querySelector('.sphere-code-map');
        const planet = document.querySelector('.hero-planet');
        if (!svg || !planet) return;
        const canvas = document.createElement('canvas');
        canvas.className = 'sphere-code-canvas';
        const ctx = canvas.getContext('2d', { alpha: true });
        if (!ctx) return;
        svg.classList.add('sphere-code-map-source');
        planet.appendChild(canvas);
        let width = 0, height = 0, dpr = 0, scaleX = 1, scaleY = 1;
        let epoch = 0, sequence = 0, pendingSequence = 0;
        let worker = null, ready = false, workerFailed = false;
        let watchdog = 0, animationFrame = 0, nextFrameTime = 0;
        let stillFrameNeeded = true, workerPresented = false;
        let lastPresentedSeconds = -Infinity;
        const frames = [];
        const phone = matchMedia('(max-width: 600px)');
        const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
        const startTime = performance.now();
        // Invalidate queued and in-flight frames after a size or visibility change.
        function releaseFrame(frame) {
            if (--frame.packet.remaining === 0) frame.bitmap.close();
        }
        function clearFrames() {
            frames.splice(0).forEach(releaseFrame);
            nextFrameTime = 0; workerPresented = false; epoch++;
        }
        function resize() {
            const rect = planet.getBoundingClientRect();
            const nextWidth = Math.max(Math.round(rect.width), 1);
            const nextHeight = Math.max(Math.round(rect.height), 1);
            const nextDpr = Math.min(window.devicePixelRatio || 1, DPR_LIMIT);
            if (width === nextWidth && height === nextHeight && dpr === nextDpr) return;
            width = nextWidth; height = nextHeight; dpr = nextDpr;
            const pixelWidth = Math.round(width * dpr), pixelHeight = Math.round(height * dpr);
            if (canvas.width !== pixelWidth) canvas.width = pixelWidth;
            if (canvas.height !== pixelHeight) canvas.height = pixelHeight;
            canvas.style.width = width + 'px'; canvas.style.height = height + 'px';
            scaleX = dpr * width / 260; scaleY = dpr * height / 260;
            clearFrames(); stillFrameNeeded = true;
        }
        resize();
        // SVG paths and font metrics do not depend on CSS size or DPR. Prepare once.
        const rows = prepareRows(svg, ctx);
        function queue() { if (!animationFrame && !phone.matches) animationFrame = requestAnimationFrame(draw); }
        function fallback() {
            clearTimeout(watchdog);
            worker?.terminate(); worker = null; ready = false; workerFailed = true;
            pendingSequence = 0; clearFrames(); stillFrameNeeded = true; queue();
        }
        // At most five ready phases in shared three-frame bitmaps, one packet in flight.
        // Pre-render exact
        // future phases so worker delivery jitter does not become display jitter.
        // This is a bounded frame buffer, not interpolation or a second animation clock.
        function pump(now = performance.now()) {
            if (!ready || pendingSequence || frames.length > 2 || phone.matches || reducedMotion.matches
                || document.hidden || !visible) return;
            if (!nextFrameTime) nextFrameTime = now + 4 * FRAME_INTERVAL;
            if (nextFrameTime < now - FRAME_INTERVAL) {
                nextFrameTime += Math.ceil((now - nextFrameTime) / FRAME_INTERVAL) * FRAME_INTERVAL;
            }
            const requestedFrames = Array.from({ length: 3 }, () => {
                const presentAt = nextFrameTime;
                nextFrameTime += FRAME_INTERVAL;
                return { presentAt, elapsedSeconds: (presentAt - startTime) / 1000 };
            });
            pendingSequence = ++sequence;
            watchdog = setTimeout(fallback, 5000);
            try { worker.postMessage({ type: 'frame', sequence: pendingSequence, epoch, frames: requestedFrames,
                width: canvas.width, height: canvas.height, scaleX, scaleY }); }
            catch (_) { fallback(); }
        }
        function startWorker() {
            if (worker || workerFailed || phone.matches || reducedMotion.matches || !scriptUrl
                || !window.Worker || !window.OffscreenCanvas || !OffscreenCanvas.prototype.transferToImageBitmap) return;
            try {
                const candidate = new Worker(scriptUrl); worker = candidate;
                watchdog = setTimeout(fallback, 5000);
                candidate.onerror = (event) => { event.preventDefault(); if (worker === candidate) fallback(); };
                candidate.onmessageerror = () => { if (worker === candidate) fallback(); };
                candidate.onmessage = ({ data }) => {
                    let retained = false;
                    try {
                        if (worker !== candidate) return;
                        if (data.type === 'ready') {
                            clearTimeout(watchdog); ready = true; pump(); queue();
                        } else if (data.type === 'frame') {
                            if (data.sequence !== pendingSequence) return;
                            pendingSequence = 0; clearTimeout(watchdog);
                            if (data.epoch === epoch && !phone.matches && !document.hidden && visible && !reducedMotion.matches) {
                                const packet = { remaining: data.frames.length };
                                data.frames.forEach((frame, index) => frames.push({
                                    ...frame, bitmap: data.bitmap, frameOffset: index * data.width, packet
                                }));
                                retained = true;
                            }
                            pump();
                        } else if (data.type === 'failed') fallback();
                    } catch (_) { fallback(); }
                    finally { if (!retained) data.bitmap?.close(); }
                };
                candidate.postMessage({ type: 'init', rows });
            } catch (_) { fallback(); }
        }
        function draw(currentTime) {
            animationFrame = 0;
            if (phone.matches) return;
            if (!reducedMotion.matches) queue();
            if (document.hidden || !visible) return;
            let frame = null;
            while (frames.length && frames[0].presentAt <= currentTime) {
                if (frame) releaseFrame(frame); frame = frames.shift();
            }
            // A delayed startup/worker response must not rewind a phase already
            // displayed by the fallback renderer. Keep drawing current phases instead.
            if (frame && (currentTime - frame.presentAt > 2 * FRAME_INTERVAL
                || frame.elapsedSeconds < lastPresentedSeconds)) {
                releaseFrame(frame); frame = null; workerPresented = false;
            }
            if (frame) {
                try {
                    renderFrame(ctx, rows, frame.elapsedSeconds, scaleX, scaleY, frame.bitmap, frame.frameOffset);
                    lastPresentedSeconds = frame.elapsedSeconds;
                    workerPresented = true; stillFrameNeeded = false;
                } catch (_) { fallback(); }
                finally { releaseFrame(frame); }
            }
            pump(currentTime);
            if (ready && workerPresented && !reducedMotion.matches) return;
            const delta = currentTime - lastFrameTime;
            if (!reducedMotion.matches && delta < FRAME_INTERVAL) return;
            if (reducedMotion.matches && !stillFrameNeeded) return;
            // Preserve the fraction of a 24 FPS interval on 60 Hz and other displays.
            lastFrameTime = currentTime - (delta % FRAME_INTERVAL);
            const elapsedSeconds = reducedMotion.matches ? 0 : (currentTime - startTime) / 1000;
            renderFrame(ctx, rows, elapsedSeconds, scaleX, scaleY);
            lastPresentedSeconds = elapsedSeconds;
            stillFrameNeeded = false;
        }
        function restart() {
            cancelAnimationFrame(animationFrame); animationFrame = 0;
            lastFrameTime = 0; stillFrameNeeded = true; clearFrames();
            if (!phone.matches) { resize(); startWorker(); queue(); }
        }
        if ('IntersectionObserver' in window) {
            new IntersectionObserver((entries) => {
                const nextVisible = entries.some(entry => entry.isIntersecting);
                if (visible !== nextVisible) { visible = nextVisible; clearFrames(); stillFrameNeeded = true; }
                if (visible) queue();
            }, { threshold: 0.01 }).observe(planet);
        }
        window.addEventListener('resize', () => { resize(); if (stillFrameNeeded) queue(); }, { passive: true });
        document.addEventListener('visibilitychange', () => { clearFrames(); stillFrameNeeded = true; if (!document.hidden) queue(); });
        phone.addEventListener('change', restart);
        reducedMotion.addEventListener('change', restart);
        restart();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initSphereCodeLoop);
    else initSphereCodeLoop();
})();
