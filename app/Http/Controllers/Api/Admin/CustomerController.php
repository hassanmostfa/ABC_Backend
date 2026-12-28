<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Admin\CustomerReferralResource;
use App\Http\Resources\Admin\CustomerResource;
use App\Jobs\DispatchErpCustomerJob;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Repositories\Customers\CustomerRepositoryInterface;
use App\Rules\CustomerName;
use App\Services\ERP\ErpCustomerService;
use App\Services\Referral\CustomerReferralDetailsService;
use App\Support\KuwaitPhone;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use App\Models\Customer;

class CustomerController extends BaseApiController
{
    protected $customerRepository;
    protected $customerReferralDetailsService;

    public function __construct(
        CustomerRepositoryInterface $customerRepository,
        CustomerReferralDetailsService $customerReferralDetailsService
    ) {
        $this->customerRepository = $customerRepository;
        $this->customerReferralDetailsService = $customerReferralDetailsService;
    }

    /**
     * Display a listing of the customers with pagination, search and filters.
     */
    public function index(Request $request): JsonResponse
    {
        // Validate filter parameters
        $request->validate([
            'search' => 'nullable|string|max:255',
            'status' => 'nullable|in:active,inactive',
            'platform' => 'nullable|in:ios,android',
            'is_completed' => 'nullable|boolean',
            'has_wallet_balance' => 'nullable|boolean',
            'has_referrals' => 'nullable|boolean',
            'min_points' => 'nullable|integer|min:0',
            'max_points' => 'nullable|integer|min:0|gte:min_points',
            'sort_by' => 'nullable|in:name,phone,email,points,is_active,created_at,updated_at',
            'sort_order' => 'nullable|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        // Prepare filters
        $filters = [
            'search' => $request->input('search'),
            'status' => $request->input('status'),
            'platform' => $request->input('platform'),
            'is_completed' => $request->boolean('is_completed', true),
            'has_wallet_balance' => $request->boolean('has_wallet_balance') ? true : null,
            'has_referrals' => $request->boolean('has_referrals') ? true : null,
            'min_points' => $request->input('min_points'),
            'max_points' => $request->input('max_points'),
            'sort_by' => $request->input('sort_by', 'created_at'),
            'sort_order' => $request->input('sort_order', 'desc'),
        ];

        // Remove empty filters
        $filters = array_filter($filters, function ($value) {
            return $value !== null && $value !== '';
        });

        $perPage = $request->input('per_page', 15);
        $customers = $this->customerRepository->getAllPaginated($filters, $perPage);

        // Transform customers using resource
        $transformedCustomers = CustomerResource::collection($customers->items());

        // Create a custom response with pagination and filters
        $response = [
            'success' => true,
            'message' => 'Customers retrieved successfully',
            'data' => $transformedCustomers,
            'pagination' => [
                'current_page' => $customers->currentPage(),
                'last_page' => $customers->lastPage(),
                'per_page' => $customers->perPage(),
                'total' => $customers->total(),
                'from' => $customers->firstItem(),
                'to' => $customers->lastItem(),
            ]
        ];

        if (!empty($filters)) {
            $response['filters'] = $filters;
        }

        return response()->json($response);
    }

    /**
     * Store a newly created customer in storage.
     */
    public function store(Request $request): JsonResponse
    {
        if ($request->filled('phone')) {
            $request->merge(['phone' => KuwaitPhone::normalize($request->input('phone'))]);
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255', new CustomerName()],
            'phone' => [
                'required',
                'string',
                'max:20',
                'unique:customers,phone',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (KuwaitPhone::findCustomer($value) !== null) {
                        $fail('The phone has already been taken.');
                    }
                },
            ],
            'customer_code' => 'nullable|string|max:100|unique:customers,customer_code',
            'email' => 'nullable|email|max:255|unique:customers,email',
            'is_active' => 'boolean',
            'is_credit' => 'boolean',
            'points' => 'integer|min:0',
            'addresses' => 'nullable|array',
            'addresses.*.country_id' => 'required_with:addresses|integer|exists:countries,id',
            'addresses.*.governorate_id' => 'required_with:addresses|integer|exists:governorates,id',
            'addresses.*.area_id' => 'required_with:addresses|integer|exists:areas,id',
            'addresses.*.lat' => 'nullable|numeric|between:-90,90',
            'addresses.*.lng' => 'nullable|numeric|between:-180,180',
            'addresses.*.type' => 'nullable|in:apartment,house,office',
            'addresses.*.building_name' => 'nullable|string|max:255',
            'addresses.*.apartment_number' => 'nullable|string|max:255',
            'addresses.*.company' => 'nullable|string|max:255',
            'addresses.*.street' => 'nullable|string|max:255',
            'addresses.*.house' => 'nullable|string|max:255',
            'addresses.*.block' => 'nullable|string|max:255',
            'addresses.*.floor' => 'nullable|string|max:255',
            'addresses.*.phone_number' => 'nullable|string|max:20',
            'addresses.*.additional_directions' => 'nullable|string',
            'addresses.*.address_label' => 'nullable|string|max:255',
        ]);

        $customerData = $request->except('addresses');
        if (isset($customerData['name'])) {
            $customerData['name'] = CustomerName::normalize($customerData['name']);
        }
        $customerData['is_completed'] = true;
        $customer = $this->customerRepository->create($customerData);
        
        // Create addresses if provided
        if ($request->has('addresses') && is_array($request->addresses)) {
            foreach ($request->addresses as $addressData) {
                $addressData['customer_id'] = $customer->id;
                $customer->addresses()->create($addressData);
            }
        }
        
        // Load relationships
        $customer->load(['wallet', 'addresses.country', 'addresses.governorate', 'addresses.area']);

        // Log activity
        logAdminActivity('created', 'Customer', $customer->id);

        $admin = $request->user();
        $createdBy = (int) ($admin?->admin_id ?? 0);

        DispatchErpCustomerJob::dispatchAfterResponse(
            $customer->id,
            ErpCustomerService::SOURCE_CALS,
            $createdBy,
        );

        return $this->createdResponse(new CustomerResource($customer), 'Customer created successfully');
    }

