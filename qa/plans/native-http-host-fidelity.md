# Native HTTP host fidelity

## B01 — Cookie and status fidelity

Foundation [Swoole control](https://github.com/infocyph/Foundation/actions/runs/47836675766/job/146689663900) and [OpenSwoole control](https://github.com/infocyph/Foundation/actions/runs/47836675766/job/146689663835) reproduce missing raw Cookie headers in both hosts and 419 becoming 200 on OpenSwoole with published Runwire 4.0.1 only. No Foundation or Webrick installation. Disable host cookie parsing; centralize nonempty status reasons across native and Swoole writers. Preserve raw bytes, numeric statuses and existing header validation. Add unit controls and real-host wire acceptance to the existing Swoole matrix. SEC/COMPAT/STRUCT/FLOW-02: source correction committed; hosted validation pending. No release or merge.

## B02 — Producer cancellation

Investigate independently for RoadRunner, FrankenPHP and Swoole. Do not claim support for remote disconnect notification without native evidence.

## B01.1 — Fidelity QA and migration inventory

- CORE-01 / COMPAT-01: preserve public signatures, numeric final statuses, cookie bytes and header validation. The original hosted Swoole/OpenSwoole matrix (run 47839277102) passed at 404439f.
- FLOW-02 / EXEC-02: reconcile the four reviewed changed source types in the 3.1-to-4.0 migration inventory without changing detector scope or declaration policy; correct formatting and assert the request method in the custom-status test.
- REQUEST / SEC: exercise percent-encoded, duplicate-name and empty cookie values on the real host, plus redirect and bodyless status. HTTP/2 cookie fidelity remains pending separate native qualification.
- STRUCT / PERF: reuse the existing status mapping; no new hot-path abstraction or per-request work in this batch.
- Evidence: changes staged for hosted CI; no new-head pass claimed. Dynamic fake method review and analyzer failures remain open.
 
## B01.2 — Analyzer remediation

Pending: PHPStan 29 and Psalm 13 findings per PHP 8.4/8.5/8.6 at 404439f. Review actual initialization, typing, CLI trust boundaries, TLS ALPN metadata and executor delay bounds; retain all detectors. Verify same-toolchain base comparison where needed. No suppression or scope reduction.

## B02 qualification checklist

Pending: independent host contracts, per-request cancellation ownership, producer wakeup, terminal state, cleanup, concurrent-request isolation and subsequent-request health. Distinguish observed write failure from asynchronous remote disconnect. Reuse RequestContext and RequestFinalizer; no worker-wide cancellation for individual disconnects.

### B01.2a — Typed QA state and benchmark trust boundaries

FLOW-02 / TYPE-01: replace mixed by-reference independent HTTP/2 test state with typed test-local state; retain assertions and peer cleanup; type soak payload and bounds and validate CLI argument presence. SEC / REQUEST: reuse the existing approved local evidence-path validator at the comparative reader, test wrapper rejection, and use hash_equals for the WebSocket proof. Existing taint policy unchanged. No production-path changes. Precreate wire response evidence for legitimate empty responses. Hosted verification pending; remaining readonly initialization, TLS metadata, HPACK CLI validation, bounded executor delay and fake-method review are not closed.
