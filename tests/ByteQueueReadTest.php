<?php

declare(strict_types=1);

use Infocyph\Runwire\Network\Internal\ByteBudget;
use Infocyph\Runwire\Network\Internal\ByteQueue;

it('preserves partial chunk reads, front peeks and exact shared byte accounting', function (): void {
    $budget = new ByteBudget(32);
    $queue = new ByteQueue($budget);
    $queue->append('abc');
    $queue->append('DEFG');
    $queue->append('hij');

    expect($queue->read(2))->toBe('ab')
        ->and($queue->peek())->toBe('cDEFGhij')
        ->and($queue->front(3))->toBe('c')
        ->and($queue->bytes())->toBe(8)
        ->and($budget->used())->toBe(8);

    expect($queue->read(5))->toBe('cDEFG')
        ->and($queue->peek())->toBe('hij')
        ->and($queue->bytes())->toBe(3)
        ->and($budget->used())->toBe(3);

    $queue->append('klm');
    expect($queue->read(128))->toBe('hijklm')
        ->and($queue->read(1))->toBe('')
        ->and($queue->bytes())->toBe(0)
        ->and($budget->used())->toBe(0);
});

it('reads across compaction boundaries without leaking or duplicating bytes', function (): void {
    $budget = new ByteBudget(4_096);
    $queue = new ByteQueue($budget);
    $expected = '';
    for ($i = 0; $i < 300; ++$i) {
        $chunk = sprintf('%03d-', $i);
        $expected .= $chunk;
        $queue->append($chunk);
    }

    $actual = '';
    while (!$queue->isEmpty()) {
        $actual .= $queue->read(91);
        expect($budget->used())->toBe($queue->bytes());
    }

    expect($actual)->toBe($expected)
        ->and($queue->bytes())->toBe(0)
        ->and($queue->peek())->toBe('')
        ->and($budget->used())->toBe(0);

    $queue->append('reuse');
    expect($queue->read(10))->toBe('reuse')
        ->and($budget->used())->toBe(0);
});

it('keeps interleaved read, discard and clear semantics bounded', function (): void {
    $budget = new ByteBudget(10);
    $queue = new ByteQueue($budget);
    $queue->append('12345');
    $queue->append('67890');
    expect($budget->used())->toBe(10)
        ->and(fn() => $queue->append('x'))->toThrow(OverflowException::class);
    expect($queue->read(3))->toBe('123')
        ->and($queue->peek())->toBe('4567890');
    $queue->discard(4);
    expect($queue->read(5))->toBe('890')
        ->and($queue->bytes())->toBe(0)
        ->and($budget->used())->toBe(0);

    $queue->append('abc');
    $queue->clear();
    expect($budget->used())->toBe(0)
        ->and($queue->peek())->toBe('');
});

it('peeks and consumes the active single chunk without leaking budget across partial offsets', function (): void {
    $budget = new ByteBudget(16);
    $queue = new ByteQueue($budget);
    $queue->append('abcdef');
    $queue->append('GHI');

    expect($queue->peek(4))->toBe('abcd')
        ->and($queue->read(2))->toBe('ab')
        ->and($queue->peek(2))->toBe('cd')
        ->and($queue->bytes())->toBe(7)
        ->and($budget->used())->toBe(7);

    expect($queue->read(4))->toBe('cdef')
        ->and($queue->front(2))->toBe('GH')
        ->and($queue->peek(2))->toBe('GH')
        ->and($queue->bytes())->toBe(3)
        ->and($budget->used())->toBe(3);

    expect($queue->read(1))->toBe('G')
        ->and($queue->peek())->toBe('HI')
        ->and($queue->read(2))->toBe('HI')
        ->and($queue->bytes())->toBe(0)
        ->and($budget->used())->toBe(0);

    $queue->append('reused');
    expect($queue->peek(6))->toBe('reused')
        ->and($queue->read(6))->toBe('reused')
        ->and($budget->used())->toBe(0);
});


it('releases aggregate discard bytes once and resets a fully discarded queue for reuse', function (): void {
    $budget = new ByteBudget(1024);
    $queue = new ByteQueue($budget);
    $other = new ByteQueue($budget);
    $other->append('other');
    for ($i = 0; $i < 128; ++$i) {
        $queue->append('abcd');
    }
    $queue->discard(0);
    $queue->discard(257);
    expect($queue->bytes())->toBe(255)
        ->and($queue->front(4))->toBe('bcd')
        ->and($budget->used())->toBe(260);
    $queue->discard(255);
    expect($queue->isEmpty())->toBeTrue()
        ->and($budget->used())->toBe(5);
    $queue->append('new');
    expect($queue->read(3))->toBe('new')
        ->and($budget->used())->toBe(5);
    $other->clear();
    expect($budget->used())->toBe(0);
});

