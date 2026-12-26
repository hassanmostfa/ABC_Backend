<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\PermissionController;
use App\Http\Controllers\Api\Admin\AdminController;
use App\Http\Controllers\Api\Admin\CustomerController;
use App\Http\Controllers\Api\Admin\CategoryController;
use App\Http\Controllers\Api\Admin\SubcategoryController;
use App\Http\Controllers\Api\Admin\ProductController;
use App\Http\Controllers\Api\Admin\ProductPackagingController;
use App\Http\Controllers\Api\Admin\OfferController;
use App\Http\Controllers\Api\Admin\SubscriptionController;
use App\Http\Controllers\Api\Admin\CharityController;
use App\Http\Controllers\Api\Admin\CountryController;
use App\Http\Controllers\Api\Admin\GovernorateController;
use App\Http\Controllers\Api\Admin\AreaController;
use App\Http\Controllers\Api\Admin\SocialMediaLinkController;
use App\Http\Controllers\Api\Admin\CareerController;
use App\Http\Controllers\Api\Admin\OrderController;
use App\Http\Controllers\Api\Admin\SpecialOrderController;
use App\Http\Controllers\Api\Admin\RefundRequestController;
use App\Http\Controllers\Api\Admin\ComplaintController;
use App\Http\Controllers\Api\Admin\InvoiceController;
use App\Http\Controllers\Api\Admin\PaymentController;
use App\Http\Controllers\Api\Admin\PointsTransactionController;
use App\Http\Controllers\Api\Admin\SettingsController;
use App\Http\Controllers\Api\Admin\CustomerAddressController;
use App\Http\Controllers\Api\Admin\TeamMemberController;
use App\Http\Controllers\Api\Admin\SliderController;
use App\Http\Controllers\Api\Admin\FaqController;
use App\Http\Controllers\Api\Admin\WalletChargeOfferController;
use App\Http\Controllers\Api\Admin\ServiceController;
use App\Http\Controllers\Api\Admin\CouponController as AdminCouponController;
use App\Http\Controllers\Api\Admin\ActivityLogController;
use App\Http\Controllers\Api\Admin\NotificationController as AdminNotificationController;
use App\Http\Controllers\Api\Admin\GeneralNotificationController;
use App\Http\Controllers\Api\Admin\StatisticsController;
use App\Http\Controllers\Api\Web\ProductController as WebProductController;
use App\Http\Controllers\Api\Web\CategoryController as WebCategoryController;
use App\Http\Controllers\Api\Web\AuthController;
use App\Http\Controllers\Api\Web\SocialMediaLinkController as WebSocialMediaLinkController;
use App\Http\Controllers\Api\Web\TeamMemberController as WebTeamMemberController;
use App\Http\Controllers\Api\Web\SliderController as WebSliderController;
use App\Http\Controllers\Api\Web\AppContentController as WebAppContentController;
use App\Http\Controllers\Api\Web\NotificationController as CustomerNotificationController;
use App\Http\Controllers\Api\Shared\ContactUsController;
use App\Http\Controllers\Api\Shared\DeliverySlotController;
use App\Http\Controllers\Api\UtilsController;
use App\Http\Controllers\Api\Mobile\auth\AuthController as MobileAuthController;
use App\Http\Controllers\Api\Mobile\offers\OfferController as MobileOfferController;
use App\Http\Controllers\Api\Mobile\subscriptions\SubscriptionController as MobileSubscriptionController;
use App\Http\Controllers\Api\Mobile\services\ServiceController as MobileServiceController;
use App\Http\Controllers\Api\Mobile\categories\CategoryController as MobileCategoryController;
use App\Http\Controllers\Api\Mobile\orders\OrderController as MobileOrderController;
use App\Http\Controllers\Api\Web\orders\OrderController as WebOrderController;
use App\Http\Controllers\Api\Mobile\addresses\CustomerAddressController as MobileCustomerAddressController;
use App\Http\Controllers\Api\Mobile\locations\LocationController as MobileLocationController;
use App\Http\Controllers\Api\Mobile\payments\PaymentController as MobilePaymentController;
use App\Http\Controllers\Api\Mobile\profile\ProfileController as MobileProfileController;
use App\Http\Controllers\Api\Mobile\AppContentController as MobileAppContentController;
use App\Http\Controllers\Api\Mobile\points_transactions\PointsTransactionController as MobilePointsTransactionController;
use App\Http\Controllers\Api\Mobile\wallet\WalletController as MobileWalletController;
use App\Http\Controllers\Api\Mobile\products\ProductController as MobileProductController;
use App\Http\Controllers\Api\Mobile\coupons\CouponController as MobileCouponController;
use App\Http\Controllers\Api\Mobile\feedbacks\FeedbackController as MobileFeedbackController;
use App\Http\Controllers\Api\OctopusOrderController;
use App\Http\Controllers\Api\PublicErpOrderController;
use App\Http\Controllers\Api\WarehouseStockController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/


   // Admin Authentication Routes (Public)
