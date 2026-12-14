<?php

namespace App\Console\Commands;

use App\Models\Auth\User;
use App\Modules\Analytics\Services\ReportService;
use App\Modules\Notification\Notifications\ForecastedStockoutNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class CheckForecastedStockouts extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'inventory:check-forecasts';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Notify Admins and Managers about products at or below their forecast reorder point.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Calculating inventory forecasts...');

        $reportService = new ReportService;
        $forecast = $reportService->getInventoryForecast();

        // Products at or below their computed reorder point (lead-time demand + safety stock),
        // including those already out of stock: these need a purchase order now.
        $criticalItems = array_filter($forecast, function ($item) {
            return in_array($item['status'], ['out_of_stock', 'critical'], true);
        });

        if (empty($criticalItems)) {
            $this->info('No critical stock-outs predicted.');

            return;
        }

        $this->info('Found '.count($criticalItems).' critical items. Sending notifications...');

        // Notify Admins and Managers
        $recipients = User::where('is_active', true)
            ->whereHas('role', function ($q) {
                $q->whereIn('name', ['Admin', 'Manager']);
            })->get();

        if ($recipients->isEmpty()) {
            $this->warn('No recipients found to notify.');

            return;
        }

        foreach ($criticalItems as $item) {
            Notification::send($recipients, new ForecastedStockoutNotification(
                productId: $item['id'],
                productName: $item['name'],
                daysRemaining: $item['days_remaining'],
                estimatedDate: $item['estimated_stock_out'],
                outOfStock: $item['status'] === 'out_of_stock',
            ));
        }

        $this->info('Done!');
    }
}
