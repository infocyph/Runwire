#!/usr/bin/env python3
"""Sample real Linux server supervisor and descendants while a client runs."""
import json
import os
import sys
import time
from pathlib import Path

pid = int(sys.argv[1])
keep = Path(sys.argv[2])
out = Path(sys.argv[3])
ticks_by_pid = {}
rss_peak = 0
fd_peak = 0
process_peak = 0
samples = 0
started = time.monotonic()
clock_ticks = os.sysconf("SC_CLK_TCK")
detail = len(sys.argv) == 5 and sys.argv[4] == "--detail"
next_detail = started
pss_peak = None
pss_samples = 0
cgroup_peak = None
cgroup_samples = 0
cgroup_path = None
cgroup_stable = True


def cgroup_memory(root):
    """Sample the entire verified v2 membership, not server-private memory."""
    try:
        membership = next(line[3:] for line in (Path("/proc") / str(root) / "cgroup").read_text().splitlines()
                          if line.startswith("0::"))
        parts = Path(membership).parts
        if not membership.startswith("/") or ".." in parts:
            return None
        directory = Path("/sys/fs/cgroup").joinpath(*parts[1:])
        # Fail closed if the runner's mount root does not correspond to membership.
        if str(root) not in (directory / "cgroup.procs").read_text().split():
            return None
        current = int((directory / "memory.current").read_text().strip())
        if current < 0:
            return None
        return membership, current
    except (OSError, ValueError, StopIteration):
        return None


def process_pss(proc, expected_start):
    """Count PSS only while the sampled process identity remains unchanged."""
    try:
        text = (proc / "smaps_rollup").read_text()
        value = int(next(line.split()[1] for line in text.splitlines() if line.startswith("Pss:")))
        stat = (proc / "stat").read_text().rsplit(") ", 1)[1].split()
        return value * 1024 if value >= 0 and stat[19] == expected_start else None
    except (OSError, IndexError, ValueError, StopIteration):
        return None


def tree(root):
    pending = [root]
    visited = set()
    while pending:
        current = pending.pop()
        if current in visited:
            continue
        visited.add(current)
        proc = Path("/proc") / str(current)
        if not proc.exists():
            continue
        yield current, proc
        children = proc / "task" / str(current) / "children"
        if children.is_file():
            pending.extend(int(v) for v in children.read_text().split())


while keep.exists():
    rss = 0
    fds = 0
    processes = 0
    detailed_sample = detail and time.monotonic() >= next_detail
    pss_total = 0
    pss_complete = True
    members = list(tree(pid)) if detailed_sample else ()
    for current, proc in members if detailed_sample else tree(pid):
        try:
            stat = (proc / "stat").read_text().rsplit(") ", 1)[1].split()
            cpu_ticks = int(stat[11]) + int(stat[12])
            start_identity = stat[19]
            text = (proc / "status").read_text()
            rss_kib = int(next(line.split()[1] for line in text.splitlines()
                               if line.startswith("VmRSS:")))
            descriptors = len(list((proc / "fd").iterdir()))
        except (OSError, IndexError, ValueError, StopIteration):
            pss_complete = False
            continue
        first, _ = ticks_by_pid.get(current, (cpu_ticks, cpu_ticks))
        ticks_by_pid[current] = (first, cpu_ticks)
        rss += rss_kib * 1024
        fds += descriptors
        processes += 1
        if detailed_sample:
            value = process_pss(proc, start_identity)
            if value is None:
                pss_complete = False
            else:
                pss_total += value
    if detailed_sample:
        next_detail = time.monotonic() + 15
        # No partial tree totals, even if a worker changed during collection.
        if (pss_complete and processes == len(members)
                and {entry[0] for entry in tree(pid)} == {entry[0] for entry in members}):
            pss_peak = max(pss_peak or 0, pss_total)
            pss_samples += 1
        memory = cgroup_memory(pid)
        if memory is not None:
            membership, current = memory
            if cgroup_path is not None and membership != cgroup_path:
                cgroup_stable = False
            cgroup_path = membership
            cgroup_peak = max(cgroup_peak or 0, current)
            cgroup_samples += 1
    if processes == 0:
        raise SystemExit("No Runwire server supervisor/worker tree sampled")
    rss_peak = max(rss_peak, rss)
    fd_peak = max(fd_peak, fds)
    process_peak = max(process_peak, processes)
    samples += 1
    time.sleep(0.15)

elapsed = time.monotonic() - started
cpu_seconds = sum(max(0, last - first) for first, last in ticks_by_pid.values()) / clock_ticks
result = {
    "samples": samples, "duration_seconds": round(elapsed, 3),
    "cpu_percent": round(cpu_seconds / max(elapsed, 0.01) * 100, 3),
    "rss_peak_bytes": rss_peak, "fd_peak_count": fd_peak,
    "peak_process_count": process_peak
}
if detail:
    result.update({
        "tree_pss_measurement_scope": "visible_leader_thread_descendants_identity_checked_not_atomic",
        "tree_pss_peak_sampled_bytes": pss_peak,
        "tree_pss_complete_samples": pss_samples,
        "cgroup_scope": "whole_verified_v2_membership_includes_other_runner_processes",
        "cgroup_membership": cgroup_path if cgroup_stable else None,
        "cgroup_memory_current_peak_sampled_bytes": cgroup_peak if cgroup_stable else None,
        "cgroup_memory_samples": cgroup_samples if cgroup_stable else 0,
        "non_php_native_allocator_bytes": None,
        "non_php_native_allocator_reason": "not directly exposed by the portable runtime"
    })
out.write_text(json.dumps(result, indent=2) + "\n")
