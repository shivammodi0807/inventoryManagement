<?php

namespace App\Modules\Analytics\Services;

use InvalidArgumentException;

/**
 * Safety stock for variable demand AND variable lead time:
 *
 *     SS = Z × √( LT × σd² + d² × σLT² )
 *
 *   d    average daily demand (units/day)
 *   σd   standard deviation of daily demand (units/day)
 *   LT   expected lead time (days)
 *   σLT  standard deviation of the lead time (days)
 *   Z    service-level factor (1.65 ≈ 95% chance of not running out during a lead time)
 *
 * Both terms under the root are in units², so the result is in units.
 * Pure arithmetic: no database access.
 */
class SafetyStockCalculator
{
    public const SERVICE_LEVEL_Z = 1.65;

    /**
     * @return int safety stock in whole units, rounded up
     *
     * @throws InvalidArgumentException when any input is negative
     */
    public static function calculate(float $avgDailyDemand, float $demandStdDev, float $leadTimeDays, float $leadTimeStdDev): int
    {
        foreach ([
            'average daily demand' => $avgDailyDemand,
            'demand standard deviation' => $demandStdDev,
            'lead time' => $leadTimeDays,
            'lead time standard deviation' => $leadTimeStdDev,
        ] as $name => $value) {
            if ($value < 0) {
                throw new InvalidArgumentException("Safety stock input '{$name}' must not be negative, got {$value}.");
            }
        }

        $variance = $leadTimeDays * $demandStdDev ** 2 + $avgDailyDemand ** 2 * $leadTimeStdDev ** 2;

        // Round to 9 decimals first so floating-point noise (e.g. 23.100000000000001)
        // doesn't push an exact result up by one unit.
        return (int) ceil(round(self::SERVICE_LEVEL_Z * sqrt($variance), 9));
    }
}
