# Implementation Plan: E01 Planned Rest and Availability Correction

**Branch**: `001-e01-planned-rest-correction` | **Date**: 2026-09-11 | **Spec**: [`spec.md`](spec.md)

## Summary

Correct the planned-rest model so MBEscala can forecast driver availability from planned schedule timestamps rather than only calendar-day blocks. The implementation should introduce one server-authoritative temporal calculation contract, represent new continuous planned-rest intervals while preserving legacy day-only occurrences, and make complete validation, in-memory allocation, edit propagation, delay propagation, and Gantt projections use consistent semantics.

The correction must not change the business intent of [`D06-folga-rotativa.md`](../../docs/decisoes/D06-folga-rotativa.md), must not turn the product into a timekeeping system, and must not implement the unapproved 35-hour hypothesis.

## Technical Context

**Language/Version**: PHP 8.x; browser JavaScript ES6 without a build step  
**Backend**: REST-style PHP API, PDO/MySQL, centralized service logic in [`EscalaEngine.php`](../../api/services/EscalaEngine.php)  
**Frontend**: vanilla JavaScript Gantts in [`app.js`](../../js/app.js)  
**Database**: MySQL schema in [`database.sql`](../../database.sql), existing schedule, occurrence, and delay tables  
**Testing**: Existing PHP behavioral/probe tests; new deterministic temporal scenarios planned but not executed in this phase  
**Timezone**: Must be explicitly configured and used consistently for date-plus-time construction; proposed deployment value is `America/Sao_Paulo` pending confirmation  
**Precision**: Canonical calculations use integer seconds and timezone-aware timestamps; legacy date-only data is marked as day-level precision  
**Constraints**: Preserve API consumers, legacy records, existing status semantics, D06 intent, and separation of driver and vehicle planning  
**Scope**: Driver planned availability, continuous planned rest, delay consistency, Gantt projection, and contract documentation  

## Constitution Check

The current [`constitution.md`](../../.specify/memory/constitution.md) contains placeholders rather than project-specific principles. No concrete constitutional gate can therefore be evaluated from that file. The following explicit user-approved guardrails are treated as mandatory planning constraints:

- No implementation, migration execution, production data change, or test execution in this planning phase.
- Do not alter the business intent of D06.
- Do not invent or implement a 35-hour legal rule without an approved requirement.
- Preserve legacy day-only occurrences through compatibility behavior.
- Keep the product focused on planned schedules and forecasts, not actual timekeeping.

**Initial gate**: PASS with the above guardrails; constitutional principles are incomplete and should be formalized separately, not invented in this feature plan.

**Post-design gate**: PASS. The design artifacts maintain the guardrails, use additive compatibility, separate independent rules, and leave normative/legal decisions outside the feature.

## Architectural Approach

### 1. Canonical temporal service contract

Introduce a single server-side calculation boundary, preferably as a focused service/value-object layer adjacent to [`EscalaEngine.php`](../../api/services/EscalaEngine.php), responsible for:

1. normalizing planned date and departure time;
2. resolving manual versus route-default duration;
3. loading planned delay with zero fallback;
4. calculating effective route end exactly once;
5. deriving the 11-hour interjourney interval;
6. loading explicit planned-rest intervals and legacy day-only blockers;
7. returning availability and rule-specific conflict reasons.

The service becomes the source of temporal semantics. Controllers should orchestrate requests and persistence, not reproduce timestamp formulas.

### 2. Continuous planned-rest model with legacy fallback

Use an additive model. The implementation must choose between nullable temporal fields on occurrences and a dedicated interval table after checking current indexes, uniqueness, and deployment conventions. In either physical design:

- explicit `starts_at` and `ends_at` are authoritative for new exact intervals;
- source occurrence linkage is retained;
- legacy `motorista + data + tipo` remains valid;
- legacy data is returned as `legacy-day-only` precision and does not receive guessed hours;
- explicit intervals use `[start,end)` semantics;
- migration is reversible and does not rewrite historical times that are unknown.

### 3. Consistent allocation and propagation

Update all paths to consume the same temporal contract:

