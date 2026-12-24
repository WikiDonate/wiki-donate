@php
    $formula = $donation->formula;
    $article = $formula?->article;
    $date = ($donation->completed_at ?? $donation->created_at)?->format('d M, Y');
    $amount = number_format((float) $donation->amount, 2);
    $currency = strtoupper($donation->currency ?: 'USD');
    $donorName = $donation->user?->username ?: ($donation->donor_name ?: 'Guest');
    $donorEmail = $donation->user?->email ?: $donation->donor_email;
@endphp
<!DOCTYPE html>
<html>
<head>
    <title>New donation received - Wiki Donate</title>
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
                            <h1 style="margin: 0 0 8px 0; font-size: 22px; font-weight: 700; color: #ffffff;">New donation received</h1>
                            <p style="margin: 0; font-size: 14px; color: rgba(255, 255, 255, 0.9);">A donor just completed a donation</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 32px 24px;">
                            <p style="margin: 0 0 16px 0; font-size: 16px; color: #374151; line-height: 1.5;">
                                A donation of <strong>{{ $currency }} {{ $amount }}</strong> was completed on WikiDonate.
                            </p>
                            <p style="margin: 0 0 8px 0; font-size: 14px; color: #374151;">
                                <strong style="color: #111827;">Donation details</strong>
                            </p>
                            <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Donor: <strong>{{ $donorName }}</strong>@if ($donorEmail) ({{ $donorEmail }})@endif</p>
                            @if ($article?->title)
                                <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Article: <strong>{{ $article->title }}</strong></p>
                            @endif
                            @if ($formula?->name)
                                <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Formula: <strong>{{ $formula->name }}</strong></p>
                            @endif
                            <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Payment method: <strong>{{ ucfirst($donation->payment_method ?: 'unknown') }}</strong></p>
                            @if ($date)
                                <p style="margin: 0 0 6px 0; font-size: 14px; color: #374151;">Date: <strong>{{ $date }}</strong></p>
                            @endif
                            <p style="margin: 0 0 16px 0; font-size: 14px; color: #374151;">Donation ID: <strong>#{{ $donation->id }}</strong></p>
                            <p style="margin: 0; font-size: 12px; color: #6b7280;">
                                Review it in Admin → Donations.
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