Route::prefix('admin')->group(function () {
   Route::post('/login', [AdminController::class, 'login'])
      ->middleware('throttle:5,1'); // Strict rate limit: 5 attempts per minute  
   Route::post('/special-orders/login', [SpecialOrderController::class, 'login'])
      ->middleware('throttle:5,1');
});

// Admin Management Routes (Protected)
Route::middleware(['auth:sanctum', 'special-order.portal'])->prefix('admin')->group(function () {
   // Admin Authentication (Protected)
   Route::controller(AdminController::class)->group(function () {
      Route::post('/logout', 'logout');
      Route::get('/profile', 'profile');
   });

   // Dashboard Statistics
   Route::get('/statistics', [StatisticsController::class, 'index'])->middleware('admin.permission:orders,view');

   // Admin Users Management
   Route::controller(AdminController::class)->prefix('admins')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:admins,view');
         Route::post('/', 'store')->middleware('admin.permission:admins,add');
         Route::get('/roles', 'getRoles')->middleware('admin.permission:roles,view'); // This must come before {id} routes
         Route::get('/{id}', 'show')->middleware('admin.permission:admins,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:admins,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:admins,delete');
      });

   // Roles Management
   Route::controller(RoleController::class)->prefix('roles')->group(function () {
      Route::get('/', 'index')->middleware('admin.permission:roles,view');
      Route::post('/', 'store')->middleware('admin.permission:roles,add');
      Route::get('/permissions-structure', 'getPermissionsStructure')->middleware('admin.permission:roles,view');
      Route::get('/{id}', 'show')->middleware('admin.permission:roles,view');
      Route::put('/{id}', 'update')->middleware('admin.permission:roles,edit');
      Route::delete('/{id}', 'destroy')->middleware('admin.permission:roles,delete');
   });

