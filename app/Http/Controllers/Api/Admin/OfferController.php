<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Repositories\Offers\OfferRepositoryInterface;
use App\Http\Requests\OfferListFilterRequest;
use App\Http\Resources\Admin\OfferResource;
use App\Http\Requests\Admin\OfferRequest;
use App\Support\KuwaitPhone;
use App\Traits\ManagesFileUploads;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Offer;

class OfferController extends BaseApiController
{
    use ManagesFileUploads;
    
    protected $offerRepository;

    public function __construct(OfferRepositoryInterface $offerRepository)
    {
        $this->offerRepository = $offerRepository;
    }

    /**
     * Display a listing of the offers with pagination and filters.
     */
    public function index(OfferListFilterRequest $request): JsonResponse
    {
        $perPage = $request->input('per_page', 15);
        $filters = $request->offerFilters();
        
        $offers = $this->offerRepository->getAllPaginated($filters, $perPage);

        // Transform data using OfferResource
        $transformedOffers = OfferResource::collection($offers->items());

        // Create a custom response with pagination and filters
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
            ]
        ];

        if (!empty($filters)) {
            $response['filters'] = $filters;
        }

        return response()->json($response);
    }

    /**
     * Display a listing of subscription offers only with pagination and filters.
     */
    public function subscriptions(OfferListFilterRequest $request): JsonResponse
    {
        $perPage = $request->input('per_page', 15);
        $filters = $request->offerFilters();
        
        // Add filter to get only subscription offers, cheapest payable price first
        $filters['is_subscription'] = true;
        $filters['sort_by_price'] = true;
        
        $offers = $this->offerRepository->getAllPaginated($filters, $perPage);

        unset($filters['sort_by_price']);

        // Transform data using OfferResource
        $transformedOffers = OfferResource::collection($offers->items());

        // Create a custom response with pagination and filters
        $response = [
            'success' => true,
            'message' => 'Subscription offers retrieved successfully',
            'data' => $transformedOffers,
            'pagination' => [
                'current_page' => $offers->currentPage(),
                'last_page' => $offers->lastPage(),
                'per_page' => $offers->perPage(),
                'total' => $offers->total(),
                'from' => $offers->firstItem(),
                'to' => $offers->lastItem(),
            ]
        ];

        if (!empty($filters)) {
            $response['filters'] = $filters;
        }

        return response()->json($response);
    }

    /**
     * Return offers assigned to the customer found by phone.
     */
    public function byPhone(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => 'required|string|max:30',
            'active_only' => 'nullable|boolean',
        ]);

        $customer = KuwaitPhone::findCustomer($validated['phone']);

        if (!$customer) {
            return $this->notFoundResponse('Customer not found');
        }

        $offers = $this->offerRepository->getByCustomerId(
            $customer->id,
            $request->boolean('active_only')
        );

        return $this->successResponse([
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
            ],
            'offers' => OfferResource::collection($offers),
        ], $offers->isEmpty()
            ? 'No customer-specific offers found'
            : 'Customer-specific offers retrieved successfully');
    }

    /**
     * Store a newly created offer in storage.
     */
    public function store(OfferRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            $conditions = $validatedData['conditions'] ?? [];
            $rewards = $validatedData['rewards'] ?? [];
            $customerIds = array_key_exists('customer_ids', $validatedData)
                ? array_values(array_unique(array_map('intval', $validatedData['customer_ids'] ?? [])))
                : null;
            
            // Handle image upload
            if ($request->hasFile('image')) {
                $imagePath = $this->uploadFile($request->file('image'), Offer::$STORAGE_DIR, 'public');
                $validatedData['image'] = $imagePath;
            }
            
            // Remove conditions, rewards, and customer assignments from offer data
            unset($validatedData['conditions'], $validatedData['rewards'], $validatedData['customer_ids']);

            if (!empty($customerIds)) {
                $validatedData['is_dashboard_only'] = true;
            }
            
            $offer = $this->offerRepository->create($validatedData);
            
            // Create conditions
            foreach ($conditions as $conditionData) {
                $conditionData['offer_id'] = $offer->id;
                $offer->conditions()->create($conditionData);
            }
            
            // Create rewards
            foreach ($rewards as $rewardData) {
                $rewardData['offer_id'] = $offer->id;
                $offer->rewards()->create($rewardData);
            }

            if ($customerIds !== null) {
                $offer->customers()->sync($customerIds);
            }
            
            // Reload the offer with all relationships for response
            $offer = $this->offerRepository->findById($offer->id);
            
            // Log activity
            logAdminActivity('created', 'Offer', $offer->id);
            
            return $this->createdResponse($offer, 'Offer created successfully');
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create offer',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified offer.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $offer = $this->offerRepository->findById($id);

        if (!$offer) {
            return $this->notFoundResponse('Offer not found');
        }

        // Transform data using OfferResource
        $transformedOffer = new OfferResource($offer);

        return $this->resourceResponse($transformedOffer, 'Offer retrieved successfully');
    }

    /**
     * Update the specified offer in storage.
     */
    public function update(OfferRequest $request, int $id): JsonResponse
    {
        $validatedData = $request->validated();
        $conditions = $validatedData['conditions'] ?? [];
        $rewards = $validatedData['rewards'] ?? [];
        $customerIds = array_key_exists('customer_ids', $validatedData)
            ? array_values(array_unique(array_map('intval', $validatedData['customer_ids'] ?? [])))
            : null;
        
        // Get the existing offer to check for old image
        $existingOffer = $this->offerRepository->findById($id);
        
        // Handle image upload
        if ($request->hasFile('image')) {
            // Delete old image if it exists
            if ($existingOffer && $existingOffer->image && $existingOffer->deleteImage()) {
                $existingOffer->deleteImage();
            }
            
            $imagePath = $this->uploadFile($request->file('image'), Offer::$STORAGE_DIR, 'public');
            $validatedData['image'] = $imagePath;
        }
        
        // Remove conditions, rewards, and customer assignments from offer data
        unset($validatedData['conditions'], $validatedData['rewards'], $validatedData['customer_ids']);

        if (!empty($customerIds)) {
            $validatedData['is_dashboard_only'] = true;
        }
        
        $offer = $this->offerRepository->update($id, $validatedData);

        if (!$offer) {
            return $this->notFoundResponse('Offer not found');
        }

        // Update conditions - delete existing and create new ones
        $offer->conditions()->delete();
        foreach ($conditions as $conditionData) {
            $conditionData['offer_id'] = $offer->id;
            $offer->conditions()->create($conditionData);
        }
        
        // Update rewards - delete existing and create new ones
        $offer->rewards()->delete();
        foreach ($rewards as $rewardData) {
            $rewardData['offer_id'] = $offer->id;
            $offer->rewards()->create($rewardData);
        }

        if ($customerIds !== null) {
            $offer->customers()->sync($customerIds);
        }

        // Reload the offer with all relationships for response
        $offer = $this->offerRepository->findById($offer->id);

        // Log activity
        logAdminActivity('updated', 'Offer', $offer->id);

        return $this->updatedResponse($offer, 'Offer updated successfully');
    }

    /**
     * Remove the specified offer from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        // Get the offer to check for image before deletion
        $offer = $this->offerRepository->findById($id);
        
        if (!$offer) {
            return $this->notFoundResponse('Offer not found');
        }
        
        // Delete the image file if it exists
        if ($offer->image && $offer->deleteImage()) {
            $offer->deleteImage();
        }
        
        $deleted = $this->offerRepository->delete($id);

        if (!$deleted) {
            return $this->notFoundResponse('Offer not found');
        }

        // Log activity
        logAdminActivity('deleted', 'Offer', $id);

        return $this->deletedResponse('Offer deleted successfully');
    }
}
