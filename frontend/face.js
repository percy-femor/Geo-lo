/**
 * GeoFace — the browser half of face recognition.
 *
 * Loads face-api.js from a CDN on demand, then turns a camera frame into the same
 * 128-value face embedding the server expects. The image never leaves the device; only
 * the embedding (128 numbers) is posted, and the server decides whether it matches the
 * face on file. This is what makes recognition reliable where hashing raw pixels was not.
 *
 * Usage:
 *   await GeoFace.ready();                       // load engine + models (call once)
 *   const r = await GeoFace.describe(videoEl);   // { ok, descriptor } or { ok:false, reason }
 *   GeoFace.failureMessage(r.reason)             // human wording, mirrors the server
 */
(function () {
    'use strict';

    var VERSION = '1.7.15';
    // Two independent CDNs for the same build. If the primary is blocked or unreachable
    // (captive portal, regional block, flaky network), the loader falls back to the other
    // before giving up — so a single CDN hiccup no longer kills face recognition.
    var BASES = [
        'https://cdn.jsdelivr.net/npm/@vladmandic/face-api@' + VERSION + '/',
        'https://unpkg.com/@vladmandic/face-api@' + VERSION + '/'
    ];

    var MESSAGES = {
        no_face: 'No face detected. Look straight at the camera in good light and keep your whole face in the frame.',
        invalid_face: 'No face detected. Look straight at the camera in good light and keep your whole face in the frame.',
        multiple_faces: 'More than one face is visible. Make sure only you are in front of the camera.',
        model_error: 'Face recognition could not start on this device. Check your connection and try again.',
        mismatch: 'That face did not match the one on file. Face the camera in good light and try again, or ask your admin to reset your face.',
        liveness_failed: 'We could not confirm that you are a live person. Face the camera in good light and slowly turn your head to one side and then the other, then try again.'
    };

    var modelsPromise = null;

    function loadScript(base) {
        return new Promise(function (resolve, reject) {
            if (window.faceapi) { resolve(); return; }
            var script = document.createElement('script');
            script.src = base + 'dist/face-api.js';
            script.async = true;
            script.onload = function () {
                window.faceapi ? resolve() : reject(new Error('face-api did not initialise'));
            };
            script.onerror = function () { reject(new Error('Could not load the face engine from ' + base)); };
            document.head.appendChild(script);
        });
    }

    // Loads the script and its three model shards from one CDN. Models are heavy
    // (a few MB), so a successful load is remembered for the lifetime of the page.
    function loadFromBase(base) {
        return loadScript(base).then(function () {
            var api = window.faceapi;
            var modelUrl = base + 'model/';
            return Promise.all([
                api.nets.tinyFaceDetector.loadFromUri(modelUrl),
                api.nets.faceLandmark68TinyNet.loadFromUri(modelUrl),
                api.nets.faceRecognitionNet.loadFromUri(modelUrl)
            ]);
        });
    }

    function loadModels() {
        if (modelsPromise) return modelsPromise;
        // Try each CDN in turn; keep the last error so the caller (and the console) can
        // see why every origin failed instead of a blanket "model_error".
        function attempt(index) {
            return loadFromBase(BASES[index]).catch(function (error) {
                if (index < BASES.length - 1) {
                    if (window.console && console.warn) console.warn('GeoFace: ' + BASES[index] + ' failed, trying the next CDN —', error && error.message);
                    return attempt(index + 1);
                }
                throw error;
            });
        }
        modelsPromise = attempt(0).catch(function (error) {
            modelsPromise = null; // allow a later retry
            if (window.console && console.error) console.error('GeoFace: all CDNs failed —', error);
            throw error;
        });
        return modelsPromise;
    }

    // The score threshold is deliberately low. Budget Android front cameras and indoor
    // light push the detector's confidence down, so a real face often scores just under
    // face-api's default 0.5 (and under our old 0.4), and liveness then times out with
    // "No face detected". 0.25 lets a dim, slightly soft face through without adding any
    // work per frame — the network cost at this input size is unchanged, so this does not
    // make login any slower.
    function detectorOptions() {
        return new window.faceapi.TinyFaceDetectorOptions({ inputSize: 320, scoreThreshold: 0.25 });
    }

    // Compiles the detector pipeline ahead of the first check-in by running one inference
    // on a tiny blank canvas. "Not used for a long time" always lands the worker on a fresh
    // page (the app signs them out after 30 idle minutes), and on a fresh page the first
    // real inference stalls for seconds while WebGL builds its shaders — exactly the frame
    // the first liveness check would otherwise be stuck waiting on. Warming here moves that
    // one-off cost off the check-in path.
    async function warmup() {
        await loadModels();
        try {
            var canvas = document.createElement('canvas');
            canvas.width = 128;
            canvas.height = 128;
            await window.faceapi.detectAllFaces(canvas, detectorOptions()).withFaceLandmarks(true);
        } catch (e) {
            // A warm-up failure is not fatal — the real check tries again and reports it.
        }
    }

    // Runs detection + alignment + embedding over a <video>/<canvas>/<img>.
    async function describe(input) {
        var api = window.faceapi;
        if (!api) return { ok: false, reason: 'model_error' };
        var results = await api
            .detectAllFaces(input, detectorOptions())
            .withFaceLandmarks(true)
            .withFaceDescriptors();
        if (!results || results.length === 0) return { ok: false, reason: 'no_face' };
        if (results.length > 1) return { ok: false, reason: 'multiple_faces' };
        return {
            ok: true,
            descriptor: Array.prototype.slice.call(results[0].descriptor),
            score: results[0].detection.score
        };
    }

    // Liveness --------------------------------------------------------------
    // This build has no anti-spoofing model, so liveness is proven by motion: the worker
    // must turn their head to one side and then the other. A printed photo or a frozen
    // screen cannot follow the prompt, while a live person passes in a second or two.
    // It runs on the live camera feed *before* the frame is captured for recognition.
    var LIVENESS = {
        timeoutMs: 15000,
        sampleMs: 120,
        settleSamples: 3,
        turn: 0.06      // each way, as a fraction of the face-box width
    };

    function sleep(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    // A single detection pass is raced against a short timer. If the engine ever stalls
    // (a dropped camera frame, a lost GPU context, a phone that was just backgrounded),
    // the race resolves null and the liveness loop keeps ticking instead of freezing
    // forever on a promise that never settles.
    var DETECT_TIMEOUT_MS = 2000;
    // The very first inference on a freshly opened page is much slower than the rest: the
    // WebGL backend compiles its shaders and allocates buffers on that first pass. Giving
    // the first pass a longer budget stops a cold engine (the "system not used for a long
    // time" case, which always starts from a fresh page) from timing out before it runs.
    var DETECT_TIMEOUT_FIRST_MS = 6000;

    function detectOnce(input, timeoutMs) {
        return Promise.race([
            Promise.resolve(
                window.faceapi.detectAllFaces(input, detectorOptions()).withFaceLandmarks(true)
            ).catch(function () { return null; }),
            sleep(timeoutMs || DETECT_TIMEOUT_MS).then(function () { return null; })
        ]);
    }

    // How far the nose sits from the centre of the face box, as a fraction of its width.
    // Turning the head slides the nose sideways, so this is a cheap yaw reading.
    function noseOffset(result) {
        var landmarks = result.landmarks;
        var nose = landmarks && landmarks.getNose ? landmarks.getNose() : null;
        var point = (nose && nose[3]) || (landmarks && landmarks.positions && landmarks.positions[30]);
        var box = result.detection && result.detection.box;
        if (!point || !box || !box.width) return null;
        return (point.x - (box.x + box.width / 2)) / box.width;
    }

    async function verifyLiveness(input, options) {
        options = options || {};
        const onProgress = options.onProgress || function () {};
        const timeoutMs = options.timeoutMs || LIVENESS.timeoutMs;
        if (!window.faceapi) return { ok: false, reason: 'model_error' };

        const started = Date.now();
        let baseline = null;
        let lowest = null;
        let highest = null;
        let samples = 0;
        // The hint is carried across frames instead of being rebuilt every pass. A single
        // frame the detector drops must not wipe an instruction the worker is already
        // following — that is what made the prompt flap back to "look straight" mid-turn
        // and left the worker holding still while the check waited for a head turn.
        let hint = 'Face the camera in good light and fill the frame with your face.';
        // A cancelled modal flips shouldStop() to true, so the loop ends at once instead of
        // keeping the camera busy and the Start button locked until the 15s timeout.
        const shouldStop = options.shouldStop || function () { return false; };

        function report(progress) {
            onProgress({ progress: progress || 0, hint: hint });
        }
        report(0);
        if (shouldStop()) return { ok: false, reason: 'aborted' };

        let firstPass = true;
        while (Date.now() - started < timeoutMs) {
            const results = await detectOnce(input, firstPass ? DETECT_TIMEOUT_FIRST_MS : DETECT_TIMEOUT_MS);
            firstPass = false;
            if (shouldStop()) return { ok: false, reason: 'aborted' };
            const result = results && results.length ? results[0] : null;
            const offset = result ? noseOffset(result) : null;

            if (offset !== null) {
                samples++;
                if (samples <= LIVENESS.settleSamples) {
                    // Average the resting pose only while the worker holds still; every
                    // later frame widens the excursion we have seen in both directions.
                    baseline = baseline === null ? offset : (baseline * (samples - 1) + offset) / samples;
                    lowest = lowest === null ? baseline : Math.min(lowest, baseline);
                    highest = highest === null ? baseline : Math.max(highest, baseline);
                    hint = 'Hold still a moment while we find your face…';
                    report(0);
                } else {
                    lowest = Math.min(lowest, offset);
                    highest = Math.max(highest, offset);
                    const left = Math.max(0, baseline - lowest);   // turned one way
                    const right = Math.max(0, highest - baseline); // turned the other way
                    const settled = samples > LIVENESS.settleSamples + 2;
                    const passed = settled && left >= LIVENESS.turn && right >= LIVENESS.turn;
                    hint = passed
                        ? 'Thank you — holding your image now.'
                        : (left >= LIVENESS.turn || right >= LIVENESS.turn)
                            ? 'Good — now slowly turn your head the other way.'
                            : 'Slowly turn your head to one side, then the other.';
                    report(passed ? 1 : Math.min(1, (left + right) / (LIVENESS.turn * 2)));
                    if (passed) return { ok: true, samples: samples, detection: result.detection };
                }
            } else if (samples === 0 && (Date.now() - started) > 2000) {
                // Only coach the framing when no face has ever been found — if a face was
                // seen before, a dropped frame keeps the current instruction on screen.
                hint = 'No face yet — move to brighter light, hold the phone steady and fill the frame with your face.';
                report(0);
            }
            await sleep(LIVENESS.sampleMs);
            if (shouldStop()) return { ok: false, reason: 'aborted' };
        }
        return { ok: false, reason: samples > 0 ? 'liveness_failed' : 'no_face' };
    }

    // Turns an already-detected face into a 128-value embedding WITHOUT running the
    // detector again. verifyLiveness has just located the face, so re-detecting it with
    // describe() would waste a full detection + landmark pass on the frame the worker is
    // waiting on. This reuses that work and only runs the recognition step.
    async function descriptorFromDetection(input, detection) {
        var api = window.faceapi;
        if (!api || !api.extractFaceTensors || !detection) throw new Error('descriptor reuse unavailable');
        var tensors = await api.extractFaceTensors(input, [detection]);
        try {
            var descriptor = await api.nets.faceRecognitionNet.computeFaceDescriptor(tensors[0]);
            return Array.prototype.slice.call(descriptor);
        } finally {
            tensors.forEach(function (t) { try { t.dispose(); } catch (e) {} });
        }
    }

    window.GeoFace = {
        ready: loadModels,
        // Loads the models and runs one throwaway inference so the engine is already warm
        // before the first check-in. Callers use it as fire-and-forget.
        warmup: async function () {
            try { await warmup(); return true; }
            catch (e) { return false; }
        },
        failureMessage: function (reason) {
            return MESSAGES[reason] || MESSAGES.mismatch;
        },
        describe: async function (input) {
            try {
                await loadModels();
                return await describe(input);
            } catch (error) {
                return { ok: false, reason: 'model_error', detail: String((error && error.message) || error) };
            }
        },
        // Builds the embedding from a face liveness already found, skipping the second
        // detection pass. Callers fall back to describe() when this is unavailable.
        describeDetection: async function (input, detection) {
            try {
                await loadModels();
                return { ok: true, descriptor: await descriptorFromDetection(input, detection) };
            } catch (error) {
                return { ok: false, reason: 'model_error', detail: String((error && error.message) || error) };
            }
        },
        // Confirms a live person is in front of the camera before the frame is captured.
        verifyLiveness: async function (input, options) {
            try {
                await loadModels();
                return await verifyLiveness(input, options);
            } catch (error) {
                return { ok: false, reason: 'model_error', detail: String((error && error.message) || error) };
            }
        }
    };
})();
