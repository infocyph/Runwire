#!/usr/bin/env python3
"""Fixed H2 workload with an independent libcurl peer and bounded measurements."""

import argparse
import io
import json
import time

import pycurl

from adaptive_benchmark import Latencies


CONCURRENCY = 8
CONNECTION_REQUEST_LIMIT = 8000
EXPECTED_BODY = b"x" * 768


def multi_connection() -> pycurl.CurlMulti:
    multi = pycurl.CurlMulti()
    multi.setopt(pycurl.M_PIPELINING, pycurl.PIPE_MULTIPLEX)
    multi.setopt(pycurl.M_MAX_TOTAL_CONNECTIONS, 1)
    multi.setopt(pycurl.M_MAX_CONCURRENT_STREAMS, CONCURRENCY)
    return multi


def run_phase(multi, issued, port, ca_file, duration):
    options = {
        pycurl.URL: f"https://localhost:{port}/benchmark",
        pycurl.HTTP_VERSION: pycurl.CURL_HTTP_VERSION_2TLS,
        pycurl.SSL_VERIFYPEER: 1,
        pycurl.SSL_VERIFYHOST: 2,
        pycurl.CAINFO: ca_file,
        pycurl.PROXY: "",
        pycurl.IPRESOLVE: pycurl.IPRESOLVE_V4,
        pycurl.PIPEWAIT: 1,
        pycurl.TIMEOUT_MS: 5000,
        pycurl.MAXFILESIZE: len(EXPECTED_BODY),
    }
    active = {}
    latencies = Latencies()
    cpu_started = time.process_time()
    started = time.monotonic()
    deadline = started + duration
    try:
        while (now := time.monotonic()) < deadline or active:
            if now > deadline + 5:
                raise RuntimeError("The H2 phase did not drain")
            if now < deadline:
                if not active and issued == CONNECTION_REQUEST_LIMIT:
                    multi.close()
                    multi = multi_connection()
                    issued = 0
                while len(active) < CONCURRENCY and issued < CONNECTION_REQUEST_LIMIT:
                    handle = pycurl.Curl()
                    body = io.BytesIO()
                    for option, value in options.items():
                        handle.setopt(option, value)
                    handle.setopt(pycurl.WRITEDATA, body)
                    multi.add_handle(handle)
                    active[handle] = body
                    issued += 1
            _, running = multi.perform()
            _, completed, failed = multi.info_read(CONCURRENCY)
            if failed:
                raise RuntimeError(f"H2 transfer validation failed: {failed[0][2]}")
            for handle in completed:
                if (handle.getinfo(pycurl.INFO_HTTP_VERSION) != pycurl.CURL_HTTP_VERSION_2_0
                    or handle.getinfo(pycurl.RESPONSE_CODE) != 200
                    or active[handle].getvalue() != EXPECTED_BODY):
                    raise RuntimeError("H2 transfer validation failed: protocol, status or body mismatch")
                latencies.append(handle.getinfo(pycurl.TOTAL_TIME_T) / 1000)
                multi.remove_handle(handle)
                handle.close()
                del active[handle]
            if running and not completed:
                multi.select(0.1)
    except BaseException:
        for handle in active:
            multi.remove_handle(handle)
            handle.close()
        multi.close()
        raise

    elapsed = time.monotonic() - started
    if not len(latencies):
        multi.close()
        raise RuntimeError("No H2 responses were validated")
    return multi, issued, {
        "requests": len(latencies),
        "errors": 0,
        "duration_seconds": elapsed,
        "concurrency": CONCURRENCY,
        "throughput_rps": len(latencies) / elapsed,
        "p50_ms": latencies.percentile(0.50),
        "p95_ms": latencies.percentile(0.95),
        "p99_ms": latencies.percentile(0.99),
        "client_cpu_percent": (time.process_time() - cpu_started) / elapsed * 100,
        "correctness_passed": True,
    }


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("port", type=int)
    parser.add_argument("ca_file")
    parser.add_argument("warmup", type=int)
    parser.add_argument("duration", type=int)
    args = parser.parse_args()
    if not (1 <= args.port <= 65535 and args.warmup > 0 and args.duration > 0):
        parser.error("Port and durations must be in range")
    if not pycurl.version_info()[4] & pycurl.VERSION_HTTP2:
        raise SystemExit("HTTP/2 support in libcurl is required")
    multi, issued, _ = run_phase(multi_connection(), 0, args.port, args.ca_file, args.warmup)
    multi, _, result = run_phase(multi, issued, args.port, args.ca_file, args.duration)
    multi.close()
    print(json.dumps(dict(result, warmup_seconds=args.warmup, phase_seconds=args.duration,
                          protocol="h2-via-independent-libcurl", client_version=pycurl.version)))
