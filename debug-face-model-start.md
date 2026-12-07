# Debug Session: face-model-start
- **Status**: [OPEN]
- **progress_status**: analyzed
- **Issue**: Face recognition initialization fails with a generic connection error on multiple devices.
- **Project Root**: `C:\Users\user\xampp\htdocs\Geo-lo`
- **Evidence Source**: Temporary HTTP Debug Server plus local and deployed browser tests.
- **Evidence Directory**: `C:\Users\user\AppData\Local\Temp\geolo-face-model-start`
- **Debug Server**: `http://127.0.0.1:7777/event`
- **Log File**: `C:\Users\user\AppData\Local\Temp\geolo-face-model-start\trae-debug-log-face-model-start.ndjson`
- **Reproduction**: On the worker login page, enter valid credentials, reach the face step, click the retry/verify button, and capture the model/script load sequence and any initialization exception.

## Reproduction Steps
1. Load the current worker login page over HTTPS or localhost.
2. Enter valid worker credentials to reach the face step.
3. Click the face verification button and capture the browser-side diagnostic events.

## Hypotheses & Verification
| ID | Hypothesis | Likelihood | Effort | Evidence |
|----|------------|------------|--------|----------|
| A | A stale page, service worker, or cached `face.js` is being served. | Medium | Low | REJECTED in tested local and deployed sessions: deployed page uses `geolo-v3`, and current face flow was loaded. Target-device cache remains unobserved. |
| B | The face-api script or one of its model files is blocked or fails to load. | High | Low | REJECTED in tested sessions: script, all three manifests, and all three weight shards loaded successfully. |
| C | The engine and models load, but model initialization or descriptor inference throws. | Medium | Low | REJECTED in tested sessions: all models initialized and a real face image produced a descriptor on both local and deployed pages. |
| D | The failure is specific to the affected device's camera/video-frame inference path. | Medium | Low | INCONCLUSIVE: the affected device camera path was not available for reproduction. |

## Log Evidence
### Pre-Fix Runtime Evidence
- HTTP collector startup and event probe succeeded; the event log is at the path recorded above.
- Local browser event lines 2-6: jsDelivr script loaded and all three face models completed initialization.
- Local browser event lines 11-12: descriptor inference on a real test face completed with `ok: true`.
- Deployed browser test: `GeoFace.ready()` returned `ok: true`; the network panel listed the engine, all three manifests, and all three shards with no failed requests.
- Deployed browser test: `GeoFace.describe()` on the same public test image returned `ok: true` with detection score `0.616`.
- The target-device camera-frame failure has not been reproduced, so this evidence does not establish the user's specific root cause.

## Verification Conclusion
The CDN, model initialization, and still-image descriptor inference are working in the tested local and deployed browsers. The user's reported failure is still unresolved; the best remaining hypothesis is an exception on the affected camera/video-frame path. The local login UI now includes the engine's returned diagnostic detail, but the deployed login page does not yet contain that change.

## Final Evidence Gate
- **Evidence Sources**: `C:\Users\user\AppData\Local\Temp\geolo-face-model-start\trae-debug-log-face-model-start.ndjson`; browser network/evaluation results for `http://localhost:8080/Geo-lo/frontend/login.html` and `https://geo-lo.onrender.com/app/login.html`.
- **progress_status**: analyzed; awaiting deployment and target-device diagnostic text.
- **Hypothesis Conclusions**: A REJECTED in tested sessions (target cache not observed); B REJECTED in tested sessions; C REJECTED in tested sessions; D INCONCLUSIVE pending the affected device's diagnostic detail.
