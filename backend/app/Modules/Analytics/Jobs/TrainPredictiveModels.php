<?php

namespace App\Modules\Analytics\Jobs;

use App\Models\Inventory\Product;
use App\Models\Supplier\Supplier;
use App\Modules\Analytics\Services\PredictionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Nightly job (scheduled in routes/console.php): retrains every model and stores
 * fresh predictions. Products or suppliers without enough history simply keep
 * using the fallback calculations in ReportService.
 */
class TrainPredictiveModels implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Training ~20 Prophet models takes a few minutes.
    public int $timeout = 900;

    public function handle(PredictionService $predictionService): void
    {
        Log::info('Starting predictive models training job.');

        $demandSynced = 0;
        $products = Product::where('is_active', true)->get();
        foreach ($products as $product) {
            try {
                $predictionService->trainDemandModel($product->id);
                // Sync even if training was refused: an existing model may still apply,
                // and a missing model clears stale predictions.
                if ($predictionService->syncPredictions($product->id)) {
                    $demandSynced++;
                }
            } catch (\Throwable $e) {
                Log::error("Failed to train/sync demand model for product {$product->id}: ".$e->getMessage());
            }
        }

        $leadTimeSynced = 0;
        $suppliers = Supplier::where('is_active', true)->get();
        foreach ($suppliers as $supplier) {
            try {
                $predictionService->trainLeadTimeModel($supplier->id);
                if ($predictionService->syncLeadTimePrediction($supplier->id)) {
                    $leadTimeSynced++;
                }
            } catch (\Throwable $e) {
                Log::error("Failed to train/sync lead time model for supplier {$supplier->id}: ".$e->getMessage());
            }
        }

        Log::info("Finished predictive models training job: demand {$demandSynced}/{$products->count()} products, lead time {$leadTimeSynced}/{$suppliers->count()} suppliers.");
    }
}