// Permissions Management
   Route::controller(PermissionController::class)->prefix('permissions')->group(function () {
      Route::get('/', 'index')->middleware('admin.permission:permissions,view');
      Route::get('/categories', 'getCategories')->middleware('admin.permission:permissions,view');
      Route::get('/items', 'getAllItems')->middleware('admin.permission:permissions,view');
      Route::get('/categories/{category}/items', 'getItemsByCategory')->middleware('admin.permission:permissions,view');
      
      // Permission Categories
      Route::post('/categories', 'storeCategory')->middleware('admin.permission:permissions,add');
      Route::put('/categories/{category}', 'updateCategory')->middleware('admin.permission:permissions,edit');
      Route::delete('/categories/{category}', 'destroyCategory')->middleware('admin.permission:permissions,delete');
      
      // Permission Items
      Route::post('/items', 'storeItem')->middleware('admin.permission:permissions,add');
      Route::put('/items/{item}', 'updateItem')->middleware('admin.permission:permissions,edit');
      Route::delete('/items/{item}', 'destroyItem')->middleware('admin.permission:permissions,delete');
   });

      // Customers Management
      Route::controller(CustomerController::class)->prefix('customers')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:customers,view');
         Route::post('/', 'store')->middleware('admin.permission:customers,add');
         Route::get('/active', 'active')->middleware('admin.permission:customers,view');
         Route::get('/inactive', 'inactive')->middleware('admin.permission:customers,view');
         Route::get('/{id}/referrals', 'referrals')->whereNumber('id')->middleware('admin.permission:customers,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:customers,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:customers,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:customers,delete');
      });

      // Customer Addresses Management
      Route::controller(CustomerAddressController::class)->prefix('customer-addresses')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:customers,view');
         Route::post('/', 'store')->middleware('admin.permission:customers,add');
         Route::get('/customer/{customerId}', 'getByCustomer')->middleware('admin.permission:customers,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:customers,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:customers,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:customers,delete');
      });

            // Categories Management
      Route::controller(CategoryController::class)->prefix('categories')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:categories,view');
         Route::post('/', 'store')->middleware('admin.permission:categories,add');
         Route::get('/active', 'active')->middleware('admin.permission:categories,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:categories,view');
         Route::post('/{id}', 'update')->middleware('admin.permission:categories,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:categories,delete');
      });

            // Subcategories Management
      Route::controller(SubcategoryController::class)->prefix('subcategories')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:subcategories,view');
         Route::post('/', 'store')->middleware('admin.permission:subcategories,add');
         Route::get('/category/{categoryId}', 'getByCategory')->middleware('admin.permission:subcategories,view');
         Route::put('/{id}/product-variants/sort', 'sortProductVariants')->middleware('admin.permission:subcategories,edit');
         Route::get('/{id}', 'show')->middleware('admin.permission:subcategories,view');
         Route::post('/{id}', 'update')->middleware('admin.permission:subcategories,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:subcategories,delete');
      });

            // Product Packagings Management
      Route::controller(ProductPackagingController::class)->prefix('product-packagings')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:product_packagings,view');
         Route::post('/', 'store')->middleware('admin.permission:product_packagings,add');
         Route::get('/active', 'active')->middleware('admin.permission:product_packagings,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:product_packagings,view');
         Route::match(['put', 'post', 'patch'], '/{id}', 'update')->middleware('admin.permission:product_packagings,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:product_packagings,delete');
      });

            // Products Management
      Route::controller(ProductController::class)->prefix('products')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:products,view');
         Route::post('/', 'store')->middleware('admin.permission:products,add');
         Route::get('/category/{categoryId}', 'getByCategory')->middleware('admin.permission:products,view');
         Route::get('/subcategory/{subcategoryId}', 'getBySubcategory')->middleware('admin.permission:products,view');
         Route::get('/with-variants', 'getWithVariants')->middleware('admin.permission:products,view');
         Route::get('/without-variants', 'getWithoutVariants')->middleware('admin.permission:products,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:products,view');
         Route::post('/{id}', 'update')->middleware('admin.permission:products,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:products,delete');
      });

            // Offers Management
      Route::controller(OfferController::class)->prefix('offers')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:offers,view');
         Route::get('/subscriptions', 'subscriptions')->middleware('admin.permission:offers,view');
         Route::get('/by-phone', 'byPhone')->middleware('admin.permission:offers,view');
         Route::post('/', 'store')->middleware('admin.permission:offers,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:offers,view');
         Route::post('/{id}', 'update')->middleware('admin.permission:offers,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:offers,delete');
      });

            // Subscriptions Management
      Route::controller(SubscriptionController::class)->prefix('subscriptions')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:subscriptions,view');
         Route::get('/periods', 'periods')->middleware('admin.permission:subscriptions,view');
         Route::post('/', 'store')->middleware('admin.permission:subscriptions,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:subscriptions,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:subscriptions,edit');
         Route::patch('/{id}/toggle-active', 'toggleActive')->middleware('admin.permission:subscriptions,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:subscriptions,delete');
      });
  
            // Customer Subscriptions Management (purchased subscriptions)
      Route::controller(SubscriptionController::class)->prefix('customer-subscriptions')->group(function () {
         Route::get('/', 'customerSubscriptionsIndex')->middleware('admin.permission:subscriptions,view');
         Route::post('/', 'storeCustomerSubscription')->middleware(['admin.permission:subscriptions,add', 'customer.account.completed']);
         Route::get('/{id}', 'customerSubscriptionShow')->middleware('admin.permission:subscriptions,view');
         Route::patch('/{id}/cancel', 'cancelCustomerSubscription')->middleware('admin.permission:subscriptions,edit');
      });

            // Subscription Orders Management (orders from subscriptions)
      Route::controller(SubscriptionController::class)->prefix('subscription-orders')->group(function () {
         Route::get('/', 'subscriptionOrdersIndex')->middleware('admin.permission:subscriptions,view');
         Route::get('/{id}', 'subscriptionOrderShow')->whereNumber('id')->middleware('admin.permission:subscriptions,view');
      });

            // Charities Management
      Route::controller(CharityController::class)->prefix('charities')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:charities,view');
         Route::post('/', 'store')->middleware('admin.permission:charities,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:charities,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:charities,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:charities,delete');
      });

            // Countries Management
      Route::controller(CountryController::class)->prefix('countries')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:countries,view');
         Route::post('/', 'store')->middleware('admin.permission:countries,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:countries,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:countries,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:countries,delete');
      });

            // Governorates Management
      Route::controller(GovernorateController::class)->prefix('governorates')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:governorates,view');
         Route::post('/', 'store')->middleware('admin.permission:governorates,add');
         Route::get('/country/{countryId}', 'getByCountry')->middleware('admin.permission:governorates,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:governorates,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:governorates,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:governorates,delete');
      });

            // Areas Management
      Route::controller(AreaController::class)->prefix('areas')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:areas,view');
         Route::post('/', 'store')->middleware('admin.permission:areas,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:areas,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:areas,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:areas,delete');
      });

            // Social Media Links Management
      Route::controller(SocialMediaLinkController::class)->prefix('social-media-links')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:social_media_links,view');
         Route::post('/', 'store')->middleware('admin.permission:social_media_links,add');
         Route::get('/active', 'active')->middleware('admin.permission:social_media_links,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:social_media_links,view');
         Route::post('/{id}', 'update')->middleware('admin.permission:social_media_links,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:social_media_links,delete');
      });

            // Careers Management
      Route::controller(CareerController::class)->prefix('careers')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:careers,view');
         Route::post('/', 'store')->middleware('admin.permission:careers,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:careers,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:careers,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:careers,delete');
      });

            // Team Members Management
      Route::controller(TeamMemberController::class)->prefix('team-members')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:team_members,view');
         Route::post('/', 'store')->middleware('admin.permission:team_members,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:team_members,view');
         Route::post('/{id}', 'update')->middleware('admin.permission:team_members,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:team_members,delete');
      });

            // Sliders Management
      Route::controller(SliderController::class)->prefix('sliders')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:sliders,view');
         Route::post('/', 'store')->middleware('admin.permission:sliders,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:sliders,view');
         Route::post('/{id}', 'update')->middleware('admin.permission:sliders,edit');
         Route::patch('/{id}/toggle-published', 'togglePublished')->middleware('admin.permission:sliders,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:sliders,delete');
      });

      // Services Management
      Route::controller(ServiceController::class)->prefix('services')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:services,view');
         Route::post('/', 'store')->middleware('admin.permission:services,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:services,view');
         Route::post('/{id}', 'update')->middleware('admin.permission:services,edit');
         Route::patch('/{id}/toggle-active', 'toggleActive')->middleware('admin.permission:services,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:services,delete');
      });

            // FAQs Management
      Route::controller(FaqController::class)->prefix('faqs')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:faqs,view');
         Route::post('/', 'store')->middleware('admin.permission:faqs,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:faqs,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:faqs,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:faqs,delete');
      });

            // Wallet Charge Offers Management
      Route::controller(WalletChargeOfferController::class)->prefix('wallet-charge-offers')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:wallet_charge_offers,view');
         Route::post('/', 'store')->middleware('admin.permission:wallet_charge_offers,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:wallet_charge_offers,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:wallet_charge_offers,edit');
         Route::patch('/{id}/toggle-active', 'toggleActive')->middleware('admin.permission:wallet_charge_offers,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:wallet_charge_offers,delete');
      });

            // Orders Management
      Route::controller(OrderController::class)->prefix('orders')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:orders,view');
         Route::post('/', 'store')->middleware(['admin.permission:orders,add', 'customer.account.completed']);
         Route::post('/recreate-cash', 'recreateCash')->middleware(['admin.permission:order_recreate|orders,add', 'customer.account.completed']);
         Route::patch('/bulk-status', 'bulkUpdateStatus')->middleware('admin.permission:orders,edit');
         Route::post('/sync-erp-status', 'syncAllErpStatuses')->middleware('admin.permission:orders,edit');
         Route::get('/{id}', 'show')->middleware('admin.permission:orders,view');
         Route::get('/{id}/invoice-pdf', 'downloadInvoice')->middleware('admin.permission:orders,view');
         Route::put('/{id}', 'update')->middleware(['admin.permission:order_edit|orders,edit', 'prevent.update.completed.order']);
         Route::patch('/{id}/cancel', 'cancel')->middleware('admin.permission:orders,edit');
         Route::post('/{id}/regenerate-payment-link', 'regeneratePaymentLink')->middleware('admin.permission:orders,edit');
         Route::post('/{id}/refund-difference', 'refundDifference')->middleware('admin.permission:orders,edit');
         Route::post('/{id}/cancel-pending-edit', 'cancelPendingEdit')->middleware('admin.permission:orders,edit');
         Route::post('/{id}/sync-payment', 'syncPayment')->middleware('admin.permission:orders,edit');
         Route::post('/{id}/resend-to-erp', 'resendToErp')->middleware('admin.permission:orders,edit');
         Route::get('/{id}/erp-status', 'getErpStatus')->middleware('admin.permission:orders,view');
         Route::post('/{id}/sync-erp-status', 'syncErpStatus')->middleware('admin.permission:orders,edit');
         Route::post('/{id}/switch-to-payment-link', 'switchToPaymentLink')->middleware('admin.permission:orders,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:orders,delete');
      });

      // Special Orders: call center creates, home delivery manager confirms, CEO approves.
      Route::controller(SpecialOrderController::class)->prefix('special-orders')->group(function () {
         Route::post('/logout', 'logout');
         Route::get('/me', 'me')->middleware('admin.permission:special_order_confirmations|special_order_approvals,view');
         Route::get('/', 'index')->middleware('admin.permission:special_order_confirmations|special_order_approvals,view');
         Route::post('/', 'store')->middleware(['admin.permission:special_orders,add', 'customer.account.completed']);
         Route::get('/{id}', 'show')->middleware('admin.permission:special_order_confirmations|special_order_approvals,view');
         Route::patch('/{id}/confirm', 'confirm')->middleware('admin.permission:special_order_confirmations,edit');
         Route::patch('/{id}/approve', 'approve')->middleware('admin.permission:special_order_approvals,edit');
         Route::patch('/{id}/reject', 'reject')->middleware('admin.permission:special_order_confirmations|special_order_approvals,edit');
      });

      // Refund Requests Management
      Route::controller(RefundRequestController::class)->prefix('refund-requests')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:refund_requests,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:refund_requests,view');
         Route::patch('/{id}/approve', 'approve')->middleware('admin.permission:refund_requests,edit');
         Route::patch('/{id}/reject', 'reject')->middleware('admin.permission:refund_requests,edit');
      });

      // Complaints Management
      Route::controller(ComplaintController::class)->prefix('complaints')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:complaints,view');
         Route::get('/trends', 'trends')->middleware('admin.permission:complaints,view');
         Route::post('/', 'store')->middleware('admin.permission:complaints,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:complaints,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:complaints,edit');
         Route::patch('/{id}/status', 'updateStatus')->middleware('admin.permission:complaints,edit');
         Route::patch('/{id}/qa-signoff', 'qaSignOff')->middleware('admin.permission:complaints,edit');
         Route::post('/{id}/attachments', 'storeAttachment')->middleware('admin.permission:complaints,edit');
         Route::post('/{id}/communications', 'storeCommunication')->middleware('admin.permission:complaints,edit');
      });

      // Invoices Management
      Route::controller(InvoiceController::class)->prefix('invoices')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:invoices,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:invoices,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:invoices,edit');
      });

      // Payments Management
      Route::controller(PaymentController::class)->prefix('payments')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:transactions,view');
         Route::patch('/{id}/cancel', 'cancelPayment')->middleware('admin.permission:transactions,edit');
      });

      // Points Transactions Management
      Route::controller(PointsTransactionController::class)->prefix('points-transactions')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:points_transactions,view');
      });
      
            // Contact Us Management (Admin)
      Route::controller(ContactUsController::class)->prefix('contact-us')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:contact_us,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:contact_us,view');
         Route::post('/{id}/reply', 'reply')->whereNumber('id')->middleware('admin.permission:contact_us,edit');
         Route::patch('/{id}/mark-read', 'markAsRead')->middleware('admin.permission:contact_us,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:contact_us,delete');
      });

            // Settings Management
      Route::controller(SettingsController::class)->prefix('settings')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:settings,view');
         Route::put('/', 'update')->middleware('admin.permission:settings,edit');
      });

            // Activity Logs Management
      Route::controller(ActivityLogController::class)->prefix('activity-logs')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:activity_logs,view');
      });

            // Admin Notifications Management
      Route::controller(AdminNotificationController::class)->prefix('notifications')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:notifications,view');
         Route::get('/unread', 'unread')->middleware('admin.permission:notifications,view');
         Route::get('/unread-count', 'unreadCount')->middleware('admin.permission:notifications,view');
         Route::get('/{id}', 'show')->middleware('admin.permission:notifications,view');
         Route::patch('/{id}/mark-read', 'markAsRead')->middleware('admin.permission:notifications,edit');
         Route::patch('/mark-all-read', 'markAllAsRead')->middleware('admin.permission:notifications,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:notifications,delete');
      });

            // General Notifications (broadcast to all customers)
      Route::controller(GeneralNotificationController::class)->prefix('general-notifications')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:general_notifications,view');
         Route::post('/', 'store')->middleware('admin.permission:general_notifications,add');
         Route::get('/{id}', 'show')->whereNumber('id')->middleware('admin.permission:general_notifications,view');
      });

      // Coupons Management (Admin)
      Route::controller(AdminCouponController::class)->prefix('coupons')->group(function () {
         Route::get('/', 'index')->middleware('admin.permission:coupons,view');
         Route::post('/', 'store')->middleware('admin.permission:coupons,add');
         Route::get('/{id}', 'show')->middleware('admin.permission:coupons,view');
         Route::put('/{id}', 'update')->middleware('admin.permission:coupons,edit');
         Route::patch('/{id}/toggle-active', 'toggleActive')->middleware('admin.permission:coupons,edit');
         Route::delete('/{id}', 'destroy')->middleware('admin.permission:coupons,delete');
      });
});

