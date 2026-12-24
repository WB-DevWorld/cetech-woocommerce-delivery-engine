# Primary Development Environment

> **Mostly history.** The site facts below are from August and September 2026. To set up a computer, use the [development guide](engineering/DEVELOPMENT_GUIDE.md). What runs where today is in [STATUS_CURRENT.md](STATUS_CURRENT.md).

**Environments on 22 September 2026:**
- `https://training.cetechbpa.com` is the currently authorized shared physical-QA/training environment. It runs `1.0.0-dev.attention-count.1`, schema `6`, after Issue #32 physical QA PASS.
- `https://flairoc.com/intl/` remains an important CETECH reference/target environment with historical Stage 0B evidence, but the post-RC.12 candidate stream has **not** been promoted there.
- Neither training installation nor FLAIROC historical qualification is production promotion. Pilot/production writes require separate explicit authorization.

**Primary local/QA runtime:** PHP **8.5.x** (CETECH production target). See `docs/PHP-RUNTIME-POLICY.md` and `docker/php85-qa/`.

Do not qualify a CETECH release only on PHP 8.3/8.4. Isolated qualification must be able to reproduce PHP 8.5, current supported WordPress, current supported WooCommerce, and MariaDB 11.4 (current isolated-qualification database until production names a different version).

**Purpose:**
Provide controlled local/CI qualification plus explicitly authorized shared-environment QA without making any one hostname part of product architecture.

**Portability:**  
The Delivery Engine must remain a reusable WooCommerce plugin. It must **not** depend on the hostname, theme, currency, country, products, suppliers, origins, or configuration of this environment. Do not hardcode `flairoc.com` (or any store hostname) into core business logic, resolvers, rates, or shipping behaviour. Site-specific credentials and test fixtures belong in local environment configuration and documentation only.

**Training environment history:**
`https://training.cetechbpa.com` was blocked by Cloudflare HTTP 525 during an earlier 2026-08-10 staging attempt, but later recovered and became the active shared physical-QA/training surface used through RC.12 and post-RC.12 candidate verification. Treat older “former staging target” language as historical only.

**FLAIROC history:**
The Stage 0B facts below remain historical qualification evidence for `https://flairoc.com/intl/`; they are not a statement that the latest post-RC.12 candidate is deployed there.

**Credentials:**  
Do not store passwords, application passwords, API keys, tokens, cookies, or other secrets in this document. Use a local gitignored `.env.local` (or equivalent) for agent/developer access.

Typical local keys (names only): `FLAIROC_BASE_URL` / `FLAIROC_WP_ADMIN_URL`, `FLAIROC_WP_USERNAME`, `FLAIROC_WP_APP_PASSWORD`, optional WooCommerce `WC_CONSUMER_KEY` / `WC_CONSUMER_SECRET`.

**Environment facts (Stage 0B final, 2026-08-10):**  
- WordPress **7.0.3**; WooCommerce **11.0.0** (DB **11.0.0**); PHP **8.5.5**; table prefix `flagh_`  
- HPOS enabled; classic checkout; Woodmart Child / Woodmart 8.5.7  
- WP Rocket + Redis Object Cache active; WPML/WCML/WCFM/WoodMart present  
- Delivery Engine `1.0.0-rc.1` active; schema `cetech_de_db_version=2`  
- Stage 0B **VERIFIED**: customer/runtime flags OFF (dormant storefront), COD OFF, Code Snippets not executing  
- Application Password authentication works for authenticated REST (except Nginx-blocked `users/me` path)  
- Delivery Engine has no V1 public REST config API — prefer wp-admin for flag/config changes; do not reactivate Code Snippets for Stage 0B leftovers 

**REST automation notes (non-secret):**  
- WooCommerce REST with consumer keys works for commerce inventory and payment gateway toggles.  
- WordPress Application Password Basic auth works for plugins/settings/posts and (when healthy) authenticated admin-capable routes.  
- `/wp-json/wp/v2/users/me` may still return Nginx 403 under the user-enumeration rule; use other authenticated endpoints for health checks.  
- Cloudflare managed challenge still blocks automated `wp-login.php` / wp-admin HTML for this agent.  
- Delivery Engine has no V1 public REST config API — flag/config writes need wp-admin UI or a disposable capability-gated bridge (never Code Snippets after the Stage 0B outage).

**Code Snippets (Stage 0B incident):**  
Disabled at filesystem level as `code-snippets.disabled` after a temporary one-shot snippet caused HTTP 500. **Do not reactivate** until its residual Stage 0B snippet records are removed. Residual disabled files/DB rows are not a Stage 0B verification blocker while not executing.

**Deferred infrastructure:**  
Redis key namespace / prefix / database isolation hardening was observed as undefined (`WP_REDIS_PREFIX`, `WP_CACHE_KEY_SALT`, `WP_REDIS_DATABASE`) and is **deferred by project owner** — not a Stage 0B verification blocker unless cross-installation contamination is proven.

Related:  
See `docs/POST-RC-BASELINE-VERIFICATION.md` for Stage 0 / Stage 0A / Stage 0B verification results against this environment.  
See `docs/PHP-RUNTIME-POLICY.md` for supported PHP 8.3–8.5.x (minimum 8.3; CETECH production 8.5.x). Isolated PHP 8.5 Compose: `docker/php85-qa/`.
