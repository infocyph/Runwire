<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Internal;

use Infocyph\Runwire\Supervisor\WorkerGroup;

/**
 * Provides derived state and slot queries across supervised child records.
 */
final class ChildSet
{
    /** @param array<int, ChildRecord> $children */
    public static function canRecycle(ChildRecord $record, array $children, int $pid): bool
    {
        return $record->state->serving() && !self::hasReplacementFor($children, $pid);
    }

    /**
     * @param array<string, WorkerGroup> $groups
     * @param array<string, array<int, int>> $currentSlots
     * @param array<int, ChildRecord> $children
     */
    public static function generationReady(
        array $groups,
        array $currentSlots,
        array $children,
        int $generation,
    ): bool {
        foreach (self::slots($groups) as [$group, $slot]) {
            $pid = $currentSlots[$group->name][$slot] ?? null;
            $record = $pid !== null ? ($children[$pid] ?? null) : null;
            if ($record === null || !$record->state->serving()) {
                return false;
            }
            if ($group->reloadable && $record->generation !== $generation) {
                return false;
            }
        }

        return true;
    }

    /** @param array<int, ChildRecord> $children */
    public static function hasReplacementFor(array $children, int $pid): bool
    {
        return array_any($children, fn(ChildRecord $record): bool => $record->replacesPid === $pid);
    }

    /**
     * An admitted slot settles only with one serving owner, or after removal and reaping.
     * @param array<string, WorkerGroup> $groups
     * @param array<int, ChildRecord> $children
     */
    public static function memoryReservationSettled(string $group, int $slot, array $groups, array $children): bool
    {
        $owners = array_filter(
            $children,
            static fn(ChildRecord $child): bool => $child->group->name === $group && $child->slot === $slot,
        );
        if ($slot >= ($groups[$group]->count ?? 0)) {
            return $owners === [];
        }

        return count($owners) === 1 && array_all(
            $owners,
            static fn(ChildRecord $child): bool => $child->state->serving() && !$child->expectedStop,
        );
    }

    /**
     * @param array<string, WorkerGroup> $groups
     * @param array<string, array<int, int>> $currentSlots
     * @param array<int, ChildRecord> $children
     */
    public static function reloadComplete(
        array $groups,
        array $currentSlots,
        array $children,
        int $generation,
    ): bool {
        foreach (self::slots($groups, reloadableOnly: true) as [$group, $slot]) {
            $pid = $currentSlots[$group->name][$slot] ?? null;
            $record = $pid !== null ? ($children[$pid] ?? null) : null;

            if ($record === null
                || $record->generation !== $generation
                || !$record->state->serving()) {
                return false;
            }
        }

        return array_all(
            $children,
            static fn(ChildRecord $record): bool => !$record->group->reloadable
                || $record->generation >= $generation,
        );
    }

    /**
     * Retire a slot only if it still points to the exiting child.
     * @param array<string, array<int, int>> $currentSlots
     */
    public static function removeCurrentSlot(ChildRecord $record, array &$currentSlots): void
    {
        if (($currentSlots[$record->group->name][$record->slot] ?? null) === $record->pid) {
            unset($currentSlots[$record->group->name][$record->slot]);
        }
    }

    /**
     * Return whether a retired scale-in slot is safe to reissue after reaping its old owner.
     *
     * @param array<string, WorkerGroup> $groups
     * @param array<string, array<int,int>> $currentSlots
     * @param array<int, ChildRecord> $children
     */
    public static function shouldRestoreAfterScaleIn(
        ChildRecord $record,
        array $groups,
        array $currentSlots,
        array $children,
        bool $stopping,
        bool $reloading,
    ): bool {
        $name = $record->group->name;
        $target = $groups[$name]->count ?? 0;

        return !$stopping && !$reloading
            && $record->expectedStop && $record->slot < $target
            && !isset($currentSlots[$name][$record->slot])
            && !array_any(
                $children,
                static fn(ChildRecord $child): bool => $child->group->name === $name && $child->slot === $record->slot,
            );
    }

    /**
     * @param array<string, WorkerGroup> $groups
     * @return list<array{0: WorkerGroup, 1: int}>
     */
    public static function slots(array $groups, bool $reloadableOnly = false): array
    {
        $slots = [];
        foreach ($groups as $group) {
            if ($reloadableOnly && !$group->reloadable) {
                continue;
            }
            for ($slot = 0; $slot < $group->count; ++$slot) {
                $slots[] = [$group, $slot];
            }
        }

        return $slots;
    }

    /**
     * @param array<string, WorkerGroup> $groups
     * @param array<string, array<int, int>> $currentSlots
     * @param array<int, ChildRecord> $children
     */
    public static function unavailableReloadableSlots(
        array $groups,
        array $currentSlots,
        array $children,
    ): int {
        $unavailable = 0;
        foreach (self::slots($groups, reloadableOnly: true) as [$group, $slot]) {
            $pid = $currentSlots[$group->name][$slot] ?? null;
            $record = $pid !== null ? ($children[$pid] ?? null) : null;
            if ($record === null || !$record->state->serving()) {
                ++$unavailable;
            }
        }

        return $unavailable;
    }
}