// Payment Callback Routes (Public - called by Ottu)
Route::controller(PaymentController::class)->prefix('payments/callback')->group(function () {
   Route::get('/success', 'success')->name('payments.success');
   Route::get('/cancel', 'cancel')->name('payments.cancel');
   Route::post('/notification', 'notification')->name('payments.notification');
   // Wallet charge callbacks
   Route::get('/wallet-charge/success', 'walletChargeSuccess')->name('payments.wallet-charge.success');
   Route::get('/wallet-charge/cancel', 'walletChargeCancel')->name('payments.wallet-charge.cancel');
   Route::post('/wallet-charge/notification', 'walletChargeNotification')->name('payments.wallet-charge.notification');
});

// Contact Us Routes (Public)
Route::controller(ContactUsController::class)->prefix('contact-us')->group(function () {
   Route::post('/', 'store');
});

// Utils Routes (Public)
Route::controller(UtilsController::class)->prefix('utils')->group(function () {
   Route::get('/categories', 'getCategories');
   Route::get('/categories/{categoryId}/subcategories', 'getSubcategories');
});

// Location Routes (Public)
Route::controller(GovernorateController::class)->prefix('governorates')->group(function () {
   Route::get('/country/{countryId}', 'getByCountry');
});

Route::controller(AreaController::class)->prefix('admin/areas')->group(function () {
   Route::get('/governorate/{governorateId}', 'getByGovernorate');
});

