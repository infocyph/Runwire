#!/usr/bin/env bash
# Matched diagnostic density; not a substitute for the frozen five-pair gate.
set -euo pipefail
output="$(mkdir -p "$1" && cd "$1" && pwd)"
workers="$2"
root="$(cd "$(dirname "$0")/.." && pwd)"
export RUNWIRE_BENCH_WORKERS="$workers"
export RUNWIRE_RUNTIME_BUILD="$(git -C "$root" rev-parse HEAD)"
python3 "$root/benchmarks/release_cpu_affinity.py" > "$output/affinity.json"
server_cpu="$(jq -r .server_cpu "$output/affinity.json")"
client_cpu="$(jq -r .client_cpu "$output/affinity.json")"
port="$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0",$e,$m);if(!$s)exit(1);$a=stream_socket_get_name($s,false);echo substr(strrchr($a,":"),1);fclose($s);')"
started="$(date +%s%N)"
setsid taskset -c "$server_cpu" php -d opcache.enable_cli=1 "$root/benchmarks/http1_server.php" "$port" > "$output/server.log" 2>&1 &
server=$!
sampler=""
cleanup() {
  rm -f "$output/sampling"
  if [ -n "$sampler" ]; then wait "$sampler" || true; fi
  kill -TERM -- "-$server" 2>/dev/null || true
  for attempt in $(seq 1 50); do
    kill -0 "$server" 2>/dev/null || break
    sleep 0.1
  done
  kill -KILL -- "-$server" 2>/dev/null || true
  wait "$server" 2>/dev/null || true
}
trap cleanup EXIT
ready=0
for attempt in $(seq 1 200); do
  kill -0 "$server" 2>/dev/null || { cat "$output/server.log"; exit 1; }
  children="$(wc -w < "/proc/$server/task/$server/children")"
  if { [ "$children" -eq "$workers" ] || { [ "$workers" -eq 1 ] && [ "$children" -eq 0 ]; }; } &&
    [ "$(taskset -c "$client_cpu" curl -fsS --max-time 1 "http://127.0.0.1:$port/benchmark" 2>/dev/null || true)" = ok ]; then
    ready=1
    break
  fi
  sleep 0.05
done
test "$ready" = 1
jq -n --argjson elapsed_ns "$(($(date +%s%N) - started))" --argjson requested "$workers" --argjson observed_children "$children" \
  '{startup_to_verified_response_ns:$elapsed_ns,requested_workers:$requested,observed_direct_children:$observed_children}' > "$output/startup.json"
touch "$output/sampling"
python3 "$root/benchmarks/c4_process_resource_sampler.py" "$server" "$output/sampling" "$output/tree.json" --detail &
sampler=$!
/usr/bin/time -f '%P' -o "$output/client-cpu.txt" taskset -c "$client_cpu" php "$root/benchmarks/http1_sustained_bench.php" "$port" 32 15 180 "$server" > "$output/client.json"
rm "$output/sampling"
wait "$sampler"
sampler=""
jq -e --argjson workers "$workers" '.workers == $workers and .correctness_passed and .continuous_duration_passed and .successful_requests == .requests_total and .successful_requests > 0 and .timeouts_total == 0 and .errors_total == 0 and .validation_failures == 0' "$output/client.json" >/dev/null
jq -e '.samples > 100 and .rss_peak_bytes > 0 and .fd_peak_count > 0 and
  ((.tree_pss_peak_sampled_bytes == null and .tree_pss_complete_samples == 0) or
   (.tree_pss_peak_sampled_bytes > 0 and .tree_pss_complete_samples > 0)) and
  ((.cgroup_memory_current_peak_sampled_bytes == null and .cgroup_memory_samples == 0) or
   (.cgroup_memory_current_peak_sampled_bytes > 0 and .cgroup_memory_samples > 0)) and
  .non_php_native_allocator_bytes == null' "$output/tree.json" >/dev/null
jq '{workers,successful_requests,throughput_rps,latency_ms,cpu_percent,rss_peak_bytes}' "$output/client.json"
cat "$output/startup.json" "$output/tree.json" "$output/client-cpu.txt"
