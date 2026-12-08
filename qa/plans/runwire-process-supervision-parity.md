# Runwire 4.1 — native process supervision parity

Status: implementation active; 19 logical batches. Hosted verification pending for changed source.
Base: main at `37fce79f0edd4a08680b25e66de598cc3f5f7834`.
Proposed release: 4.1.0 (additive API, not a release authorization).

## Scope and ownership

**Maintainer scope (2026-12-08): Runwire only.** All changes stay on PR #21; Foundation and Omnibus are read-only contract references. Do not modify, migrate, bump dependencies, create PRs, or trigger workflows in either downstream repository. Consumer-style fixtures run inside Runwire only; actual downstream migration/qualification is deferred to separate maintainer-authorized work.

Foundation [PR #24](https://github.com/infocyph/Foundation/pull/24), tracker B16R01, retains eight files in src/Process because Runwire 4.0.2 is not a complete replacement for its command/worker supervision contracts. Move general child-process execution and lifecycle mechanics into Runwire; Foundation retains application command selection, scheduler/lease policy and configuration. Omnibus [worker supervision plan](https://github.com/infocyph/Omnibus/blob/feature/runwire-worker-supervision/qa/plans/omnibus-runwire-worker-supervision.md) is a separate consumer task: Supervisor owns forked PHP workers, ProcessRunner owns executable subprocesses. Do not force forked PHP closures into external commands.

References: [Foundation process sources](https://github.com/infocyph/Foundation/tree/feature/foundation-production-remediation/src/Process), [Foundation tracker](https://github.com/infocyph/Foundation/blob/feature/foundation-production-remediation/qa/plans/foundation-production-remediation.md), [ecosystem Runwire feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/runwire.md), [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md).

## Confirmed baseline and compatibility

- Existing Command/ProcessPolicy/ProcessRunner already own absolute executable validation, explicit environment and working-directory allowlists, bounded argv/stdin/output/deadlines, stream consumers, monotonic clocks, and termination escalation. Retain these defaults and public calling patterns; do not loosen policy for untrusted callers.
- ProcessRunner::run currently accepts Command and optional output consumers; no per-process external cancellation or heartbeat control. Command timeout must be finite and positive; no inactivity deadline. TerminationReason currently has EXITED, OUTPUT_LIMIT and TIMEOUT. Any new enum cases require exhaustive-match migration guidance.
- IoMode::INHERIT exists for stdout/stderr; stdin currently uses a null device or a pipe. Direct terminal input ownership is not equivalent to a stream producer.
- ProcessHandle/ProcessTerminator already isolate POSIX groups and enumerate Linux descendants. Review gaps when the direct child exits first, fork/reparent races, group setup failure and Windows tree/path handling; do not describe existing POSIX support as absent.
- Foundation ProcessOptions additionally supports callback cancellation, heartbeat loss, idle timeout, direct terminal streams, inherited environment overlays, shell/relative command inputs, nullable total timeout/output ceiling and configurable signal handling. Preserve required behavior through explicit safe policies or deliberate Foundation migrations, not unrestricted defaults. Foundation permits breaking changes, but Runwire 4.x compatibility is a goal.
- Existing Runwire ProcessExecutor and Supervisor are distinct execution owners. Reuse existing cancellation, time and signal primitives where compatible; avoid a competing event loop, supervisor, or duplicated state machine.

## Ordered implementation tracker

One logical batch = one commit, tracker update in the same commit. No automatic merge or release. Use GitHub Actions on ubuntu-latest for mandatory QA/analysis/security; add targeted portable platform jobs only where necessary for claimed Windows/macOS support. Cancel superseded runs, avoid duplicate push/PR jobs. Review current Composer versions before edits; preserve PHP 8.4/8.5/8.6 and optional extension boundaries. Analyzer batches 50+ findings where available; no suppressions, vendor patches or reduced assertions to make green.

| Batch | Status | Work and exit evidence |
| --- | --- | --- |
| RW-P00 | Baseline verified; audit recorded, remaining inventory pending | Freeze main and released 4.0.2 contracts; inventory all Foundation process call sites and tests, Runwire ProcessExecutor/ProcessRunner/Supervisor consumers and downstream 4.x integrations. Classify required behavior vs unsafe legacy behavior, record ownership and API/BC matrix. Establish hosted baseline. |
| RW-P00A | Overflow/deadline/read fixes committed; CI pending; select/write classification deferred to P08 | Reproduce existing post-exit overflow, stale deadline polling and I/O failure classification; land focused regressions with root-cause fixes, not deliberately red commits. Keep existing truncate semantics. |
| RW-P00B | First-cause transition committed; CI pending; cleanup hardening P06A | Establish stable first-cause termination transition, raw exit/signal contract, exception preservation and compatibility rules before adding new causes. |
| RW-P01 | Open | Add explicit process cancellation via existing Runwire cancellation primitive or compatible control callback; optional only, check without output, before start and during waits. Monotonic bounded polling, first cause stable, terminate/reap even if callback throws, preserve original exception. Test cancel before launch, silent active child, input/output waits, post-exit and concurrent independent runs. |
| RW-P02 | Open | Add optional heartbeat with explicit interval and monotonic scheduling independent of output. Lease loss triggers distinct termination, exceptions preserve original failure and clean child. No busy-spin or default per-chunk callback overhead. Test renewal, loss, no output, throwing callback and interaction with cancellation/deadline. |
| RW-P03 | Open | Add optional idle timeout. Define activity (stdout/stderr and documented successful input progress), startup baseline and exact deadline; use nearest deadline in I/O wait. Define unsupported direct-terminal inactivity detection explicitly; do not silently misrepresent it. Test silent vs progressing child, boundary and combined deadlines. |
| RW-P04 | Open | Add explicit inherited stdin/full interactive mode and parent signal policy; retain capture/stream/discard and independent stream options. No false claim of PTY allocation. Preserve TTY ownership, avoid unsafe process-group detachment in interactive mode; restore prior handlers/async flags on all exits; account for nested/concurrent signal ownership. Test terminal and redirected streams, SIGINT/SIGTERM, handler restoration and callback exceptions. |
| RW-P04A | Open | Explicit parent signal ownership, optional guarded PCNTL boundary, handler restoration/partial-install failures and nested ownership tests. Do not interfere with Supervisor or other caller-owned handlers. |
| RW-P05 | Open | Separate capture retention budget from total streamed bytes; support long-running supervised commands through explicit trusted no-total-deadline or renewed deadline policy with finite termination bounds and bounded memory. Preserve existing finite defaults/overflow semantics. Explicit privileged unbounded capture only if required and approved after call-site review; prefer migration to streaming/spooling. Test sustained I/O, overflow, bounded retained memory, policy rejection, no loss of exit diagnostics. |
| RW-P05A | Open | Capture and callback streaming concurrently with one sink and independent bounded capture/stream limits; verify passthrough and mixed streams. |
| RW-P06 | Open | Extend existing ProcessHandle/ProcessTerminator rather than fork another lifecycle engine. Verify group and descendant cleanup when leader exits, reparenting, bounded post-exit drain, PID reuse safety, TERM/KILL escalation, detached handle cap and failure paths. Windows tree termination using a verified platform mechanism, no shell interpolation. Document limits (detached external children/unsupported platform); do not promise universal tree ownership. Hosted platform and negative orphan tests. |
| RW-P06A | Open | Bound detached handle retention and eviction; fork ownership, exception-safe cleanup and preservation of primary failures. |
| RW-P07 | Open | Preserve absolute-executable/argv bypass-shell default and allowlists. Support explicitly trusted executable lookup and validated Windows drive/UNC paths as applicable; canonicalize under allowed policy, avoid PATH/CWD hijack. Add explicit allowlisted inherited environment or overlay, do not expose ambient secrets by default. Foundation shell-string callers migrate to argv or explicit trusted shell executable; no automatic shell fallback. Test NUL, injection, symlink/escape, env/cwd/argument bounds and portable resolution. |
| RW-P07A | Open | Qualify Windows drive/UNC, process-pipe and tree behavior, and macOS/optional-extension compatibility with targeted hosted jobs. No unsupported claims. |
| RW-P08 | Open | Extend termination/result contract for cancellation, heartbeat loss, idle timeout, interruption and I/O failures with documented precedence, signal and exit-code semantics; retain existing fields/cases and finite duration reporting. Confirm exception versus result behavior on failed launch/I/O/callback, no false success on kill. Consolidate duplicated helpers only after tests; update README/API docs/migration and all 13 engineering sections. |
| RW-P08A | Open | All 13 PHPForge sections, source/type/call-hop budget and hot-path review; no speculative optimizations. |
| RW-P09 | Open | Run existing process/supervisor/executor tests, full PHPForge QA/analysis/security, exact lowest/stable installs and appropriate portable/runtime checks. Add Foundation contract fixtures for CLI/Composer, scheduler lock heartbeat, worker drain/cancel, signal and exit parity. Verify no changes to HTTP/1.1, HTTP/2, coroutine/host/supervisor APIs unless independently necessary and BC-safe. Run Runwire-owned compatibility regression checks; performance hot-path measurements only if enabled/authorized, no unsupported speed claim. |
| RW-P09A | Open | Runwire-local consumer-contract fixtures based on read-only Foundation/Omnibus requirements; actual downstream integration is deferred, not a prerequisite to changing those repositories. |
| RW-P10 | Open | Release candidate evidence, docs/distribution exclusions and review threads, record exact SHA, resolved versions, run/job links and remaining caveats. Release 4.1.0 only on maintainer authorization; downstream migrations are separate and explicitly out of scope. |

## Temporary CI scope

Maintainer-authorized: defer PHPForge benchmark matrix and release-candidate CPU/topology performance preflights during implementation. Dedicated release certification remains opt-in and must not be triggered now. Preserve package installation, runtime/protocol interoperability, portability, QA, analysis, security, and lifecycle correctness assertions (including fixture scripts in benchmarks/ when they test correctness). Re-enable performance qualification before making measured performance or full certification claims.

## Engineering and release gates

Apply all 13 PHPForge sections plus execution checkpoints. Prefer fewer classes/methods/files, one lifecycle/termination owner, bounded resource use, no hot-path service discovery or unnecessary allocations, no duplicate hash/identity primitives. Review P1 before measured P2. Keep new controls cold when disabled. Preserve optional platform dependencies and existing public defaults. No HTTP/3 or Workerman reintroduction. Existing security rules and process policy remain authoritative.

No release claim based on merely adding APIs. Hosted Runwire-local regression must demonstrate cancellation, heartbeat, idle, interactive and tree cleanup contracts required by consumers. Actual downstream integration remains deferred. Distinguish code complete, candidate verified, published verified. Full ecosystem feedback candidates outside this scoped process change remain separate, not silently closed.

## Source review findings and rulings

- RW-01/05: leader-exit cleanup and process-group establishment races (P06); PID reuse and explicit platform limitations must be tested.
- RW-02/10: post-exit output overflow can retain EXITED; expired execution deadline can cause busy polling during post-exit drain (P00A).
- RW-03/04: cleanup may mask primary callback exception; detached eviction can block (P06A).
- RW-06: persistent I/O failure is conflated with EOF/interruption (P00A/P08).
- RW-07: Windows drive-letter path rejected by separator-only validation (P07/P07A).
- RW-08: signal handlers are process-wide; Supervisor ownership must not be overridden silently (P04A).
- RW-09: descendant traversal uses repeated array_shift and lacks a clear traversal budget (P06/P08A).
- Consumer requirements: inherited stdin with forwarded output, optional total timeout, bounded capture independent of streamed volume, lease heartbeat, explicit environment overlay, raw outcome and cancellation; simultaneous capture and callback requires a single sink extension. Runwire must not own application lock or queue semantics.
- EXEC-01/03: source/behavior, security, ownership, compatibility, bounds and exact-head evidence are mandatory; pending is not verified. CORE-01/COMPAT-02 preserve defaults and existing call forms. FLOW-02 retain gates and assertions. TYPE/STRUCT/MEM/SEC/DATA/OBS/CONFIG/OPS apply to process boundaries; unrelated HTTP, database and crypto paths are out of scope unless touched. PERF-01/05 require measured evidence for speed claims, not speculative changes. Full rule-level verification remains pending.

## Evidence log

- RW-P00: published 4.0.2 tag resolves to base 37fce79f0edd4a08680b25e66de598cc3f5f7834. At plan-only head a052ee81bde9f68cc914bbb12285d6796c09f32d all six reported workflows succeeded: HTTP/2 48023298712, candidate 48023298845, portable 48023298797, Swoole 48023298765, hosted 48023298926, security/standards 48023299398 (PHP 8.4/8.5/8.6 stable/lowest and analysis passed; separate Security Report skipped). Inventory: 841 files, 14 native process files reviewed, Foundation eight process files and three direct consumer sites inspected read-only, Omnibus plan reviewed. No blanket semantic audit of unrelated files claimed. Current external dependency freshness and remaining consumer inventory pending. PHPForge principles blob c1f68be02b22a4d3377b7be91f563b12e7f68955.

- CI scope: benchmark matrix disabled via documented PHPForge run_benchmark input; candidate CPU/topology steps retained but deferred. No QA/analysis/test detector changes. Hosted verification pending.

- RW-P00A: post-exit drain no longer polls expired execution/escalation deadlines; TERMINATE overflow is recorded even when the leader already exited, TRUNCATE unchanged; failed output reads throw rather than masquerading as EOF. Added deterministic internal transition and short-lived output regression tests. Select interruption versus persistent failure and early stdin closure semantics remain P08. Hosted tests pending.

- RW-P00B: one ProcessTermination::request transition owns first-cause selection and TERM deadline, independent of raw exit/signal; subsequent causes cannot overwrite it. Existing timeout/overflow enum values retained. Failed launch, failed termination and callback exceptions remain exceptions; primary-failure cleanup hardening remains P06A. Regression covers first-cause stability; hosted verification pending.
