<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>فاتورة {{ $invoice_number }}</title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: dejavusans, sans-serif;
            font-size: 11px;
            color: #1f2937;
            margin: 0;
            padding: 24px 20px 32px;
            background: #f0f2f5;
            direction: rtl;
            text-align: right;
        }
        .sheet {
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 14px;
            padding: 28px 32px 32px;
        }
        .brand {
            margin-bottom: 22px;
        }
        .brand-logo {
            height: 56px;
            width: auto;
            max-width: 220px;
        }
        .brand-fallback {
            font-size: 26px;
            font-weight: bold;
            color: #06c167;
        }
        .greeting {
            font-size: 12px;
            line-height: 1.8;
            color: #374151;
            margin-bottom: 22px;
        }
        .greeting strong { color: #111827; }
        table.meta {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 24px;
        }
        table.meta td {
            padding: 9px 0;
            border-bottom: 1px solid #f3f4f6;
            vertical-align: top;
        }
        table.meta td.lbl {
            width: 38%;
            color: #6b7280;
            font-size: 10.5px;
            padding-left: 12px;
        }
        table.meta td.val {
            color: #111827;
            font-weight: 600;
            font-size: 11px;
        }
        table.meta td.val.address {
            font-weight: normal;
            line-height: 1.65;
            unicode-bidi: plaintext;
        }
        table.items {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8px;
        }
        table.items thead th {
            background: #f3f4f6;
            color: #4b5563;
            font-size: 10px;
            font-weight: 600;
            padding: 10px 8px;
            text-align: right;
        }
        table.items tbody td {
            padding: 11px 8px;
            border-bottom: 1px solid #f3f4f6;
            vertical-align: top;
        }
        table.items th.num,
        table.items td.num {
            text-align: left;
            white-space: nowrap;
            direction: ltr;
            unicode-bidi: embed;
        }
        table.totals {
            width: 300px;
            margin-top: 18px;
            margin-right: auto;
            margin-left: 0;
            border-collapse: collapse;
        }
        table.totals td {
            padding: 7px 0;
            font-size: 11px;
        }
        table.totals td.lbl { color: #6b7280; text-align: right; }
        table.totals td.amt {
            text-align: left;
            font-weight: 600;
            direction: ltr;
            unicode-bidi: embed;
        }
        table.totals tr.grand td {
            padding-top: 12px;
            border-top: 1px solid #e5e7eb;
            font-size: 13px;
            font-weight: bold;
        }
        table.totals tr.grand td.lbl { color: #111827; }
        table.totals tr.grand td.amt {
            color: #06c167;
            font-size: 14px;
        }
        .section-title {
            margin-top: 22px;
            margin-bottom: 8px;
            font-size: 12px;
            font-weight: bold;
            color: #111827;
        }
        table.payments {
            width: 100%;
            border-collapse: collapse;
        }
        table.payments th {
            background: #f9fafb;
            font-size: 10px;
            color: #6b7280;
            padding: 8px;
            text-align: right;
        }
        table.payments td {
            padding: 8px;
            border-bottom: 1px solid #f3f4f6;
            font-size: 10px;
        }
        .note {
            margin-top: 20px;
            padding: 12px 14px;
            background: #f9fafb;
            border-radius: 8px;
            border: 1px solid #e5e7eb;
            line-height: 1.65;
        }
        .note-title {
            font-size: 10px;
            color: #6b7280;
            margin-bottom: 4px;
        }
        .footer {
            margin-top: 22px;
            font-size: 9px;
            color: #9ca3af;
            text-align: center;
        }
        .offer-tag {
            font-size: 9px;
            color: #059669;
        }
    </style>
</head>
<body>
    <div class="sheet">
        <div class="brand">
            @if(!empty($logo_src))
                <img src="{{ $logo_src }}" class="brand-logo" alt="{{ $company }}">
            @else
                <span class="brand-fallback">{{ $company }}</span>
            @endif
        </div>

        <div class="greeting">
            مرحباً <strong>{{ $greeting_name }}</strong>،
            شكراً لاختيارك <strong>{{ $company }}</strong>.
            فيما يلي تفاصيل طلبك:
        </div>

        <table class="meta">
            @foreach($order_details as $row)
                <tr>
                    <td class="lbl">{{ $row['label'] }}</td>
                    <td class="val @if(!empty($row['multiline'])) address @endif">{{ $row['value'] }}</td>
                </tr>
            @endforeach
        </table>

        <table class="items">
            <thead>
                <tr>
                    <th>اسم الصنف</th>
                    <th class="num">الكمية</th>
                    <th class="num">سعر الوحدة</th>
                    <th class="num">الإجمالي</th>
                </tr>
            </thead>
            <tbody>
                @forelse($items as $item)
                    <tr>
                        <td>
                            {{ $item['name'] }}
                            @if($item['is_offer'])
                                <span class="offer-tag">(عرض)</span>
                            @endif
                        </td>
                        <td class="num">{{ $item['quantity'] }}</td>
                        <td class="num">{{ $item['unit_price'] }}</td>
                        <td class="num">{{ $item['total'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" style="color:#9ca3af;">لا توجد أصناف في هذا الطلب.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <table class="totals">
            @foreach($summary as $row)
                <tr @if(!empty($row['grand'])) class="grand" @endif>
                    <td class="lbl">{{ $row['label'] }}</td>
                    <td class="amt">{{ $row['value'] }}</td>
                </tr>
            @endforeach
        </table>

        @if(count($payments) > 0)
            <div class="section-title">المدفوعات</div>
            <table class="payments">
                <thead>
                    <tr>
                        <th>العملية</th>
                        <th>الطريقة</th>
                        <th>الحالة</th>
                        <th>التاريخ</th>
                        <th class="num">المبلغ</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($payments as $payment)
                        <tr>
                            <td>{{ $payment['number'] }}</td>
                            <td>{{ $payment['method'] }}</td>
                            <td>{{ $payment['status'] }}</td>
                            <td>{{ $payment['paid_at'] ?: '—' }}</td>
                            <td class="num">{{ $payment['amount'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @if($note)
            <div class="note">
                <div class="note-title">ملاحظة</div>
                <div style="white-space: pre-line; unicode-bidi: plaintext;">{{ $note }}</div>
            </div>
        @endif

        <div class="footer">
            تم إنشاء هذه الفاتورة في {{ $generated_at }}
        </div>
    </div>
</body>
</html>