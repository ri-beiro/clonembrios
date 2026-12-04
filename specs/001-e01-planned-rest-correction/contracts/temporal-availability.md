# Temporal Availability Contract

## Status

Proposed implementation contract. This document does not change the current API.

## Purpose

Provide one server-authoritative representation for planned route intervals, continuous planned rest, interjourney availability, conflict reasons, and precision metadata.

## Canonical calculation input

```json
{
  "driver_id": 42,
  "schedule_id": 981,
  "route_id": 17,
  "planned_date": "2026-09-11",
  "planned_departure": "23:20:00",
  "base_duration_seconds": 44400,
  "planned_delay_seconds": 1200,
  "application_timezone": "America/Sao_Paulo"
}
```

## Canonical calculation output

```json
{
  "schedule_id": 981,
  "driver_id": 42,
  "route_interval": {
    "starts_at": "2026-09-11T23:20:00-03:00",
    "ends_at": "2026-09-12T11:40:00-03:00",
    "interval_notation": "[start,end)",
    "base_duration_seconds": 44400,
    "planned_delay_seconds": 1200,
    "precision": "exact"
  },
  "interjourney": {
    "rule_code": "INTERJOURNEY_11H",
    "starts_at": "2026-09-12T11:40:00-03:00",
    "ends_at": "2026-09-12T22:40:00-03:00",
    "duration_seconds": 39600
  },
  "planned_rest_intervals": [],
  "available_from": "2026-09-12T22:40:00-03:00",
  "blocking_reasons": [],
  "precision": "exact"
}
```

## Conflict response

```json
{
  "available": false,
  "conflicts": [
    {
      "code": "INTERJOURNEY_11H",
      "source_schedule_id": 981,
      "starts_at": "2026-09-12T11:40:00-03:00",
      "ends_at": "2026-09-12T22:40:00-03:00",
      "candidate_starts_at": "2026-09-12T21:30:00-03:00",
      "message_key": "driver.rest.interjourney_insufficient"
    }
  ],
  "precision": "exact"
}
```

## Legacy fallback response

```json
{
  "available": false,
  "conflicts": [
    {
      "code": "LEGACY_DAY_BLOCK",
      "source_occurrence_id": 551,
      "source_date": "2026-09-12",
      "message_key": "driver.rest.legacy_day_block"
    }
  ],
  "precision": "legacy-day-only",
  "requires_explicit_interval": true
}
```

## Proposed endpoint surface

The implementation may extend existing endpoints or add versioned routes, but must preserve existing response fields for current consumers.

### `GET /api/escala/{id}/disponibilidade`

Returns the canonical projection for one assigned schedule and driver.

**Query parameters**

- `include_rest_intervals`: boolean, default `true`.
- `include_reasons`: boolean, default `true`.

**Requirements**

- Must identify timezone and precision.
- Must not expose actual clock-in/out data.
- Must separate driver availability from vehicle availability.

### `POST /api/escala/validar-disponibilidade`

Evaluates a candidate assignment without mutating the schedule.

**Request**

```json
{
  "driver_id": 42,
  "route_id": 17,
  "planned_date": "2026-09-12",
  "planned_departure": "22:40:00",
  "base_duration_seconds": 36000,
  "planned_delay_seconds": 0,
  "ignore_schedule_id": 981
}
```

**Requirements**

- Must use the same contract as manual validation and in-memory allocation.
- Must return rule-specific conflicts.
- Must not mutate assignments, occurrences, or delay records.

### Delay propagation result

Existing delay registration may retain its request shape. Its result must expose a deterministic propagation summary:

```json
{
  "root_schedule_id": 981,
  "evaluated_schedule_ids": [982, 983],
  "actions": [
    {
      "schedule_id": 982,
      "action": "reassigned",
      "driver_id": 44
    },
    {
      "schedule_id": 983,
      "action": "alert",
      "driver_id": null,
      "reason_code": "NO_AVAILABLE_DRIVER"
    }
  ],
  "traversal_policy": "affected-chain",
  "outcome": "alert"
}
```

## Compatibility rules

- Existing fields such as schedule date, departure time, duration, delay, driver, and status remain available.
- New fields are additive and nullable during rollout.
- Clients that do not understand interval fields continue to receive legacy day-level behavior.
- `precision` is mandatory in new temporal projections so clients cannot mistake fallback data for exact timestamps.
- Existing `Alerta` and `Extra Pendente` status meanings remain unchanged.