// Career Application Routes (Public)
Route::controller(CareerController::class)->prefix('careers')->group(function () {
   Route::post('/', 'store');
});

// Protected ERP endpoint: send order payload and return ERP response.
// Requires octopus.token middleware (Authorization: Bearer abc_... or X-Access-Token header)
Route::middleware('octopus.token')->group(function () {
    Route::post('/erp/orders/send', [PublicErpOrderController::class, 'sendOrder']);
    Route::get('/erp/orders/status', [PublicErpOrderController::class, 'getOrderStatus']);
});

// Protected Warehouse Stock endpoints: require admin authentication with product view permission.
Route::middleware(['auth:sanctum', 'special-order.portal', 'admin.permission:products,view'])
    ->controller(WarehouseStockController::class)
    ->prefix('warehouse')
    ->group(function () {
        Route::get('/stock', 'getStock');
        Route::get('/test-connection', 'testConnection');
    });

// Web Product Routes (Public)
Route::controller(WebProductController::class)->prefix('products')->group(function () {
   Route::get('/', 'getAllProductsWithVariants');
   Route::get('/variants-as-products', 'getAllVariantsAsProducts');
   Route::get('/most-selling', 'getMostSellingProducts');
   Route::get('/{id}', 'getProductWithVariants');
   Route::get('/category/{categoryId}', 'getProductsByCategoryWithVariants');
   Route::get('/subcategory/{subcategoryId}', 'getProductsBySubcategoryWithVariants');
});

