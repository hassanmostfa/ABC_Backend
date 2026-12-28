<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Setting;
use App\Models\SettingTranslation;

class SettingSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $settings = [
            [
                'key' => 'one_point_money_value',
                'value' => '1', // Money value per 1 point (e.g. 0.1 = 1 point = 0.1 KWD)
            ],
            [
                'key' => 'min_points_to_convert',
                'value' => '10', // Minimum points required to convert to wallet money
            ],
            [
                'key' => 'wallet_charge_gift',
                'value' => '5', // Default gift percentage when no charge offer is selected (e.g. 5 = 5%, 50 KWD charge -> 2.5 KWD bonus credited as points)
            ],
            [
                'key' => 'minimum_wallet_charge',
                'value' => '1', // Minimum amount (KWD) to charge wallet
            ],
            [
                'key' => 'tax',
                'value' => '0.15', // Tax rate (15%)
            ],
            [
                'key' => 'otp_test_code',
                'value' => '1234', // OTP test code for development/testing
            ],
            [
                'key' => 'is_production',
                'value' => '0', // 0 = false (development), 1 = true (production)
            ],
            // Delivery Settings
            [
                'key' => 'delivery_price',
                'value' => '3', // Delivery price
            ],
            [
                'key' => 'minimum_home_order',
                'value' => '5', // Minimum home order amount
            ],
            [
                'key' => 'minimum_charity_order',
                'value' => '13', // Minimum charity order amount
            ],
            [
                'key' => 'special_order_max_discount_percentage',
                'value' => '50', // Largest discount (%) the call center may grant on a special order
            ],
            [
                'key' => 'opening_time',
                'value' => '10:00 am', // Opening time
            ],
            [
                'key' => 'closing_time',
                'value' => '10:00 pm', // Closing time
            ],
            [
                'key' => 'delivery_days',
                'value' => '7', // Delivery days
            ],
            [
                'key' => 'same_day_delivery_enabled',
                'value' => '1', // 1 = today is bookable, 0 = earliest bookable date is tomorrow
            ],
            [
                'key' => 'erp_stock_sync_enabled',
                'value' => '1', // 1 = sync stock from ERP, 0 = skip ERP stock sync
            ],
            [
                'key' => 'order_stock_check_enabled',
                'value' => '1', // 1 = reject orders that exceed variant stock, 0 = create the order anyway
            ],
            [
                'key' => 'slot_interval',
                'value' => '720', // Slot interval (in minutes)
            ],
            [
                'key' => 'max_delivery_per_slot',
                'value' => '999', // Maximum delivery per slot
            ],
            [
                'key' => 'day_offs',
                'value' => '[]', // Day offs (JSON array, e.g., ["saturday", "sunday"])
            ],
            [
                'key' => 'complaint_action_emails',
                'value' => json_encode(config('complaints.action_emails', [])), // Emails notified on every new complaint (JSON array)
            ],
            // Payment gateway / method customer codes (configure per provider)
            [
                'key' => 'cash_customer_code',
                'value' => '',
            ],
            [
                'key' => 'wallet_customer_code',
                'value' => '',
            ],
            [
                'key' => 'knet_customer_code',
                'value' => '',
            ],
            [
                'key' => 'credit_card_customer_code',
                'value' => '',
            ],
            // Payment method visibility: 1 = true (shown), 0 = false (hidden)
            [
                'key' => 'cash_payment_enabled',
                'value' => '1',
            ],
            [
                'key' => 'wallet_payment_enabled',
                'value' => '1',
            ],
            [
                'key' => 'credit_card_payment_enabled',
                'value' => '1',
            ],
            [
                'key' => 'knet_payment_enabled',
                'value' => '1',
            ],
            [
                'key' => 'apple_pay_payment_enabled',
                'value' => '1',
            ],
            // Referral Settings
            [
                'key' => 'referral_points',
                'value' => '10', // Points awarded to the referrer after the new customer completes a paid order
            ],
            // Points earned from a completed paid order: 1 = on, 0 = off
            [
                'key' => 'order_points_enabled',
                'value' => '1',
            ],
            [
                'key' => 'order_points_per_kwd',
                'value' => '10', // Points given for each 1 KWD of the paid invoice
            ],
            // App update dialogs (1 = yes, 0 = no)
            [
                'key' => 'android_show_update_dialog',
                'value' => '0',
            ],
            [
                'key' => 'android_force_update',
                'value' => '0',
            ],
            [
                'key' => 'ios_show_update_dialog',
                'value' => '0',
            ],
            [
                'key' => 'ios_force_update',
                'value' => '0',
            ],
        ];

        foreach ($settings as $setting) {
            Setting::updateOrCreate(
                ['key' => $setting['key']],
                ['value' => $setting['value']]
            );
        }

        // Translatable settings with default content
        $translatableSettings = [
            'about' => [
                'en' => "Welcome to our application.\n\nWe are committed to providing you with the best experience. Our mission is to deliver quality products and excellent service to our customers.\n\nThank you for choosing us.",
                'ar' => "مرحباً بكم في تطبيقنا.\n\nنحن ملتزمون بتقديم أفضل تجربة لكم. مهمتنا هي تقديم منتجات عالية الجودة وخدمة ممتازة لعملائنا.\n\nشكراً لاختياركم لنا.",
            ],
            'terms_and_conditions' => [
                'en' => "Terms and Conditions\n\n1. Acceptance of Terms\nBy using our application, you agree to these terms and conditions.\n\n2. Use of Service\nYou must use the service in compliance with applicable laws and regulations.\n\n3. Privacy\nYour privacy is important to us. Please review our privacy policy for more information.\n\n4. Changes\nWe reserve the right to modify these terms at any time. Continued use of the service constitutes acceptance of changes.",
                'ar' => "الشروط والأحكام\n\n1. قبول الشروط\nباستخدام تطبيقنا، فإنك توافق على هذه الشروط والأحكام.\n\n2. استخدام الخدمة\nيجب عليك استخدام الخدمة بما يتوافق مع القوانين واللوائح المعمول بها.\n\n3. الخصوصية\nخصوصيتك مهمة بالنسبة لنا. يرجى مراجعة سياسة الخصوصية لمزيد من المعلومات.\n\n4. التغييرات\nنحتفظ بالحق في تعديل هذه الشروط في أي وقت. يشكل الاستمرار في استخدام الخدمة قبولاً للتغييرات.",
            ],
        ];

        foreach ($translatableSettings as $key => $translations) {
            $setting = Setting::updateOrCreate(
                ['key' => $key],
                ['value' => null]
            );

            foreach ($translations as $locale => $value) {
                SettingTranslation::updateOrCreate(
                    ['setting_id' => $setting->id, 'locale' => $locale],
                    ['value' => $value]
                );
            }
        }
    }
}
