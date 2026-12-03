<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Admin\CustomerResource;
use App\Jobs\DispatchErpCustomerJob;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Repositories\Customers\CustomerRepositoryInterface;
use App\Rules\CustomerName;
use App\Services\ERP\ErpCustomerService;
use App\Support\KuwaitPhone;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use App\Models\Customer;

class CustomerController extends BaseApiController
{
    protected $customerRepository;

    public function __construct(CustomerRepositoryInterface $customerRepository)
    {
        $this->customerRepository = $customerRepository;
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