// Web Category Routes (Public)
Route::controller(WebCategoryController::class)->group(function () {
   Route::get('/categories', 'getAllCategories');
   Route::get('/subcategories', 'getAllSubcategories');
   Route::get('categories/{categoryId}/subcategories', 'getSubcategoriesByCategory');
});

// Public Product Packagings (no auth, no pagination)
Route::get('/product-packagings', [ProductPackagingController::class, 'all']);

// Web Social Media Links Routes (Public)
Route::controller(WebSocialMediaLinkController::class)->prefix('social-media-links')->group(function () {
   Route::get('/', 'getAllActiveLinks');
});

// Web Team Members Routes (Public)
Route::controller(WebTeamMemberController::class)->prefix('team-members')->group(function () {
   Route::get('/', 'getAll');
});

// Web Sliders Routes (Public)
Route::controller(WebSliderController::class)->prefix('sliders')->group(function () {
   Route::get('/', 'getAllPublished');
});

// Web App Content Routes (Public)
Route::controller(WebAppContentController::class)->group(function () {
   Route::get('/about', 'getAbout');
   Route::get('/order-settings', 'getOrderSettings');
   Route::get('/payment-methods', 'getPaymentMethods');
   Route::get('/terms-and-conditions', 'getTermsAndConditions');
   Route::get('/offers', 'getOffers');
   Route::get('/offers/{id}', 'getOfferDetails')->whereNumber('id');
});

// Delivery time slots (public; uses settings: opening_time, closing_time, slot_interval, max_delivery_per_slot, day_offs, delivery_days)
Route::post('/delivery-slots', [DeliverySlotController::class, 'index']);

// Customer Authentication Routes (Public)
Route::controller(AuthController::class)->prefix('auth')->group(function () {
   Route::post('/register', 'register');
   Route::post('/login', 'login');
   Route::post('/check-customer', 'checkCustomer');
});

// Customer Authentication Routes (Protected)
Route::middleware('api.auth')->controller(AuthController::class)->prefix('auth')->group(function () {
   Route::post('/logout', 'logout');
   Route::get('/profile', 'profile');
});

// Customer Notifications Routes (Protected)
Route::middleware('api.auth')->controller(CustomerNotificationController::class)->prefix('notifications')->group(function () {
   Route::get('/', 'index');
   Route::get('/unread', 'unread');
   Route::get('/unread-count', 'unreadCount');
   Route::patch('/mark-all-read', 'markAllAsRead');
   Route::get('/{id}', 'show')->whereNumber('id');
   Route::patch('/{id}/mark-read', 'markAsRead')->whereNumber('id');
   Route::delete('/{id}', 'destroy')->whereNumber('id');
});

// Mobile Customer Notifications Routes (Protected)
Route::middleware('api.auth')->controller(CustomerNotificationController::class)->prefix('mobile/notifications')->group(function () {
   Route::get('/', 'index');
   Route::get('/unread', 'unread');
   Route::get('/unread-count', 'unreadCount');
   Route::patch('/mark-all-read', 'markAllAsRead');
   Route::get('/{id}', 'show')->whereNumber('id');
   Route::patch('/{id}/mark-read', 'markAsRead')->whereNumber('id');
   Route::delete('/{id}', 'destroy')->whereNumber('id');
});


