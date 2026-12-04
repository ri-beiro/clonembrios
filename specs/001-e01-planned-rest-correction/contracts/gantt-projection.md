# Gantt Projection Contract

## Status

Proposed UI/read-model contract. It does not change [`js/app.js`](../../js/app.js) during planning.

## Purpose

Ensure weekly, daily, and monthly visualizations communicate the same planned temporal model as the server while preserving their different precision levels.

## Common projection fields

```json
{
  "driver_id": 42,
  "date": "2026-09-12",
  "timezone": "America/Sao_Paulo",
  "items": [],
  "precision": "exact",
  "scope": "driver"
}
```

Each item must identify its type:

- `route`: planned route occupancy.
- `interjourney`: derived 11-hour rest after a route.
- `planned_rest`: explicit continuous rest interval.
- `legacy_day_block`: date-only fallback occurrence.
- `availability_marker`: derived next-available timestamp.
- `alert`: unresolved or partial propagation result.

## Route item

```json
{
  "type": "route",
  "schedule_id": 981,
  "starts_at": "2026-09-11T23:20:00-03:00",
  "ends_at": "2026-09-12T11:40:00-03:00",
  "label": "Rota 17",
  "status": "Confirmada",
  "overnight": true,
  "planned_delay_seconds": 1200
}
```

## Rest item

```json
{
  "type": "planned_rest",
  "rest_interval_id": 551,
  "starts_at": "2026-09-12T11:40:00-03:00",
  "ends_at": "2026-09-13T11:40:00-03:00",
  "source_type": "Folga Semanal",
  "precision": "exact",
  "is_legacy_day_only": false
}
```

## Availability marker

```json
{
  "type": "availability_marker",
  "available_from": "2026-09-13T11:40:00-03:00",
  "source_schedule_id": 981,
  "reasons": ["INTERJOURNEY_11H", "PLANNED_REST"]
}
```

## View requirements

### Weekly view

- Render route intervals and planned-rest intervals on the driver timeline.
- Split visual fragments at date boundaries while preserving the original interval identity.
- Display legacy day-only blocks as day-level blocks or badges with an explicit precision indicator.
- Display an availability marker only when the server supplies an exact or clearly bounded projection.

### Daily view

- Render the 24-hour ruler using the application timezone.
- Render overnight continuation fragments from the canonical interval, not by independently re-deriving duration.
- Show planned rest as a temporal block when exact; show a date-level fallback when legacy-only.
- Display conflict reason details in the existing audit/drawer interaction rather than relying on color alone.

### Monthly view

- Remain a compact day-level view unless a future endpoint supplies an approved intraday projection.
- Use dots/badges for routes, rest, and alerts with separate semantic classes.
- Do not render a dot as evidence of exact driver availability.
- Expose scope metadata such as `day-level` or `aggregate` to accessibility text and tooltips.

## Accessibility and semantics

- Color is supplementary; every rest, alert, and availability marker needs text or an accessible label.
- Labels must distinguish driver rest from vehicle stoppage.
- Time labels must include local date when an interval crosses midnight.
- Legacy precision must be communicated as “day-level” rather than presented as an exact time.

## Backward compatibility

- Existing route cards and status labels remain usable when new interval fields are absent.
- Existing occurrence badges remain available for date-only records.
- New rendering must tolerate an empty interval collection and unknown future item types.
