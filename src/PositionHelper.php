<?php

declare(strict_types=1);

namespace App;

final class PositionHelper
{
    public const float STEP = 1000.0;
    public const float MIN_GAP = 1e-6;

    /**
     * @param list<array{id: int, position: float}> $orderedItems
     */
    public static function nextPosition(array $orderedItems): float
    {
        if ($orderedItems === []) {
            return self::STEP;
        }

        $last = $orderedItems[count($orderedItems) - 1]['position'];
        return is_finite($last) ? $last + self::STEP : self::STEP;
    }

    /**
     * Compute the new position (or full renumbered sequence when precision gap is too small)
     * when moving $movingId relative to $beforeId or $afterId.
     *
     * @param list<array{id: int, position: float}> $orderedItems Sorted ASC by position, id
     * @return array{position: float, needsRenumber: bool, newOrder: list<int>}
     */
    public static function calculateMove(
        array $orderedItems,
        int $movingId,
        ?int $beforeId,
        ?int $afterId
    ): array {
        if ($beforeId !== null && $afterId !== null) {
            throw new HttpException(400, 'invalid_position', I18n::t('error.invalid_position'));
        }

        if ($beforeId === $movingId || $afterId === $movingId) {
            throw new HttpException(400, 'invalid_position', I18n::t('error.invalid_position'));
        }

        $others = [];
        foreach ($orderedItems as $item) {
            if ($item['id'] !== $movingId) {
                $others[] = $item;
            }
        }

        $insertIndex = count($others);
        if ($beforeId !== null) {
            $found = self::findIndex($others, $beforeId);
            if ($found === null) {
                throw new HttpException(400, 'invalid_position', I18n::t('error.invalid_position'));
            }
            $insertIndex = $found;
        } elseif ($afterId !== null) {
            $found = self::findIndex($others, $afterId);
            if ($found === null) {
                throw new HttpException(400, 'invalid_position', I18n::t('error.invalid_position'));
            }
            $insertIndex = $found + 1;
        }

        $newOrder = [];
        foreach ($others as $idx => $item) {
            if ($idx === $insertIndex) {
                $newOrder[] = $movingId;
            }
            $newOrder[] = $item['id'];
        }
        if ($insertIndex === count($others)) {
            $newOrder[] = $movingId;
        }

        $prevPos = $insertIndex > 0 ? $others[$insertIndex - 1]['position'] : null;
        $nextPos = $insertIndex < count($others) ? $others[$insertIndex]['position'] : null;

        if ($prevPos === null && $nextPos === null) {
            return ['position' => self::STEP, 'needsRenumber' => false, 'newOrder' => $newOrder];
        }

        if ($prevPos === null) {
            $candidate = $nextPos - self::STEP;
            if (!is_finite($candidate) || $candidate >= $nextPos) {
                return ['position' => self::STEP, 'needsRenumber' => true, 'newOrder' => $newOrder];
            }
            return ['position' => $candidate, 'needsRenumber' => false, 'newOrder' => $newOrder];
        }

        if ($nextPos === null) {
            $candidate = $prevPos + self::STEP;
            if (!is_finite($candidate) || $candidate <= $prevPos) {
                return ['position' => self::STEP * count($newOrder), 'needsRenumber' => true, 'newOrder' => $newOrder];
            }
            return ['position' => $candidate, 'needsRenumber' => false, 'newOrder' => $newOrder];
        }

        $gap = $nextPos - $prevPos;
        if (!is_finite($gap) || $gap <= self::MIN_GAP * 2.0) {
            $renumberedPos = self::STEP * ($insertIndex + 1);
            return ['position' => $renumberedPos, 'needsRenumber' => true, 'newOrder' => $newOrder];
        }

        $candidate = $prevPos + ($gap / 2.0);
        if (!is_finite($candidate) || $candidate <= $prevPos || $candidate >= $nextPos) {
            $renumberedPos = self::STEP * ($insertIndex + 1);
            return ['position' => $renumberedPos, 'needsRenumber' => true, 'newOrder' => $newOrder];
        }

        return ['position' => $candidate, 'needsRenumber' => false, 'newOrder' => $newOrder];
    }

    /**
     * @param list<array{id: int, position: float}> $items
     */
    private static function findIndex(array $items, int $id): ?int
    {
        foreach ($items as $idx => $item) {
            if ($item['id'] === $id) {
                return $idx;
            }
        }
        return null;
    }
}