// =====================================================================================================
// ================== Mobile Authentication Routes ======================================================
// =====================================================================================================
Route::prefix('mobile/auth')->group(function () {
   // OTP routes with aggressive rate limiting to prevent brute force
   Route::post('/send-otp', [MobileAuthController::class, 'sendOtp'])
      ->middleware('throttle:6,1'); // 6 requests per minute
   Route::post('/verify-otp', [MobileAuthController::class, 'verifyOtp'])
      ->middleware('throttle:6,1'); // 6 requests per minute to prevent brute force
   Route::post('/resend-otp', [MobileAuthController::class, 'resendOtp'])
      ->middleware('throttle:3,1'); // 3 requests per minute (more restrictive for resend)
   
   Route::post('/complete-registration', [MobileAuthController::class, 'completeRegistration'])->middleware('api.auth');
   Route::post('/logout', [MobileAuthController::class, 'logout'])->middleware('api.auth');
   Route::delete('/account', [MobileAuthController::class, 'deleteAccount'])->middleware('api.auth');
});
// =====================================================================================================
// ================== Mobile  Routes (Public) =====================================================
// =====================================================================================================
Route::prefix('mobile/offers')->group(function () {
      Route::get('/', [MobileOfferController::class, 'index']);
      Route::get('/by-product-variant/{productVariantId}', [MobileOfferController::class, 'getByProductVariant']);
      Route::get('/{id}', [MobileOfferController::class, 'show']);
   });

// Subscriptions Routes (Public & Protected) - Unified for Mobile & Web
Route::prefix('subscriptions')->group(function () {
   Route::get('/', [MobileSubscriptionController::class, 'index']);

   Route::middleware('api.auth')->group(function () {
      Route::post('/purchase', [MobileSubscriptionController::class, 'purchase'])->middleware('customer.account.completed');
      Route::get('/my-subscriptions', [MobileSubscriptionController::class, 'mySubscriptions']);
      Route::get('/my-subscriptions/{id}', [MobileSubscriptionController::class, 'mySubscriptionDetails'])->whereNumber('id');
   });

   Route::get('/{id}', [MobileSubscriptionController::class, 'show'])->whereNumber('id');
});

Route::prefix('mobile/services')->group(function () {
   Route::get('/', [MobileServiceController::class, 'index']);

   Route::middleware('api.auth')->group(function () {
      Route::post('/purchase', [MobileServiceController::class, 'purchase'])->middleware('customer.account.completed');
      Route::get('/vouchers', [MobileServiceController::class, 'vouchers']);
   });
});

Route::prefix('mobile/app-content')->group(function () {
      Route::get('/about', [MobileAppContentController::class, 'getAbout']);
      Route::get('/terms-and-conditions', [MobileAppContentController::class, 'getTermsAndConditions']);
      Route::get('/social-media-links', [MobileAppContentController::class, 'getSocialMediaLinks']);
      Route::get('/faqs', [MobileAppContentController::class, 'getFaqs']);
      Route::get('/order-settings', [MobileAppContentController::class, 'getOrderSettings']);
      Route::get('/update-settings', [MobileAppContentController::class, 'getUpdateSettings']);
      Route::get('/payment-methods', [MobileAppContentController::class, 'getPaymentMethods']);
   });

Route::prefix('mobile/products')->group(function () {
      Route::get('/', [MobileProductController::class, 'getAllProducts']);
      Route::get('/variants-as-products', [MobileProductController::class, 'getVariantsAsProducts']);
      Route::get('/most-selling', [MobileProductController::class, 'getMostSelling']);
      Route::get('/category/{categoryId}', [MobileProductController::class, 'getByCategory']);
      Route::get('/subcategory/{subcategoryId}', [MobileProductController::class, 'getBySubcategory']);
      Route::get('/{id}', [MobileProductController::class, 'show']);
   });

Route::prefix('mobile/categories')->group(function () {
      Route::get('/', [MobileCategoryController::class, 'getAllCategories']);
      Route::get('/subcategories', [MobileCategoryController::class, 'getAllSubcategories']);
      Route::get('/{categoryId}/subcategories', [MobileCategoryController::class, 'getSubcategoriesByCategory']);
   });

