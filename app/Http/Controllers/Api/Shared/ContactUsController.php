<?php

namespace App\Http\Controllers\Api\Shared;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Admin\ContactUsRequest;
use App\Http\Requests\Admin\ReplyContactUsRequest;
use App\Http\Resources\ContactUsResource;
use App\Mail\ContactUsReplyMail;
use App\Models\Admin;
use App\Repositories\ContactUs\ContactUsRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ContactUsController extends BaseApiController
{
    protected $contactUsRepository;

    public function __construct(ContactUsRepositoryInterface $contactUsRepository)
    {
        $this->contactUsRepository = $contactUsRepository;
    }

    /**
     * Store a newly created contact message in storage.
     */
    public function store(ContactUsRequest $request): JsonResponse
    {
        $contactUs = $this->contactUsRepository->create($request->validated());
        $transformedContactUs = new ContactUsResource($contactUs);

        return $this->createdResponse($transformedContactUs, 'Contact message sent successfully');
    }

    /**
     * Display a listing of contact messages (for admin use).
     */
    public function index(Request $request): JsonResponse
    {
        // Validate filter parameters
        $request->validate([
            'search' => 'nullable|string|max:255',
            'status' => 'nullable|in:read,unread,replied,unreplied',
            'sort_by' => 'nullable|in:name,email,is_read,replied_at,created_at,updated_at',
            'sort_order' => 'nullable|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        // Prepare filters
        $filters = [
            'search' => $request->input('search'),
            'status' => $request->input('status'),
            'sort_by' => $request->input('sort_by', 'created_at'),
            'sort_order' => $request->input('sort_order', 'desc'),
        ];

        // Remove empty filters
        $filters = array_filter($filters, function ($value) {
            return $value !== null && $value !== '';
        });

        $perPage = $request->input('per_page', 15);
        $contactMessages = $this->contactUsRepository->getAllPaginated($filters, $perPage);

        // Transform the data using ContactUsResource
        $transformedMessages = ContactUsResource::collection($contactMessages->items());

        // Create a custom response with pagination and filters
        $response = [
            'success' => true,
            'message' => 'Contact messages retrieved successfully',
            'data' => $transformedMessages,
            'pagination' => [
                'current_page' => $contactMessages->currentPage(),
                'last_page' => $contactMessages->lastPage(),
                'per_page' => $contactMessages->perPage(),
                'total' => $contactMessages->total(),
                'from' => $contactMessages->firstItem(),
                'to' => $contactMessages->lastItem(),
            ]
        ];

        if (!empty($filters)) {
            $response['filters'] = $filters;
        }

        return response()->json($response);
    }

    /**
     * Display the specified contact message.
     */
    public function show(int $id): JsonResponse
    {
        $contactMessage = $this->contactUsRepository->findById($id);

        if (!$contactMessage) {
            return $this->notFoundResponse('Contact message not found');
        }

        $transformedContactMessage = new ContactUsResource($contactMessage);
        return $this->resourceResponse($transformedContactMessage, 'Contact message retrieved successfully');
    }

    /**
     * Mark contact message as read.
     */
    public function markAsRead(int $id): JsonResponse
    {
        $success = $this->contactUsRepository->markAsRead($id);

        if (!$success) {
            return $this->notFoundResponse('Contact message not found');
        }

        return $this->successResponse([], 'Contact message marked as read successfully');
    }

    /**
     * Reply to a contact message and email the user via the dedicated contact_us mailer.
     */
    public function reply(ReplyContactUsRequest $request, int $id): JsonResponse
    {
        $existing = $this->contactUsRepository->findById($id);

        if (!$existing) {
            return $this->notFoundResponse('Contact message not found');
        }

        if (!$existing->email || !filter_var($existing->email, FILTER_VALIDATE_EMAIL)) {
            return $this->errorResponse('Contact message does not have a valid email address.', 422);
        }

        $admin = $request->user();
        $adminId = $admin instanceof Admin ? $admin->id : null;
        $replyText = $request->input('reply');
        $subject = $request->input('subject');

        try {
            $contactMessage = DB::transaction(function () use ($id, $replyText, $adminId, $subject) {
                $updated = $this->contactUsRepository->reply($id, $replyText, $adminId);

                Mail::mailer('contact_us')
                    ->to($updated->email)
                    ->send(new ContactUsReplyMail($updated, $subject));

                return $updated;
            });

            logAdminActivity('replied', 'ContactUs', $contactMessage->id);

            return $this->successResponse(
                new ContactUsResource($contactMessage),
                'Reply sent successfully'
            );
        } catch (\Throwable $e) {
            Log::error('Failed to send contact us reply email', [
                'contact_us_id' => $id,
                'email' => $existing->email,
                'message' => $e->getMessage(),
            ]);

            return $this->serverErrorResponse('Failed to send reply email: ' . $e->getMessage());
        }
    }


    /**
     * Remove the specified contact message from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        $deleted = $this->contactUsRepository->delete($id);

        if (!$deleted) {
            return $this->notFoundResponse('Contact message not found');
        }

        return $this->deletedResponse('Contact message deleted successfully');
    }
}
