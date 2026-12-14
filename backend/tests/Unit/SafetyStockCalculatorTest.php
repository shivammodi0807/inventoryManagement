<?php

use App\Modules\Analytics\Services\SafetyStockCalculator;

// SS = Z × √( LT × σd² + d² × σLT² ), Z = 1.65, rounded up to whole units.
// Argument order: calculate(d, σd, LT, σLT)

test('uses both demand and lead-time variation', function () {
    // 1.65 × √(7×3² + 10²×2²) = 1.65 × √(63 + 400) = 1.65 × √463 = 1.65 × 21.5174 = 35.50 → ceil = 36
    expect(SafetyStockCalculator::calculate(10, 3, 7, 2))->toBe(36);
});

test('with steady demand (σd = 0) it reduces to Z × d × σLT', function () {
    // 1.65 × √(7×0 + 10²×2²) = 1.65 × √400 = 1.65 × 20 = 33 → 33
    expect(SafetyStockCalculator::calculate(10, 0, 7, 2))->toBe(33);
});

test('with a fixed lead time (σLT = 0) it reduces to Z × σd × √LT', function () {
    // 1.65 × √(9×3² + 10²×0) = 1.65 × √81 = 1.65 × 9 = 14.85 → ceil = 15
    expect(SafetyStockCalculator::calculate(10, 3, 9, 0))->toBe(15);
});

test('no demand at all needs no safety stock', function () {
    // 1.65 × √(7×0 + 0×2²) = 0
    expect(SafetyStockCalculator::calculate(0, 0, 7, 2))->toBe(0);
});

test('rejects negative inputs', function (float $d, float $sd, float $lt, float $slt) {
    SafetyStockCalculator::calculate($d, $sd, $lt, $slt);
})->with([
    'negative demand' => [-1, 3, 7, 2],
    'negative demand std dev' => [10, -3, 7, 2],
    'negative lead time' => [10, 3, -7, 2],
    'negative lead time std dev' => [10, 3, 7, -2],
])->throws(InvalidArgumentException::class);
