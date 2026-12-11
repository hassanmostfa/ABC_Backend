<?php

use App\Models\PermissionCategory;
use App\Models\PermissionItem;
use App\Models\Role;
use App\Models\RolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $category = PermissionCategory::query()->where('slug', 'orders_management')->first();
        if (!$category) {
            return;
        }

        $orderEdit = PermissionItem::query()->updateOrCreate(
            ['slug' => 'order_edit'],
            [
                'name' => 'Edit Orders',
                'permission_category_id' => $category->id,
                'description' => 'Update existing orders (items, totals, payment method, etc.)',
                'sort_order' => 3,
                'is_active' => true,
            ]
        );

        $orderRecreate = PermissionItem::query()->updateOrCreate(
            ['slug' => 'order_recreate'],
            [
                'name' => 'Recreate Orders',
                'permission_category_id' => $category->id,
                'description' => 'Cancel a cash order and recreate it with new data',
                'sort_order' => 4,
                'is_active' => true,
            ]
        );

        $superAdmin = Role::query()->where('name', 'Super Admin')->first();
        if ($superAdmin) {
            foreach ([$orderEdit, $orderRecreate] as $item) {
                $superAdmin->permissions()->updateOrCreate(
                    ['permission_item_id' => $item->id],
                    [
                        'can_view' => true,
                        'can_add' => true,
                        'can_edit' => true,
                        'can_delete' => true,
                    ]
                );
            }
        }

        $ordersItem = PermissionItem::query()->where('slug', 'orders')->first();
        if (!$ordersItem) {
            return;
        }

        RolePermission::query()
            ->where('permission_item_id', $ordersItem->id)
            ->get()
            ->each(function (RolePermission $ordersPermission) use ($orderEdit, $orderRecreate): void {
                if ($ordersPermission->can_edit) {
                    RolePermission::query()->updateOrCreate(
                        [
                            'role_id' => $ordersPermission->role_id,
                            'permission_item_id' => $orderEdit->id,
                        ],
                        [
                            'can_view' => true,
                            'can_add' => false,
                            'can_edit' => true,
                            'can_delete' => false,
                        ]
                    );
                }

                if ($ordersPermission->can_add) {
                    RolePermission::query()->updateOrCreate(
                        [
                            'role_id' => $ordersPermission->role_id,
                            'permission_item_id' => $orderRecreate->id,
                        ],
                        [
                            'can_view' => true,
                            'can_add' => true,
                            'can_edit' => false,
                            'can_delete' => false,
                        ]
                    );
                }
            });
    }

    public function down(): void
    {
        foreach (['order_edit', 'order_recreate'] as $slug) {
            $item = PermissionItem::query()->where('slug', $slug)->first();
            if (!$item) {
                continue;
            }

            DB::table('role_permissions')->where('permission_item_id', $item->id)->delete();
            $item->delete();
        }
    }
};