- [`validarTravasDebug()`](../../api/services/EscalaEngine.php:474);
- [`processarAlocacaoEmMemoria()`](../../api/services/EscalaEngine.php:823);
- [`validarMotoristaDisponivel()`](../../api/services/EscalaEngine.php:1357);
- [`resolverAtribuicao()`](../../api/services/EscalaEngine.php:1287);
- schedule edit processing in [`EscalaController.php`](../../api/controllers/EscalaController.php);
- delay registration and cascade in [`AtrasoController.php`](../../api/controllers/AtrasoController.php);
- automatic anticipation in [`anteciparFolgaSeNecessario()`](../../api/services/EscalaEngine.php:2000).

The in-memory query must include `atraso_minutos`. Edit propagation must use the same effective-end calculation as validation. Delay propagation must expose deterministic traversal and preserve `Alerta` and `Extra Pendente` outcomes.

### 4. Read models for Gantts

The server should expose route, interjourney, planned-rest, legacy-block, availability-marker, and alert items with precision and timezone metadata. Weekly and daily views render exact intervals and date-boundary fragments. Monthly view remains day-level unless a separately approved intraday contract is introduced.

The implementation should minimize new date arithmetic in [`app.js`](../../js/app.js). Existing route and vehicle views remain compatible, and driver rest must not be merged with vehicle stoppage.

### 5. Aggregate forecast boundary

Keep [`gerarPrevisaoMalha()`](../../api/services/EscalaEngine.php:2119) as aggregate capacity planning. If individual availability forecasting is required, expose it as a distinct read model or endpoint using the canonical service. Do not add ambiguous driver-level fields to the aggregate response.

## Affected Files and Components

### Production components expected to change during implementation

- [`api/services/EscalaEngine.php`](../../api/services/EscalaEngine.php): consume canonical temporal service, include delays in all prior-route reconstruction, preserve independent D06/DSR constraints, expose availability reasons.
- New focused temporal service/value object under [`api/services/`](../../api/services/): normalize timestamps and calculate route/rest/availability intervals.
- [`api/controllers/EscalaController.php`](../../api/controllers/EscalaController.php): route validation/edit responses through the shared contract; remove duplicate edit-window arithmetic.
- [`api/controllers/AtrasoController.php`](../../api/controllers/AtrasoController.php): use shared effective end and deterministic propagation summary.
- [`api/controllers/OcorrenciasController.php`](../../api/controllers/OcorrenciasController.php): accept and validate explicit planned-rest interval fields while retaining legacy day-only behavior.
- [`database.sql`](../../database.sql): additive schema definition only after the physical model is selected; include indexes, nullability, and rollback notes.
- [`js/app.js`](../../js/app.js): consume interval projections in weekly/daily/monthly views, show precision and availability/rest semantics, preserve legacy rendering.
- Relevant CSS files under [`css/`](../../css/): semantic styles and accessible labels for route/rest/availability/alert items if required.
- Existing behavioral/probe test files under [`tests/`](../../tests/): add deterministic temporal equivalence and compatibility coverage; existing tests remain unchanged until implementation tasks are approved.

### Planning artifacts created now

- [`spec.md`](spec.md)
- [`research.md`](research.md)
- [`data-model.md`](data-model.md)
- [`contracts/temporal-availability.md`](contracts/temporal-availability.md)
- [`contracts/gantt-projection.md`](contracts/gantt-projection.md)
- [`quickstart.md`](quickstart.md)
- [`plan.md`](plan.md)

No `tasks.md` is created by this plan phase.

## Data and Migration Strategy

1. Inspect current effective schema and indexes before selecting columns-versus-table.
2. Prefer additive nullable fields or a dedicated interval table with source occurrence linkage.
3. Add indexes supporting driver/time overlap queries and source occurrence lookup.
4. Preserve unique constraints and current daily occurrence writes.
5. Define dual-read behavior: exact interval first, legacy day fallback second.
6. Do not backfill historical start/end times without authoritative data.
7. Add feature-flag or rollout control if deployment conventions support it.
8. Validate rollback with the scenarios in [`quickstart.md`](quickstart.md).
9. Confirm the discrepancy between code usage of `e.atraso_minutos` and the documented schema before writing any migration.

