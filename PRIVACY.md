# Birkly CMS — Ops telemetry and feedback data

This document describes what a self-hosted Birkly installation may send to Birkly Ops (`ops.birkly.cloud`) when optional platform telemetry is enabled. It applies to the open-source CMS core, not your public site analytics (which stay on your server).

## Telemetry toggle

- **Setting:** `settings/platform.json` → `ops_telemetry_enabled` (default **true**), or **Settings → System → Ops telemetry**.
- When **off**, the CMS does **not** call the Ops installation register endpoint. CMS update checks use only your **version** and **release channel** (no installation id).
- Turning telemetry off does not disable the in-admin **Feedback** widget; see below.

## When telemetry is on — installation register (periodic)

Sent to Ops when an admin loads the CMS (throttled, about every six hours) or when provisioning a feedback relay secret:

| Field | Purpose |
|-------|---------|
| `installation_id` | Pseudonymous install id (`inst_…` persisted on first register, or a legacy id when one was already in use) |
| `cms_version` | Installed CMS version |
| `channel` | Release channel (`alpha`, `beta`, `stable`) |
| `program_tier` | Alpha/beta program label |
| `last_seen` | UTC timestamp |
| `public_site_mode` | How the public site is served (no public URL in this payload) |
| `delivery_health_summary` | Coarse delivery check result |

**Not sent:** HTTP `Host`, public CMS base URL, or full URLs of your site.

The request may include an HMAC signature when a per-install relay secret is already stored.

## When telemetry is on — update check

HTTP GET to releases/check with query parameters:

- `version` — current CMS version
- `channel` — release channel  
- `installation_id` — same id as registration (omitted when telemetry is off)

## Feedback relay (user-initiated)

When an admin submits **Feedback**, the CMS may relay the report to Ops if a relay URL is configured and a relay secret exists (provisioned via register when telemetry is on).

Typical payload:

- `install_id` — same as `birkly_ops_registration_install_id()` (not your hostname)
- `feedback` — title, description, category, type, **admin path only** for page context (no hostname), browser user-agent, optional screenshots
- `submitted_at` — UTC timestamp

**Email address:** included in the relay payload **only if** the submitter enables the contact/follow-up option in the feedback form. Otherwise no account email is sent to Ops.

## Install identity (no regeneration)

- If `settings/installation.json` already has an `inst_…` id, that id is kept.
- On first successful Ops register, the CMS stores `install_id` in `settings/platform.json` together with the feedback relay secret so register, update checks, and feedback all use the same id.
- Legacy installs that stored a relay secret **before** `install_id` was persisted may still use the old **project-host** style id until you set `install_id` manually; the CMS does not rename Ops records automatically.

## Related

- Product-wide policies: [Birkly Marketplace privacy](https://marketplace.birkly.cloud/legal/privacy) (purchases and Hub).
- Security contact: [SECURITY.md](SECURITY.md).