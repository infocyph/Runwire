# Native HTTP host fidelity

## B01 — Cookie and status fidelity

Foundation [Swoole control](https://github.com/infocyph/Foundation/actions/runs/47836675766/job/146689663900) and [OpenSwoole control](https://github.com/infocyph/Foundation/actions/runs/47836675766/job/146689663835) reproduce missing raw Cookie headers in both hosts and 419 becoming 200 on OpenSwoole with published Runwire 4.0.1 only. No Foundation or Webrick installation. Disable host cookie parsing; centralize nonempty status reasons across native and Swoole writers. Preserve raw bytes, numeric statuses and existing header validation. Add unit controls and real-host wire acceptance to the existing Swoole matrix. SEC/COMPAT/STRUCT/FLOW-02: source correction committed; hosted validation pending. No release or merge.

## B02 — Producer cancellation

Investigate independently for RoadRunner, FrankenPHP and Swoole. Do not claim support for remote disconnect notification without native evidence.
