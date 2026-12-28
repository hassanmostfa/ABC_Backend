<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\OfferListFilterRequest;
use App\Http\Resources\Mobile\OfferListResource;
use App\Http\Resources\Mobile\OfferResource;
use App\Models\Setting;
use App\Repositories\Offers\OfferRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AppContentController extends BaseApiController
{
    public function __construct(
        protected OfferRepositoryInterface $offerRepository
    ) {}

    /**
     * Get locale from Accept-Language header (or locale param), defaults to 'en'.
     */
    private function getLocaleFromRequest(Request $request): string
    {
        $acceptLanguage = $request->header('Accept-Language');

        if ($acceptLanguage) {
            $languages = explode(',', $acceptLanguage);
            $primaryLanguage = strtolower(trim(explode(';', $languages[0])[0]));

            if (str_starts_with($primaryLanguage, 'ar')) {
                return 'ar';
            }
            if (str_starts_with($primaryLanguage, 'en')) {
                return 'en';
            }
        }

        $localeParam = $request->input('locale', 'en');
        return in_array($localeParam, ['en', 'ar']) ? $localeParam : 'en';
    }

    /**
     * Get about content by Accept-Language header.
     */
    public function getAbout(Request $request): JsonResponse
    {
        $locale = $this->getLocaleFromRequest($request);
        $content = Setting::getTranslatedValue('about', $locale, '');

        return $this->successResponse(
            ['content' => $content, 'locale' => $locale],
            'About content retrieved successfully'
        );
    }

    /**
     * Get terms and conditions by Accept-Language header.
     */
    public function getTermsAndConditions(Request $request): JsonResponse
    {
        $locale = $this->getLocaleFromRequest($request);
        $content = Setting::getTranslatedValue('terms_and_conditions', $locale, '');

        return $this->successResponse(
            ['content' => $content, 'locale' => $locale],
            'Terms and conditions retrieved successfully'
        );
    }

    /**
     * Get order-related settings: tax, delivery_price, minimum_home_order, app ordering status
     * and payment method visibility (true = shown, false = hidden).
     */
    public function getOrderSettings(Request $request): JsonResponse
    {
        $locale = $this->getLocaleFromRequest($request);
        $paymentMethods = Setting::paymentMethodEnabledSettings();

        return $this->successResponse(
            [
                'tax' => (float) Setting::getValue('tax', 0.15),
                'delivery_price' => (float) Setting::getValue('delivery_price', 0),
                'minimum_home_order' => (float) Setting::getValue('minimum_home_order', 0),
                'ordering_enabled' => (bool) (Setting::getValue('app_ordering_enabled', '1') === '1' || Setting::getValue('app_ordering_enabled', '1') === 1),
                'ordering_disabled_message' => (string) Setting::getTranslatedValue('app_ordering_disabled_message', $locale, ''),
                'cash_payment_enabled' => $paymentMethods['cash'],
                'wallet_payment_enabled' => $paymentMethods['wallet'],
                'credit_card_payment_enabled' => $paymentMethods['credit_card'],
                'knet_payment_enabled' => $paymentMethods['knet'],
                'apple_pay_payment_enabled' => $paymentMethods['apple_pay'],
            ],
            'Order settings retrieved successfully'
        );
    }

    /**
     * Public payment method visibility flags (no auth): true = shown, false = hidden.
     */
    public function getPaymentMethods(): JsonResponse
    {
        $paymentMethods = Setting::paymentMethodEnabledSettings();

        return $this->successResponse(
            [
                'cash_payment_enabled' => $paymentMethods['cash'],
                'wallet_payment_enabled' => $paymentMethods['wallet'],
                'credit_card_payment_enabled' => $paymentMethods['credit_card'],
                'knet_payment_enabled' => $paymentMethods['knet'],
                'apple_pay_payment_enabled' => $paymentMethods['apple_pay'],
            ],
            'Payment methods settings retrieved successfully'
        );
    }

    /**
     * Display a listing of active offers with pagination and filters.
     * Response shape matches the mobile offers index API.
     */
    public function getOffers(OfferListFilterRequest $request): JsonResponse
    {
        try {
            $perPage = $request->input('per_page', 15);
            $filters = $request->offerFilters(activeOnly: true);

            // Exclude subscription and dashboard-only offers for website
            $filters['exclude_subscription'] = true;
            $filters['exclude_dashboard_only'] = true;
            unset($filters['is_dashboard_only']);

            $offers = $this->offerRepository->getAllPaginated($filters, $perPage);
            $transformedOffers = OfferListResource::collection($offers->items());

            $response = [
                'success' => true,
                'message' => 'Offers retrieved successfully',
                'data' => $transformedOffers,
                'pagination' => [
                    'current_page' => $offers->currentPage(),
                    'last_page' => $offers->lastPage(),
                    'per_page' => $offers->perPage(),
                    'total' => $offers->total(),
                    'from' => $offers->firstItem(),
                    'to' => $offers->lastItem(),
                ],
            ];

            if (!empty($filters)) {
                $response['filters'] = $filters;
            }

            return response()->json($response);
        } catch (\Exception $e) {
            return $this->serverErrorResponse('An error occurred while retrieving offers: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified offer.
     * Response shape matches the mobile offer details API.
     */
    public function getOfferDetails(int $id): JsonResponse
    {
        try {
            $offer = $this->offerRepository->findById($id);

            if (!$offer || $offer->is_subscription || $offer->isDashboardOnly() || $offer->isCustomerSpecific()) {
                return $this->notFoundResponse('Offer not found');
            }

            return $this->successResponse(
                new OfferResource($offer),
                'Offer retrieved successfully'
            );
        } catch (\Exception $e) {
            return $this->serverErrorResponse('An error occurred while retrieving the offer: ' . $e->getMessage());
        }
    }
}
