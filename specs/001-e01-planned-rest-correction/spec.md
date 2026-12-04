# Feature Specification: E01 Planned Rest and Availability Correction

**Feature Branch**: `001-e01-planned-rest-correction`
**Created**: 2026-09-11
**Status**: Draft for implementation planning
**Input**: Confirmed E01 audit of planned driver rest by schedule time

## User Scenarios & Testing

### User Story 1 - Predict the next planned driver availability

As a schedule planner, I need the system to calculate a driver's planned route end, applicable rest interval, and next planned availability as continuous timestamps so that a subsequent route is accepted or rejected against the real planned timeline rather than only against calendar dates.

**Acceptance Scenarios**

1. **Given** a planned route with a start timestamp and estimated duration, **when** its planned end is calculated, **then** the result is a timestamp that can cross midnight.
2. **Given** a route with planned delay minutes, **when** its effective planned end is calculated, **then** the delay is included exactly once in the end timestamp.
3. **Given** a route end and an 11-hour interjourney requirement, **when** the next route starts before the resulting availability timestamp, **then** the allocation is rejected or surfaced as a conflict using the existing application status conventions.
4. **Given** an explicit continuous rest interval, **when** a route overlaps any portion of that interval, **then** the route is rejected independently of the calendar date on which the interval starts.

### User Story 2 - Represent planned 24-hour rest without changing D06

As a schedule planner, I need planned weekly rest or an automatically anticipated day off to be representable as a continuous interval, while keeping the D06 rotating-day calculation and its business meaning unchanged.

**Acceptance Scenarios**

1. **Given** an existing legacy day-only `Folga` or `Folga Semanal` occurrence, **when** the new temporal calculation reads it, **then** it remains valid through a documented compatibility fallback.
2. **Given** a new or enriched planned rest interval with start and end timestamps, **when** a route begins inside or overlaps the interval, **then** the route is blocked.
3. **Given** a rest interval that starts on one date and ends on the next, **when** the daily, weekly, or monthly view is rendered, **then** the interval remains continuous in the underlying data and is visually associated with every affected date.
4. **Given** an automatic six-day anticipation, **when** it is created, **then** it preserves the existing D06 rule that anticipation does not re-anchor the rotation.

### User Story 3 - Keep all allocation paths temporally consistent

As an operator, I need manual validation, in-memory auto-allocation, edit propagation, and delay propagation to use the same temporal calculation so that the same schedule produces the same availability result regardless of the entry point.

**Acceptance Scenarios**

1. **Given** the same prior route, delay, rest requirement, and candidate route, **when** complete validation and in-memory allocation evaluate availability, **then** both produce the same result.
2. **Given** a schedule edit that changes start or duration, **when** future schedules are evaluated, **then** the edit uses the same effective-end calculation as the validator, including persisted planned delay where applicable.
3. **Given** a delay that makes a future route unavailable, **when** the delay cascade runs, **then** the affected route is re-evaluated using the same availability contract and existing `Alerta` / `Extra Pendente` semantics are preserved.
4. **Given** a chain of affected future routes, **when** propagation is executed, **then** its traversal boundary, ordering, and non-recursive or recursive behavior are explicit and testable.

### User Story 4 - Visualize planned rest and availability

As a planner, I need the weekly and daily Gantts to distinguish route occupancy, continuous planned rest, and next availability so that the visual schedule communicates the same temporal model used by the engine.

**Acceptance Scenarios**

1. **Given** a route crossing midnight, **when** the daily or weekly Gantt renders it, **then** the occupied portion on each affected date is displayed consistently with the route interval.
2. **Given** a continuous rest interval crossing midnight, **when** the Gantt renders it, **then** it is shown as a rest interval rather than only as a day badge.
3. **Given** a legacy day-only occurrence, **when** it is rendered, **then** the existing visual meaning remains available without inventing an unverified timestamp.
4. **Given** monthly data, **when** the monthly view renders it, **then** it may remain an aggregate/day-level view but must not imply intraday availability precision that the endpoint does not provide.

### User Story 5 - Preserve the distinction between individual availability and aggregate capacity

As a planner, I need monthly capacity forecasting to remain clearly distinct from individual driver availability so that aggregate operational capacity is not mistaken for a per-driver rest prediction.

**Acceptance Scenarios**

1. **Given** the existing aggregate monthly forecast, **when** it is returned, **then** its aggregate scope and limitations are explicit.
2. **Given** a requirement for individual availability forecasting, **when** the design is applied, **then** it uses a separate contract or extension rather than silently changing the meaning of the existing aggregate forecast.

## Edge Cases

