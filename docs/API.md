# REST API

MSP Align has a REST API for automation tools (n8n, Zapier, Power Automate), AI agents, scripts and other systems.
It reads and changes planning data: clients, contacts, devices, projects, budgets, licensing, meetings, compliance,
alignment reviews, health scores, backups, service levels and vendors. JSON in and out.

**Alignment (2.3.0)** has its own scope, `alignment:read` / `alignment:write`. Keys made before 2.3.0 don't have it:
edit the key under Settings → API and tick Alignment.

**Compliance (2.57.0)**: controls list their `proofs` (documents and links), and
`GET /clients/{id}/compliance/{framework}/controls/{control}/history` lists who changed what. `document_id` stays as the
main document. (2.60.0) Controls have a `response` for the auditor, and `GET /clients/{id}/compliance/{framework}/reviews` lists the
finished yearly reviews.

**Vendors (2.10.0)** are read-only, with their own scope `vendors:read`: `GET /vendors` (each client's vendors as its
Vendors page shows them; `client_id`, `category`, `include_retired`, `updated_since`), `GET /vendors/{id}` and
`GET /vendor-templates`. Keys made before 2.10.0 don't have it: edit the key under Settings → API and tick Vendors.

**What changed (2.4.0):** `GET /clients/{id}/changes` returns what changed since the client's last completed business
review (or `?since=m<meeting id>` / `?since=YYYY-MM-DD`). It needs `clients:read`; each part (devices, projects,
alignment, compliance, licenses, backups, tickets) is included only when the key can read that area.

**Health score (2.5.0)** has its own scope, `health:read`. Keys made before 2.5.0 don't have it: edit the key under
Settings → API and tick Health score. `GET /clients/{id}/health` returns the score, band and each area's score;
an area's details (what pulls it down) come only when the key can also read that area. `GET /clients/{id}/health/history`
returns one entry per day (`?days=`, default 90).

The reference below is generated from the same route table and validation rules the API itself uses, so it always
matches the release it was built from. Your own server has the same reference under **Settings → API → API reference**,
and serves the machine-readable description at `https://<your server>/api/v1/openapi.json`.
[Download the OpenAPI description](https://mspalign.org/openapi.json) (OpenAPI 3.1) for this release.

## Getting started

1. **Turn it on:** Settings → API → **Turn on** (admins only; it's off on a new install).
2. **Create a key:** give it a name, the scopes it needs (read or write per area), and optionally limit it to some
   clients, set an expiry and a per-minute rate limit. The key (`msa_…`) is shown once; only a hash is kept.
3. **Call it:** the base URL is `https://<your server>/api/v1`.

```bash
export ALIGN_KEY="msa_…"
curl -s -H "Authorization: Bearer $ALIGN_KEY" https://align.example.com/api/v1
curl -s -H "Authorization: Bearer $ALIGN_KEY" "https://align.example.com/api/v1/devices?attention=true&per_page=20"
```

- **n8n, Zapier, Power Automate:** an HTTP Request step with the header `Authorization` = `Bearer msa_…`.
- **AI agents:** give them the OpenAPI description and a key with only the scopes they need.
- **Every change** is in the audit log under the key's name, and every request in the key's 30-day request log.
- A key stops working when the admin who created it is disabled or is no longer an admin.

## Ids

- `id` is MSP Align's own id for a record: a number.
- **Ids from your PSA are text** (since 2.0): `psa_id` on clients, contacts and licenses, and `psa_asset_id` on
  devices, for example `"57"` for ITFlow. A PSA that uses other kinds of ids (GUIDs, for example) fits the same field.
- The older `itflow_*` fields (`itflow_client_id`, `itflow_contact_id`, `itflow_asset_id`, …) are still there, as
  numbers, so integrations written for 1.x keep working.

> **Upgrading an integration from 1.x:** before 2.0, `psa_id` was a number for ITFlow (`57`); now it is text (`"57"`).
> If a flow or script compares `psa_id` with a number, compare it as text or use the `itflow_*` field instead.

## Compatibility

The API is versioned in its path (`/api/v1`). From 2.0 on, changes to v1 only add things: new endpoints, new fields in
responses and new optional fields in requests. Ignore fields you don't know, rather than failing on them. Anything that
would break an integration will come as a new version (`/api/v2`), announced in [What's new](../README.md#whats-new),
with v1 kept alongside it.

<!-- api-reference -->