## API and UI Contract Strategy

The proposed contracts are documented in:

- [`contracts/temporal-availability.md`](contracts/temporal-availability.md)
- [`contracts/gantt-projection.md`](contracts/gantt-projection.md)

Compatibility rules:

- existing response fields remain available;
- new temporal fields are additive and nullable during rollout;
- `precision` is required in new temporal projections;
- exact boundary and timezone behavior are documented;
- validation remains non-mutating;
- aggregate forecast scope remains explicit;
- status meanings remain unchanged.

## Test Strategy

Tests should be added only during the implementation phase and should remain deterministic, isolated, and planned-time-only.

### Temporal calculation

- exact 11-hour acceptance;
- below-11-hour rejection;
- fractional duration normalization;
- planned delay applied once;
- midnight and month-end crossing;
- half-open interval boundaries;
- explicit timezone behavior.

### Rest and compatibility

- exact continuous 24-hour interval overlap;
- rest interval spanning dates;
- legacy day-only fallback;
- no invented times for legacy records;
- multiple/adjacent interval handling;
- automatic anticipation without D06 re-anchoring.

### Equivalence

For identical fixtures, compare complete validation with:

- in-memory Best-Fit allocation;
- manual assignment/edit propagation;
- delay registration/cascade.

The expected result is identical effective end, availability, and rule code.

### D06 and independent rules

- pre-anchor and post-anchor calculations;
- six-day limit independent of rotating day;
- Sunday/28-day rule independent of D06;
- interjourney independent of D06 and planned weekly rest.

### Gantt and forecast

- weekly exact intervals;
- daily overnight fragments;
- monthly day-level precision;
- accessible labels not dependent on color;
- driver versus vehicle separation;
- aggregate forecast not presented as individual availability.

## Risks and Mitigations

| Risk | Mitigation |
|---|---|
| Existing schema differs from documented [`database.sql`](../../database.sql) | Inspect effective schema before migration; make migration additive and reversible. |
| Delay applied twice or omitted in one path | Centralize calculation and add cross-path equivalence tests. |
| Legacy date-only occurrence receives invented time | Preserve `legacy-day-only` precision and explicit fallback semantics. |
| Midnight/timezone mismatch between PHP and browser | Server-authoritative timestamps, configured timezone, serialized offset, and boundary tests. |
| D06 behavior changes unintentionally | Keep D06 logic and decision file unchanged; test pre-anchor, post-anchor, anticipation, and independent six-day rules. |
| Delay cascade stops at five routes and leaves later schedules stale | Define affected-chain traversal and expose partial outcomes if a bounded rollout is temporarily required. |
| Monthly view implies exact availability | Keep monthly scope metadata day-level/aggregate and use separate individual endpoint. |
| Rest and vehicle stoppage are conflated | Separate contracts, item types, styles, and source identifiers. |
| Unapproved 35-hour rule is inferred from README wording | Keep it explicitly out of scope until business/legal requirements are approved. |
| Migration impacts existing clients | Nullable additive fields, dual-read fallback, compatibility response fields, and rollback validation. |

## Implementation Sequence

1. Confirm effective schema, timezone configuration, endpoint compatibility, and existing delay column/index state.
2. Implement the canonical temporal calculation contract with unit-level deterministic coverage.
3. Add explicit planned-rest persistence/read compatibility without rewriting legacy occurrences.
4. Route complete validation and in-memory allocation through the contract, including delay loading.
5. Route edit and delay propagation through the contract and finalize traversal semantics.
6. Add read-model/API fields and preserve existing response shapes.
7. Update weekly/daily/monthly Gantts and accessibility semantics.
8. Keep aggregate forecast unchanged; add individual projection only if separately approved.
9. Run the validation scenarios in [`quickstart.md`](quickstart.md), then execute the broader regression suite.
10. Perform convergence review against [`spec.md`](spec.md); do not alter [`D06-folga-rotativa.md`](../../docs/decisoes/D06-folga-rotativa.md).

## Non-Goals

