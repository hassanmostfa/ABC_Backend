<?php

namespace App\Services\Orders;

use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class OrderInvoicePdfService
{
    /**
     * Why this order cannot be downloaded, or null when the PDF can be built.
     */
    public function unavailableMessage(Order $order): ?string
    {
        if ($order->status !== 'completed') {
            return 'Invoice PDF is available only for completed orders.';
        }

        if (! $order->invoice) {
            return 'This order has no invoice.';
        }

        return null;
    }

    public function download(Order $order): Response
    {
        $order->loadMissing([
            'customer',
            'charity',
            'items.product',
            'items.variant',
            'invoice.payments',
            'customerAddress.country',
            'customerAddress.governorate',
            'customerAddress.area',
        ]);

        $invoice = $order->invoice;
        $filename = $this->filename($invoice->invoice_number, $order->order_number);

        $html = View::make('pdf.order-invoice', $this->viewData($order))->render();

        return $this->pdfResponse($html, $filename);
    }

    private function pdfResponse(string $html, string $filename): Response
    {
        $tempDir = storage_path('app/mpdf-tmp');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'tempDir' => $tempDir,
            'margin_left' => 12,
            'margin_right' => 12,
            'margin_top' => 14,
            'margin_bottom' => 14,
            'directionality' => 'rtl',
        ]);
        $mpdf->autoScriptToLang = true;
        $mpdf->autoLangToFont = true;
        $mpdf->autoArabic = true;
        $mpdf->WriteHTML($html);

        return response($mpdf->Output('', Destination::STRING_RETURN), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(Order $order): array
    {
        $invoice = $order->invoice;
        $payments = $invoice->payments
            ->sortBy('id')
            ->values()
            ->map(function (Payment $payment) {
                return [
                    'number' => $payment->payment_number ?: ('#'.$payment->id),
                    'method' => $this->label($payment->method ?: $payment->gateway),
                    'amount' => $this->money($payment->amount),
                    'status' => $this->label($payment->status),
                    'paid_at' => $this->formatDateTime($payment->paid_at),
                    'reference' => $payment->receipt_id ?: $payment->track_id ?: $payment->tran_id,
                ];
            })
            ->all();

        $items = $order->items->values()->map(function ($item) {
            return [
                'name' => $this->itemDisplayName($item),
                'sku' => $item->sku ?: $item->variant?->sku ?: $item->product?->sku,
                'quantity' => (int) $item->quantity,
                'unit_price' => $this->money($item->unit_price),
                'discount' => $this->money($item->discount ?? 0),
                'tax' => $this->money($item->tax ?? 0),
                'total' => $this->money($item->total_price),
                'is_offer' => (bool) $item->is_offer,
            ];
        })->all();

        $deliveryDate = $order->delivery_date ? $this->formatDate($order->delivery_date) : null;
        $deliveryTime = $order->delivery_time
            ? Carbon::parse($order->delivery_time)->format('H:i')
            : null;
        $deliveryWhen = trim(implode(' ', array_filter([$deliveryDate, $deliveryTime]))) ?: null;
        $billTo = $this->billTo($order);
        $deliveryAddress = $this->deliveryAddress($order);
        $orderedAt = $this->formatDateTime($order->created_at);
        $completedAt = $order->status === 'completed'
            ? $this->formatDateTime($order->updated_at)
            : null;

        return [
            'company' => config('app.name', 'ABC'),
            'logo_src' => $this->logoDataUri(),
            'invoice_number' => $invoice->invoice_number,
            'greeting_name' => $this->greetingName($billTo['name']),
            'order_details' => $this->orderDetailsRows(
                $order,
                $billTo['name'],
                $deliveryAddress,
                $orderedAt,
                $deliveryWhen,
                $completedAt
            ),
            'note' => $order->note,
            'items' => $items,
            'payments' => $payments,
            'summary' => $this->summary($order),
            'generated_at' => $this->formatDateTime(now()),
        ];
    }

    /**
     * @return list<array{label: string, value: string, multiline?: bool}>
     */
    private function orderDetailsRows(
        Order $order,
        string $customerName,
        string $deliveryAddress,
        ?string $orderedAt,
        ?string $deliveryWhen,
        ?string $completedAt
    ): array {
        $invoice = $order->invoice;
        $rows = [
            ['label' => 'رقم الطلب', 'value' => $order->order_number ?: '—'],
            ['label' => 'وقت الطلب', 'value' => $orderedAt ?: '—'],
            ['label' => 'موعد التوصيل', 'value' => $deliveryWhen ?: '—'],
        ];

        if ($completedAt) {
            $rows[] = ['label' => 'وقت إتمام الطلب', 'value' => $completedAt];
        }

        $rows[] = ['label' => 'طريقة الدفع', 'value' => $this->label($order->payment_method)];
        $rows[] = ['label' => 'نوع التوصيل', 'value' => $this->label($order->delivery_type)];
        $rows[] = ['label' => 'اسم العميل', 'value' => $customerName];
        $rows[] = [
            'label' => 'عنوان العميل',
            'value' => $deliveryAddress,
            'multiline' => true,
        ];
        $rows[] = ['label' => 'رقم الفاتورة', 'value' => $invoice->invoice_number ?: '—'];
        $rows[] = ['label' => 'حالة الفاتورة', 'value' => $this->label($invoice->status)];

        if ($order->erp_invoice_no) {
            $rows[] = ['label' => 'فاتورة ERP', 'value' => $order->erp_invoice_no];
        }

        $paidAt = $this->formatDateTime($invoice->paid_at);
        if ($paidAt) {
            $rows[] = ['label' => 'تاريخ السداد', 'value' => $paidAt];
        }

        return $rows;
    }

    private function logoDataUri(): ?string
    {
        $path = public_path('images/ABC LOGO.png');
        if (! is_file($path)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode((string) file_get_contents($path));
    }

    private function greetingName(string $fullName): string
    {
        $fullName = trim($fullName);
        if ($fullName === '' || $fullName === '—') {
            return 'عميلنا العزيز';
        }

        $parts = preg_split('/\s+/u', $fullName) ?: [];

        return $parts[0] ?? $fullName;
    }

    /**
     * @return array{name: string, lines: list<string>}
     */
    private function billTo(Order $order): array
    {
        if ($order->customer) {
            return [
                'name' => $order->customer->name ?: 'عميل',
                'lines' => array_values(array_filter([
                    $order->customer->phone,
                    $order->customer->email,
                ])),
            ];
        }

        if ($order->charity) {
            return [
                'name' => $order->charity->name_ar ?: $order->charity->name_en ?: 'جمعية',
                'lines' => array_values(array_filter([
                    $order->charity->phone,
                ])),
            ];
        }

        return ['name' => '—', 'lines' => []];
    }

    private function deliveryAddress(Order $order): string
    {
        $address = $order->customerAddress;
        if (! $address instanceof CustomerAddress) {
            $fallback = trim((string) $order->address);

            return $fallback !== '' ? $fallback : '—';
        }

        $location = array_filter([
            $this->placeLabel($address->area),
            $this->placeLabel($address->governorate),
            $this->placeLabel($address->country),
        ]);

        $line = $address->formatted_address;
        if ($location !== []) {
            $suffix = implode(', ', $location);
            $line = $line === '—' ? $suffix : $line.', '.$suffix;
        }

        if ($address->phone_number) {
            $line .= "\n".$address->phone_number;
        }

        return $line;
    }

    /**
     * @return list<array{label: string, value: string, emphasis?: bool}>
     */
    private function summary(Order $order): array
    {
        $invoice = $order->invoice;
        $rows = [
            ['label' => 'المجموع الفرعي', 'value' => $this->money($order->total_amount)],
            ['label' => 'رسوم التوصيل', 'value' => $this->money($invoice->delivery_fee ?? 0)],
            ['label' => 'الضريبة', 'value' => $this->money($invoice->tax_amount)],
        ];

        $discounts = [
            'خصم العروض' => $invoice->offer_discount,
            'خصم الكوبون' => $invoice->coupons_discount,
            'خصم خاص' => $invoice->special_discount,
            'خصم النقاط' => $invoice->points_discount,
        ];

        foreach ($discounts as $label => $amount) {
            if ((float) $amount > 0) {
                $extra = $label === 'خصم النقاط' && (int) $invoice->used_points > 0
                    ? ' ('.(int) $invoice->used_points.' نقطة)'
                    : '';
                $rows[] = ['label' => $label.$extra, 'value' => '- '.$this->money($amount)];
            }
        }

        $refunded = $invoice->differenceRefundsTotal();
        if ($refunded > 0) {
            $rows[] = ['label' => 'مبلغ مسترد (تعديل الطلب)', 'value' => '- '.$this->money($refunded)];
        }

        $rows[] = [
            'label' => 'الإجمالي الكلي',
            'value' => $this->money($invoice->amount_due),
            'grand' => true,
        ];

        $netPaid = $invoice->netPaidAmount();
        if ($netPaid > 0 || $invoice->status === 'paid') {
            $rows[] = ['label' => 'المبلغ المدفوع', 'value' => $this->money($netPaid)];
        }

        return $rows;
    }

    private function itemDisplayName($item): string
    {
        $name = trim((string) ($item->name ?? ''));
        if ($name === '' && $item->product) {
            $ar = trim((string) ($item->product->name_ar ?? ''));
            $en = trim((string) ($item->product->name_en ?? ''));
            $name = $ar !== '' ? $ar : $en;
        }

        if ($name === '') {
            $name = 'صنف';
        }

        $size = trim((string) ($item->variant?->size ?? ''));
        if ($size !== '' && ! str_contains(mb_strtolower($name), mb_strtolower($size))) {
            $name .= ' - '.$size;
        }

        return $name;
    }

    private function placeLabel($model): ?string
    {
        if (! $model) {
            return null;
        }

        $ar = trim((string) ($model->name_ar ?? ''));
        $en = trim((string) ($model->name_en ?? ''));

        return $ar !== '' ? $ar : ($en !== '' ? $en : null);
    }

    private function filename(?string $invoiceNumber, ?string $orderNumber): string
    {
        $base = $invoiceNumber ?: $orderNumber ?: 'order';
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) ?: 'order';

        return 'invoice-'.trim($safe, '-').'.pdf';
    }

    private function money(mixed $amount): string
    {
        return number_format((float) $amount, 3).' د.ك';
    }

    private function label(?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '—';
        }

        return match ($value) {
            'completed' => 'مكتملة',
            'failed' => 'فاشلة',
            'refunded' => 'مستردة',
            'pending' => 'قيد الانتظار',
            'processing' => 'قيد المعالجة',
            'cancelled' => 'ملغى',
            'refund' => 'مسترد',
            'rejected' => 'مرفوض',
            'paid' => 'مدفوعة',
            'cash' => 'نقداً',
            'wallet' => 'المحفظة',
            'online_link' => 'دفع إلكتروني',
            'credit' => 'آجل',
            'delivery' => 'توصيل',
            'pickup' => 'استلام من الفرع',
            default => $value,
        };
    }

    private function formatDateTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $dt = $value instanceof Carbon ? $value->copy() : Carbon::parse($value);

        return $dt->timezone(config('app.timezone', 'Asia/Kuwait'))
            ->locale('ar')
            ->translatedFormat('d M Y، h:i A');
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $dt = $value instanceof Carbon ? $value->copy() : Carbon::parse($value);

        return $dt->timezone(config('app.timezone', 'Asia/Kuwait'))
            ->locale('ar')
            ->translatedFormat('d M Y');
    }
}
