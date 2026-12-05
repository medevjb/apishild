<?php

// The dashboard is a separate Next.js app (apps/dashboard). This backend serves the
// JSON API (routes/api.php), Sanctum's /sanctum/csrf-cookie, the /up liveness and
// /ready readiness probes, and the owner-only Horizon UI. No web pages, no signup.
