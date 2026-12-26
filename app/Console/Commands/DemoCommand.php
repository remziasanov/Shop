<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Demo\DemoCatalogSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('shop:demo {--force : Allow running in production} {--fresh : Delete existing demo data first} {--no-images : Do not generate photos} {--limit= : Only the first N products}')]
#[Description('Create demo catalog data: categories, products and generated photos')]
class DemoCommand extends Command
{
    public function handle(DemoCatalogSeeder $seeder): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->components->error(__('demo.production_refused'));

            return self::FAILURE;
        }

        $limit = $this->option('limit');

        if ($limit !== null && (! ctype_digit((string) $limit) || (int) $limit < 1)) {
            $this->components->error(__('demo.invalid_limit'));

            return self::FAILURE;
        }

        if (app()->isProduction()) {
            // NF-114: the demo receipts change the stock of the demo products.
            $this->components->warn(__('demo.production_receipts'));
        }

        if ($this->option('fresh')) {
            $deleted = $seeder->fresh();
            $this->components->info(__('demo.fresh_done', ['products' => $deleted['products'], 'categories' => $deleted['categories']]));
        }

        $withImages = ! $this->option('no-images');
        $report = $seeder->run($withImages, $limit !== null ? (int) $limit : null);

        $this->components->info(__('demo.summary_title'));
        $this->line(__('demo.categories', ['created' => $report['categories_created'], 'updated' => $report['categories_updated']]));
        $this->line(__('demo.products', ['created' => $report['products_created'], 'updated' => $report['products_updated']]));
        $this->line(__('demo.wholesale', ['prices' => $report['wholesale_prices'], 'variants' => $report['variants'], 'promo' => $report['promo'], 'filters' => $report['filters']]));
        $this->line($withImages
            ? __('demo.images', ['created' => $report['images_created'], 'skipped' => $report['images_skipped']])
            : __('demo.images_disabled'));

        // NF-157: shown once, written nowhere.
        if (($report['certificate_codes'] ?? []) !== []) {
            $this->line(__('demo.certificate_codes'));

            foreach ($report['certificate_codes'] as $line) {
                $this->line('  '.$line);
            }
        }

        foreach ($report['warnings'] as $warning) {
            $this->components->warn(__('demo.warning', ['message' => $warning]));
        }

        return self::SUCCESS;
    }
}
