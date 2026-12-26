<?php

declare(strict_types=1);

it('requires a clean source tree and a pinned candidate checkout', function (): void {
    $workflow = file_get_contents(dirname(__DIR__) . '/.github/workflows/release-certification.yml');
    if (!is_string($workflow)) {
        throw new RuntimeException('Release certification workflow must be readable.');
    }
    $preflightSections = explode('  release-preflight:', $workflow, 2);
    if (!isset($preflightSections[1])) {
        throw new RuntimeException('Release certification must contain a preflight section.');
    }
    $preflight = explode('  matched-performance:', $preflightSections[1], 2)[0];
    expect($preflight)->toContain('test ! -d docs/plans', 'test ! -d qa/plans')
        ->toContain('test "$(git rev-parse HEAD)" = "${CANDIDATE_SHA,,}"')
        ->toContain('exit 1');
    $matchedSections = explode('  matched-performance:', $workflow, 2);
    if (!isset($matchedSections[1])) {
        throw new RuntimeException('Release certification must contain matched performance.');
    }
    $matched = explode('  matched-protocols:', $matchedSections[1], 2)[0];
    expect(substr_count($matched, '          path: candidate'))->toBe(1)
        ->and(substr_count($matched, 'name: runwire-release-matched-performance'))->toBe(1)
        ->and($matched)->toContain('actual="$(git -C candidate rev-parse HEAD)"')
        ->toContain('test "$(git -C candidate rev-parse HEAD)" = "$EXPECTED_CANDIDATE"');
});

it('warms both revisions before every full measured trial and reports failed comparisons without bypassing the gate', function (): void {
    $script = file_get_contents(dirname(__DIR__) . '/benchmarks/matched_release_certification.sh');
    \PHPUnit\Framework\Assert::assertIsString($script);

    expect($script)->toContain('for trial in 1 2 3 4 5; do')
        ->and(substr_count($script, '"$baseline_build" 30 180'))->toBe(2)
        ->and(substr_count($script, '"$candidate_build" 30 180'))->toBe(2)
        ->and($script)->toContain('5.0.x-candidate', 'comparison_status=$?', 'exit "$comparison_status"')
        ->toContain('cat "$output_dir/comparison.json"', '.budget_enforced == true and .passed == true')
        ->toContain('candidate_server_dir="$baseline_dir"', 'candidate_build="$baseline_build"', 'reverse-comparison.json');

    $workflow = file_get_contents(dirname(__DIR__) . '/.github/workflows/release-certification.yml');
    \PHPUnit\Framework\Assert::assertIsString($workflow);
    expect($workflow)->toContain('RUNWIRE_COMPARISON_MODE: aa', 'release-certification/matched/aa', 'release-certification/matched/ab');
    expect($workflow)->toContain('Verify strict matched-runner CPU affinity and topology', 'release-topology-inventory.json')
        ->toContain('.published_baseline == $baseline', '.candidate_source == $candidate', '.isolation.client_separate_physical_core == true');
    $calibrationPosition = strpos($workflow, 'release-certification/matched/aa');
    $comparisonPosition = strpos($workflow, 'release-certification/matched/ab');
    \PHPUnit\Framework\Assert::assertIsInt($calibrationPosition);
    \PHPUnit\Framework\Assert::assertIsInt($comparisonPosition);
    expect($calibrationPosition)->toBeLessThan($comparisonPosition);
});
