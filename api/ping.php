<?php
// Lightweight keep-alive endpoint for external pingers (cron-job.org, UptimeRobot,
// etc.). Returns a tiny JSON payload so pingers don't get "output too large" errors.
// Any HTTP request to this file still resets Render's 15-minute idle timer.
header('Content-Type: application/json');
echo '{"ok":true}';
