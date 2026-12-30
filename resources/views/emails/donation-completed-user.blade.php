@php
    $username = $donation->user?->username ?: ($donation->donor_name ?: 'Friend');
    $amount = number_format((float) $donation->amount, 2);
    $formulaLink = $donation->formula?->shareUrl();
@endphp
<!DOCTYPE html>
<html>
<head>
    <title>Donation received - Wiki Donate</title>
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
                            <h1 style="margin: 0 0 8px 0; font-size: 22px; font-weight: 700; color: #ffffff;">Thank you for your donation!</h1>
                            <p style="margin: 0; font-size: 14px; color: rgba(255, 255, 255, 0.9);">Your donation has been received</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 32px 24px;">
                            <p style="margin: 0 0 12px 0; font-size: 16px; color: #374151;">Dear {{ $username }},</p>
                            <p style="margin: 0; font-size: 15px; color: #374151; line-height: 1.6;">
                                Thank you for your generosity in donating <strong>${{ $amount }}</strong>!
                                Share the link to the formula you chose to donate through
                                @if ($formulaLink)
                                    <a href="{{ $formulaLink }}" style="color: #4f46e5;">{{ $formulaLink }}</a>.
                                @else
                                    your formula page.
                                @endif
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
