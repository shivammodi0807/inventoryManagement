<?php

namespace App\Modules\Analytics\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PredictionService
{
    protected string $mlUrl;

    public function __construct()
    {
        $this->mlUrl = rtrim(config('services.ml.url', 'http://localhost:8001'), '/');
    }

    /**
     * Get predictions from the database for a given product.
     */
    public function getDemandPredictions(int $productId, int $days = 30): Collection
    {
        return DB::table('predictions')
            ->where('product_id', $productId)
            ->where('type', 'demand')
            ->where('target_date', '>=', now()->toDateString())
            ->where('target_date', '<=', now()->addDays($days)->toDateString())
            ->orderBy('target_date')
            ->get();
    }

    /**
     * Call ML service to train a model for a specific product.
     * Returns false (and logs why) if the service is down or refuses, e.g. too little sales history.
     */
    public function trainDemandModel(int $productId, int $horizonDays = 30): bool
    {
        return $this->post('/train/demand', [
            'product_id' => $productId,
            'horizon_days' => $horizonDays,
        ], 300) !== null;
    }

    /**
     * Call ML service to train lead time model for a specific supplier.
     */
    public function trainLeadTimeModel(int $supplierId): bool
    {
        return $this->post('/train/lead-time', ['supplier_id' => $supplierId], 120) !== null;
    }

    /**
     * Fetch demand predictions from the ML service and store them in the database.
     *
     * Returns true when fresh predictions were stored. When the product has no
     * trained model (404), its old predictions are removed so the forecast falls
     * back to the sales average instead of showing an outdated AI forecast.
     */
    public function syncPredictions(int $productId): bool
    {
        try {
            $response = Http::timeout(30)->post("{$this->mlUrl}/predict", [
                'product_id' => $productId,
                'horizon_days' => 30,
            ]);
        } catch (ConnectionException $e) {
            Log::warning("ML service unreachable while syncing product {$productId}: {$e->getMessage()}");

            return false;
        }

        if ($response->status() === 404) {
            $this->clearFutureDemandPredictions($productId);

            return false;
        }

        $predictions = $response->successful() ? $response->json('predictions') : null;
        if (! is_array($predictions) || $predictions === []) {
            Log::warning("ML service returned no predictions for product {$productId} (HTTP {$response->status()}).");

            return false;
        }

        $now = now();
        $inserts = array_map(fn (array $pred) => [
            'product_id' => $productId,
            'type' => 'demand',
            'target_date' => $pred['date'],
            'predicted_value' => $pred['demand'],
            'confidence_lower' => $pred['lower'],
            'confidence_upper' => $pred['upper'],
            'model_used' => 'prophet',
            'created_at' => $now,
            'updated_at' => $now,
        ], $predictions);

        DB::transaction(function () use ($productId, $inserts) {
            $this->clearFutureDemandPredictions($productId);
            DB::table('predictions')->insert($inserts);
        });

        return true;
    }

    /**
     * Fetch the predicted lead time for a supplier and store it in the database.
     * One row per supplier: predicted days in predicted_value, spread in std_dev_days.
     */
    public function syncLeadTimePrediction(int $supplierId): bool
    {
        try {
            $response = Http::timeout(30)->post("{$this->mlUrl}/predict/lead-time", [
                'supplier_id' => $supplierId,
                'month' => now()->month,
            ]);
        } catch (ConnectionException $e) {
            Log::warning("ML service unreachable while syncing lead time for supplier {$supplierId}: {$e->getMessage()}");

            return false;
        }

        if ($response->status() === 404) {
            DB::table('predictions')->where('supplier_id', $supplierId)->where('type', 'lead_time')->delete();

            return false;
        }

        if (! $response->successful() || $response->json('predicted_lead_time_days') === null) {
            Log::warning("ML service returned no lead time for supplier {$supplierId} (HTTP {$response->status()}).");

            return false;
        }

        DB::transaction(function () use ($supplierId, $response) {
            DB::table('predictions')->where('supplier_id', $supplierId)->where('type', 'lead_time')->delete();
            DB::table('predictions')->insert([
                'supplier_id' => $supplierId,
                'type' => 'lead_time',
                'target_date' => now()->toDateString(),
                'predicted_value' => (float) $response->json('predicted_lead_time_days'),
                'std_dev_days' => (float) $response->json('std_dev_days'),
                'model_used' => 'random_forest',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return true;
    }

    /**
     * Calculate Safety Stock based on AI predictions.
     * Service Level = 95% (Z-score = 1.65)
     */
    public function calculateSafetyStock(int $productId, float $stdDevLeadTime, float $avgDailyDemand): float
    {
        // Safety Stock = Z * stdDev(LT) * SQRT(AvgDemand)
        $zScore = 1.65; // 95%

        $safetyStock = $zScore * $stdDevLeadTime * sqrt($avgDailyDemand);

        return round($safetyStock);
    }

    private function clearFutureDemandPredictions(int $productId): void
    {
        DB::table('predictions')
            ->where('product_id', $productId)
            ->where('type', 'demand')
            ->where('target_date', '>=', now()->toDateString())
            ->delete();
    }

    /**
     * POST to the ML service. Returns the decoded JSON, or null if the service is
     * unreachable or answered with an error (the reason is logged).
     */
    private function post(string $path, array $payload, int $timeout): ?array
    {
        try {
            $response = Http::timeout($timeout)->post("{$this->mlUrl}{$path}", $payload);
        } catch (ConnectionException $e) {
            Log::warning("ML service unreachable ({$path}): {$e->getMessage()}");

            return null;
        }

        if (! $response->successful()) {
            Log::info("ML service refused {$path} (HTTP {$response->status()}): ".$response->json('detail', $response->body()));

            return null;
        }

        return $response->json() ?? [];
    }
}
