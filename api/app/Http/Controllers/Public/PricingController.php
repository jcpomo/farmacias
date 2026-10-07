<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Contracts\BillingGateway;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Support\Api\ErrorCode;
use App\Support\Billing\PriceList;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Throwable;

class PricingController extends Controller
{
    public function __invoke(BillingGateway $gateway): JsonResponse
    {
        $prices = $this->prices($gateway);

        return response()->json(['data' => [
            'currency' => $prices->currency,
            'tax_percent' => (int) config('gesfar.billing.tax_percent'),
            'unit_amounts' => $prices->toArray(),
            'limits' => config('gesfar.billing.limits'),
        ]]);
    }

    private function prices(BillingGateway $gateway): PriceList
    {
        $cached = Cache::get('gesfar.pricing');
        if ($cached instanceof PriceList) {
            return $cached;
        }

        try {
            $prices = $gateway->prices();
            Cache::put('gesfar.pricing', $prices, 3600);
            Cache::forever('gesfar.pricing.last', $prices);

            return $prices;
        } catch (Throwable $e) {
            report($e);
            $last = Cache::get('gesfar.pricing.last');

            if ($last instanceof PriceList) {
                return $last;
            }

            throw new ApiException(ErrorCode::HttpError, 'Los precios no están disponibles en este momento. Inténtalo de nuevo más tarde.', 503);
        }
    }
}
