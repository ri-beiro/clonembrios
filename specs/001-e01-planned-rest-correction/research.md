# Research: E01 Planned Rest and Availability Correction

## Scope

This research resolves design questions identified during the confirmed E01 audit. It is planning-only: no production implementation, migration, or test execution is performed here.

## Decision 1: Use a canonical temporal calculation contract

- **Decision**: Introduce one application-level temporal contract for planned route intervals, planned delay, effective route end, required interjourney rest, and next availability. The contract should be consumed by complete validation, in-memory allocation, edit propagation, delay propagation, and read models used by the Gantts.
- **Rationale**: The audit found that `validarTravasDebug()` includes `atraso_minutos`, while `processarAlocacaoEmMemoria()` reconstructs prior route ends without it. `EscalaController` also has a separate edit-window formula. A single contract prevents semantic drift and ensures that the same input produces the same decision.
- **Alternatives considered**:
  - Keep formulas in each caller: rejected because it preserves the confirmed divergence risk.
  - Persist every derived timestamp: useful for reporting but insufficient as the source of truth; derived values can become stale after edits or delay changes.
  - Move all temporal logic to JavaScript: rejected because allocation and validation must remain server-authoritative.

## Decision 2: Model continuous planned rest as an explicit interval, with legacy fallback

- **Decision**: Represent new or enriched planned rest as a continuous start/end interval associated with a driver and source occurrence. Preserve existing date-only occurrences and interpret them through an explicit compatibility fallback rather than inventing hours.
- **Rationale**: A date-only block cannot prove a 24-hour interval or a next-availability timestamp. An explicit interval solves midnight crossing and overlap checks while preserving existing records during rollout.
- **Alternatives considered**:
  - Treat every date-only `Folga` as midnight-to-midnight: rejected as an unapproved semantic assumption and potentially inconsistent with existing operator usage.
  - Add only a `duration` field: rejected because duration without an authoritative start timestamp is ambiguous.
  - Create a wholly separate rest table with no relation to occurrences: rejected because it complicates operator editing and legacy traceability; a dedicated interval entity may still be implemented physically if that is the safest migration, but it must retain source linkage.

## Decision 3: Keep 11-hour interjourney, D06, DSR/Sunday, and future legal rules separate

- **Decision**: Treat the 11-hour interjourney interval, continuous planned rest, D06 rotation, Sunday/28-day constraints, and any future special legal duration as separate constraints that can be evaluated together but are not collapsed into one rule.
- **Rationale**: D06 explicitly requires separation of rotating folga, six-consecutive-day validation, and Sunday/DSR rules. The audit also found insufficient approved data to implement the README’s 35-hour wording as a new legal rule.
- **Alternatives considered**:
  - Encode every rest rule as one configurable duration: rejected because it hides distinct business reasons and would risk changing D06 semantics.
  - Replace D06 with continuous intervals: rejected because it changes the approved business decision.

## Decision 4: Make planned delay part of the route interval wherever prior schedules are reconstructed

- **Decision**: Load `atraso_minutos` in all prior-schedule reconstruction queries and apply it exactly once to the effective route end. The same value must be used by validation, best-fit allocation, edit propagation, and delay cascades.
- **Rationale**: A delayed route remains occupied for planning purposes. Omitting the delay in memory can allocate a driver before the driver’s effective end plus interjourney rest.
- **Alternatives considered**:
  - Apply delay only in the delay controller: rejected because other allocation paths can run without that controller.
  - Mutate route duration permanently: rejected because it loses the distinction between base estimate and planned delay.

## Decision 5: Preserve aggregate monthly forecasting and define an individual forecast separately

- **Decision**: Keep `gerarPrevisaoMalha()` as an aggregate capacity forecast. If individual availability is required, expose a separate projection contract built on the canonical temporal model.
- **Rationale**: The current method counts daily demand and structural capacity; it does not simulate each driver’s route/rest chain. Changing its meaning silently would break consumers and make aggregate output appear more precise than it is.
- **Alternatives considered**:
  - Rewrite the existing forecast as an individual simulation: rejected for compatibility and scope reasons.
  - Add undocumented driver-level fields to the current response: rejected because it conflates two different models.

## Decision 6: Use server-authoritative intervals and view-specific projections for Gantts

- **Decision**: The server provides route/rest interval data and explicit precision/scope metadata. Weekly and daily views render continuous intervals; monthly view remains day-level unless an approved endpoint supplies more precision.
- **Rationale**: The browser currently reconstructs route timing and displays day-only folga badges. Reusing server-derived intervals reduces duplicate date arithmetic and makes midnight behavior consistent.
- **Alternatives considered**:
  - Keep all interval arithmetic in `js/app.js`: rejected because it duplicates engine rules.
  - Make the monthly Gantt fully intraday immediately: rejected because its current endpoint and visual density are day-oriented; it may be a later extension.

## Decision 7: Define exact boundary and timezone behavior before implementation

- **Decision**: Adopt one documented half-open interval convention `[start, end)` for route and rest overlap checks, preserve the existing acceptance of exactly 11 hours, and use one configured application timezone for timestamp construction and serialization.
- **Rationale**: Half-open intervals make adjacent route/rest boundaries deterministic. The existing validator accepts exactly 11 hours and that behavior should be preserved. Explicit timezone handling prevents PHP/browser disagreement around midnight.
- **Alternatives considered**:
  - Closed intervals: rejected because adjacent intervals would falsely overlap.
  - Browser-local timezone: rejected because server decisions could differ by user locale.
  - Add a new timezone per record: rejected as unnecessary complexity unless a later business requirement demands it.

## Decision 8: Delay propagation must have an explicit traversal contract

- **Decision**: Preserve existing status outcomes but specify the propagation query ordering, candidate limit, whether re-evaluation is recursive, and how a route is marked when no replacement exists. The implementation plan should prefer a deterministic full affected-chain traversal, but any bounded rollout must expose the bound and produce an operator-visible result.
- **Rationale**: The current delay flow limits inspection to five future routes and does not guarantee a complete transitive recomputation. Hidden truncation can leave later schedules inconsistent.
- **Alternatives considered**:
  - Keep the hard-coded five-route limit without documentation: rejected because it creates silent under-propagation.
  - Recompute the entire month unconditionally: rejected as potentially expensive and broader than the required affected-chain behavior.

## Decision 9: Migration must be additive and reversible

- **Decision**: Prefer additive schema changes or a new interval table with nullable fields and source linkage. Existing date-only occurrences remain valid. Deployment must include backfill policy, dual-read or fallback behavior, indexes, and rollback handling.
- **Rationale**: Existing data has daily occurrences and may not have reliable times. Destructive conversion would invent semantics or make rollback difficult.
- **Alternatives considered**:
  - Rewrite all historical occurrences into timed intervals: rejected because historical times are unavailable.
  - Make new time columns mandatory immediately: rejected because legacy rows and existing clients would fail.

## Unresolved but bounded questions

- The exact physical schema shape (columns on `ocorrencias_MBEscala` versus a dedicated interval table) remains an implementation choice after checking current indexes, uniqueness constraints, and deployment conventions.
- The precise source-to-interval mapping for DSR versus ordinary `Folga` requires product confirmation; the plan must not infer a legal 24-hour or 35-hour rule from the README alone.
- Whether individual availability should be exposed through a new endpoint or an opt-in expansion of an existing endpoint requires API compatibility review.
- These questions do not block the architecture: both alternatives must satisfy the contracts and compatibility rules documented in the plan.
