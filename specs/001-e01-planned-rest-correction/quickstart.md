# Quickstart Validation Guide: E01 Planned Rest and Availability Correction

## Purpose

Validate the planned-time correction after implementation without treating the system as a timekeeping system. Scenarios use planned route and rest timestamps only.

## Prerequisites

- PHP 8.x and the project’s configured MySQL database.
- A test database or isolated CD containing representative drivers, routes, schedules, occurrences, and delays.
- Application timezone configured explicitly as `America/Sao_Paulo` or the approved deployment timezone.
- Existing behavioral test harness available, but no production data should be used for destructive validation.
- Review [`data-model.md`](data-model.md), [`temporal-availability.md`](contracts/temporal-availability.md), and [`gantt-projection.md`](contracts/gantt-projection.md) before execution.

## Validation sequence

### 1. Baseline compatibility

1. Load a legacy date-only `Folga` occurrence.
2. Confirm the API returns a day-level or legacy precision marker.
3. Confirm no invented start/end hours appear.
4. Confirm the existing day-level allocation block remains active.

Expected result: old records remain usable and are not silently reinterpreted as exact intervals.

### 2. Canonical route timing

Create planned scenarios with:

- start at `2026-09-11 23:20`;
- base duration `12h00`;
- planned delay `20m`;
- next candidate at `2026-09-12 22:40`.

Verify:

- effective end is `2026-09-12 11:40`;
- the 11-hour availability boundary is `2026-09-12 22:40`;
- a candidate before that boundary conflicts;
- a candidate exactly at that boundary is accepted under the current rule.

Expected result: complete validation and in-memory allocation agree.

### 3. Continuous rest overlap

Create an explicit planned rest interval from `2026-09-12 11:40` through `2026-09-13 11:40`.

Verify:

- a route starting during the interval is blocked;
- a route ending exactly at the interval start is not falsely rejected under `[start,end)` semantics;
- a route crossing midnight remains one continuous logical interval;
- weekly and daily projections render fragments linked to the same interval identity.

Expected result: rest is evaluated temporally rather than as a single date badge.

### 4. Delay consistency

Use one prior route with identical base timing in four paths:

- complete driver validation;
- automatic in-memory allocation;
- schedule edit propagation;
- delay registration/cascade.

Run once with zero delay and once with a delay that pushes the end across midnight.

Verify that all paths use the same effective end and produce the same conflict decision. Verify that delay is not added twice.

Expected result: no path allocates the driver before the delayed route’s effective availability.

### 5. D06 preservation

Use a driver with `folga_ref_data` and evaluate dates both before and after the reference date.

Verify independently:

- rotating-day calculation;
- six-consecutive-day limit;
- Sunday/28-day rule;
- automatic anticipation without re-anchoring.

Expected result: the correction does not change D06 business intent and exposes any pre-anchor behavior as a deterministic test result.

### 6. Gantt validation

Inspect weekly, daily, and monthly views for:

- overnight route;
- exact planned rest interval;
- legacy day-only occurrence;
- availability marker;
- delay alert.

Verify:

- weekly/daily views show continuous exact intervals and date-boundary fragments;
- legacy records are visibly day-level;
- monthly view remains compact and does not imply intraday precision;
- driver-rest and vehicle-stop visuals remain distinct;
- text/accessibility labels do not rely on color alone.

### 7. Aggregate forecast boundary

Run the monthly aggregate forecast and compare it with individual availability projections.

Verify that:

- aggregate capacity remains aggregate;
- individual driver availability is not inferred from aggregate saldo;
- any new individual endpoint identifies its scope and precision.

## Suggested automated scenario identifiers

- `E01-REST-LEGACY-01`
- `E01-ROUTE-MIDNIGHT-01`
- `E01-INTERJOURNEY-EXACT-11H`
- `E01-INTERJOURNEY-BELOW-11H`
- `E01-DELAY-ALLOCATION-EQUIVALENCE`
- `E01-DELAY-EDIT-EQUIVALENCE`
- `E01-DELAY-CASCADE-CHAIN`
- `E01-REST-CONTINUOUS-24H`
- `E01-REST-CROSS-MIDNIGHT`
- `E01-D06-PRE-ANCHOR`
- `E01-D06-ANTICIPATION-NO-REANCHOR`
- `E01-GANTT-PRECISION`
- `E01-FORECAST-SCOPE`

## Rollback validation

After a migration rollback or feature-flag disablement:

1. Existing daily occurrences remain readable.
2. Existing schedule assignment and status fields remain intact.
3. Legacy clients continue receiving their prior fields.
4. New interval fields may be absent, but no client should treat absence as an exact zero-duration interval.
5. No route or occurrence is deleted solely because it lacks explicit timing.
