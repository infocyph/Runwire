<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\Http2\Enum\FrameType;
use Infocyph\Runwire\Http\Http2\Internal\ConnectionError;
use Infocyph\Runwire\Http\Http2\Internal\ControlFrameBudget;
use Infocyph\Runwire\Loop\SelectLoop;

it('rejects inbound WINDOW_UPDATE floods without legitimate outbound DATA', function (): void {
    $budget = new ControlFrameBudget(new SelectLoop(), 2);
    $budget->consume(FrameType::WINDOW_UPDATE);
    $budget->consume(FrameType::WINDOW_UPDATE);

    expect(fn() => $budget->consume(FrameType::WINDOW_UPDATE))
        ->toThrow(ConnectionError::class);
});

it('credits only bounded WINDOW_UPDATE work earned from queued HTTP2 DATA', function (): void {
    $budget = new ControlFrameBudget(new SelectLoop(), 2);
    $budget->creditOutboundData(16_384);
    $budget->consume(FrameType::WINDOW_UPDATE);
    $budget->consume(FrameType::WINDOW_UPDATE);
    $budget->consume(FrameType::WINDOW_UPDATE);
    $budget->consume(FrameType::WINDOW_UPDATE);

    expect(fn() => $budget->consume(FrameType::WINDOW_UPDATE))
        ->toThrow(ConnectionError::class);
});

it('does not exempt PING or SETTINGS floods using outbound DATA credits', function (): void {
    $budget = new ControlFrameBudget(new SelectLoop(), 2);
    $budget->creditOutboundData(65_535);
    $budget->consume(FrameType::PING);
    $budget->consume(FrameType::SETTINGS);

    expect(fn() => $budget->consume(FrameType::PING))
        ->toThrow(ConnectionError::class);
});

it('caps outbound credit even for the maximum platform byte count', function (): void {
    $budget = new ControlFrameBudget(new SelectLoop(), 1);
    $budget->creditOutboundData(PHP_INT_MAX);
    for ($index = 0; $index < 9; ++$index) {
        $budget->consume(FrameType::WINDOW_UPDATE);
    }
    expect(fn() => $budget->consume(FrameType::WINDOW_UPDATE))->toThrow(ConnectionError::class);
});

it('charges priority and GOAWAY work independently of earned DATA credit', function (FrameType $type): void {
    $budget = new ControlFrameBudget(new SelectLoop(), 2);
    $budget->creditOutboundData(65_535);
    $budget->consume($type);
    $budget->consume($type);
    expect(fn() => $budget->consume($type))->toThrow(ConnectionError::class);
})->with([FrameType::PRIORITY, FrameType::GOAWAY]);

it('ignores extension semantics but charges unknown frame processing against the control ceiling', function (): void {
    $budget = new ControlFrameBudget(new SelectLoop(), 2);
    $budget->creditOutboundData(65_535);
    $budget->consume(null);
    $budget->consume(null);
    expect(fn() => $budget->consume(null))->toThrow(ConnectionError::class);
});
