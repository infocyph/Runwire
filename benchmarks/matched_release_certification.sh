#!/usr/bin/env bash
set -euo pipefail

if [ "$#" -ne 3 ]; then
  echo "Usage: $0 <baseline-dir> <candidate-dir> <output-dir>" >&2
  exit 2
fi

baseline_dir="$(cd "$1" && pwd)"
candidate_dir="$(cd "$2" && pwd)"
output_dir="$3"
mkdir -p "$output_dir"

baseline_build="${RUNWIRE_BASELINE_BUILD:?Exact published baseline identity required}"
candidate_build="${RUNWIRE_CANDIDATE_BUILD:?Exact candidate identity required}"
[[ "$baseline_build" =~ ^[0-9a-f]{40}$ && "$candidate_build" =~ ^[0-9a-f]{40}$ && "$baseline_build" != "$candidate_build" ]]
test "$(git -C "$baseline_dir" rev-parse HEAD)" = "$baseline_build"
test "$(git -C "$candidate_dir" rev-parse HEAD)" = "$candidate_build"
comparison_mode="${RUNWIRE_COMPARISON_MODE:-ab}"
candidate_server_dir="$candidate_dir"
baseline_label="4.0.1-baseline"
candidate_label="4.1.x-candidate"
case "$comparison_mode" in
  aa)
    candidate_server_dir="$baseline_dir"
    candidate_build="$baseline_build"
    baseline_label="4.0.1-control-a"
    candidate_label="4.0.1-control-b"
    ;;
  ab) ;;
  *) echo "Unknown comparison mode: $comparison_mode" >&2; exit 2 ;;
esac
printf '%s\n' "$comparison_mode" > "$output_dir/comparison-mode.txt"
php_version="$(php -r 'echo PHP_VERSION;')"
extension_versions="$(php -r '
$extensions = ["pcntl", "posix", "event", "Zend OPcache"];
$values = [];
foreach ($extensions as $extension) {
    if (!extension_loaded($extension)) {
        continue;
    }
    $version = phpversion($extension);
    $values[] = $extension . "=" . (is_string($version) && $version !== "" ? $version : "builtin");
}
echo implode(",", $values);
')"
opcache="$(php -d opcache.enable_cli=1 -r 'echo function_exists("opcache_get_status") && opcache_get_status(false) !== false ? "enabled-cli" : "disabled";')"

if [ "$opcache" != "enabled-cli" ]; then
  echo "OPcache must be enabled for matched release certification." >&2
  exit 1
fi

if ! command -v taskset >/dev/null 2>&1 || ! command -v python3 >/dev/null 2>&1; then
  echo "Matched certification requires Linux taskset and Python 3 for verifiable CPU isolation." >&2
  exit 1
fi

# Select two different physical cores from the actual runner cpuset. Both
# baseline and candidate servers use the SAME server core, sequentially;
# the benchmark client uses a separate physical core in every trial.
affinity_json="$(python3 "$candidate_dir/benchmarks/release_cpu_affinity.py")"
printf '%s\n' "$affinity_json" | jq -e \
  '.client_separate_physical_core == true and .same_server_cpu_for_baseline_and_candidate == true' >/dev/null
printf '%s\n' "$affinity_json" > "$output_dir/cpu-affinity.json"
server_cpu="$(jq -r '.server_cpu' "$output_dir/cpu-affinity.json")"
client_cpu="$(jq -r '.client_cpu' "$output_dir/cpu-affinity.json")"

tls_dir=""
if [ "${RUNWIRE_BENCH_TLS:-0}" = "1" ]; then
  command -v openssl >/dev/null 2>&1 || { echo "OpenSSL CLI required for TLS certification." >&2; exit 1; }
  tls_dir="$(mktemp -d)"
  chmod 700 "$tls_dir"
  openssl req -x509 -newkey rsa:2048 -sha256 -nodes -days 1 \
    -subj '/CN=localhost' -addext 'subjectAltName=DNS:localhost' \
    -keyout "$tls_dir/server.key" -out "$tls_dir/ca.pem" >/dev/null 2>&1
  export RUNWIRE_BENCH_TLS_CA="$tls_dir/ca.pem"
fi

baseline_pid=""
candidate_pid=""

cleanup() {
  if [ -n "$tls_dir" ]; then
    rm -rf "$tls_dir"
  fi
  for pid in "$baseline_pid" "$candidate_pid"; do
    if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
      kill -TERM "$pid" 2>/dev/null || true
      for _ in $(seq 1 100); do
        if ! kill -0 "$pid" 2>/dev/null; then
          break
        fi
        sleep 0.02
      done
      if kill -0 "$pid" 2>/dev/null; then
        kill -KILL "$pid" 2>/dev/null || true
      fi
      wait "$pid" 2>/dev/null || true
    fi
  done
}
trap cleanup EXIT

find_port() {
  php -r '
  $server = stream_socket_server("tcp://127.0.0.1:0", $errno, $error);
  if (!is_resource($server)) {
      throw new RuntimeException($error);
  }
  $name = stream_socket_get_name($server, false);
  fclose($server);
  if (!is_string($name) || !str_contains($name, ":")) {
      throw new RuntimeException("Unable to resolve ephemeral release-certification port.");
  }
  echo substr(strrchr($name, ":"), 1);
  '
}

wait_ready() {
  local port="$1"
  local pid="$2"
  local log="$3"
  for _ in $(seq 1 300); do
    if php -r '
    $socket = @stream_socket_client("tcp://127.0.0.1:" . $argv[1], $errno, $error, 0.05);
    if (!is_resource($socket)) {
        throw new RuntimeException($error);
    }
    fclose($socket);
    ' "$port" >/dev/null 2>&1
    then
      return 0
    fi
    if ! kill -0 "$pid" 2>/dev/null; then
      cat "$log" >&2
      return 1
    fi
    sleep 0.02
  done
  echo "Server on port $port did not become ready." >&2
  cat "$log" >&2
  return 1
}