- Actual timekeeping, clock-in/out, or real-world attendance capture.
- A new legal interpretation of DSR or a 35-hour rule.
- Changing D06’s business decision or rewriting its decision document.
- Replacing aggregate capacity planning with individual simulation.
- Vehicle allocation semantics.
- Destructive historical data conversion.
- Implementing production code, migrations, or tests in this planning phase.

## E01 Audit Closure and Decision Matrix

This section records the documentary audit performed before TDD. It distinguishes decisions closed by repository evidence from decisions blocked by unavailable operational or external evidence. No conclusion below authorizes implementation, migration, test execution, or production change.

| # | Decision | Evidence and conclusion | Status | Required before implementation |
|---|---|---|---|---|
| 1 | Physical model for continuous intervals | The logical model is additive and must preserve legacy day-only occurrences. The versioned schema has `DATE` plus nullable `TIME` fields but no canonical `starts_at`/`ends_at`; the effective database schema, indexes, and constraints were not accessible. | **BLOCKED BY OPERATIONAL EVIDENCE** | Run the approved read-only `SHOW CREATE TABLE`, `SHOW COLUMNS`, and `SHOW INDEX` checks, then select nullable occurrence fields, a dedicated interval table, or a justified hybrid. |
| 2 | Legacy fallback states | Exact timestamps are `EXACT`; date-only records are conservative `LEGACY_DAY_ONLY` blockers with no invented time; insufficient or contradictory information is `INCONCLUSIVE`. These states must be visible in validation and projections. | **CLOSED** | Encode the state names and precedence in TDD and API contracts. |
| 3 | Official planning timezone | `America/Sao_Paulo` is present in [`auth/session.php`](../../auth/session.php), but no uniform API/PHP/PDO/MySQL/browser policy was evidenced. A test also sets MySQL to UTC, so repository evidence cannot establish the deployed contract. | **BLOCKED BY OPERATIONAL EVIDENCE** | Confirm runtime PHP timezone, MySQL session/global timezone, serialization offset policy, and browser interpretation. Keep `America/Sao_Paulo` as the candidate, not as a proven deployment fact. |
| 4 | Delay propagation policy | The invariant is closed: planned delay contributes exactly once to effective route end, interjourney rest, availability, and every reconstruction path. The operational cascade policy is not closed because current driver and vehicle traversals are bounded at different limits and may report success after truncation. | **PARTIALLY CLOSED; CASCADE POLICY BLOCKED** | Approve complete traversal or an explicit bounded `partial`/`alert` outcome, including ordering, limits, remapping, and observability. |
| 5 | `escalas_MBEscala.atraso_minutos` | [`AtrasoController.php`](../../api/controllers/AtrasoController.php) and the engine use the field, while [`database.sql`](../../database.sql) omits it and [`Database.php`](../../api/config/Database.php) attempts an automatic additive column repair. | **BLOCKED BY OPERATIONAL EVIDENCE** | Inspect the installed schema and migration history read-only; do not treat code usage or auto-repair as proof of physical existence or index state. |
| 6 | One temporal service | Duplicate formulas are confirmed in validation, in-memory allocation, anticipation, edit propagation, delay handling, and [`app.js`](../../js/app.js). The canonical server-side temporal service is therefore the required architecture; controllers and UI must consume it rather than recreate temporal semantics. | **CLOSED** | Implement through TDD with cross-path equivalence cases, including delayed prior routes. |
| 7 | Mandatory edge cases | The mandatory set is closed: integer-second and fractional-duration normalization, exact/below 11-hour boundaries, `[start,end)` adjacency, midnight, month-end, continuous multi-day rest, multiple intervals, legacy fallback, DST/timezone behavior, delay exactly once, and deterministic cascade boundaries. | **CLOSED** | Turn each listed boundary into deterministic tests after the blocked runtime assumptions are confirmed. |
| 8 | Gantt authority | The target contract is closed: weekly/daily Gantt items are projections of server-calculated intervals; the client may clip and render but must not calculate route end, delay, rest, availability, or conflict. Current [`app.js`](../../js/app.js) violates this target by rebuilding end times and overnight fragments from legacy fields. | **CLOSED AS TARGET; CURRENT IMPLEMENTATION NON-CONFORMANT** | Define additive read-model fields and migrate rendering without changing the monthly aggregate meaning. |
| 9 | 35-hour/DSR/legal separation | DSR/general Sunday behavior, 11-hour interjourney rest, D06, and any future special legal hypothesis remain separate rules. No universal 35-hour rule is authorized by this feature. | **CLOSED FOR E01 SCOPE** | Obtain a separately approved legal/business requirement before adding any special 35-hour rule or identifying data. |
| 10 | D06 preservation | The observed seven-day anchored rotation is consistent with [`D06-folga-rotativa.md`](../../docs/decisoes/D06-folga-rotativa.md). Anticipation must not re-anchor or restart the cycle; the six-day and Sunday/28-day rules remain independent. | **CLOSED** | Preserve the decision document and add regression coverage only during implementation. |

