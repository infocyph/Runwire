# Runwire — optional independent native ecosystem integration plan

**Status:** DRAFT / PLANNING ONLY — no implementation authorized by this plan.
**Base:** main
**Branch:** `plan/optional-native-ecosystem-integration`
**Updated:** 2026-12-20
**Scope:** `infocyph/Runwire` Composer package only.
**Implementation:** NOT STARTED. All checkboxes open.

## Objective

Preserve Runwire as a fully functional, independently deployable **pure-PHP Composer runtime/server**, while defining how consumers may optionally use independent PIE extensions **Runwire-Core** (native networking/PHP execution) and **Runwire-Cells** (stateful actors). Integration code, if approved and implemented later, belongs **inside Runwire**, not in a third adapter Composer package. Neither native product depends on Runwire, and Runwire must never require either native extension for ordinary installation.

## Product boundaries and non-negotiable decisions

1. `infocyph/runwire` remains the one Composer package with its own PHP server and all current documented functionality; do not remove or silently degrade pure-PHP features.
2. `infocyph/runwire-core` is an **independent PIE PHP extension**, not a Composer adapter or backend that must implement Runwire's APIs. It owns native HTTP/networking, scheduling and Zend-safe PHP execution. Its release, versioning, namespace and benchmarks are independent.
3. `infocyph/runwire-cells` is a **separate independent PIE PHP extension** for stateful actors, mailboxes, persistence and distributed ownership; it is not Runwire's process manager or a required feature of the Runwire server.
4. The optional Core adapter is part of Runwire's own source tree and may map supported lifecycle/configuration and request/response semantics to Core, using only Core's published PHP API. Never duplicate Core's protocol engine, reactor, scheduler or Zend bindings in Runwire.
5. The optional Cells integration, if useful, is a separate thin application-level facility (cell client/provider), not an implicit request pipeline or runtime dependency. Do not conflate native HTTP serving with durable cell operations.
6. `composer require infocyph/runwire` must not trigger native compilation, install an extension, launch a daemon or require a native binary. PIE extension installation is explicit and separately documented. No extra Composer package is required for the optional adapters.
7. Native extension availability alone must **not** silently switch production backends. Backend selection is explicit, with a capability probe/diagnostic command. Unsupported combinations fail clearly rather than silently pretending to support features.
8. A versioned optional interoperability contract is required before any native integration is enabled: PHP ABI/extension version, capabilities, API signatures, lifecycle, cancellation, errors, streaming, security and process ownership. Do not assume stable Zend ABI across PHP versions.
9. No shared mandatory ABI, synchronized release cycle or dependency direction from Core/Cells to Runwire. All products remain usable independently.
10. No claim that Rust threads can invoke arbitrary PHP callbacks; native extension ownership and Zend lifecycle remain the responsibility of the respective extension.

## Proposed internal code layout (not yet implemented)

```text
src/
  Runtime/
    ... existing pure-PHP implementations ...
    Native/
      CoreCapabilityProbe.php
      CoreRuntimeAdapter.php
      CoreConfigurationMapper.php
      CoreLifecycleBridge.php
  Integration/
    Cells/
      CellsCapabilityProbe.php
      CellsClientAdapter.php
tests/
  Native/
    CoreAdapterTest.php
    CoreCompatibilityTest.php
    CellsAdapterTest.php
docs/
  native-integration.md
  plans/runwire-optional-native-ecosystem-integration.md
```

Paths are illustrative; reuse existing contracts, configuration and tests rather than adding unnecessary abstractions. Keep the implementation small, lazy-loaded and zero-overhead on the pure-PHP hot path.

## Decisions and capability policy

- **Default mode:** pure PHP, preserving existing behavior.
- **Optional Core mode:** explicit user selection and verified Core PIE extension. Must document which Runwire features map exactly, require adaptation or remain unsupported.
- **Optional Cells use:** explicit opt-in client integration independent of Core mode; Cells may be used with pure-PHP Runwire if its published API supports that use case.
- **Failure policy:** missing/incompatible extension fails clearly when requested; no silent production fallback. Diagnostic mode may recommend corrective steps.
- **Security:** extension-provided request metadata must be normalized and validated at the trust boundary. Preserve cancellation, body limits, header handling, timeout and response lifecycle semantics.
- **Performance:** no overhead in pure-PHP mode from probing native extensions on each request; benchmark adapter overhead separately from Core-native and pure-PHP servers. No performance promises without matched tests.

