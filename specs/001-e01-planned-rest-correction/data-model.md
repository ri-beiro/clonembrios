# Data Model: E01 Planned Rest and Availability Correction

## Design boundary

This model describes the target implementation contract. It does not alter [`database.sql`](../../database.sql) or any production table during planning.

## Entity: Planned Route Interval

Logical representation of one planned driver route.

| Field | Type | Required | Description |
|---|---|---:|---|
| `schedule_id` | integer | yes | Existing `escalas_MBEscala.id`. |
| `driver_id` | integer | yes for driver decisions | Existing driver assignment. Null is allowed for pending/unassigned schedules. |
| `route_id` | integer | yes | Existing route reference. |
| `planned_start` | timezone-aware timestamp in application timezone | yes | `data_escala` plus effective planned departure time. |
| `base_duration_seconds` | integer | yes | Duration derived from manual or route estimate, normalized once. |
| `planned_delay_seconds` | integer | yes | `atraso_minutos * 60`; defaults to zero when absent. |
| `effective_end` | timezone-aware timestamp | yes | `planned_start + base_duration + planned_delay`. |
| `is_overnight` | boolean | yes | Existing pernoite behavior, retained as a route attribute. |
| `source_precision` | enum | yes | `exact`, `legacy-derived`, or `unknown`, indicating whether timing was explicit or defaulted. |

### Invariants

- `effective_end` is later than `planned_start` for a positive-duration route.
- Planned delay is applied exactly once.
- The interval is half-open: `[planned_start, effective_end)`.
- A route may cross midnight and month-end without being split in the canonical model.

## Entity: Required Interjourney Rest

Derived constraint after a planned route.

| Field | Type | Required | Description |
|---|---|---:|---|
| `route_schedule_id` | integer | yes | Source schedule. |
| `rest_start` | timestamp | yes | Equal to route `effective_end`. |
| `rest_end` | timestamp | yes | `rest_start + 11 hours` unless a separately approved rule applies. |
| `duration_seconds` | integer | yes | Current default is `39600`. |
| `rule_code` | enum | yes | `INTERJOURNEY_11H`. |

### Invariants

- This constraint is not a D06 occurrence and not a weekly rest interval.
- A next route beginning at exactly `rest_end` satisfies the current boundary rule.

## Entity: Planned Rest Interval

Continuous planned driver blocking interval.

| Field | Type | Required | Description |
|---|---|---:|---|
| `rest_interval_id` | integer or external identifier | implementation choice | Stable identity for the interval. |
| `driver_id` | integer | yes | Driver subject to the block. |
| `source_occurrence_id` | integer nullable | recommended | Link to `ocorrencias_MBEscala` where applicable. |
| `source_type` | enum | yes | `Folga`, `Folga Semanal`, `AnticipatedFolga`, `DSR`, or future explicitly approved type. |
| `starts_at` | timestamp | yes for explicit interval | Continuous start. |
| `ends_at` | timestamp | yes for explicit interval | Continuous end, strictly after start. |
| `duration_seconds` | integer derived | yes | `ends_at - starts_at`; not an independent source of truth. |
| `is_legacy_day_only` | boolean | yes | True when only date-level data exists. |
| `source_date` | date nullable | compatibility | Original occurrence date for legacy fallback. |
| `observance_status` | enum | yes | `planned`, `legacy-fallback`, or `superseded`. |

### Invariants

- Explicit intervals use `[starts_at, ends_at)`.
- An explicit interval may span dates.
- Legacy day-only records remain readable but do not receive invented hours.
- The model must not label an interval as 35-hour DSR without an approved rule and source data.

## Entity: Driver Availability Projection

Derived read model; not necessarily persisted.

| Field | Type | Required | Description |
|---|---|---:|---|
| `driver_id` | integer | yes | Driver. |
| `available_from` | timestamp nullable | yes when route context exists | Earliest planned timestamp after all applicable constraints. |
| `blocking_reasons` | array | yes | Rule codes and source identifiers contributing to the result. |
| `source_schedule_id` | integer nullable | context | Route that produced the projection. |
| `precision` | enum | yes | `exact`, `legacy-day-only`, or `aggregate`. |
| `calculated_at` | timestamp | yes for observability | Calculation timestamp, not a business event. |

### Invariants

- Availability is derived from route end plus applicable constraints, not from a single calendar flag.
- A legacy day-only occurrence may produce a conservative day-level blocking result but not a fabricated exact timestamp.
- Vehicle availability is a separate projection and must not be merged into this entity.

## Entity: Delay Propagation Chain

Operational computation record or in-memory structure for deterministic propagation.

| Field | Type | Required | Description |
|---|---|---:|---|
| `root_schedule_id` | integer | yes | Schedule whose delay or timing changed. |
| `candidate_schedule_ids` | ordered list | yes | Future schedules selected by deterministic date/start ordering. |
| `evaluated_schedule_ids` | ordered list | yes | Candidates actually re-evaluated. |
| `replacement_actions` | ordered list | yes | Reassignment, alert, or pending outcome. |
| `traversal_policy` | enum | yes | `affected-chain` preferred; any bounded policy must be explicit. |
| `outcome` | enum | yes | `stable`, `partial`, or `alert`. |

## Relationships

```mermaid
flowchart LR
    S[Planned schedule] --> R[Planned route interval]
    R --> I[Interjourney 11h constraint]
    R --> A[Driver availability projection]
    O[Occurrence] --> F[Planned rest interval]
    F --> A
    R --> C[Delay propagation chain]
    D[D06 rotation state] --> A
    V[Vehicle schedule] -. separate resource model .-> V2[Vehicle projection]
```

## Legacy compatibility mapping

1. Existing `ocorrencias_MBEscala` records with `data` and blocking `tipo` remain valid.
2. Explicit interval fields or a linked interval record take precedence when present.
3. When no explicit times exist, the read model marks precision as `legacy-day-only` and preserves current date-level blocking behavior.
4. Historical records are not backfilled with guessed midnight or shift-specific times.
5. New UI flows must make the distinction between exact interval and day-only occurrence visible.

## State transitions

### Planned rest interval

```text
legacy-day-only -> explicit-planned
explicit-planned -> superseded
legacy-day-only -> superseded
```

Transitions must preserve source occurrence identity and auditability.

### Delay propagation

```text
stable -> partial       when a bounded or incomplete chain is explicitly reported
stable -> alert         when a future route cannot be safely assigned
partial -> stable       only after all affected schedules are reconciled
partial -> alert        when reconciliation leaves an unresolved conflict
```

## Validation rules

- Reject explicit intervals where `ends_at <= starts_at`.
- Reject route intervals with negative duration or negative delay.
- Normalize fractional route hours to integer seconds once at the contract boundary.
- Require one configured application timezone for date-plus-time construction.
- Require deterministic ordering by planned start and schedule identity for propagation.
- Keep `INTERJOURNEY_11H`, D06 rotation, six-day limit, Sunday/28-day rules, and planned rest as independently reported reasons.