### DECISÕES FECHADAS

- Use the three explicit precision/fallback states: `EXACT`, `LEGACY_DAY_ONLY`, and `INCONCLUSIVE`.
- Make one server-authoritative temporal service the only owner of route interval, delay, interjourney, planned-rest, and availability calculations.
- Apply planned delay exactly once in every reconstruction path.
- Require the documented edge-case matrix, including half-open intervals and date-boundary crossings.
- Treat weekly/daily Gantt output as a projection of server intervals; client-side clipping/rendering is permitted, client-side temporal recomputation is not.
- Keep general DSR, interjourney, D06, six-day, vehicle availability, and any special legal hypothesis independent.
- Preserve D06 exactly, including its anchor and non-reanchoring anticipation semantics.

### DECISÕES AINDA ABERTAS

- The physical interval representation cannot be selected until the installed schema, indexes, constraints, and deployment convention are inspected.
- The official runtime timezone and serialization contract cannot be confirmed from repository files alone.
- The physical presence and operational status of `escalas_MBEscala.atraso_minutos` cannot be confirmed from [`database.sql`](../../database.sql) versus automatic repair behavior.
- The delay cascade traversal policy remains open: complete chain versus bounded traversal with explicit `partial`/`alert` outcomes, including operational limits and ordering.
- The business/legal source and data requirements for any special 35-hour rule remain outside E01 and must not be inferred.

### BUGS QUE DEVEM VIRAR TASK TDD

**BUG REAL — TDD SEPARADO:** [`validarTravasDebug()`](../../api/services/EscalaEngine.php:474) loads and applies `atraso_minutos` when reconstructing prior availability, while [`processarAlocacaoEmMemoria()`](../../api/services/EscalaEngine.php:823) reconstructs the prior route without loading the same delay. [`anteciparFolgaSeNecessario()`](../../api/services/EscalaEngine.php:2000) has the same omission pattern. This can make manual validation, automatic/in-memory allocation, anticipation, and later delay cascades disagree about driver availability. The defect must receive an independent regression task and must not be hidden inside the broader temporal-service refactor.

Additional TDD tasks must cover:

- duplicate temporal formulas across engine, controller, delay cascade, and Gantt;
- bounded cascade reporting that must not label an incomplete traversal as complete success;
- legacy day-only records without invented hours;
- timezone/session consistency and DST-sensitive date-boundary behavior once the runtime contract is confirmed;
- Multi-CD isolation while comparing equivalent temporal outcomes.

### AUDITORIA DE ESCOPO E ALTERAÇÕES

- No production code was changed.
- No tests or harness files were changed.
- No SQL command, migration, schema change, or production-data operation was executed.
- [`D06-folga-rotativa.md`](../../docs/decisoes/D06-folga-rotativa.md) was not changed.
- [`phase4b_final.out`](../../phase4b_final.out) was not changed.
- No `tasks.md` was created.
- The only permitted artifact requiring this audit record is this feature [`plan.md`](plan.md).

## Completion Gate for This Plan

E01 is ready for TDD only for the closed semantic decisions. Overall implementation remains blocked until the operational evidence and cascade policy listed above are explicitly resolved. This plan phase does not authorize implementation, migrations, tests, or production changes.

**STATUS E01: AINDA BLOQUEADO POR DECISÕES**