// =====================================================================================================
// ================== Mobile Order Routes (Protected) ======================================================
// =====================================================================================================
Route::middleware('api.auth')->prefix('mobile/orders')->group(function () {
   Route::post('/', [MobileOrderController::class, 'store'])->middleware('customer.account.completed');
   Route::get('/', [MobileOrderController::class, 'index']);
   Route::get('/{id}', [MobileOrderController::class, 'show']);
   Route::get('/{id}/invoice-pdf', [MobileOrderController::class, 'downloadInvoice']);
   Route::patch('/{id}/cancel', [MobileOrderController::class, 'cancel']);
   Route::post('/{id}/regenerate-payment-link', [MobileOrderController::class, 'regeneratePaymentLink']);
   Route::post('/{id}/sync-payment', [MobileOrderController::class, 'syncPayment']);
});

// Website customer orders (same contract as mobile; order numbers use WEB- prefix; Upayments return/cancel URLs point at the marketing site)
Route::middleware('api.auth')->prefix('web/orders')->group(function () {
   Route::post('/', [WebOrderController::class, 'store'])->middleware('customer.account.completed');
   Route::get('/', [WebOrderController::class, 'index']);
   Route::get('/{id}', [WebOrderController::class, 'show']);
   Route::get('/{id}/invoice-pdf', [WebOrderController::class, 'downloadInvoice']);
   Route::patch('/{id}/cancel', [WebOrderController::class, 'cancel']);
   Route::post('/{id}/regenerate-payment-link', [WebOrderController::class, 'regeneratePaymentLink']);
   Route::post('/{id}/sync-payment', [WebOrderController::class, 'syncPayment']);
});

Route::middleware('api.auth')->prefix('mobile/customer-addresses')->group(function () {
   Route::get('/', [MobileCustomerAddressController::class, 'index']);
   Route::post('/', [MobileCustomerAddressController::class, 'store']);
   Route::get('/{id}', [MobileCustomerAddressController::class, 'show']);
   Route::put('/{id}', [MobileCustomerAddressController::class, 'update']);
   Route::delete('/{id}', [MobileCustomerAddressController::class, 'destroy']);
});

Route::prefix('mobile/locations')->group(function () {
   Route::get('/countries', [MobileLocationController::class, 'getCountries']);
   Route::get('/countries/{countryId}/governorates', [MobileLocationController::class, 'getGovernoratesByCountry']);
   Route::get('/governorates/{governorateId}/areas', [MobileLocationController::class, 'getAreasByGovernorate']);
});

Route::middleware('api.auth')->prefix('mobile/payments')->group(function () {
   Route::get('/', [MobilePaymentController::class, 'index']);
});

// =====================================================================================================
// ================== Mobile Profile Routes (Protected) ======================================================
// =====================================================================================================
Route::middleware('api.auth')->prefix('mobile/profile')->group(function () {
   Route::get('/', [MobileProfileController::class, 'show']);
   Route::post('/', [MobileProfileController::class, 'update']);
   Route::patch('/language', [MobileProfileController::class, 'updateCurrentLanguage']);
   Route::put('/change-password', [MobileProfileController::class, 'changePassword']);
   Route::get('/referral', [MobileProfileController::class, 'referralInfo']);
   Route::post('/referral/verify', [MobileProfileController::class, 'verifyReferralCode']);
});

// =====================================================================================================
// ================== Mobile Points Transactions Routes (Protected) ======================================================
// =====================================================================================================
// Points convert settings (public – app can show rate and minimum before convert)

Route::middleware('api.auth')->prefix('mobile/points-transactions')->group(function () {
   Route::post('/convert-points', [MobilePointsTransactionController::class, 'convertPoints']);
   Route::get('/', [MobilePointsTransactionController::class, 'transactions']);
   Route::get('/convert-settings', [MobilePointsTransactionController::class, 'convertSettings']);
});

Route::middleware('api.auth')->post('/points-transactions/discount', [MobilePointsTransactionController::class, 'calculateDiscount']);

// =====================================================================================================
// ================== Mobile Wallet Routes (Protected) ======================================================
// =====================================================================================================
// Wallet charge settings (public – app can show bonus and minimum before charge)
Route::middleware('api.auth')->prefix('mobile/wallet')->group(function () {
   Route::post('/charge', [MobileWalletController::class, 'charge']);
   Route::get('/charge-settings', [MobileWalletController::class, 'chargeSettings']);
   Route::get('/charge-offers', [MobileWalletController::class, 'chargeOffers']);
});

Route::middleware('api.auth')->prefix('mobile/coupons')->group(function () {
   Route::post('/apply', [MobileCouponController::class, 'apply']);
});

Route::middleware('api.auth')->prefix('feedbacks')->group(function () {
   Route::get('/', [MobileFeedbackController::class, 'index']);
   Route::post('/', [MobileFeedbackController::class, 'store']);
});
   
Route::middleware('api.auth')->group(function () {
});

// =====================================================================================================
// ================== Octopus Integration Routes (Public) =============================================
// =====================================================================================================
Route::prefix('octopus')->middleware('octopus.token')->group(function () {
    Route::post('/orders', [OctopusOrderController::class, 'store']);
});
// =====================================================================================================
// =====================================================================================================