it('reuses fully drained multi-chunk queues without retaining byte charges', function (): void {
    $budget = new ByteBudget(64);
    $queue = new ByteQueue($budget);
    $other = new ByteQueue($budget);
    $other->append('held');
    for ($i = 0; $i < 100; ++$i) {
        $queue->append('ab');
        $queue->append('cd');
        expect($queue->read(4))->toBe('abcd')
            ->and($queue->bytes())->toBe(0)
            ->and($budget->used())->toBe(4);
    }
    $queue->append('again');
    expect($queue->read(5))->toBe('again')
        ->and($budget->used())->toBe(4);
});

it('joins a fully requested chunk sequence without changing sparse-head order or another owner charge', function (): void {
    $budget = new ByteBudget(1_024);
    $queue = new ByteQueue($budget);
    $other = new ByteQueue($budget);
    $other->append('reserved');
    $queue->append('discard');
    $queue->append('alpha');
    $queue->append("\0beta");
    $queue->append('gamma');
    $queue->discard(7);

    expect($queue->peek())->toBe("alpha\0betagamma")
        ->and($budget->used())->toBe(23)
        ->and($queue->read(PHP_INT_MAX))->toBe("alpha\0betagamma")
        ->and($budget->used())->toBe(8);
    $queue->append('abc');
    $queue->append('def');
    expect($queue->read(1))->toBe('a')
        ->and($queue->peek())->toBe('bcdef')
        ->and($queue->read(PHP_INT_MAX))->toBe('bcdef')
        ->and($budget->used())->toBe(8);
    $other->clear();
    expect($budget->used())->toBe(0);
});

it('finds CRLF across chunk boundaries and logical offsets without copying or consuming queued bytes', function (): void {
    $budget = new ByteBudget(64);
    $queue = new ByteQueue($budget);
    $queue->append("old\r\nab\r");
    $queue->append("\nnext");
    $queue->append("\r");
    $queue->append("\n");
    expect($queue->firstCrlfOffset())->toBe(3)
        ->and($budget->used())->toBe($queue->bytes());
    $queue->discard(5);
    expect($queue->firstCrlfOffset())->toBe(2)
        ->and($queue->read(4))->toBe("ab\r\n");
    expect($queue->firstCrlfOffset())->toBe(4)
        ->and($queue->read(6))->toBe("next\r\n")
        ->and($queue->firstCrlfOffset())->toBeNull()
        ->and($budget->used())->toBe(0);
});

it('resumes delimiter scans across appends and invalidates offsets after consumption and reuse', function (): void {
    $budget = new ByteBudget(1_024);
    $queue = new ByteQueue($budget);
    for ($i = 0; $i < 128; ++$i) {
        $queue->append('x');
        expect($queue->firstCrlfOffset())->toBeNull();
    }
    $queue->append("\r");
    expect($queue->firstCrlfOffset())->toBeNull()
        ->and($queue->firstCrlfOffset())->toBeNull();
    $queue->append("\nnext");
    expect($queue->firstCrlfOffset())->toBe(128);
    $queue->discard(100);
    expect($queue->firstCrlfOffset())->toBe(28)
        ->and($queue->read(30))->toBe(str_repeat('x', 28) . "\r\n")
        ->and($queue->firstCrlfOffset())->toBeNull();
    $queue->append("\r");
    expect($queue->firstCrlfOffset())->toBeNull();
    $queue->append("\n");
    expect($queue->firstCrlfOffset())->toBe(4)
        ->and($queue->read(6))->toBe("next\r\n")
        ->and($budget->used())->toBe(0);
    $queue->append('prefix');
    expect($queue->firstCrlfOffset())->toBeNull()
        ->and($queue->read(3))->toBe('pre');
    $queue->append("\r\n");
    expect($queue->firstCrlfOffset())->toBe(3);
    $queue->clear();
    $queue->append("\r\n");
    expect($queue->firstCrlfOffset())->toBe(0);
    $queue->clear();
    expect($budget->used())->toBe(0);
});