    /**
     * Display the specified customer.
     */
    public function show(int $id): JsonResponse
    {
        $customer = $this->customerRepository->findById($id);

        if (!$customer) {
            return $this->notFoundResponse('Customer not found');
        }

        return $this->resourceResponse(new CustomerResource($customer), 'Customer retrieved successfully');
    }

    /**
     * Detailed referral data for one customer: totals for all customers they
     * referred, plus per-referral order/payment/subscription breakdowns.
     *
     * Query params: per_page (1-100, default 15), is_completed (optional
     * filter for the referrals list only; the summary always covers all referrals).
     */
    public function referrals(Request $request, int $id): JsonResponse
    {
        // Accept "true"/"false" query values in addition to 1/0.
        if ($request->has('is_completed') && is_string($request->input('is_completed'))) {
            $isCompletedValue = strtolower(trim($request->input('is_completed')));
            if (in_array($isCompletedValue, ['true', '1'], true)) {
                $request->merge(['is_completed' => true]);
            } elseif (in_array($isCompletedValue, ['false', '0'], true)) {
                $request->merge(['is_completed' => false]);
            }
        }

        $request->validate([
            'per_page' => 'nullable|integer|min:1|max:100',
            'is_completed' => 'nullable|boolean',
        ]);

        try {
            $customer = Customer::query()->with('wallet')->find($id);

            if (!$customer) {
                return $this->notFoundResponse('Customer not found');
            }

            $isCompletedFilter = $request->has('is_completed')
                ? $request->boolean('is_completed')
                : null;

            $result = $this->customerReferralDetailsService->details(
                $customer,
                $isCompletedFilter,
                (int) $request->input('per_page', 15)
            );

            $referrals = $result['referrals'];
            $summary = $result['summary'];

            $data = [
                'referrer' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'phone' => $customer->phone,
                    'email' => $customer->email,
                    'customer_code' => $customer->customer_code,
                    'points' => (int) ($customer->points ?? 0),
                    'referral_code' => $customer->referral_code,
                    'referral_count' => (int) $summary['completed_referrals'],
                    'wallet_balance' => (float) ($customer->wallet->balance ?? 0),
                    'is_active' => (bool) $customer->is_active,
                    'is_completed' => (bool) $customer->is_completed,
                    'is_credit' => (bool) $customer->is_credit,
                    'current_language' => $customer->current_language ?? 'en',
                    'device_platform' => $customer->device_platform,
                    'app_version' => $customer->app_version,
                    'created_at' => \format_datetime_app_tz($customer->created_at),
                    'updated_at' => \format_datetime_app_tz($customer->updated_at),
                ],
                'summary' => $summary,
                'referrals' => CustomerReferralResource::collection($referrals->items()),
                'pagination' => [
                    'current_page' => $referrals->currentPage(),
                    'last_page' => $referrals->lastPage(),
                    'per_page' => $referrals->perPage(),
                    'total' => $referrals->total(),
                    'from' => $referrals->firstItem(),
                    'to' => $referrals->lastItem(),
                ],
            ];

            if ($isCompletedFilter !== null) {
                $data['filters'] = ['is_completed' => $isCompletedFilter];
            }

            return $this->successResponse($data, 'Customer referral details retrieved successfully');
        } catch (\Exception $e) {
            return $this->serverErrorResponse('Failed to retrieve customer referral details: ' . $e->getMessage());
        }
    }

    /**
     * Update the specified customer in storage.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if ($request->filled('phone')) {
            $request->merge(['phone' => KuwaitPhone::normalize($request->input('phone'))]);
        }

        $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', new CustomerName()],
            'phone' => 'sometimes|required|string|max:20',
            'customer_code' => 'nullable|string|max:100|unique:customers,customer_code,' . $id,
            'email' => 'nullable|email|max:255|unique:customers,email,' . $id,
            'is_active' => 'boolean',
            'is_credit' => 'boolean',
            'points' => 'integer|min:0',
            'addresses' => 'nullable|array',
            'addresses.*.id' => [
                'nullable',
                'integer',
                Rule::exists('customer_addresses', 'id')->where(fn ($query) => $query->where('customer_id', $id)),
            ],
            'addresses.*.country_id' => 'required_with:addresses|integer|exists:countries,id',
            'addresses.*.governorate_id' => 'required_with:addresses|integer|exists:governorates,id',
            'addresses.*.area_id' => 'required_with:addresses|integer|exists:areas,id',
            'addresses.*.lat' => 'nullable|numeric|between:-90,90',
            'addresses.*.lng' => 'nullable|numeric|between:-180,180',
            'addresses.*.type' => 'nullable|in:apartment,house,office',
            'addresses.*.building_name' => 'nullable|string|max:255',
            'addresses.*.apartment_number' => 'nullable|string|max:255',
            'addresses.*.company' => 'nullable|string|max:255',
            'addresses.*.street' => 'nullable|string|max:255',
            'addresses.*.house' => 'nullable|string|max:255',
            'addresses.*.block' => 'nullable|string|max:255',
            'addresses.*.floor' => 'nullable|string|max:255',
            'addresses.*.phone_number' => 'nullable|string|max:20',
            'addresses.*.additional_directions' => 'nullable|string',
            'addresses.*.address_label' => 'nullable|string|max:255',
        ]);

        $customer = $this->customerRepository->findById($id);

        if (!$customer) {
            return $this->notFoundResponse('Customer not found');
        }

        $updateData = $request->except('addresses');
        if (array_key_exists('name', $updateData)) {
            $updateData['name'] = CustomerName::normalize($updateData['name']);
        }

        $customer = $this->customerRepository->update($id, $updateData);

        if ($request->has('addresses') && is_array($request->addresses)) {
            $this->syncCustomerAddresses($customer, $request->addresses);
            $customer->load(['wallet', 'addresses.country', 'addresses.governorate', 'addresses.area']);
        }

        // Log activity
        logAdminActivity('updated', 'Customer', $id);

        return $this->updatedResponse(new CustomerResource($customer), 'Customer updated successfully');
    }

    /**
     * Replace customer addresses with the submitted list (update by id, create when id is omitted).
     *
     * @param  array<int, array<string, mixed>>  $addresses
     */
    protected function syncCustomerAddresses(Customer $customer, array $addresses): void
    {
        $keepIds = [];

        foreach ($addresses as $addressData) {
            $addressId = $addressData['id'] ?? null;
            unset($addressData['id']);
            $addressData['customer_id'] = $customer->id;

            if ($addressId) {
                $customer->addresses()->whereKey($addressId)->update($addressData);
                $keepIds[] = (int) $addressId;
                continue;
            }

            $created = $customer->addresses()->create($addressData);
            $keepIds[] = $created->id;
        }

        if ($keepIds !== []) {
            $customer->addresses()->whereNotIn('id', $keepIds)->delete();
        } else {
            $customer->addresses()->delete();
        }
    }

    /**
     * Remove the specified customer from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        $customer = $this->customerRepository->findById($id);

        if (!$customer) {
            return $this->notFoundResponse('Customer not found');
        }

        if (Order::where('customer_id', $id)->exists()) {
            return $this->errorResponse('Cannot delete customer because they are related to orders.', 422);
        }

        if (Invoice::whereHas('order', fn ($query) => $query->where('customer_id', $id))->exists()) {
            return $this->errorResponse('Cannot delete customer because they are related to invoices.', 422);
        }

        if (Payment::where('customer_id', $id)->exists()) {
            return $this->errorResponse('Cannot delete customer because they are related to payments.', 422);
        }

        $deleted = $this->customerRepository->delete($id);

        if (!$deleted) {
            return $this->notFoundResponse('Customer not found');
        }

        // Log activity
        logAdminActivity('deleted', 'Customer', $id);

        return $this->deletedResponse('Customer deleted successfully');
    }

}
