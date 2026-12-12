# ADR 0001: API-first backend

- Status: Accepted
- Date: 2026-12-12

## Context

The Backend Engineer role brief explicitly assigns this repository the backend API and core engine. Separate web and mobile clients consume the API. Building a customer-facing Blade interface in this repository would spend the three-day assessment window on work outside the assigned deliverable.

## Decision

- Treat Laravel as an API-first modular monolith.
- Expose versioned JSON endpoints under `/api/v1`.
- Use Laravel Sanctum personal access tokens for bearer-authenticated clients.
- Keep domain/application services independent of HTTP controllers and provider SDKs.
- Use explicit request validation and API resources; do not return Eloquent models wholesale.
- Keep the existing Laravel web routes only for framework/system compatibility and any small operational utilities. Do not expand the customer Blade UI as part of the backend assessment.
- Keep the API contract in `docs/api/openapi.yaml`.

## Consequences

- Separate frontend/mobile clients can integrate against the versioned contract.
- API route names use the `api.v1.*` namespace to avoid collisions with Laravel web route names.
- Email verification and password reset are available through API-compatible flows.
- CORS, production token policy, database concurrency and provider callback security still require environment-specific configuration and tests.