## Task-level implementation roadmap

**Task completion rule:** One completed task per commit where practical, with tracker updates and relevant evidence in the same commit. A partial implementation is IN PROGRESS, never checked DONE. The planning-only commit does not complete any implementation task.

### R0 — contracts and compatibility discovery
- [ ] **R0.01** Inventory existing Runwire server, runtime, configuration, lifecycle, request/response and worker contracts from current main; map pure-PHP invariants.
- [ ] **R0.02** Inspect the actual published Core PHP API/extension metadata when available; identify feasible integration points and versioned capability contract.
- [ ] **R0.03** Inspect the actual published Cells API when available; establish whether a thin optional client is useful and define the independent stateful contract.
- [ ] **R0.04** Approve ADR for explicit backend selection, extension absence, incompatibility errors and native lifecycle ownership.
- [ ] **R0.05** Define feature-parity and semantic compatibility matrix (HTTP versions, streaming, WebSocket/SSE, cancellation, timeouts, signals, workers, telemetry, security, extension ABI).

### R1 — optional Core integration inside Runwire
- [ ] **R1.01** Implement lazy, once-per-start capability discovery and version compatibility validation; no hot-path probes.
- [ ] **R1.02** Implement minimal Core adapter using existing Runwire runtime interfaces; no native transport or scheduling duplication.
- [ ] **R1.03** Map server configuration, startup, graceful drain, stop, errors and lifecycle callbacks; reject unsupported semantics explicitly.
- [ ] **R1.04** Map HTTP request/response and streaming with correct header/body limits, cancellation, backpressure and ownership.
- [ ] **R1.05** Add protocol-specific adapter behavior only where supported by Core's certified public API; no fabricated parity for H2/H3, WebSocket or gRPC.
- [ ] **R1.06** Add isolated pure-PHP regression tests and Core-present/Core-absent compatibility tests.

### R2 — optional Cells integration inside Runwire
- [ ] **R2.01** Define and implement a minimal Cells client/provider behind explicit opt-in; do not couple to Core backend selection.
- [ ] **R2.02** Validate timeout, retry, idempotency, authentication, serialization, failure mapping and stateful acknowledgment semantics against Cells' documented API.
- [ ] **R2.03** Verify Cells-absent mode leaves all existing Runwire functionality and dependencies unchanged.

### R3 — release qualification and documentation
- [ ] **R3.01** Add GitHub Actions matrices for pure PHP alone, Core enabled, Cells enabled and both enabled **only when verified test artifacts are available**; do not block ordinary pure-PHP development on unpublished extension artifacts.
- [ ] **R3.02** Measure matched full-PHP workloads, successful RPS, p50/p95/p99, CPU, RSS, errors, cold startup, graceful drain and adapter overhead. Compare feature-equivalent configurations.
- [ ] **R3.03** Document explicit PIE installation, compatibility versions, selection configuration, diagnostics, operational requirements and rollback to pure PHP.
- [ ] **R3.04** Confirm no new mandatory Composer packages, no automatic native installation, no pure-PHP behavior regression and no unresolved high-severity security defects.
- [ ] **R3.05** Prepare release-readiness evidence and maintainer review; do not merge, tag or publish without authorization.

## CI and tracker policy

- GitHub Actions is the authoritative execution/QA environment; Ubuntu-latest preferred; concurrency with cancellation; avoid duplicate push/PR work.
- Keep QA/analysis enabled; stage expensive performance/soak jobs appropriately before release qualification.
- Never automatically merge a PR, publish a release or treat skipped/failed checks as green.
- Each task record must include commit SHA, changed paths, reproducible checks, compatibility matrix, raw benchmark evidence where relevant, known limitations and remaining blockers.
- Update the plan tracker in the same commit as implementation. Do not generate repeated progress commits without advancing completed task criteria.

## Release gates

**Pure-PHP gate:** Composer-only install works without either PIE extension; all existing Runwire tests and semantics pass.

**Core adapter gate:** native mode selected explicitly; correct version and capability negotiation, lifecycle, cancellation, request/response and fault behavior; no undocumented semantic mismatch.

**Cells adapter gate:** no implicit Core dependency, safe stateful operation semantics, authenticated access and correct failure/timeout handling.

**Final gate:** documented support matrix, CI evidence, performance comparisons, security review and maintainer approval. Until then, this is a roadmap, not an implementation claim.
