@php
    $formula = $donation->formula;
    $article = $formula?->article;
    $currency = strtoupper($donation->currency ?: 'USD');
    $refunded = number_format((float) $refundAmount, 2);
    $original = number_format((float) $donation->amount, 2);
    $totalRefunded = number_format((float) ($donation->refund_amount ?? $refundAmount), 2);
    $fullyRefunded = $donation->isRefunded();
    $reason = ucfirst(str_replace('_', ' ', $refundReason ?: 'refund'));
    $date = ($donation->refunded_at ?? $donation->completed_at ?? $donation->created_at)?->format('d M, Y');
@endphp
<!DOCTYPE html>
<html>
<head>
    <title>Refund issued - Wiki Donate</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <style>
        body { margin: 0; padding: 0; background-color: #f4f4f5; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; }
        table { border-collapse: collapse; }
    </style>
</head>
<body style="margin: 0; padding: 0; background-color: #f4f4f5;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f4f4f5; padding: 40px 0;">
        <tr>
            <td align="center">
                <table width="100%" cellpadding="0" cellspacing="0" style="max-width: 500px; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px rgba(0, 0, 0, 0.05); border: 1px solid #e5e7eb;">
                    <tr>
                        <td style="padding: 32px 24px; text-align: center; background: linear-gradient(135deg, #4f46e5, #9333ea);">
                            <h1 style="margin: 0 0 8px 0; font-size: 22px; font-weight: 700; color: #ffffff;">
                                {{ $fullyRefunded ? 'Your donation has been refunded' : 'A refund has been issued' }}
                            </h1>
                            <p style="margin: 0; font-size: 14px; color: rgba(255, 255, 255, 0.9);">Refund notification</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 32px 24px;">
                            <p style="margin: 0 0 16px 0; font-size: 16px; color: #374151; line-height: 1.5;">
                                A refund of <strong>{{ $currency }} {{ $refunded }}</strong> has been issued for your donation.
                            </p>
                            <p style="margin: 0 0 8px 0; font-size: 14px; color: #374151;">
                                <strong style="color: #111827;">Refund details</strong>
                            </p>
                            <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Original donation: <strong>{{ $currency }} {{ $original }}</strong></p>
                            <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Total refunded: <strong>{{ $currency }} {{ $totalRefunded }}</strong></p>
                            @if ($article?->title)
                                <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Article: <strong>{{ $article->title }}</strong></p>
                            @endif
                            @if ($formula?->name)
                                <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Formula: <strong>{{ $formula->name }}</strong></p>
                            @endif
                            <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Reason: <strong>{{ $reason }}</strong></p>
                            <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Payment method: <strong>{{ ucfirst($donation->payment_method ?: 'unknown') }}</strong></p>
                            @if ($date)
                                <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Date: <strong>{{ $date }}</strong></p>
                            @endif
                            <p style="margin: 0 0 16px 0; font-size: 14px; color: #374151;">Donation ID: <strong>#{{ $donation->id }}</strong></p>
                            <p style="margin: 0; font-size: 14px; color: #6b7280; line-height: 1.5;">
                                The refund is processed by your payment provider and may take a few business days to appear.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 0 24px 32px 24px;">
                            <hr style="border: none; border-top: 1px solid #e5e7eb; margin: 0 0 16px 0;">
                            <p style="margin: 0; font-size: 12px; color: #9ca3af; text-align: center;">- The Wiki Donate Team</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