- A route or rest interval crosses midnight, month-end, or daylight-saving-sensitive dates.
- A planned duration is fractional and must be converted without accumulating rounding drift.
- A route has no explicit delay record and must default to zero delay.
- A legacy occurrence has only `motorista + data + tipo` and no time fields.
- A rest interval ends exactly when a route starts; boundary inclusivity must be defined consistently.
- A route starts exactly 11 hours after the previous effective end; the existing acceptance boundary must remain explicit.
- Multiple rest intervals overlap or are adjacent.
- An automatic anticipated rest conflicts with an existing blocking occurrence.
- D06 reference dates are evaluated before and after the anchor date.
- An overnight route touches a rest interval on its start date or continuation date.
- Delay propagation affects fewer routes than the available future chain; the boundary must be visible and deterministic.
- A vehicle interval is displayed in a vehicle Gantt and must not be confused with driver availability.

## Requirements

### Functional Requirements

- **FR-001**: The system MUST expose one canonical calculation contract for planned route start, base duration, planned delay, effective route end, required interjourney rest, and next planned availability.
- **FR-002**: The canonical calculation MUST operate on continuous timestamps and support midnight crossing.
- **FR-003**: All driver allocation paths that decide availability MUST consume the canonical temporal contract, including complete validation, in-memory allocation, manual assignment/edit propagation, and delay propagation.
- **FR-004**: Planned delay MUST be loaded wherever prior route occupancy is reconstructed and MUST be applied exactly once.
- **FR-005**: The system MUST support explicit start and end timestamps for continuous planned rest intervals, including intervals that span calendar dates.
- **FR-006**: Legacy day-only blocking occurrences MUST remain readable through a documented compatibility fallback and MUST NOT be assigned invented hours.
- **FR-007**: A route MUST be considered conflicting when its interval overlaps a blocking continuous rest interval, using one documented boundary convention.
- **FR-008**: The 11-hour interjourney rule MUST remain separate from weekly rest, D06 rotation, Sunday/28-day rules, and any future special legal rule.
- **FR-009**: Automatic anticipated rest MUST preserve D06’s no-re-anchoring behavior.
- **FR-010**: D06 behavior before and after `folga_ref_data` MUST be covered by deterministic tests without changing the decision’s business intent.
- **FR-011**: The delay cascade MUST document and implement its traversal limit, ordering, conflict outcome, and preservation of existing `Alerta` and `Extra Pendente` states.
- **FR-012**: Weekly and daily Gantts MUST consume the same route/rest interval semantics used by the temporal engine.
- **FR-013**: Monthly Gantt and aggregate forecast MUST clearly indicate their day-level or aggregate scope and MUST NOT claim individual intraday availability unless a separate contract provides it.
- **FR-014**: Schema migration, if selected by the implementation plan, MUST preserve existing day-only occurrences and provide a rollback or compatibility strategy.
- **FR-015**: The implementation MUST document timezone, timestamp precision, midnight, month-end, and exact-boundary behavior.

### Non-Functional Requirements

- **NFR-001**: Existing API consumers and legacy records MUST remain compatible during rollout.
- **NFR-002**: Temporal calculations MUST be deterministic for the same inputs and timezone configuration.
- **NFR-003**: The correction MUST avoid duplicating temporal formulas across controllers, services, and JavaScript.
- **NFR-004**: The implementation MUST preserve the separation between driver planning and vehicle planning.
- **NFR-005**: The design MUST provide observable conflict reasons sufficient for operator diagnosis.

## Key Entities

- **Planned Route Interval**: A driver's planned route start, effective end, source duration, and planned delay.
- **Planned Rest Interval**: A continuous driver rest/blocking interval with source type and compatibility metadata.
- **Driver Availability Window**: The derived timestamp at which the driver may begin another planned route after route end and required rest.
- **Legacy Daily Occurrence**: Existing date-level occurrence that remains valid without an inferred time interval.
- **D06 Rotation State**: Existing weekly rotating-day state based on `dia_folga_semanal` and `folga_ref_data`; its business intent is out of scope for change.
- **Delay Propagation Chain**: Ordered future schedules re-evaluated after an effective route end changes.

## Assumptions

- The product remains a planning and forecasting system, not a point/timekeeping system.
- The audit-confirmed 24-hour continuous rest gap is a modeling gap; this specification does not assert a new legal interpretation.
- The README reference to 35-hour DSR is insufficient to implement a special 35-hour rule without an approved business/legal contract and required data.
- Existing status semantics such as `Alerta` and `Extra Pendente` remain valid unless a later approved decision changes them.

## Out of Scope

- Recording actual worked hours, clock-in/out, or proof of real-world compliance.
- Changing the business meaning or rotation algorithm defined by [`D06-folga-rotativa.md`](../../docs/decisoes/D06-folga-rotativa.md).
- Implementing or declaring a 35-hour legal rule without an approved requirement.
- Replacing aggregate `gerarPrevisaoMalha()` with individual simulation unless separately approved.
- Vehicle availability or vehicle Gantt semantics.
- Normative legal documentation for E01.
- Production implementation, migration execution, or test execution as part of this planning artifact.