start_server() {
  local root="$1"
  local port="$2"
  local log="$3"
  (
    cd "$root"
    if [ "${RUNWIRE_BENCH_TLS:-0}" = "1" ]; then
      exec taskset -c "$server_cpu" php -d opcache.enable_cli=1 \
        "$candidate_dir/benchmarks/http1_tls_server.php" "$root" "$port" \
        "$tls_dir/ca.pem" "$tls_dir/server.key"
    else
      exec taskset -c "$server_cpu" php -d opcache.enable_cli=1 benchmarks/http1_server.php "$port"
    fi
  ) >"$log" 2>&1 &
  LAST_PID=$!
}

run_evidence() {
  local label="$1"
  local port="$2"
  local pid="$3"
  local build="$4"
  local warmup="$5"
  local duration="$6"
  local result="$7"

  RUNWIRE_BENCH_TLS="${RUNWIRE_BENCH_TLS:-0}" \
  RUNWIRE_BENCH_TLS_CA="${RUNWIRE_BENCH_TLS_CA:-}" \
  RUNWIRE_RUNTIME_VERSION="$label" \
  RUNWIRE_RUNTIME_BUILD="$build" \
  RUNWIRE_PHP_VERSION="$php_version" \
  RUNWIRE_INSTRUMENTATION="release-certification-matched-pinned-physical-cores" \
  RUNWIRE_OPCACHE="$opcache" \
  RUNWIRE_EXTENSION_VERSIONS="$extension_versions" \
    taskset -c "$client_cpu" php "$candidate_dir/benchmarks/http1_sustained_bench.php" \
      "$port" 16 "$warmup" "$duration" "$pid" > "$result"

  jq -e '
    .correctness_passed == true
    and .successful_requests == .requests_total
    and .errors_total == 0
    and .timeouts_total == 0
    and .validation_failures == 0
  ' "$result" >/dev/null
}

# Reserve the baseline port before selecting the candidate's port. Selecting
# both free ports before either server binds may return the same ephemeral port.
baseline_port="$(find_port)"
start_server "$baseline_dir" "$baseline_port" "$output_dir/baseline-server.log"
baseline_pid="$LAST_PID"
wait_ready "$baseline_port" "$baseline_pid" "$output_dir/baseline-server.log"
candidate_port="$(find_port)"
if [ "$candidate_port" = "$baseline_port" ]; then
  echo "Candidate and baseline cannot share a listening port." >&2
  exit 1
fi
start_server "$candidate_server_dir" "$candidate_port" "$output_dir/candidate-server.log"
candidate_pid="$LAST_PID"
wait_ready "$candidate_port" "$candidate_pid" "$output_dir/candidate-server.log"

# Each measured trial receives its own identical 30-second warm-up.
# An idle server must not inherit a colder starting state merely because
# its comparator ran first. Retain all five 180-second samples and their
# original alternating order; do not discard outliers or relax variance.

baseline_trials=()
candidate_trials=()
for trial in 1 2 3 4 5; do
  baseline_result="$output_dir/baseline-trial-$trial.json"
  candidate_result="$output_dir/candidate-trial-$trial.json"

  if [ $((trial % 2)) -eq 1 ]; then
    run_evidence "$baseline_label" "$baseline_port" "$baseline_pid" "$baseline_build" 30 180 "$baseline_result"
    run_evidence "$candidate_label" "$candidate_port" "$candidate_pid" "$candidate_build" 30 180 "$candidate_result"
  else
    run_evidence "$candidate_label" "$candidate_port" "$candidate_pid" "$candidate_build" 30 180 "$candidate_result"
    run_evidence "$baseline_label" "$baseline_port" "$baseline_pid" "$baseline_build" 30 180 "$baseline_result"
  fi

  baseline_trials+=("$baseline_result")
  candidate_trials+=("$candidate_result")
done

php "$candidate_dir/benchmarks/sustained_summary.php" "${baseline_trials[@]}" > "$output_dir/baseline-summary.json"
php "$candidate_dir/benchmarks/sustained_summary.php" "${candidate_trials[@]}" > "$output_dir/candidate-summary.json"
cat "$output_dir/baseline-summary.json"
cat "$output_dir/candidate-summary.json"

# Preserve the comparator's nonzero status, but emit its numeric decision
# even when the strict variance or regression gate fails.
comparison_status=0
php "$candidate_dir/benchmarks/regression_compare.php" \
  "$output_dir/baseline-summary.json" \
  "$output_dir/candidate-summary.json" \
  > "$output_dir/comparison.json" || comparison_status=$?
cat "$output_dir/comparison.json"
if [ "$comparison_status" -ne 0 ]; then
  exit "$comparison_status"
fi
jq -e '.budget_enforced == true and .passed == true' "$output_dir/comparison.json" >/dev/null

# A/A must pass in both directions; a one-sided improvement is also noise.
if [ "$comparison_mode" = "aa" ]; then
  reverse_status=0
  php "$candidate_dir/benchmarks/regression_compare.php" \
    "$output_dir/candidate-summary.json" "$output_dir/baseline-summary.json" \
    > "$output_dir/reverse-comparison.json" || reverse_status=$?
  cat "$output_dir/reverse-comparison.json"
  test "$reverse_status" -eq 0
  jq -e '.budget_enforced == true and .passed == true' "$output_dir/reverse-comparison.json" >/dev/null
fi
